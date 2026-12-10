<?php

namespace App\Services\Auth;

use App\Models\User;

/**
 * Extension point for future OTP challenge & verification delivery.
 *
 * Deferred by design in Phase 0: no fake OTP provider is registered.
 */
interface OtpChannelContract
{
    public function sendChallenge(User $user, string $channel): void;

    public function verifyChallenge(User $user, string $code): bool;
}
