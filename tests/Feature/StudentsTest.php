<?php

use App\Models\Classes;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| GET /api/students — satu rute, dua hak
|--------------------------------------------------------------------------
|
| Rute ini sengaja publik: siswa meminjam barang tanpa login, dan form-nya butuh
| daftar nama sekelasnya. Yang TIDAK boleh ikut publik adalah kemampuan membaca
| seluruh buku induk sekaligus.
|
| Isi tabel ini bukan data karangan — ia ditarik dari aplikasi pusat dan memuat
| nama serta NIS siswa sungguhan. Aplikasi ini tidak dipublikasikan ke internet,
| jadi batas terakhirnya adalah jaringan sekolah itu sendiri — jaringan yang
| dipakai bersama oleh populasi yang paling mungkin mencoba-coba.
|
*/

// --- Tanpa login ------------------------------------------------------------

it('menolak permintaan daftar siswa tanpa kelas kalau tidak login', function () {
    Student::factory()->count(3)->create();

    $this->getJson('/api/students')
        ->assertStatus(422)
        ->assertJsonPath('message', 'Pilih kelas lebih dulu — daftar siswa hanya bisa dibaca per kelas.');
});

it('melayani satu kelas sekali jalan untuk form peminjaman', function () {
    $kelasA = Classes::factory()->create();
    $kelasB = Classes::factory()->create();
    Student::factory()->count(2)->create(['class_id' => $kelasA->id]);
    Student::factory()->count(3)->create(['class_id' => $kelasB->id]);

    $response = $this->getJson("/api/students?class_id={$kelasA->id}")->assertOk();

    expect($response->json())->toHaveCount(2);
    collect($response->json())->each(fn ($s) => expect($s['class_id'])->toBe($kelasA->id));
});

it('tidak membocorkan NIS ke pemakai yang tidak login', function () {
    $kelas = Classes::factory()->create();
    Student::factory()->create(['nis' => '1234567890', 'class_id' => $kelas->id]);

    $response = $this->getJson("/api/students?class_id={$kelas->id}")->assertOk();

    // Form peminjaman hanya memakai id, name, dan class_id — NIS tidak pernah
    // dibacanya. Mengirimnya berarti membagikan data yang tidak dipakai siapa pun.
    expect($response->json(0))->toHaveKeys(['id', 'name', 'class_id']);
    expect($response->json(0))->not->toHaveKey('nis');
    expect($response->json(0))->not->toHaveKey('source_id');
});

it('tidak menampilkan siswa non-aktif kepada pemakai yang tidak login', function () {
    $kelas = Classes::factory()->create();
    Student::factory()->create(['class_id' => $kelas->id, 'status' => 'aktif']);
    Student::factory()->create(['class_id' => $kelas->id, 'status' => 'lulus']);

    $response = $this->getJson("/api/students?class_id={$kelas->id}")->assertOk();

    expect($response->json())->toHaveCount(1);
});

it('mengabaikan include_inactive dari pemakai yang tidak login', function () {
    $kelas = Classes::factory()->create();
    Student::factory()->create(['class_id' => $kelas->id, 'status' => 'aktif']);
    Student::factory()->create(['class_id' => $kelas->id, 'status' => 'dihapus']);

    // Parameter yang sama persis dipakai halaman admin. Tanpa token, ia tidak
    // boleh berarti apa pun.
    $response = $this->getJson("/api/students?class_id={$kelas->id}&include_inactive=1")->assertOk();

    expect($response->json())->toHaveCount(1);
});

// --- Dengan login -----------------------------------------------------------

it('memberi admin daftar utuh beserta info kelasnya', function () {
    Sanctum::actingAs(User::factory()->create());

    Student::factory()->count(3)->create();

    $response = $this->getJson('/api/students')->assertOk();

    expect($response->json())->toHaveCount(3);
    expect($response->json(0))->toHaveKeys(['id', 'name', 'nis', 'status', 'class_id', 'class']);
});

it('membuka siswa non-aktif untuk admin lewat include_inactive', function () {
    Sanctum::actingAs(User::factory()->create());

    $kelas = Classes::factory()->create();
    Student::factory()->create(['class_id' => $kelas->id, 'status' => 'aktif']);
    Student::factory()->create(['class_id' => $kelas->id, 'status' => 'lulus']);

    expect($this->getJson("/api/students?class_id={$kelas->id}")->json())->toHaveCount(1);
    expect($this->getJson("/api/students?class_id={$kelas->id}&include_inactive=1")->json())->toHaveCount(2);
});

it('rejects duplicate NIS', function () {
    Sanctum::actingAs(User::factory()->create());

    $class = Classes::factory()->create();
    Student::factory()->create(['nis' => '1234567890', 'class_id' => $class->id]);

    $this->postJson('/api/students', ['name' => 'Test', 'nis' => '1234567890', 'class_id' => $class->id])
        ->assertStatus(422);
});

it('menolak penulisan siswa tanpa login', function () {
    $class = Classes::factory()->create();

    $this->postJson('/api/students', ['name' => 'Test', 'nis' => '999', 'class_id' => $class->id])
        ->assertStatus(401);
});

/**
 * Sengaja memakai token sungguhan, bukan `Sanctum::actingAs`.
 *
 * `actingAs` menempelkan user langsung ke guard, jadi ia tetap hijau meski
 * pembacaan token dari header Authorization rusak sama sekali. Yang membedakan
 * admin dari publik di endpoint ini adalah `$request->user('sanctum')`, dan
 * guard `sanctum` tidak tertulis di config/auth.php — ia disuntikkan Sanctum
 * saat runtime. Test inilah yang memastikan jalur itu benar-benar hidup, supaya
 * kegagalannya tidak muncul sebagai "admin kok cuma lihat sebagian data".
 */
it('mengenali admin dari header Authorization pada rute publik', function () {
    $user = User::factory()->create();
    $token = $user->createToken('uji')->plainTextToken;

    Student::factory()->count(3)->create();

    $response = $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/students')
        ->assertOk();

    expect($response->json())->toHaveCount(3);
    expect($response->json(0))->toHaveKey('nis');
});

it('memperlakukan token ngawur sebagai pemakai publik, bukan sebagai galat', function () {
    $kelas = Classes::factory()->create();
    Student::factory()->create(['class_id' => $kelas->id]);

    // Rute ini publik: token yang tidak dikenali tidak boleh menjatuhkan 401 ke
    // siswa yang sedang meminjam — ia cukup diperlakukan sebagai bukan-admin.
    $this->withHeader('Authorization', 'Bearer token-ngawur')
        ->getJson('/api/students')
        ->assertStatus(422);

    $response = $this->withHeader('Authorization', 'Bearer token-ngawur')
        ->getJson("/api/students?class_id={$kelas->id}")
        ->assertOk();

    expect($response->json(0))->not->toHaveKey('nis');
});
