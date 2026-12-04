<x-templates.app>
    <div style="max-width:440px;margin:2.5rem auto;">
        <section class="panel" style="display:flex;flex-direction:column;gap:1rem;">
            <div>
                <x-atoms.badge>BANTUAN AKUN</x-atoms.badge>
                <h1 style="margin:0.5rem 0 0;">Pulihkan kata sandi</h1>
            </div>
            <x-organisms.feedback />
            <form method="post" action="/forgot-password" style="display:flex;flex-direction:column;gap:0.9rem;">
                @csrf
                <x-molecules.field name="email" label="Email akun" type="email" :remember="false" required />
                <x-atoms.button>Kirim instruksi pemulihan</x-atoms.button>
            </form>
            <p><a href="/login">Kembali masuk</a></p>
        </section>
    </div>
</x-templates.app>
