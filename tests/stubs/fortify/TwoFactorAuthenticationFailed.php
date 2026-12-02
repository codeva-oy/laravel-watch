<?php

namespace Laravel\Fortify\Events;

/** Stands in for Fortify's event, which is not a dependency of the package. */
class TwoFactorAuthenticationFailed
{
    public function __construct(public $user) {}
}
