<?php

declare(strict_types=1);

namespace Codeva\Watch\Console;

use Codeva\Watch\Transport\ServerClient;
use Illuminate\Console\Command;

use function config;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_replace;
use function sprintf;
use function var_export;

/**
 * Prints what to plant for the project's canary tokens: .env lines for tokens and
 * links, the fake admin accounts to add to the database, and the WATCH_CANARY_LOGINS
 * line that makes this package report logins as them. It writes nothing: the .env is
 * yours to edit, and the values must not end up anywhere they were not meant to be.
 *
 * The project token alone lists nothing, as it sits in the same .env the canaries are
 * planted in: the code from the Canary tokens page in Watch works once, for 15 minutes.
 *
 * @internal
 */
final class CanaryCommand extends Command
{
    protected $signature = 'watch:canary {code : The one-time code from the Canary tokens page in Watch}';

    protected $description = 'Print the .env lines and fake logins to plant for the project\'s canary tokens';

    public function handle(ServerClient $server): int
    {
        if (! config('watch.server_url') || ! config('watch.token')) {
            $this->components->error('WATCH_SERVER_URL and WATCH_TOKEN must be set.');

            return self::FAILURE;
        }

        $code = $this->argument('code');

        $response = $server->post('/api/canaries', (string) json_encode(['code' => is_string($code) ? $code : '']), [
            'Authorization: Bearer '.config('watch.token'),
            'Content-Type: application/json',
            'Accept: application/json',
        ]);

        $body = json_decode($response['body'], true);

        if ($response['status'] !== 200 || ! is_array($body) || ! is_array($body['canaries'] ?? null)) {
            $this->components->error(match ($response['status']) {
                0 => 'Watch server unreachable.',
                422 => 'That code is unknown, used or expired. Get a new one on the Canary tokens page.',
                default => "Watch server answered {$response['status']}.",
            });

            return self::FAILURE;
        }

        if ($body['canaries'] === []) {
            $this->components->info('The project has no active canaries.');

            return self::SUCCESS;
        }

        foreach ($body['canaries'] as $canary) {
            if (is_array($canary)) {
                $this->canary($canary);
            }
        }

        if (is_string($body['logins'] ?? null) && $body['logins'] !== '') {
            $this->line('# The Watch client reports any login, or try, as the fake accounts above. In the .env:');
            $this->line('WATCH_CANARY_LOGINS='.$body['logins']);
            $this->newLine();
        }

        $this->components->warn('Nothing was written. Plant each value where its comment says, and nowhere else.');

        return self::SUCCESS;
    }

    /** @param  array<mixed>  $canary */
    private function canary(array $canary): void
    {
        $this->line(sprintf('# %s: plant in %s', self::text($canary['name'] ?? ''), self::text($canary['note'] ?? '')));

        foreach (is_array($canary['env'] ?? null) ? $canary['env'] : [] as $key => $value) {
            $this->line(self::text($key).'='.self::text($value));
        }

        $login = $canary['login'] ?? null;

        if (is_array($login)) {
            $this->line('# A dormant admin for the users table, without two-factor; in tinker for example:');
            $this->line(sprintf(
                "User::forceCreate(['name' => %s, 'email' => %s, 'password' => Hash::make(%s)]);",
                var_export(self::text($canary['name'] ?? ''), true),
                var_export(self::text($login['email'] ?? ''), true),
                var_export(self::text($login['password'] ?? ''), true),
            ));
        }

        $this->newLine();
    }

    /** One line of plain text, whatever came back. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) : '';
    }
}
