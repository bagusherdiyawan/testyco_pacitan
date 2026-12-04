<x-templates.app>
    <nav class="public-nav" aria-label="Navigasi publik">
        <a class="public-brand" href="/">
            <span class="public-brand-mark" aria-hidden="true">T</span>
            <span>Testyco Pacitan</span>
        </a>
        <div class="public-nav-links">
            <a class="button button--lite" href="/">← Halaman Depan</a>
        </div>
    </nav>
    <div class="auth-shell">
        <div class="auth-brand">
            <x-atoms.badge>TESTYCO PACITAN</x-atoms.badge>
            <h2>Kelola produksi, mitra, booth &amp; POS dimsum dalam satu layar.</h2>
            <p>Masuk untuk mengakses Workspace Operasional, Dapur Pusat, Kasir POS, dan Pembukuan Testyco dalam satu tampilan terpadu sesuai izin peran akun Anda.</p>
            <div class="auth-photo-preview">
                <img src="/images/hero-dimsum.jpg" alt="Sajian dimsum Testyco Pacitan" width="520" height="260">
            </div>
            <ul class="auth-highlights">
                <li><strong>Kasir POS &amp; Shift</strong><span>Transaksi cepat &amp; blind close transparan</span></li>
                <li><strong>Alur ERP Terpadu</strong><span>Bahan → Beli → QC Lot → Resep → Produksi</span></li>
            </ul>
        </div>
        <section class="auth-card">
            <h1>Masuk workspace</h1>
            <p>Gunakan akun yang diberikan pengelola organisasi (atau akun pemilik pusat dari sistem).</p>
            <x-organisms.feedback />
            <form method="post" action="/login">
                @csrf
                <x-molecules.field name="email" label="Email" type="email" autocomplete="username" required />
                <x-molecules.field name="password" label="Kata sandi" type="password" autocomplete="current-password" required />
                <x-atoms.button>Masuk</x-atoms.button>
            </form>
            <div class="auth-links">
                <a href="/forgot-password">Lupa kata sandi?</a>
            </div>
        </section>
    </div>
</x-templates.app>
