<?php

use App\Models\Classes;
use App\Models\Student;
use App\Models\SyncState;
use App\Models\Transaction;
use App\Models\User;
use App\Services\MasterDataSyncService;
use App\Support\Sync\SyncException;
use App\Support\Sync\SyncReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Sekolah\MasterSync\Exceptions\SyncTransportException;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| Kontrak sinkronisasi (sisi consumer)
|--------------------------------------------------------------------------
|
| Yang dijaga di sini bukan "apakah data masuk", melainkan kapan aplikasi ini
| boleh dan TIDAK boleh menghapus data lokal. Setiap kasus di bawah punya versi
| nyatanya di ekosistem ini: payload yang menyempit karena global scope, kolom
| yang di-rename di pusat, dan token yang dicabut diam-diam.
|
*/

const PUSAT = 'http://pusat.test';

beforeEach(function () {
    config(['sync.base_url' => PUSAT, 'sync.token' => 'token-uji', 'sync.contract_version' => 1]);
});

// --- Bahan payload ----------------------------------------------------------

function manifestBody(array $granted = ['rombels' => true, 'siswas' => true], int $version = 1): array
{
    $resources = [];

    foreach (['rombels', 'siswas'] as $resource) {
        $resources[$resource] = [
            'scope' => "{$resource}:read",
            'granted' => $granted[$resource] ?? false,
            'label' => $resource,
            'canonical_path' => "/api/v1/sync/{$resource}",
            'sync_mode' => $resource === 'siswas' ? 'differential' : 'full',
        ];
    }

    return ['contract_version' => $version, 'resources' => $resources];
}

function halamanPayload(string $resource, array $items, mixed $boundary = [], array $meta = []): array
{
    return [
        'current_page' => 1,
        'data' => $items,
        'last_page' => 1,
        'per_page' => 200,
        'total' => count($items),
        'meta' => array_merge([
            'resource' => $resource,
            'sync_mode' => 'full',
            'is_partial' => false,
            'filtered_by' => null,
            'delete_boundary' => $boundary,
            'total_available' => count($items),
            'returned' => count($items),
        ], $meta),
    ];
}

function rombelItem(int $id, string $tingkat = 'XI', string $jurusan = 'PPLG', int $nomor = 1): array
{
    return [
        'id' => $id,
        'kelas_id' => 1,
        'tahun_ajaran_id' => 1,
        'tingkat' => (string) $nomor,
        'created_at' => '2026-07-01T00:00:00.000000Z',
        'updated_at' => '2026-08-01T00:00:00.000000Z',
        'kurikulum_id' => 1,
        'nama_rombel' => null,
        'jurusan_id' => 1,
        'kelas' => [
            'id' => 1,
            'jurusan_id' => 1,
            'tingkat' => $tingkat,
            'created_at' => '2026-07-01T00:00:00.000000Z',
            'updated_at' => '2026-07-01T00:00:00.000000Z',
            'jurusan' => [
                'id' => 1,
                'nama' => $jurusan,
                'panjang_tahun_ajaran' => 3,
                'created_at' => '2026-07-01T00:00:00.000000Z',
                'updated_at' => '2026-07-01T00:00:00.000000Z',
            ],
        ],
    ];
}

function siswaItem(int $id, string $nis, string $nama, string $status = 'aktif', ?int $rombelId = 1): array
{
    return [
        'id' => $id,
        'nama_lengkap' => $nama,
        'nis' => $nis,
        'nisn' => null,
        'status' => $status,
        'updated_at' => '2026-08-01T00:00:00.000000Z',
        'jurusan_id' => 1,
        'rombel_aktif_relation' => $rombelId === null ? null : rombelItem($rombelId),
    ];
}

/**
 * Pola URL yang lebih spesifik harus didaftarkan lebih dulu: Http::fake memakai
 * pencocokan pertama yang kena, dan `sync/siswas*` juga mengenai
 * `sync/siswas/deleted`.
 */
function fakeProvider(array $responses = []): void
{
    // Union (bukan array_merge): pola dari pemanggil menang DAN berada di depan.
    // Http::fake memakai pencocokan pertama yang kena, jadi urutannya menentukan.
    Http::fake($responses + [
        PUSAT.'/api/v1/sync/*/deleted*' => Http::response(halamanPayload('tombstone', [])),
        PUSAT.'/api/v1/manifest*' => Http::response(manifestBody()),
        PUSAT.'/api/v1/version*' => Http::response(['version' => '2026-08-01 00:00:00']),
        PUSAT.'/api/v1/sync/rombels*' => Http::response(halamanPayload('rombels', [rombelItem(1)])),
        PUSAT.'/api/v1/sync/siswas*' => Http::response(halamanPayload('siswas', [])),
    ]);
}

function jalankanSync(bool $force = true): SyncReport
{
    return app(MasterDataSyncService::class)->syncAll(force: $force);
}

// --- Preflight --------------------------------------------------------------

it('berhenti sebelum menyentuh data lokal kalau scope token kurang', function () {
    fakeProvider([
        PUSAT.'/api/v1/manifest*' => Http::response(manifestBody(['rombels' => true, 'siswas' => false])),
    ]);

    Student::factory()->create();

    expect(fn () => jalankanSync())->toThrow(SyncException::class, 'siswas:read');
    expect(Student::count())->toBe(1);
});

it('berhenti kalau versi kontrak pusat melampaui yang dipahami', function () {
    fakeProvider([
        PUSAT.'/api/v1/manifest*' => Http::response(manifestBody(version: 2)),
    ]);

    expect(fn () => jalankanSync())->toThrow(SyncException::class, 'versi 2');
});

it('menolak token yang sudah dicabut dengan pesan yang menyebut tindakannya', function () {
    fakeProvider([
        PUSAT.'/api/v1/manifest*' => Http::response(['message' => 'API Client is inactive or invalid'], 401),
    ]);

    expect(fn () => jalankanSync())->toThrow(SyncException::class, 'Terbitkan token baru');
});

it('melewati tarikan kalau versi pusat sama dengan tarikan terakhir', function () {
    fakeProvider();
    SyncState::remember('provider', '2026-08-01 00:00:00');

    $report = jalankanSync(force: false);

    expect($report->wasSkipped())->toBeTrue();
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/sync/rombels'));
});

// --- delete_boundary --------------------------------------------------------

it('tidak menghapus kelas saat boundary dibatasi kolom yang tidak dimiliki tabel lokal', function () {
    // Ini bentuk boundary sungguhan untuk `rombels`: payload lengkap HANYA di
    // dalam tahun ajaran aktif. Tabel `classes` tidak menyimpan tahun ajaran,
    // jadi ia tidak bisa membedakan kelas tahun lalu dari kelas yang hilang.
    fakeProvider([
        PUSAT.'/api/v1/sync/rombels*' => Http::response(
            halamanPayload('rombels', [rombelItem(1)], ['tahun_ajaran_id' => 2])
        ),
    ]);

    $lama = Classes::create(['source_id' => 77, 'grade' => 12, 'major' => 'PPLG', 'rombel' => 1]);

    $report = jalankanSync();

    expect(Classes::find($lama->id))->not->toBeNull();
    expect($report->toArray()['resources']['rombels']['deleted'])->toBe(0);
});

it('tidak menghapus siswa saat payload delta (boundary null)', function () {
    fakeProvider([
        PUSAT.'/api/v1/sync/siswas*' => Http::response(
            halamanPayload('siswas', [siswaItem(1, '111', 'Ada')], null, ['sync_mode' => 'differential'])
        ),
    ]);

    $kelas = Classes::create(['source_id' => 1, 'grade' => 11, 'major' => 'PPLG', 'rombel' => 1]);
    $absen = Student::factory()->create(['source_id' => 999, 'class_id' => $kelas->id]);

    jalankanSync();

    expect(Student::find($absen->id))->not->toBeNull();
});

it('menghapus siswa yang absen saat boundary menyatakan seluruh tabel', function () {
    fakeProvider([
        PUSAT.'/api/v1/sync/siswas*' => Http::response(
            halamanPayload('siswas', [siswaItem(1, '111', 'Ada')], [])
        ),
    ]);

    $kelas = Classes::create(['source_id' => 1, 'grade' => 11, 'major' => 'PPLG', 'rombel' => 1]);
    $absen = Student::factory()->create(['source_id' => 999, 'class_id' => $kelas->id]);
    $manual = Student::factory()->create(['source_id' => null, 'class_id' => $kelas->id]);

    jalankanSync();

    expect(Student::find($absen->id))->toBeNull();
    // Baris yang tidak pernah berasal dari pusat bukan miliknya untuk dihakimi.
    expect(Student::find($manual->id))->not->toBeNull();
});

it('tidak menghapus kalau ada halaman yang tidak membawa meta', function () {
    $tanpaMeta = halamanPayload('siswas', [siswaItem(1, '111', 'Ada')], []);
    unset($tanpaMeta['meta']);

    fakeProvider([PUSAT.'/api/v1/sync/siswas*' => Http::response($tanpaMeta)]);

    $kelas = Classes::create(['source_id' => 1, 'grade' => 11, 'major' => 'PPLG', 'rombel' => 1]);
    $absen = Student::factory()->create(['source_id' => 999, 'class_id' => $kelas->id]);

    jalankanSync();

    expect(Student::find($absen->id))->not->toBeNull();
});

it('tidak menghapus kalau tidak semua halaman terkumpul', function () {
    fakeProvider([
        PUSAT.'/api/v1/sync/siswas*' => Http::response(
            halamanPayload('siswas', [siswaItem(1, '111', 'Ada')], [], ['total_available' => 40])
        ),
    ]);

    $kelas = Classes::create(['source_id' => 1, 'grade' => 11, 'major' => 'PPLG', 'rombel' => 1]);
    $absen = Student::factory()->create(['source_id' => 999, 'class_id' => $kelas->id]);

    jalankanSync();

    expect(Student::find($absen->id))->not->toBeNull();
});

// --- Riwayat peminjaman -----------------------------------------------------

it('mempertahankan siswa yang punya riwayat peminjaman dan menandainya dihapus', function () {
    fakeProvider([
        PUSAT.'/api/v1/sync/siswas*' => Http::response(halamanPayload('siswas', [siswaItem(1, '111', 'Ada')], [])),
    ]);

    $kelas = Classes::create(['source_id' => 1, 'grade' => 11, 'major' => 'PPLG', 'rombel' => 1]);
    $peminjam = Student::factory()->create(['source_id' => 999, 'class_id' => $kelas->id]);
    Transaction::factory()->create(['student_id' => $peminjam->id]);

    jalankanSync();

    // Barisnya bertahan: menghapusnya ikut menghapus transaksinya (cascade).
    expect(Student::find($peminjam->id)->status)->toBe('dihapus');
    expect(Transaction::where('student_id', $peminjam->id)->count())->toBe(1);
});

// --- Tombstone --------------------------------------------------------------

it('menghapus siswa yang disebut nisan walau payload-nya delta', function () {
    fakeProvider([
        PUSAT.'/api/v1/sync/siswas/deleted*' => Http::response(
            halamanPayload('siswas:deleted', [
                ['resource' => 'siswas', 'record_id' => 999, 'deleted_at' => '2026-08-02 10:00:00'],
            ], null)
        ),
        PUSAT.'/api/v1/sync/siswas*' => Http::response(
            halamanPayload('siswas', [], null, ['sync_mode' => 'differential'])
        ),
    ]);

    $kelas = Classes::create(['source_id' => 1, 'grade' => 11, 'major' => 'PPLG', 'rombel' => 1]);
    $dihapus = Student::factory()->create(['source_id' => 999, 'class_id' => $kelas->id]);

    jalankanSync();

    expect(Student::find($dihapus->id))->toBeNull();
});

// --- Pergeseran kontrak -----------------------------------------------------

it('berteriak kalau field nama di payload berganti nama', function () {
    // Persis yang pernah terjadi: `nama` di-rename jadi `nama_lengkap` di pusat.
    // Consumer versi lama tidak error, ia cuma melewati SETIAP siswa lalu
    // melapor "berhasil". Sekarang ia berhenti sebelum menyentuh apa pun.
    $item = siswaItem(1, '111', 'Ada');
    $item['nama'] = $item['nama_lengkap'];
    unset($item['nama_lengkap']);

    fakeProvider([PUSAT.'/api/v1/sync/siswas*' => Http::response(halamanPayload('siswas', [$item], []))]);

    expect(fn () => jalankanSync())->toThrow(SyncException::class, 'nama_lengkap');
});

it('menyimpan rombel lintas jurusan (tanpa kelas induk) dengan grade 0 dan major memakai nama rombel', function () {
    $item = rombelItem(5);
    $item['kelas'] = null;
    $item['nama_rombel'] = 'Pilihan 1';

    fakeProvider([PUSAT.'/api/v1/sync/rombels*' => Http::response(halamanPayload('rombels', [$item]))]);

    $report = jalankanSync();

    $class = Classes::where('source_id', 5)->first();

    expect($class)->not->toBeNull();
    expect($class->grade)->toBe(0);
    expect($class->major)->toBe('Pilihan 1');
    expect($report->toArray()['resources']['rombels']['skipped'])->toBe(0);
    expect($report->toArray()['resources']['rombels']['created'])->toBe(1);
});

// --- Jam pusat --------------------------------------------------------------

it('memakai jam pusat sebagai updated_since, bukan jam mesin ini', function () {
    fakeProvider();
    SyncState::remember('siswas', '2026-07-20 08:15:00');

    jalankanSync();

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/api/v1/sync/siswas')
            && str_contains(urldecode($request->url()), 'updated_since=2026-07-20');
    });
});

it('menyimpan versi pusat sebagai penanda tarikan berikutnya', function () {
    fakeProvider();

    jalankanSync();

    expect(SyncState::watermarkFor('siswas'))->toBe('2026-08-01 00:00:00');
    expect(SyncState::watermarkFor('provider'))->toBe('2026-08-01 00:00:00');
});

it('tetap jalan tanpa scope version:read dan memakai updated_at payload sebagai penanda', function () {
    fakeProvider([
        PUSAT.'/api/v1/version*' => Http::response(['message' => 'Forbidden'], 403),
        PUSAT.'/api/v1/sync/siswas*' => Http::response(halamanPayload('siswas', [siswaItem(1, '111', 'Ada')], [])),
    ]);

    Classes::create(['source_id' => 1, 'grade' => 11, 'major' => 'PPLG', 'rombel' => 1]);

    $report = jalankanSync();

    expect(Student::where('nis', '111')->exists())->toBeTrue();
    expect(SyncState::watermarkFor('siswas'))->toBe('2026-08-01T00:00:00.000000Z');
    expect(implode(' ', $report->toArray()['notes']))->toContain('version:read');
});

// --- Endpoint ---------------------------------------------------------------

it('mengembalikan laporan lewat POST /api/sync', function () {
    fakeProvider();
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/sync?force=1')
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonStructure(['data' => ['summary', 'resources', 'notes', 'skipped']]);
});

it('menerjemahkan kegagalan kontrak jadi 422 dengan pesan yang bisa ditindaklanjuti', function () {
    fakeProvider([
        PUSAT.'/api/v1/manifest*' => Http::response(['message' => 'API Client is inactive or invalid'], 401),
    ]);
    Sanctum::actingAs(User::factory()->create());

    $response = $this->postJson('/api/sync')->assertStatus(422);

    expect($response->json('message'))->toContain('Terbitkan token baru');
});

// --- Pemetaan ---------------------------------------------------------------

it('memetakan siswa ke kelas lewat id rombel pusat, bukan lewat ejaan nama jurusan', function () {
    fakeProvider([
        PUSAT.'/api/v1/sync/siswas*' => Http::response(halamanPayload('siswas', [siswaItem(1, '111', 'Ada')], [])),
    ]);

    // Nama jurusan lokal sengaja berbeda ejaan dari yang dikirim pusat.
    $kelas = Classes::create(['source_id' => 1, 'grade' => 11, 'major' => 'Rekayasa Perangkat Lunak', 'rombel' => 1]);

    jalankanSync();

    expect(Student::where('nis', '111')->first()->class_id)->toBe($kelas->id);
});

it('memperlakukan status `1` dari pusat sebagai aktif', function () {
    // Kolom `status` di pusat menyimpan dua ejaan untuk keadaan yang sama, dan
    // `'1'` masih jadi default kolomnya. Consumer yang hanya mengenali `'aktif'`
    // akan menyembunyikan siswa itu dari daftar peminjam tanpa sebab.
    fakeProvider([
        PUSAT.'/api/v1/sync/siswas*' => Http::response(
            halamanPayload('siswas', [siswaItem(1, '111', 'Ada', '1')], [])
        ),
    ]);

    Classes::create(['source_id' => 1, 'grade' => 11, 'major' => 'PPLG', 'rombel' => 1]);

    jalankanSync();

    expect(Student::active()->where('nis', '111')->exists())->toBeTrue();
});

it('menyimpan status non-aktif apa adanya dan menyingkirkannya dari daftar peminjam', function () {
    fakeProvider([
        PUSAT.'/api/v1/sync/siswas*' => Http::response(
            halamanPayload('siswas', [siswaItem(1, '111', 'Ada', 'lulus')], [])
        ),
    ]);

    Classes::create(['source_id' => 1, 'grade' => 11, 'major' => 'PPLG', 'rombel' => 1]);

    jalankanSync();

    expect(Student::where('nis', '111')->first()->status)->toBe('lulus');
    $this->getJson('/api/students')->assertOk()->assertJsonCount(0);
    $this->getJson('/api/students?include_inactive=1')->assertOk()->assertJsonCount(1);
});

it('mengadopsi kelas lama yang belum punya source_id alih-alih membuat baris kembar', function () {
    fakeProvider();

    $lama = Classes::create(['grade' => 11, 'major' => 'PPLG', 'rombel' => 1]);

    jalankanSync();

    expect(Classes::count())->toBe(1);
    expect(Classes::find($lama->id)->source_id)->toBe(1);
});
