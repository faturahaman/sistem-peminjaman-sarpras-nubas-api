<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| Batas laju API
|--------------------------------------------------------------------------
|
| Sampai 2026-08-25 tidak ada satu pun batas laju di aplikasi ini: sejak
| Laravel 11 grup `api` tidak lagi memasang throttle otomatis, dan
| bootstrap/app.php tidak pernah memasangnya kembali. `POST /login` karena itu
| menerima tebakan kata sandi tanpa batas.
|
| Yang dijaga di sini bukan angkanya persis, melainkan bahwa batasnya BENAR-
| BENAR ADA dan bahwa endpoint login lebih ketat daripada endpoint biasa.
|
*/

it('menolak percobaan login ke-6 dalam satu menit', function () {
    User::factory()->create(['email' => 'admin@sarpras.test']);

    // Lima percobaan pertama boleh gagal sebagai 422 (kredensial salah) —
    // yang penting bukan 429.
    for ($ke = 1; $ke <= 5; $ke++) {
        $respons = $this->postJson('/api/login', [
            'email' => 'admin@sarpras.test',
            'password' => 'salah-'.$ke,
        ]);

        expect($respons->status())->not->toBe(429, "Percobaan ke-{$ke} sudah kena 429; batasnya terlalu ketat.");
    }

    $this->postJson('/api/login', [
        'email' => 'admin@sarpras.test',
        'password' => 'salah-6',
    ])->assertStatus(429);
});

it('batas login memblokir walau kata sandinya benar', function () {
    User::factory()->create([
        'email' => 'admin@sarpras.test',
        'password' => bcrypt('rahasia-benar'),
    ]);

    for ($ke = 1; $ke <= 5; $ke++) {
        $this->postJson('/api/login', ['email' => 'admin@sarpras.test', 'password' => 'salah']);
    }

    // Kalau batasnya hanya menghitung kegagalan, penyerang tinggal menyelipkan
    // tebakan benar di antaranya. Yang dibatasi harus PERCOBAANNYA.
    $this->postJson('/api/login', [
        'email' => 'admin@sarpras.test',
        'password' => 'rahasia-benar',
    ])->assertStatus(429);
});

it('mengirim header sisa kuota pada endpoint api', function () {
    $respons = $this->getJson('/api/classes');

    // Header ini yang membuktikan ThrottleRequests benar-benar terpasang di
    // grup api — bukan cuma di route login.
    $respons->assertHeader('X-RateLimit-Limit', 60);
    expect($respons->headers->get('X-RateLimit-Remaining'))->toBeLessThan(60);
});

it('endpoint publik selain login memakai batas grup yang lebih longgar', function () {
    // /api/classes dibiarkan publik supaya formulir peminjaman siswa bisa
    // memuat daftar kelas tanpa login. Ia tetap dibatasi, tapi 60/menit —
    // bukan 5/menit seperti login.
    for ($ke = 1; $ke <= 10; $ke++) {
        $this->getJson('/api/classes')->assertOk();
    }
});

it('membatasi enumerasi roster kelas per menit', function () {
    // Daftar siswa publik sudah dipersempit ke satu kelas tanpa NIS, tapi
    // tanpa batas laju seluruh roster sekolah tetap bisa dikumpulkan dengan
    // menaikkan class_id satu per satu.
    $status = [];

    for ($ke = 1; $ke <= 61; $ke++) {
        $status[] = $this->getJson('/api/students?class_id='.$ke)->status();
    }

    expect($status)->toContain(429);
});
