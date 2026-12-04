<x-filament-panels::page>
    <div class="ty-stack">
        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        <div class="ty-pos-layout">
            <div class="ty-card">
                <span class="ty-eyebrow">Kata Sandi Akun</span>
                <h3 class="ty-h3" style="margin-top:0.2rem;">Ganti Kata Sandi</h3>
                <p class="ty-muted">Minimal 12 karakter dengan kombinasi huruf besar, huruf kecil, dan angka. Setelah diganti, semua sesi dicabut.</p>

                <form wire:submit.prevent="changePassword" class="ty-stack" style="margin-top:0.9rem;">
                    <div class="ty-field">
                        <label>Kata Sandi Saat Ini</label>
                        <input type="password" wire:model="current_password" class="ty-input ty-input--full" required autocomplete="current-password">
                    </div>
                    <div class="ty-field">
                        <label>Kata Sandi Baru</label>
                        <input type="password" wire:model="password" class="ty-input ty-input--full" required minlength="12" autocomplete="new-password">
                    </div>
                    <div class="ty-field">
                        <label>Ulangi Kata Sandi Baru</label>
                        <input type="password" wire:model="password_confirmation" class="ty-input ty-input--full" required minlength="12" autocomplete="new-password">
                    </div>
                    <div>
                        <x-filament::button type="submit" color="primary">
                            Simpan Kata Sandi Baru
                        </x-filament::button>
                    </div>
                </form>
            </div>

            <div class="ty-card">
                <span class="ty-eyebrow">Autentikasi Dua Faktor (MFA)</span>
                @php
                    $mfaEnabled = (bool) ($security['mfa_enabled'] ?? false);
                @endphp
                <h3 class="ty-h3" style="margin-top:0.2rem;">
                    Status MFA: {{ $mfaEnabled ? 'Aktif (Terlindungi)' : 'Belum Aktif' }}
                </h3>
                <p class="ty-muted">Lindungi akun dengan kode TOTP 6 digit dari aplikasi authenticator.</p>

                @if(! $mfaEnabled && ! $enrollment)
                    <form wire:submit.prevent="beginMfa" class="ty-stack" style="margin-top:0.9rem;">
                        <div class="ty-field">
                            <label>Konfirmasi Kata Sandi Saat Ini</label>
                            <input type="password" wire:model="mfa_current_password" class="ty-input ty-input--full" required>
                        </div>
                        <div>
                            <x-filament::button type="submit" color="primary">
                                Mulai Aktivasi MFA
                            </x-filament::button>
                        </div>
                    </form>
                @elseif($enrollment)
                    <div class="ty-stack" style="margin-top:0.9rem;">
                        <div class="ty-alert ty-alert--warn">
                            <div>
                                <strong>Kunci Rahasia TOTP: <code>{{ $enrollment['secret'] ?? '' }}</code></strong>
                                <span>Simpan 10 kode pemulihan berikut di tempat aman (hanya tampil sekali):</span>
                                <div style="margin-top:0.45rem;font-family:ui-monospace,monospace;font-size:0.78rem;">
                                    {{ implode(' · ', $enrollment['recovery_codes'] ?? []) }}
                                </div>
                            </div>
                        </div>
                        <form wire:submit.prevent="enableMfa" class="ty-stack">
                            <div class="ty-field">
                                <label>Kode 6 Digit dari Aplikasi Authenticator</label>
                                <input type="text" wire:model="mfa_code" maxlength="6" class="ty-input ty-input--full" required>
                            </div>
                            <label style="display:inline-flex;align-items:center;gap:0.45rem;font-size:0.82rem;font-weight:700;">
                                <input type="checkbox" wire:model="mfa_codes_saved">
                                Saya sudah menyimpan 10 kode pemulihan
                            </label>
                            <div>
                                <x-filament::button type="submit" color="success">
                                    Aktifkan MFA Sekarang
                                </x-filament::button>
                            </div>
                        </form>
                    </div>
                @else
                    <form wire:submit.prevent="disableMfa" class="ty-stack" style="margin-top:0.9rem;">
                        <div class="ty-field">
                            <label>Kata Sandi Saat Ini</label>
                            <input type="password" wire:model="disable_password" class="ty-input ty-input--full" required>
                        </div>
                        <div class="ty-field">
                            <label>Kode 6 Digit Authenticator atau Kode Pemulihan</label>
                            <input type="text" wire:model="disable_code" class="ty-input ty-input--full" required>
                        </div>
                        <div>
                            <x-filament::button type="submit" color="danger">
                                Nonaktifkan MFA
                            </x-filament::button>
                        </div>
                    </form>
                @endif
            </div>
        </div>

        <div class="ty-card">
            <h3 class="ty-h3">Sesi Perangkat Aktif ({{ count($sessions) }})</h3>
            <p class="ty-muted">Cabut sesi dari perangkat yang tidak lagi digunakan.</p>
            @if(count($sessions))
                <div class="ty-table-wrap">
                    <table class="ty-table">
                        <thead>
                            <tr>
                                <th>Perangkat</th>
                                <th>Masuk Pada</th>
                                <th>Terakhir Aktif</th>
                                <th class="ty-text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($sessions as $sess)
                                <tr>
                                    <td>
                                        <strong>{{ $sess['name'] ?? 'Perangkat' }}</strong>
                                        @if($sess['current'] ?? false)
                                            <span class="ty-muted"> (Sesi ini)</span>
                                        @endif
                                    </td>
                                    <td>{{ $this->formatTime($sess['created_at'] ?? null) }}</td>
                                    <td>{{ $this->formatTime($sess['last_used_at'] ?? null) }}</td>
                                    <td class="ty-text-right">
                                        @if(! ($sess['current'] ?? false))
                                            <x-filament::button size="xs" color="danger" wire:click="revokeSession('{{ $sess['id'] }}')">
                                                Cabut Sesi
                                            </x-filament::button>
                                        @else
                                            <span class="ty-muted">Aktif</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="ty-empty">Tidak ada daftar sesi aktif.</p>
            @endif
        </div>
    </div>
</x-filament-panels::page>
