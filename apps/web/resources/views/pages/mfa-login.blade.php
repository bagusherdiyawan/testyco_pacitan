<x-templates.app>
    <div style="max-width:440px;margin:2.5rem auto;">
        <section class="panel" style="display:flex;flex-direction:column;gap:1rem;">
            <div>
                <x-atoms.badge>KEAMANAN LOGIN</x-atoms.badge>
                <h1 style="margin:0.5rem 0 0;">Verifikasi dua langkah</h1>
            </div>
            <x-organisms.feedback />
            <form method="post" action="/login/mfa" style="display:flex;flex-direction:column;gap:0.9rem;">
                @csrf
                <x-molecules.field name="code" label="Kode authenticator atau recovery sekali pakai" autocomplete="one-time-code" :remember="false" required />
                <x-atoms.button>Verifikasi dan masuk</x-atoms.button>
            </form>
            <p><a href="/login">Mulai login baru</a></p>
        </section>
    </div>
</x-templates.app>
