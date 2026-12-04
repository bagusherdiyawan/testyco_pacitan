<?php

namespace App\Modules\Identity\Presentation;

use App\Modules\Identity\Infrastructure\Backend;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

final class AuthController
{
    public function form(): mixed
    {
        return view('pages.login');
    }

    public function login(Request $r): mixed
    {
        $v = $r->validate(['email' => 'required|email', 'password' => 'required|string|max:255']);
        try {
            $response = Http::timeout(8)->acceptJson()->post(rtrim(config('backend.url'), '/').'/api/v1/auth/login', [...$v, 'device_name' => 'web']);
        } catch (ConnectionException $e) {
            return back()->withInput($r->only('email'))->withErrors(['email' => 'API belum tersedia. Coba kembali.']);
        }
        if (! $response->successful()) {
            return back()->withInput($r->only('email'))->withErrors(['email' => $response->status() === 429 ? 'Terlalu banyak percobaan. Tunggu sebentar.' : 'Email atau kata sandi tidak valid, atau layanan sedang tidak tersedia.']);
        }
        if ($response->json('requires_mfa') === true) {
            abort_unless(is_string($response->json('challenge')) && strlen($response->json('challenge')) === 64, 503);
            $r->session()->invalidate();
            $r->session()->regenerateToken();
            $r->session()->put(['mfa_challenge' => $response->json('challenge'), 'mfa_expires_at' => time() + 120]);

            return redirect('/login/mfa');
        }
        abort_unless(is_string($response->json('token')) && is_array($response->json('user')), 503);
        $r->session()->invalidate();
        $r->session()->regenerateToken();
        $r->session()->put(['api_token' => $response->json('token'), 'api_user' => $response->json('user'), 'api_expires_at' => time() + (int) $response->json('expires_in')]);

        return redirect('/dashboard');
    }

    public function passwordForm(): mixed
    {
        return view('pages.password');
    }

    public function password(Request $r, Backend $api): mixed
    {
        $api->request('POST', 'auth/password', $r->only('current_password', 'password', 'password_confirmation'));
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return redirect('/login')->with('status', 'Kata sandi diganti. Masuk kembali dengan kata sandi baru.');
    }

    public function logout(Request $r): mixed
    {
        try {
            Http::timeout(3)->withToken($r->session()->get('api_token', ''))->post(rtrim(config('backend.url'), '/').'/api/v1/auth/logout');
        } catch (ConnectionException $e) { /* Remote token still expires in eight hours. */
        }
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return redirect('/login');
    }
}
