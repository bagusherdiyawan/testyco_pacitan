<?php

namespace App\Modules\Identity\Infrastructure;

use Illuminate\Auth\GuardHelpers;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;

final class ApiSessionGuard implements Guard
{
    use GuardHelpers;

    public function user(): ?Authenticatable
    {
        if ($this->user !== null) {
            return $this->user;
        }

        $token = session('api_token', '');
        $expiresAt = (int) session('api_expires_at', 0);
        $raw = session('api_user');

        if (! is_string($token) || $token === '' || $expiresAt <= time() || ! is_array($raw)) {
            return null;
        }

        return $this->user = new ApiUser($raw);
    }

    public function validate(array $credentials = []): bool
    {
        return false;
    }
}
