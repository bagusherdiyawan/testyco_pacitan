<x-templates.app>
    <div style="max-width:460px;margin:2.5rem auto;">
        <section class="panel" style="display:flex;flex-direction:column;gap:1rem;">
            <div>
                <x-atoms.badge>PEMULIHAN AKUN</x-atoms.badge>
                <h1 style="margin:0.5rem 0 0;">Atur kata sandi baru</h1>
            </div>
            <x-organisms.feedback />
            <form method="post" action="/reset-password" style="display:flex;flex-direction:column;gap:0.9rem;">
                @csrf
                <x-molecules.field name="email" label="Email akun" type="email" :remember="false" required />
                <x-molecules.field name="token" label="Token dari tautan pemulihan" :remember="false" autocomplete="off" required />
                <x-molecules.field name="password" label="Kata sandi baru (12+ karakter, besar/kecil dan angka)" type="password" :remember="false" autocomplete="new-password" required />
                <x-molecules.field name="password_confirmation" label="Ulangi kata sandi baru" type="password" :remember="false" autocomplete="new-password" required />
                <x-molecules.field name="code" label="Kode authenticator/recovery bila MFA aktif" :remember="false" autocomplete="one-time-code" />
                <x-atoms.button>Konfirmasi pemulihan</x-atoms.button>
            </form>
            <p><a href="/login">Kembali ke halaman masuk</a></p>
        </section>
    </div>
    <script src="/reset-password.js?v={{ @filemtime(public_path('reset-password.js')) }}" defer></script>
</x-templates.app>
