<?php

namespace Codeva\Watch\Concerns;

use Codeva\Watch\Compatibility;
use Codeva\Watch\Core;
use Codeva\Watch\ExecutionStage;
use Codeva\Watch\Facades\Watch;
use Codeva\Watch\Hooks\GlobalMiddleware;
use Codeva\Watch\Hooks\RouteMiddleware;
use Codeva\Watch\State\CommandState;
use Codeva\Watch\State\RequestState;
use Codeva\Watch\Support\Platform;
use Codeva\Watch\Types\Str;
use Illuminate\Cache\Events\CacheEvent;
use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Routing\Route;
use Monolog\LogRecord;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use WeakMap;

use function array_shift;
use function array_unshift;
use function count;
use function debug_backtrace;
use function hash;
use function in_array;
use function is_string;
use function memory_reset_peak_usage;
use function preg_match;
use function preg_split;
use function random_int;
use function str_replace;
use function str_starts_with;
use function trim;

/**
 * @internal
 *
 * @mixin Core<RequestState|CommandState>
 */
trait CapturesState
{
    /** Security records one execution may send; see pendSecurityEvent(). */
    private const int MAX_SECURITY_EVENTS = 20;

    private bool $sampling = true;

    private bool $paused = false;

    /**
     * Exceptions from an unsampled execution, sent with a minimal execution
     * record when it finishes; everything else it recorded is discarded.
     *
     * @var list<array<mixed>>
     */
    private array $pendingExceptions = [];

    /**
     * Security records of this execution (SecuritySensor). They are sent when it
     * finishes, sampled or not: an attack is no less real for being in the share
     * of traffic that is not traced. At most MAX_SECURITY_EVENTS per execution.
     *
     * @var list<array<mixed>>
     */
    private array $pendingSecurityEvents = [];

    /**
     * @var list<array{class-string<Throwable>, callable(Throwable): (string|null)}>
     */
    private array $groupUsingCallbacks = [];

    private bool $captureDefaultVendorCommands = false;

    /**
     * @var WeakMap<Event, float>
     */
    private WeakMap $scheduledTasksSampleRates;

    /**
     * @var WeakMap<Route, bool>
     */
    private WeakMap $routesWithMiddlewareRegistered;

    /**
     * @api
     */
    public function sample(float $rate = 1.0): void
    {
        if ($rate < 0 || $rate > 1) {
            $rate = 0.0;
        }

        $this->applySampling($this->roll($rate), $rate);
    }

    private function roll(float $rate): bool
    {
        return (random_int(0, PHP_INT_MAX) / PHP_INT_MAX) <= $rate;
    }

    /**
     * The rate lives on the shared SampleRate, which every record references,
     * so a later override applies to the records already in the buffer too.
     */
    private function applySampling(bool $sample, float $rate): void
    {
        $this->sampling = $sample;
        $this->sampleRate->value = $rate;

        $this->ingest->shouldDigestWhenBufferIsFull($sample);

        Compatibility::addSamplingToContext($sample);
        Compatibility::addSampleRateToContext($rate);
    }

    /**
     * @api
     *
     * Override how exceptions of a class (and its subclasses) are grouped. The
     * callback returns the grouping key, or null to use the default.
     *
     * @param  class-string<Throwable>  $class
     * @param  callable(Throwable): (string|null)  $callback
     */
    public function groupUsing(string $class, callable $callback): void
    {
        $this->groupUsingCallbacks[] = [$class, $callback];
    }

    private function customFingerprint(Throwable $e): ?string
    {
        foreach ($this->groupUsingCallbacks as [$class, $callback]) {
            if ($e instanceof $class) {
                $key = $this->ignore(static fn () => $callback($e));

                if (is_string($key) && $key !== '') {
                    return hash('xxh128', $key);
                }
            }
        }

        return null;
    }

    /**
     * @api
     */
    public function dontSample(): void
    {
        $this->sample(rate: 0);
    }

    /**
     * @api
     */
    public function sampling(): bool
    {
        return $this->sampling;
    }

    /**
     * @internal
     */
    public function configureRequestSampling(): void
    {
        $this->sample($this->config['sampling']['requests']);
    }

    /**
     * @internal
     */
    public function configureCommandSampling(string $command): void
    {
        if (! $this->captureDefaultVendorCommands && in_array($command, $this->defaultVendorCommands(), true)) {
            $this->dontSample();

            return;
        }

        $inherited = Compatibility::getSamplingFromContext(null);

        if ($inherited === null) {
            $this->sample($this->config['sampling']['commands']);

            return;
        }

        $this->applySampling($inherited, Compatibility::getSampleRateFromContext());
    }

    /**
     * @internal
     */
    public function configureScheduledTaskSampling(Event $event): void
    {
        if (! $this->captureDefaultVendorCommands) {
            $command = str_replace(
                [Artisan::phpBinary(), Artisan::artisanBinary()],
                '',
                $event->command ?? ''
            );

            $command = preg_split('/\s+/', trim($command), 2)[0] ?? '';

            if (in_array($command, $this->defaultVendorCommands(), true)) {
                $this->dontSample();

                return;
            }
        }

        $this->sample(rate: $this->scheduledTasksSampleRates[$event] ?? $this->config['sampling']['scheduled_tasks']);
    }

    /**
     * @api
     */
    public function captureDefaultVendorCommands(bool $capture = true): void
    {
        $this->captureDefaultVendorCommands = $capture;
    }

    /**
     * @api
     *
     * @return list<string>
     */
    public static function defaultVendorCommands(): array
    {
        return [
            'auth:clear-resets',
            'config:cache',
            'horizon:snapshot',
            'horizon:status',
            'horizon:supervisor',
            'inertia:start-ssr',
            'invoke-serialized-closure',
            'model:prune',
            'watch:agent',
            'watch:install',
            'watch:status',
            'watch:sync-schedule',
            'watch:test',
            'octane:status',
            'queue:monitor',
            'reverb:start',
            'schedule:list',
        ];
    }

    /**
     * @api
     */
    public function ignore(callable $callback): mixed
    {
        $cachedPaused = $this->paused;
        $cachedSamplingInContext = Compatibility::getSamplingFromContext(null);

        try {
            $this->paused = true;
            Compatibility::addSamplingToContext(false);

            return $callback();
        } finally {
            $this->paused = $cachedPaused;

            if ($cachedSamplingInContext === null) {
                Compatibility::removeSamplingFromContext();
            } else {
                Compatibility::addSamplingToContext($cachedSamplingInContext);
            }
        }
    }

    /**
     * @api
     */
    public function resume(): void
    {
        $this->paused = false;

        Compatibility::addSamplingToContext(true);
    }

    /**
     * @api
     */
    public function pause(): void
    {
        $this->paused = true;

        Compatibility::addSamplingToContext(false);
    }

    /**
     * @api
     */
    public function paused(): bool
    {
        return $this->paused;
    }

    /**
     * @api
     */
    public function report(Throwable $e, ?bool $handled = null): void
    {
        if (! $this->enabled()) {
            return;
        }

        // Laravel never reports these (they are in its internal dontReport list):
        // they come from malformed client input, not from a fault in the app.
        if ($e instanceof RequestExceptionInterface) {
            return;
        }

        // Watch's own jobs run once and drop the batch on failure. A queue that
        // delivers one again (SQS does, at least once) or a worker that dies in it
        // is no fault in the app, so neither is reported as one.
        if ($e instanceof MaxAttemptsExceededException && self::isWatchJob($e->job)) {
            return;
        }

        // Sampled on its own rate whether or not the execution was sampled.
        if (! $this->roll($this->config['sampling']['exceptions'])) {
            return;
        }

        try {
            if ($e instanceof FatalError) {
                $this->ingest->writeNow([...$this->sensor->fatalError($e), '_fingerprint' => $this->customFingerprint($e)]);

                return;
            }

            [$record, $resolver] = $this->sensor->exception($e, $handled);

            foreach ($this->redactExceptionCallbacks as $callback) {
                $this->ignore(static fn () => ($callback)($record));
            }

            $exception = [...$resolver(), '_fingerprint' => $this->customFingerprint($e)];

            if ($this->sampling) {
                $this->ingest->write($exception);
            } else {
                $this->pendingExceptions[] = $exception;
            }
        } catch (Throwable $e) {
            Watch::unrecoverableExceptionOccurred($e);
        }
    }

    /**
     * @internal
     *
     * Sends one exception past sampling and the buffer, for watch:test.
     */
    public function reportNow(Throwable $e): void
    {
        [, $resolver] = $this->sensor->exception($e, true);

        $this->ingest->writeNow($resolver());
    }

    /**
     * @internal
     */
    public function authEvent(object $event): void
    {
        if (! $this->recordsSecurityEvents()) {
            return;
        }

        $record = $this->sensor->security()->authEvent($event, $this->currentRequest());

        if ($record !== null) {
            $this->pendSecurityEvent($record);
        }
    }

    /**
     * @internal
     */
    public function securityRequest(Request $request, Response $response): void
    {
        if (! $this->recordsSecurityEvents()) {
            return;
        }

        foreach ($this->sensor->security()->request($request, $response) as $record) {
            $this->pendSecurityEvent($record);
        }
    }

    private function recordsSecurityEvents(): bool
    {
        return $this->enabled() && $this->config['security'] && ! $this->paused;
    }

    /**
     * One request can fail a login a few times over (a Livewire form, a retry loop),
     * not hundreds: past the cap the rest of the execution's records are dropped.
     *
     * @param  array<mixed>  $record
     */
    private function pendSecurityEvent(array $record): void
    {
        if (count($this->pendingSecurityEvents) < self::MAX_SECURITY_EVENTS) {
            $this->pendingSecurityEvents[] = $record;
        }
    }

    /** The request being handled, also under Octane, where the container is the request's sandbox. */
    private function currentRequest(): ?Request
    {
        $container = Container::getInstance();

        return $container->bound('request') ? $container->make('request') : null;
    }

    /**
     * @internal
     */
    public function log(LogRecord $log): void
    {
        $this->ingest->write($this->sensor->log($log));
    }

    /**
     * @internal
     */
    public function outgoingRequest(float $startMicrotime, float $endMicrotime, RequestInterface $request, ResponseInterface $response): void
    {
        [$record, $resolver] = $this->sensor->outgoingRequest($startMicrotime, $endMicrotime, $request, $response);

        foreach ($this->rejectOutgoingRequestCallbacks as $callback) {
            if ($this->ignore(static fn () => ($callback)($record))) {
                return;
            }
        }

        foreach ($this->redactOutgoingRequestCallbacks as $callback) {
            $this->ignore(static fn () => ($callback)($record));
        }

        $this->ingest->write($resolver());
    }

    /**
     * @internal
     */
    public function query(QueryExecuted $event): void
    {
        if ($this->config['filtering']['ignore_queries'] || $this->paused) {
            return;
        }

        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, limit: 21);
        array_shift($trace);

        [$record, $resolver] = $this->sensor->query($event, $trace);

        foreach ($this->rejectQueryCallbacks as $callback) {
            if ($this->ignore(static fn () => ($callback)($record))) {
                return;
            }
        }

        foreach ($this->redactQueryCallbacks as $callback) {
            $this->ignore(static fn () => ($callback)($record));
        }

        $this->ingest->write($resolver());
    }

    /**
     * @internal
     */
    public function queuedJob(JobQueueing|JobQueued $event): void
    {
        if ($this->paused) {
            return;
        }

        $queuedJob = $this->sensor->queuedJob($event);

        if ($queuedJob === null) {
            return;
        }

        [$record, $resolver] = $queuedJob;

        foreach ($this->rejectQueuedJobCallbacks as $callback) {
            if ($this->ignore(static fn () => ($callback)($record))) {
                return;
            }
        }

        $this->ingest->write($resolver());
    }

    /**
     * @internal
     */
    public function notification(NotificationSending|NotificationSent $event): void
    {
        if ($this->config['filtering']['ignore_notifications'] || $this->paused) {
            return;
        }

        $notification = $this->sensor->notification($event);

        if ($notification === null) {
            return;
        }

        [$record, $resolver] = $notification;

        foreach ($this->rejectNotificationCallbacks as $callback) {
            if ($this->ignore(static fn () => ($callback)($record))) {
                return;
            }
        }

        $this->ingest->write($resolver());
    }

    /**
     * @internal
     */
    public function mail(MessageSending|MessageSent $event): void
    {
        if ($this->config['filtering']['ignore_mail'] || $this->paused) {
            return;
        }

        $mail = $this->sensor->mail($event);

        if ($mail === null) {
            return;
        }

        [$record, $resolver] = $mail;

        foreach ($this->rejectMailCallbacks as $callback) {
            if ($this->ignore(static fn () => ($callback)($record))) {
                return;
            }
        }

        foreach ($this->redactMailCallbacks as $callback) {
            $this->ignore(static fn () => ($callback)($record));
        }

        $this->ingest->write($resolver());
    }

    /**
     * @internal
     */
    public function cacheEvent(CacheEvent $event): void
    {
        if ($this->config['filtering']['ignore_cache_events'] || $this->paused) {
            return;
        }

        $cacheEvent = $this->sensor->cacheEvent($event);

        if ($cacheEvent === null) {
            return;
        }

        [$record, $resolver] = $cacheEvent;

        $rejectKeys = $this->captureDefaultVendorCacheKeys
            ? $this->rejectCacheKeys
            : [...$this->defaultVendorCacheKeys(), ...$this->rejectCacheKeys];

        foreach ($rejectKeys as $reject) {
            $match = @preg_match($reject, $record->key);

            if ($match === 1) {
                return;
            }

            if ($match === false && $record->key === $reject) {
                return;
            }
        }

        foreach ($this->rejectCacheEventCallbacks as $callback) {
            if ($this->ignore(static fn () => ($callback)($record))) {
                return;
            }
        }

        foreach ($this->redactCacheEventCallbacks as $callback) {
            $this->ignore(static fn () => ($callback)($record));
        }

        $this->ingest->write($resolver());
    }

    /**
     * @internal
     */
    public function stage(ExecutionStage $stage): void
    {
        if ($this->executionStageIs($stage)) {
            return;
        }

        $this->sensor->stage($stage);
    }

    /**
     * @internal
     */
    public function executionStageIs(ExecutionStage $stage): bool
    {
        return $this->executionState->stage === $stage;
    }

    /**
     * @internal
     */
    public function remember(Authenticatable $user): void
    {
        $this->executionState->user->remember($user);
    }

    /**
     * @internal
     */
    public function captureUser(): void
    {
        $user = $this->sensor->user();

        if ($user !== null) {
            $this->ingest->write($user);
        }
    }

    /**
     * @internal
     */
    public function request(Request $request, Response $response): void
    {
        [$record, $resolver] = $this->sensor->request($request, $response);

        foreach ($this->redactRequestCallbacks as $callback) {
            $this->ignore(static fn () => ($callback)($record));
        }

        $this->writeExecution($resolver());
    }

    /**
     * An execution record is what a sampled trace hangs off. In an unsampled
     * execution it is only sent, cut down, to give a pending exception context.
     *
     * @param  array<mixed>  $record
     */
    private function writeExecution(array $record): void
    {
        if ($this->sampling) {
            $this->ingest->write($record);
        } elseif ($this->pendingExceptions !== []) {
            $this->pendingExceptions[] = [...$record, '_minimal' => true];
        }
    }

    /**
     * @internal
     */
    public function jobAttempt(JobProcessed|JobReleasedAfterException|JobFailed $event): void
    {
        $jobAttempt = $this->sensor->jobAttempt($event);

        if ($jobAttempt !== null) {
            $this->writeExecution($jobAttempt);
        }
    }

    /**
     * @internal
     */
    public function captureRequestPreview(Request $request): void
    {
        // A malformed method override (_method or X-HTTP-Method-Override) makes
        // getMethod() throw. Fall back to the method that was actually sent.
        try {
            $method = $request->getMethod();
        } catch (SuspiciousOperationException) {
            $method = $request->getRealMethod();
        }

        $this->executionState->executionPreview = Str::tinyText(
            $method.' '.$request->getBaseUrl().$request->getPathInfo()
        );
    }

    /**
     * @internal
     */
    public function captureRequestRouteAction(string $routeAction): void
    {
        $state = $this->executionState;

        if (! $state instanceof RequestState) {
            return;
        }

        $state->routeAction = $state->routeAction === null ? $routeAction : "{$state->routeAction}, {$routeAction}";
    }

    /**
     * @internal
     */
    public function attachMiddlewareToRoute(Route $route): void
    {
        if ($this->routesWithMiddlewareRegistered[$route] ?? false) {
            return;
        }

        /** @var array<string> */
        $middleware = $route->middleware();

        /**
         * @see ExecutionStage::Action
         */
        $middleware[] = RouteMiddleware::class;

        if (! Compatibility::$terminatingEventExists) {
            /**
             * @see ExecutionStage::Terminating
             */
            array_unshift($middleware, GlobalMiddleware::class);
        }

        $route->action['middleware'] = $middleware;

        $this->routesWithMiddlewareRegistered[$route] = true;
    }

    /**
     * @internal
     */
    public function waitForExecution(): void
    {
        $this->dontSample();
    }

    /**
     * @internal
     */
    public function configureForJobs(): void
    {
        $this->executionState->source = 'job';
        $this->waitForExecution();
    }

    /**
     * @internal
     */
    public function prepareForNextJob(): void
    {
        $this->flush();
        $this->resume();
        memory_reset_peak_usage();
    }

    private static function isWatchJob(?Job $job): bool
    {
        return $job !== null && str_starts_with($job->resolveName(), 'Codeva\\Watch\\Jobs\\');
    }

    /**
     * @internal
     */
    public function prepareForJob(Job $job): void
    {
        // Read the dispatcher's decision before anything resets the context: on Vapor,
        // prepareForNextJob() resumes recording, which would overwrite it.
        $dispatcherSampled = Compatibility::getSamplingFromContext();
        $dispatcherRate = Compatibility::getSampleRateFromContext();

        if ($this->isVapor()) {
            $this->prepareForNextJob();
        }

        // Watch's own jobs are never recorded. If they were, sending a batch would make a
        // batch, and on a queue transport (Vapor) every send would queue another forever.
        if (self::isWatchJob($job)) {
            $this->applySampling(false, 0.0);

            return;
        }

        // A job runs only if its dispatcher was sampled, and then at the job rate.
        $jobRate = $this->config['sampling']['jobs'];

        $this->applySampling(
            $dispatcherSampled && $this->roll($jobRate),
            $dispatcherRate * $jobRate,
        );

        $state = $this->executionState;

        if (! $state instanceof CommandState) {
            return;
        }

        $state->timestamp = $this->clock->microtime();
        $state->setId($this->uuid->make());
        $state->executionPreview = Str::tinyText($job->resolveName());

        // Beanstalkd throws an exception when attempting to retrieve the job
        // after it has been processed. Previously, we were retrieving the attempts
        // when listening for the `JobProcessed|JobReleasedAfterException|JobFailed`
        // events, however the job has already been removed from beanstalkd
        // when these events fire. Instead, we will capture it much earlier in
        // the lifecycle to ensure we can always retrieve the value.
        $state->attempts = $job->attempts();
    }

    /**
     * @internal
     */
    public function captureArtisan(Artisan $artisan): void
    {
        if ($this->executionState instanceof CommandState) {
            $this->executionState->artisan = $artisan;
        }
    }

    /**
     * @internal
     */
    public function prepareForCommand(string $name): void
    {
        if ($this->executionState instanceof CommandState) {
            $this->executionState->name = $name;
            $this->executionState->executionPreview = Str::tinyText($name);
        }
    }

    /**
     * @internal
     */
    public function capturingCommandNamed(string $name): bool
    {
        return $this->executionState instanceof CommandState && $this->executionState->name === $name;
    }

    /**
     * @internal
     */
    public function command(InputInterface $input, int $status): void
    {
        [$record, $resolver] = $this->sensor->command($input, $status);

        foreach ($this->redactCommandCallbacks as $callback) {
            $this->ignore(static fn () => ($callback)($record));
        }

        $this->writeExecution($resolver());
    }

    /**
     * @internal
     */
    public function configureForScheduledTasks(): void
    {
        $this->executionState->source = 'schedule';
        $this->waitForExecution();
    }

    /**
     * @internal
     */
    public function prepareForScheduledTask(Event $event): void
    {
        /*
         * Reset state for the current scheduled task execution.
         * Since `schedule:run` executes multiple tasks sequentially,
         * we need to clear previous task data to avoid metric pollution.
         */
        $this->flush();
        $this->resume();
        memory_reset_peak_usage();

        $trace = $this->uuid->make();
        Compatibility::addTraceIdToContext($trace);
        $this->executionState->trace = $trace;
        $this->executionState->setId($trace);
        $this->executionState->timestamp = $this->clock->microtime();
        $this->configureScheduledTaskSampling($event);
    }

    /**
     * @internal
     */
    public function scheduledTask(ScheduledTaskFinished|ScheduledTaskSkipped|ScheduledTaskFailed $event): void
    {
        $this->writeExecution($this->sensor->scheduledTask($event));
    }

    /**
     * @internal
     */
    public function prepareForNextRequest(): void
    {
        $this->flush();
        $this->resume();
        memory_reset_peak_usage();

        $timestamp = $this->clock->microtime();
        $this->executionState->stage = ExecutionStage::BeforeMiddleware;
        $this->executionState->timestamp = $timestamp;
        $this->executionState->currentExecutionStageStartedAtMicrotime = $timestamp;

        $trace = $this->uuid->make();
        $this->executionState->trace = $trace;
        $this->executionState->setId($trace);
        Compatibility::addTraceIdToContext($trace);
    }

    /**
     * @internal
     */
    public function shouldCaptureLogs(): bool
    {
        return $this->enabled() && ! $this->config['filtering']['ignore_logs'] && ! $this->paused;
    }

    /**
     * @internal
     */
    public function sampleScheduledTask(Event $event, float $rate): void
    {
        $this->scheduledTasksSampleRates[$event] = $rate;
    }

    /**
     * @internal
     */
    public function flush(): void
    {
        $this->executionState->flush();
        $this->ingest->flush();
        $this->pendingExceptions = [];
        $this->pendingSecurityEvents = [];
    }

    private function isVapor(): bool
    {
        return Platform::fromEnvironment()->isVapor();
    }
}
