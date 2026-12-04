<?php
// Membuat akun contoh untuk semua peran. Jalankan sekali dari folder api:
//   php deploy-seed-accounts.php   (lihat docs/panduan-distribusi-pos-dan-akun.md)
// Kata sandi dibuat acak dan ditulis ke ~/testyco/akun-awal.txt (izin 600); tidak dicetak ke layar.
use App\Models\User;
use App\Modules\Identity\Infrastructure\Organization;
use App\Modules\Identity\Infrastructure\Store;
use Illuminate\Support\Facades\DB;

require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$center = Organization::where('type', 'center')->first();
if (! $center) { fwrite(STDERR, "Jalankan identity:bootstrap dulu.\n"); exit(1); }

$pw = function (): string {
    $c = 'ABCDEFGHJKLMNPQRSTUVWXYZ'; $l = 'abcdefghijkmnpqrstuvwxyz'; $d = '23456789';
    $s = $c[random_int(0, 23)].$l[random_int(0, 23)].$d[random_int(0, 7)];
    $all = $c.$l.$d;
    for ($i = 0; $i < 13; $i++) { $s .= $all[random_int(0, strlen($all) - 1)]; }
    return str_shuffle($s);
};

DB::transaction(function () use ($center, $pw) {
    $centerStore = Store::where('organization_id', $center->id)->first()
        ?? Store::create(['organization_id' => $center->id, 'name' => 'Gudang Pusat']);
    $partner = Organization::where('type', 'partner')->first()
        ?? Organization::create(['name' => 'Mitra Contoh', 'type' => 'partner']);
    $booth = Store::where('organization_id', $partner->id)->first()
        ?? Store::create(['organization_id' => $partner->id, 'name' => 'Booth Contoh']);

    $plan = [
        ['Admin Pusat', 'admin@testyco.id', $center, 'admin', []],
        ['Staf Gudang', 'gudang@testyco.id', $center, 'warehouse', [$centerStore->id]],
        ['Manajer Toko Pusat', 'manajer.pusat@testyco.id', $center, 'store_manager', [$centerStore->id]],
        ['Kasir Pusat', 'kasir.pusat@testyco.id', $center, 'cashier', [$centerStore->id]],
        ['Pemimpin Mitra', 'mitra@testyco.id', $partner, 'partner_lead', []],
        ['Manajer Booth', 'manajer.booth@testyco.id', $partner, 'store_manager', [$booth->id]],
        ['Kasir Booth', 'kasir.booth@testyco.id', $partner, 'cashier', [$booth->id]],
    ];
    $lines = ['Peran | Email | Kata sandi'];
    foreach ($plan as [$name, $email, $org, $role, $stores]) {
        if (User::where('email', $email)->exists()) { $lines[] = "$role | $email | (sudah ada, tidak diubah)"; continue; }
        $password = $pw();
        $user = User::create(['name' => $name, 'email' => $email, 'password' => $password]);
        DB::table('organization_user')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => $role]);
        foreach ($stores as $s) { DB::table('store_user')->insert(['store_id' => $s, 'user_id' => $user->id]); }
        $lines[] = "$role | $email | $password";
    }
    $file = dirname(__DIR__).'/akun-awal.txt';
    file_put_contents($file, implode("\n", $lines)."\n");
    chmod($file, 0600);
});
echo "Selesai. Lihat: cat ~/testyco/akun-awal.txt\n";
