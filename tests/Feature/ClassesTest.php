<?php

use App\Models\Classes;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| Kelas
|--------------------------------------------------------------------------
|
| Membaca daftar kelas dibiarkan publik — form peminjaman butuh daftar itu untuk
| menyaring siswa, dan isinya tidak memuat data pribadi siapa pun. Seluruh
| operasi TULIS ada di balik `auth:sanctum`.
|
*/

it('returns list of classes', function () {
    Classes::factory()->count(3)->create();

    $this->getJson('/api/classes')->assertOk()->assertJsonCount(3);
});

it('creates a new class', function () {
    Sanctum::actingAs(User::factory()->create());

    // Bentuk payload mengikuti StoreClassRequest: grade + major + rombel.
    $this->postJson('/api/classes', ['grade' => 10, 'major' => 'RPL', 'rombel' => 1])
        ->assertCreated()
        ->assertJsonPath('grade', 10)
        ->assertJsonPath('full_name', '10 RPL 1');
});

it('cannot delete class with students', function () {
    Sanctum::actingAs(User::factory()->create());

    $class = Classes::factory()->create();
    Student::factory()->create(['class_id' => $class->id]);

    $this->deleteJson("/api/classes/{$class->id}")->assertStatus(422);
});

it('deletes class without students', function () {
    Sanctum::actingAs(User::factory()->create());

    $class = Classes::factory()->create();

    $this->deleteJson("/api/classes/{$class->id}")->assertOk();
    $this->assertDatabaseMissing('classes', ['id' => $class->id]);
});

it('menolak penulisan kelas tanpa login', function () {
    $class = Classes::factory()->create();

    $this->postJson('/api/classes', ['grade' => 10, 'major' => 'RPL', 'rombel' => 9])->assertStatus(401);
    $this->deleteJson("/api/classes/{$class->id}")->assertStatus(401);
});
