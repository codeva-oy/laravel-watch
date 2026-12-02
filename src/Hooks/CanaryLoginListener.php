<?php

namespace Codeva\Watch\Hooks;

use Codeva\Watch\Core;
use Codeva\Watch\State\CommandState;
use Codeva\Watch\State\RequestState;
use Codeva\Watch\Support\CanaryLogins;
use Throwable;

/**
 * @internal
 */
final class CanaryLoginListener
{
    /**
     * @param  Core<RequestState|CommandState>  $watch
     */
    public function __construct(
        private Core $watch,
        private CanaryLogins $canaries,
    ) {
        //
    }

    public function __invoke(object $event): void
    {
        try {
            $this->canaries->authEvent($event);
        } catch (Throwable $e) {
            $this->watch->report($e, handled: true);
        }
    }
}
