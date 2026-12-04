<x-templates.app>
    @php
        $loggedIn = is_string(session('api_token')) && session('api_token') !== '' && (int) session('api_expires_at', 0) > time();
    @endphp

    <header class="public-header">
        <nav class="public-nav" aria-label="Navigasi publik">
            <a class="public-brand" href="/">
                <span class="public-brand-mark" aria-hidden="true">T</span>
                <span>Testyco Pacitan</span>
            </a>
            <div class="public-nav-links">
                <a href="#menu">Menu Andalan</a>
                <a href="#platform">Sistem &amp; Mode</a>
                <a href="#kemitraan">Alur Operasional</a>
                <a href="#kontak">Kontak</a>
                @if(! $unavailable)
                    <span class="nav-pill-live" aria-label="Status API terhubung">
                        <span class="live-dot" aria-hidden="true"></span>API Aktif
                    </span>
                @endif
                @if($loggedIn)
                    <a class="button" href="/dashboard">Buka Workspace →</a>
                @else
                    <a class="button" href="/login">Masuk</a>
                @endif
            </div>
        </nav>
    </header>

    <section class="hero hero--editorial" aria-labelledby="hero-title">
        <div class="hero-copy">
            <span class="hero-pill">TESTYCO INDONESIA · DAPUR PUSAT PACITAN</span>
            <h1 id="hero-title">Dimsum hangat berkualitas. Operasional dalam satu ekosistem.</h1>
            <p>Dari dapur produksi terstandar di Pacitan langsung ke booth mitra dan pelanggan—hadir dalam sajian siap santap (<em>ready to eat</em>) maupun kemasan beku (<em>frozen food</em>) dengan kontrol stok, kasir POS, dan HPP yang rapi.</p>
            <div class="hero-actions">
                <a class="button button--accent button--lg" href="{{ $loggedIn ? '/dashboard' : '/login' }}">Masuk workspace →</a>
                <a class="button button--ghost button--lg" href="#menu">Jelajahi Menu Testyco</a>
            </div>
            <div class="hero-stats" aria-label="Keunggulan operasional">
                <div><strong>Dapur Pusat</strong><span>Bahan → Beli → QC Lot → Produksi</span></div>
                <div><strong>Booth &amp; Kasir</strong><span>Stok Kukus, Shift Blind-Close &amp; Struk</span></div>
                <div><strong>Satu Panel Terpadu</strong><span>Operasional Harian hingga Pembukuan</span></div>
            </div>
        </div>

        <div class="hero-visual">
            <figure class="hero-photo-frame">
                <img src="/images/hero-dimsum.jpg" alt="Dimsum ayam hangat Testyco Pacitan di kukusan bambu dengan saus chili oil" width="800" height="450">
                <figcaption class="hero-photo-badge">
                    <span class="hero-photo-badge__tag">Signature Pacitan</span>
                    <strong>Fresh Kukus &amp; Frozen Pack</strong>
                    <span>Setiap batch terpantau mutu &amp; kedaluwarsanya.</span>
                </figcaption>
            </figure>

            <ul class="hero-points hero-points--compact" aria-label="Cakupan utama">
                <li>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 9l1-5h16l1 5M4 9v11h16V9M9 20v-6h6v6"/></svg>
                    <div><strong>Produksi &amp; QC Pusat</strong><span>Alur Bahan, Pemasok, PO, QC Lot, dan Resep terpantau</span></div>
                </li>
                <li>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 3h14v18l-3-2-2 2-2-2-2 2-2-2-3 2V3zM8 8h8M8 12h8"/></svg>
                    <div><strong>Kasir POS Anti-Fraud</strong><span>Tunai, QRIS verifikasi, voucher promo &amp; tutup shift ketat</span></div>
                </li>
            </ul>
        </div>
    </section>

    <section id="menu" class="cp-section">
        <div class="cp-head">
            <span class="badge">Menu Unggulan</span>
            <h2>Produk Favorit Pelanggan Testyco</h2>
            <p>Racikan daging pilihan dengan tekstur lembut dan <em>juicy</em>—siap dinikmati hangat di booth maupun sebagai stok camilan keluarga di rumah.</p>
        </div>
        <div class="cp-grid">
            <article class="cp-card cp-card--featured">
                <div class="cp-card__top">
                    <span class="cp-tag">Best Seller</span>
                    <span class="cp-avail">Siap Saji &amp; Frozen</span>
                </div>
                <h3>Dimsum Ayam Original + Chili Oil</h3>
                <p>Dimsum daging ayam pilihan yang lembut dan gurih alami, dipadukan dengan saus chili oil racikan khas Testyco yang pedas wangi.</p>
                <div class="cp-meta">Isi 4 / 8 pcs per porsi · Kukus hangat</div>
            </article>
            <article class="cp-card">
                <div class="cp-card__top">
                    <span class="cp-tag">Favorit Booth</span>
                    <span class="cp-avail">Siap Saji</span>
                </div>
                <h3>Dimsum Saus Mentai</h3>
                <p>Perpaduan dimsum ayam hangat dengan siraman saus mentai <em>creamy</em> gurih yang dipanggang ringan, favorit anak muda &amp; paket box.</p>
                <div class="cp-meta">Porsi regular &amp; family box</div>
            </article>
            <article class="cp-card">
                <div class="cp-card__top">
                    <span class="cp-tag">Ekonomis</span>
                    <span class="cp-avail">Harian &amp; Acara</span>
                </div>
                <h3>Dimsum Jenderal</h3>
                <p>Varian ekonomis dengan kombinasi daging ayam dan sapi bertekstur kenyal nikmat, ramah di kantong untuk camilan setiap hari.</p>
                <div class="cp-meta">Pilihan hemat untuk mitra booth</div>
            </article>
            <article class="cp-card">
                <div class="cp-card__top">
                    <span class="cp-tag">Camilan Spesial</span>
                    <span class="cp-avail">Siap Saji &amp; Frozen</span>
                </div>
                <h3>Gyoza, Risoles &amp; Lemper Sultan</h3>
                <p>Pelengkap praktis untuk setiap kunjungan booth maupun pesanan acara—dari gyoza panggang hingga lemper suwiran rempah gurih.</p>
                <div class="cp-meta">Tersedia kemasan kedap freezer</div>
            </article>
        </div>
    </section>

    <section id="platform" class="cp-section">
        <div class="cp-head">
            <span class="badge">Fleksibel Untuk Semua Peran</span>
            <h2>Satu Sistem, Dua Kenyamanan Tampilan</h2>
            <p>Baik untuk kasir booth harian maupun owner dapur pusat, antarmuka bisa disesuaikan tanpa mengorbankan kontrol stok dan keuangan.</p>
        </div>
        <div class="showcase-split">
            <article class="mode-showcase mode-showcase--warm">
                <span class="cp-tag">Untuk Kasir &amp; Mitra Booth</span>
                <h3>Operasional Harian Booth &amp; POS</h3>
                <p>Dirancang ringkas agar petugas booth fokus pada aktivitas harian paling penting:</p>
                <ul>
                    <li>Buka kemasan beku, kukus porsi siap jual, &amp; pantau tanggal kedaluwarsa</li>
                    <li>Kasir POS cepat (tunai, QRIS, diskon voucher) + cetak struk thermal 58/80mm</li>
                    <li>Pengajuan stok ke pusat, terima kiriman fisik, dan setor kas tutup shift</li>
                </ul>
            </article>
            <article class="mode-showcase mode-showcase--dark">
                <span class="cp-tag cp-tag--dark">Untuk Owner &amp; Dapur Pusat</span>
                <h3>Panel Modern Filament + ERP Terpadu</h3>
                <p>Kelola seluruh rantai produksi dan kemitraan dalam tampilan tabel modern yang bersih dan terstruktur:</p>
                <ul>
                    <li>Alur langkah terpadu: <strong>Bahan → Pemasok → Pembelian → QC Lot → Resep → Produksi</strong></li>
                    <li>Kendali mutu (<em>Dual-Control</em>): hasil masak otomatis karantina hingga lolos QC Owner</li>
                    <li>Pemantauan omzet booth 7 hari, jejak lot bahan ke hasil, dan HPP produksi real-time</li>
                </ul>
            </article>
        </div>
    </section>

    <section id="kemitraan" class="cp-section">
        <div class="cp-about">
            <div>
                <span class="badge">Tentang Testyco Pacitan</span>
                <h2>Cita Rasa Pilihan dengan Sistem Terpercaya</h2>
                <p>Seluruh proses di Testyco dikelola terstruktur dari hulu ke hilir—mulai dari pemilihan bahan baku segar di dapur pusat Pacitan, pengawasan lot bahan, produksi terstandar resep, hingga distribusi ke booth mitra.</p>
                <div class="flow-strip flow-strip--tight">
                    <article class="flow-card">
                        <span class="flow-step">1</span>
                        <h2>Bahan &amp; QC Pusat</h2>
                        <p>Bahan masuk dicek kualitasnya per lot sebelum dipakai produksi.</p>
                    </article>
                    <article class="flow-card">
                        <span class="flow-step">2</span>
                        <h2>Produksi &amp; Karantina</h2>
                        <p>Masak sesuai resep baku dan wajib rilis QC owner/admin.</p>
                    </article>
                    <article class="flow-card">
                        <span class="flow-step">3</span>
                        <h2>Stok Booth &amp; POS</h2>
                        <p>Terima fisik, kukus segar, jual via kasir POS, &amp; catat shift transparan.</p>
                    </article>
                </div>
            </div>
        </div>
    </section>

    <section id="kontak" class="cp-section">
        <div class="cp-contact">
            <div>
                <span class="hero-pill">Pacitan · Jawa Timur</span>
                <h2>Hubungi Testyco Pacitan</h2>
                <p>Tertarik bermitra booth, reseller <em>frozen food</em>, atau memesan paket dimsum untuk acara?</p>
            </div>
            <div>
                <h3>Lokasi Dapur &amp; Kantor Operasional</h3>
                <p>Perum. Laris 2 No. 11, RT/RW 01/XI, Dusun Pojok, Desa Sidoharjo, Kec. Pacitan, Kab. Pacitan, Jawa Timur</p>
                <p>Telepon / WhatsApp: <strong>0822-2833-3103</strong> · <strong>0852-3676-7808</strong></p>
            </div>
            <div class="cp-contact__cta">
                <a class="button button--accent button--lg" href="{{ $loggedIn ? '/dashboard' : '/login' }}">Masuk ke Workspace Staf →</a>
            </div>
        </div>
    </section>

    <aside role="status">Portal internal &amp; mitra Testyco Pacitan. Akses organisasi, toko, pengguna dan produk tersedia setelah masuk.</aside>
    @if($unavailable)<p role="alert">API belum tersedia. Periksa koneksi layanan backend.</p>@endif
</x-templates.app>
