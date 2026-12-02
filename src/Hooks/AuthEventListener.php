<?php

namespace Codeva\Watch\Hooks;

use Codeva\Watch\Core;
use Codeva\Watch\State\CommandState;
use Codeva\Watch\State\RequestState;
use Throwable;

/**
 * @internal
 */
final class AuthEventListener
{
    /**
     * @param  Core<RequestState|CommandState>  $watch
     */
    public function __construct(
        private Core $watch,
    ) {
        //
    }

    public function __invoke(object $event): void
    {
        try {
            $this->watch->authEvent($event);
        } catch (Throwable $e) {
            $this->watch->report($e, handled: true);
        }
    }
}
