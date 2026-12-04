<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class AccountSecurityPage extends Page
{
    protected static ?string $slug = 'account';

    protected static ?string $navigationLabel = 'Keamanan & Akun';

    protected static ?string $title = 'Kata Sandi, MFA & Sesi Perangkat';

    protected static string | UnitEnum | null $navigationGroup = 'Organisasi & Pengaturan';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.pages.account-security';

    public string $current_password = '';

    public string $password = '';

    public string $password_confirmation = '';

    public string $mfa_current_password = '';

    public string $mfa_code = '';

    public bool $mfa_codes_saved = false;

    public string $disable_password = '';

    public string $disable_code = '';

    /** @var array<string, mixed>|null */
    public ?array $security = null;

    /** @var array<int, array<string, mixed>> */
    public array $sessions = [];

    /** @var array<string, mixed>|null */
    public ?array $enrollment = null;

    public ?string $loadError = null;

    public function mount(): void
    {
        $this->loadSecurity();
    }

    protected function loadSecurity(): void
    {
        $this->loadError = null;
        $pending = session('mfa_enrollment');
        $this->enrollment = is_array($pending) && ($pending['expires_at'] ?? 0) > time()
            ? json_decode(Crypt::decryptString($pending['encrypted']), true)
            : null;
        if (! $this->enrollment) {
            session()->forget('mfa_enrollment');
        }

        try {
            $api = app(Backend::class);
            $this->security = $api->request('GET', 'auth/security')->json('data');
            $rawSessions = $api->request('GET', 'auth/sessions')->json('data');
            $this->sessions = is_array($rawSessions) ? $rawSessions : [];
        } catch (\Throwable) {
            $this->loadError = 'Gagal memuat status keamanan akun.';
        }
    }

    public function changePassword(): mixed
    {
        $this->validate([
            'current_password' => 'required|string|max:255',
            'password' => 'required|string|min:12|confirmed',
            'password_confirmation' => 'required|string|max:255',
        ]);

        try {
            app(Backend::class)->request('POST', 'auth/password', [
                'current_password' => $this->current_password,
                'password' => $this->password,
                'password_confirmation' => $this->password_confirmation,
            ]);
        } catch (ValidationException $e) {
            $this->current_password = $this->password = $this->password_confirmation = '';
            Notification::make()->title(collect($e->errors())->flatten()->first() ?: 'Kata sandi tidak memenuhi syarat.')->danger()->send();

            return null;
        } catch (\Throwable) {
            $this->current_password = $this->password = $this->password_confirmation = '';
            session()->invalidate();
            session()->regenerateToken();

            return redirect('/login')->with('status', 'Hasil ganti kata sandi belum pasti. Masuk kembali untuk memastikan status.');
        }

        $this->current_password = $this->password = $this->password_confirmation = '';
        session()->invalidate();
        session()->regenerateToken();

        return redirect('/login')->with('status', 'Kata sandi diganti. Masuk kembali dengan kata sandi baru.');
    }

    public function beginMfa(): void
    {
        $this->validate(['mfa_current_password' => 'required|string|max:255']);
        try {
            $e = app(Backend::class)->request('POST', 'auth/mfa/enroll', [
                'current_password' => $this->mfa_current_password,
            ])->json('data');
            $this->mfa_current_password = '';
            abort_unless(is_string($e['secret'] ?? null) && is_array($e['recovery_codes'] ?? null) && count($e['recovery_codes']) === 10 && is_int($e['version'] ?? null), 503);
            session()->put('mfa_enrollment', [
                'encrypted' => Crypt::encryptString(json_encode($e, JSON_THROW_ON_ERROR)),
                'expires_at' => time() + 600,
            ]);
            $this->enrollment = $e;
            Notification::make()->title('Kunci MFA siap — simpan kode pemulihan lalu masukkan kode 6 digit.')->info()->send();
        } catch (\Throwable $e) {
            $this->mfa_current_password = '';
            Notification::make()->title($e->getMessage() ?: 'Kata sandi salah atau MFA tidak dapat dimulai.')->danger()->send();
        }
    }

    public function enableMfa(): mixed
    {
        if (! $this->mfa_codes_saved) {
            Notification::make()->title('Centang konfirmasi bahwa Anda telah menyimpan kode pemulihan.')->warning()->send();

            return null;
        }
        $this->validate(['mfa_code' => 'required|string|size:6']);
        $pending = session('mfa_enrollment');
        if (! is_array($pending) || ($pending['expires_at'] ?? 0) <= time()) {
            Notification::make()->title('Sesi aktivasi MFA kedaluwarsa. Mulai ulang.')->warning()->send();
            $this->loadSecurity();

            return null;
        }
        $e = json_decode(Crypt::decryptString($pending['encrypted']), true);
        try {
            app(Backend::class)->request('POST', 'auth/mfa/enable', [
                'version' => $e['version'],
                'code' => $this->mfa_code,
            ]);
        } catch (ValidationException $err) {
            $this->mfa_code = '';
            Notification::make()->title(collect($err->errors())->flatten()->first() ?: 'Kode 6 digit tidak cocok.')->danger()->send();

            return null;
        } catch (\Throwable) {
            $this->mfa_code = '';
            session()->invalidate();
            session()->regenerateToken();

            return redirect('/login')->with('status', 'Hasil aktivasi MFA belum pasti. Masuk kembali dan periksa status.');
        }

        session()->invalidate();
        session()->regenerateToken();

        return redirect('/login')->with('status', 'MFA diaktifkan. Masuk kembali menggunakan authenticator.');
    }

    public function disableMfa(): mixed
    {
        $this->validate([
            'disable_password' => 'required|string|max:255',
            'disable_code' => 'required|string|max:80',
        ]);
        try {
            app(Backend::class)->request('POST', 'auth/mfa/disable', [
                'current_password' => $this->disable_password,
                'code' => $this->disable_code,
            ]);
        } catch (ValidationException $err) {
            $this->disable_password = $this->disable_code = '';
            Notification::make()->title(collect($err->errors())->flatten()->first() ?: 'Kata sandi atau kode MFA salah.')->danger()->send();

            return null;
        } catch (\Throwable) {
            $this->disable_password = $this->disable_code = '';
            session()->invalidate();
            session()->regenerateToken();

            return redirect('/login')->with('status', 'Hasil penonaktifan MFA belum pasti. Masuk kembali untuk memeriksa.');
        }

        session()->invalidate();
        session()->regenerateToken();

        return redirect('/login')->with('status', 'MFA dinonaktifkan dan sesi dicabut. Masuk kembali.');
    }

    public function revokeSession(string $tokenId): void
    {
        try {
            app(Backend::class)->request('POST', "auth/sessions/{$tokenId}/revoke");
            Notification::make()->title('Sesi perangkat berhasil dicabut.')->success()->send();
            $this->loadSecurity();
        } catch (\Throwable $e) {
            Notification::make()->title($e->getMessage() ?: 'Gagal mencabut sesi.')->danger()->send();
        }
    }

    public function formatTime(?string $iso): string
    {
        if (! $iso) {
            return '—';
        }

        return CarbonImmutable::parse($iso)->timezone('Asia/Jakarta')->format('d M Y H:i').' WIB';
    }
}
