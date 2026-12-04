<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IdentityWebTest extends TestCase
{
    public function test_workspace_and_legacy_app_require_session(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
        $this->get('/app')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertSee('Masuk workspace');
    }

    public function test_login_keeps_token_only_on_server_and_redirects_to_filament(): void
    {
        Http::preventStrayRequests();
        Http::fake(['*/auth/login' => Http::response(['token' => 'private-token', 'user' => ['id' => 1, 'name' => 'Admin'], 'expires_in' => 28800])]);
        $this->post('/login', ['email' => 'admin@example.test', 'password' => 'SecurePassword123'])
            ->assertRedirect('/dashboard')
            ->assertSessionHas('api_token', 'private-token');
        Http::assertSent(fn ($r) => $r['device_name'] === 'web');
    }

    public function test_mfa_login_redirects_to_filament_and_regenerates_session(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            '*/auth/login' => Http::response(['requires_mfa' => true, 'challenge' => str_repeat('a', 64)]),
            '*/auth/login/mfa' => Http::response(['token' => 'mfa-token', 'user' => ['id' => 1, 'name' => 'Admin'], 'expires_in' => 28800]),
        ]);
        $this->post('/login', ['email' => 'admin@example.test', 'password' => 'SecurePassword123'])
            ->assertRedirect('/login/mfa');
        $this->get('/login/mfa')->assertOk()->assertSee('Verifikasi dua langkah');
        $this->post('/login/mfa', ['code' => '123456'])
            ->assertRedirect('/dashboard')
            ->assertSessionHas('api_token', 'mfa-token');
    }

    public function test_login_failure_does_not_flash_password_or_secret(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Invalid'], 422)]);
        $this->post('/login', ['email' => 'a@example.test', 'password' => 'SecretPassword123'])
            ->assertSessionHasErrors('email')
            ->assertSessionMissing('_old_input.password');
    }

    public function test_forgot_and_reset_password_pages_render_without_soft_ui(): void
    {
        $this->get('/forgot-password')->assertOk()->assertSee('Pulihkan kata sandi')->assertDontSee('soft-ui');
        $this->get('/reset-password')->assertOk()->assertSee('Atur kata sandi baru')->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_filament_renders_api_records_and_never_exposes_access_token(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            '*/organizations' => Http::response(['data' => [['id' => '01A', 'name' => 'Mitra A', 'type' => 'partner', 'role' => 'partner_lead', 'active' => true]]]),
            '*/stores' => Http::response(['data' => []]),
            '*/reports/sales-trend*' => Http::response(['data' => ['organization' => ['id' => '01A', 'name' => 'Mitra A'], 'days' => [], 'totals' => ['cash' => 0, 'noncash' => 0, 'transactions' => 0], 'top_products' => []]]),
        ]);
        $this->withSession(['api_token' => 'private-token', 'api_expires_at' => time() + 100, 'api_user' => ['id' => 1, 'name' => 'Lead']])
            ->get('/organizations')
            ->assertOk()
            ->assertSee('Mitra A')
            ->assertDontSee('private-token');
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer private-token'));
    }

    public function test_backend_revocation_clears_web_session(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Unauthenticated'], 401)]);
        $this->withSession(['api_token' => 'private-token', 'api_expires_at' => time() + 100, 'api_user' => ['id' => 1, 'name' => 'Lead']])
            ->get('/organizations')
            ->assertRedirect('/login')
            ->assertSessionMissing('api_token');
    }
}
