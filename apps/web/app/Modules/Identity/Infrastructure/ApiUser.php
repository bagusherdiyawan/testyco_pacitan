<?php

namespace App\Modules\Identity\Infrastructure;

use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;

final class ApiUser implements Authenticatable, FilamentUser, HasName
{
    public function __construct(private readonly array $attributes) {}

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): mixed
    {
        return $this->attributes['id'] ?? null;
    }

    public function getKey(): mixed
    {
        return $this->getAuthIdentifier();
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken($value): void {}

    public function getRememberTokenName(): string
    {
        return '';
    }

    public function getFilamentName(): string
    {
        return (string) ($this->attributes['name'] ?? $this->attributes['email'] ?? 'Pengguna');
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return session('api_token', '') !== '' && (int) session('api_expires_at', 0) > time();
    }

    public function getAttribute(string $key): mixed
    {
        return $this->attributes[$key] ?? null;
    }

    public function getAttributeValue(string $key): mixed
    {
        return $this->attributes[$key] ?? null;
    }

    public function __get(string $key): mixed
    {
        return $this->attributes[$key] ?? null;
    }

    public function toArray(): array
    {
        return $this->attributes;
    }
}
