<?php

namespace App\Services;

use App\Models\Classes;
use App\Models\Student;
use App\Models\SyncState;
use App\Support\Sync\SyncException;
use App\Support\Sync\SyncReport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Sekolah\MasterSync\Exceptions\SyncTransportException;
use Sekolah\MasterSync\MasterSyncClient;
use Sekolah\MasterSync\PulledPayload;

/**
 * Menarik master data (rombel & siswa) dari aplikasi Manajemen Guru & Siswa.
 *
 * Aturan main yang dipegang di sini, semuanya berasal dari kontrak di
 * manajemen-guru-nilai-docs/docs/api-sync.md:
 *
 *   1. Hanya endpoint kanonik `/api/v1/...` yang dipakai.
 *   2. Sebelum menarik apa pun, manifest diperiksa: versi kontraknya masih yang
 *      dipahami kode ini, dan token memang membawa scope yang diperlukan.
 *   3. Penanda waktu differential sync memakai JAM PUSAT, bukan jam mesin ini.
 *   4. Record lokal hanya dihapus kalau `PayloadCoverage::deleteScope()` memberi
 *      izin DAN kolom boundary ada di tabel lokal — atau kalau nisan menyebutnya
 *      eksplisit. Transport & paginasi ditangani paket sekolah/master-sync-client.
 *   5. Setiap record yang tidak ikut tersimpan meninggalkan alasan di laporan.
 *      Tidak ada `continue` diam-diam.
 *
 * Satu keputusan lokal yang menyimpang dari "boleh hapus": di aplikasi ini
 * `transactions.student_id` dan `students.class_id` keduanya cascade on delete.
 * Menghapus satu siswa berarti ikut menghapus seluruh riwayat peminjamannya —
 * data yang tidak ada di pusat dan tidak bisa ditarik ulang dari mana pun. Jadi
 * izin hapus dari kontrak tetap dihormati sebagai IZIN, tapi baris yang masih
 * digantungi riwayat dipertahankan dan dilaporkan, bukan dihapus.
 */
class MasterDataSyncService
{
    public const ROMBELS = 'rombels';

    public const SISWAS = 'siswas';

    /** Penanda versi global pusat — bukan resource, karenanya diberi kunci sendiri. */
    private const PROVIDER_STATE = 'provider';

    /** `kelas.tingkat` di pusat berbentuk angka romawi. */
    private const GRADE_MAP = ['X' => 10, 'XI' => 11, 'XII' => 12, 'XIII' => 13];

    public function __construct(private readonly MasterSyncClient $client) {}

    public function syncAll(bool $force = false): SyncReport
    {
        $report = new SyncReport;

        $this->assertContract($report);

        $providerVersion = $this->fetchVersion();

        if ($providerVersion === null) {
            $report->globalNote(
                'Token tidak membawa scope `version:read`, jadi gerbang "sudah mutakhir" '
                .'tidak tersedia dan data ditarik setiap kali. Tambahkan scope itu di '
                .'klien API untuk menghemat tarikan.'
            );
        } elseif (! $force && $providerVersion === SyncState::watermarkFor(self::PROVIDER_STATE)) {
            return $report->markSkipped(
                "Tidak ada perubahan di pusat sejak {$providerVersion}. Tarikan dilewati "
                .'(jalankan dengan --force untuk memaksa).'
            );
        }

        $this->syncClasses($report, $providerVersion);
        $this->syncStudents($report, $providerVersion);

        SyncState::remember(self::PROVIDER_STATE, $providerVersion);

        return $report;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Version probe (tidak ada di paket — di-inline langsung)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * `max(updated_at)` lintas seluruh master data di pusat.
     *
     * Mengembalikan null kalau token tidak membawa scope `version:read`; itu
     * bukan kegagalan, cuma berarti gerbang "sudah mutakhir" tidak tersedia.
     * Menggunakan Http langsung karena MasterSyncClient tidak menyediakan
     * endpoint ini — paket fokus pada fetchAll/manifest/fetchDeleted.
     */
    private function fetchVersion(): ?string
    {
        $baseUrl = rtrim((string) config('sync.base_url'), '/');
        $token = (string) config('sync.token');

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout((int) config('sync.timeout', 30))
                ->get($baseUrl.'/api/v1/version');
        } catch (ConnectionException $e) {
            throw SyncException::unreachable($baseUrl, $e->getMessage());
        }

        if ($response->status() === 403) {
            return null;
        }

        if ($response->status() === 401) {
            throw SyncException::unauthenticated();
        }

        if ($response->failed()) {
            throw SyncException::httpError('/api/v1/version', $response->status(), $response->body());
        }

        return $response->json('version');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Contract assertion
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Manifest sebagai gerbang: satu panggilan memastikan kontraknya masih yang
     * dipahami kode ini dan token memang boleh membaca resource yang dibutuhkan.
     *
     * Tanpa ini, token bermodal scope kurang baru ketahuan setelah setengah data
     * masuk — dan tarikan yang berhenti di tengah persis seperti tarikan sah yang
     * lebih pendek di mata diff-delete.
     */
    private function assertContract(SyncReport $report): void
    {
        try {
            $manifest = $this->client->manifest();
        } catch (SyncTransportException $e) {
            $this->translateTransportException($e);
        }

        $remote = (int) ($manifest['contract_version'] ?? 0);
        $local = (int) config('sync.contract_version');

        if ($remote > $local && config('sync.strict_contract_version')) {
            throw SyncException::contractVersionMismatch($remote, $local);
        }

        if ($remote !== $local) {
            $report->globalNote("Versi kontrak pusat {$remote}, aplikasi ini {$local}.");
        }

        foreach (array_keys((array) config('sync.resources')) as $resource) {
            $entry = $manifest['resources'][$resource] ?? null;

            if (! is_array($entry)) {
                throw SyncException::resourceUnknown($resource);
            }

            if (! ($entry['granted'] ?? false)) {
                throw SyncException::forbidden($resource);
            }
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Rombel → classes
    // ─────────────────────────────────────────────────────────────────────────

    private function syncClasses(SyncReport $report, ?string $providerVersion): void
    {
        $resource = self::ROMBELS;
        $report->resource($resource);

        try {
            $payload = $this->client->fetchAll('/api/v1/sync/rombels', [
                'per_page' => config('sync.per_page', 200),
            ]);
        } catch (SyncTransportException $e) {
            $this->translateTransportException($e);
        }

        $bySource = Classes::whereNotNull('source_id')->get()->keyBy('source_id');
        $byShape = Classes::all()->keyBy(fn ($c) => $this->shapeKey($c->grade, $c->major, $c->rombel));

        $seen = [];

        foreach ($payload->rows as $item) {
            $sourceId = isset($item['id']) ? (int) $item['id'] : null;

            if (! $sourceId) {
                $report->skip($resource, 'record tanpa id');

                continue;
            }

            $mapped = $this->mapRombel($item, $resource, $report, $sourceId);

            if ($mapped === null) {
                continue;
            }

            [$grade, $major, $rombel] = $mapped;

            // Cocokkan lewat id pusat lebih dulu. Pencocokan lewat nama hanya
            // jaring untuk baris yang lahir sebelum kolom source_id ada — dan
            // begitu ketemu, barisnya langsung "diadopsi" supaya rename jurusan
            // di pusat tidak lagi melahirkan baris kembar.
            $existing = $bySource[$sourceId] ?? $byShape[$this->shapeKey($grade, $major, $rombel)] ?? null;

            if ($existing === null) {
                $created = Classes::create([
                    'source_id' => $sourceId,
                    'grade' => $grade,
                    'major' => $major,
                    'rombel' => $rombel,
                ]);

                $bySource[$sourceId] = $created;
                $byShape[$this->shapeKey($grade, $major, $rombel)] = $created;
                $seen[] = $sourceId;
                $report->count($resource, 'created');

                continue;
            }

            $existing->fill([
                'source_id' => $sourceId,
                'grade' => $grade,
                'major' => $major,
                'rombel' => $rombel,
            ]);

            if ($existing->isDirty()) {
                $existing->save();
                $report->count($resource, 'updated');
            }

            $bySource[$sourceId] = $existing;
            $seen[] = $sourceId;
        }

        $this->deleteAbsentClasses($payload, $seen, $report);
        $this->applyClassTombstones($report);

        SyncState::remember($resource, $providerVersion ?? $this->maxUpdatedAt($payload->rows));
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{0: int, 1: string, 2: int}|null
     */
    private function mapRombel(array $item, string $resource, SyncReport $report, int $sourceId): ?array
    {
        $label = $item['nama_rombel'] ?? "rombel id {$sourceId}";
        $kelas = $item['kelas'] ?? null;

        // `rombels.tingkat` di pusat adalah nomor rombongan ("1", "2"), bukan
        // tingkat kelas. Nilai non-numerik berarti asumsi itu tidak lagi berlaku.
        $nomor = $item['tingkat'] ?? null;

        if (! is_numeric($nomor)) {
            $report->skip($resource, 'nomor rombel bukan angka: `'.var_export($nomor, true).'`', $label);

            return null;
        }

        // Sejak pusat mendukung rombel lintas jurusan, `kelas_id` boleh null.
        // Kita petakan rombel ini dengan grade 0 dan major memakai nama rombel.
        if (! is_array($kelas)) {
            $major = trim((string) ($item['nama_rombel'] ?? 'Gabungan'));
            $major = $major === '' ? 'Gabungan' : $major;

            return [0, $major, (int) $nomor];
        }

        $tingkat = (string) ($kelas['tingkat'] ?? '');
        $grade = self::GRADE_MAP[$tingkat] ?? null;

        if ($grade === null) {
            $report->skip($resource, "tingkat kelas tidak dikenali: `{$tingkat}`", $label);

            return null;
        }

        $major = trim((string) ($kelas['jurusan']['nama'] ?? ''));

        if ($major === '') {
            $report->skip($resource, 'nama jurusan tidak ikut terbawa payload', $label);

            return null;
        }

        return [$grade, $major, (int) $nomor];
    }

    /**
     * @param  array<int, int>  $seen
     */
    private function deleteAbsentClasses(PulledPayload $payload, array $seen, SyncReport $report): void
    {
        $resource = self::ROMBELS;

        // Tabel `classes` tidak menyimpan tahun ajaran, sehingga boundary
        // `{"tahun_ajaran_id": N}` yang dikirim pusat tidak punya padanan kolom
        // di sini — deleteScope() akan mengembalikan boundary dengan key itu,
        // dan karena kolom itu tidak ada di tabel, penghapusan dilewati.
        $scope = $payload->coverage->deleteScope();

        if ($scope === null) {
            $report->note($resource, 'penghapusan dilewati: '.$payload->coverage->reason());

            return;
        }

        // Validasi kolom boundary ada di tabel lokal sebelum menjalankan hapus.
        foreach (array_keys($scope) as $column) {
            if (! \Illuminate\Support\Facades\Schema::hasColumn((new Classes)->getTable(), $column)) {
                $report->note(
                    $resource,
                    "penghapusan dilewati: boundary dibatasi `{$column}`, "
                    .'sementara tabel lokal tidak menyimpan kolom itu sehingga '
                    .'irisannya tidak bisa dibedakan'
                );

                return;
            }
        }

        $candidates = Classes::query()
            ->whereNotNull('source_id')
            ->whereNotIn('source_id', $seen ?: [0]);

        foreach ($scope as $column => $value) {
            $candidates->where($column, $value);
        }

        foreach ($candidates->withCount('students')->get() as $class) {
            // Menghapus kelas mencabut siswanya (cascade), dan siswa yang tercabut
            // mencabut riwayat peminjamannya.
            if ($class->students_count > 0) {
                $report->count($resource, 'retained');
                $report->note(
                    $resource,
                    "kelas `{$class->full_name}` sudah tidak ada di pusat tapi masih "
                    ."menaungi {$class->students_count} siswa lokal — dipertahankan"
                );

                continue;
            }

            $class->delete();
            $report->count($resource, 'deleted');
        }

        $report->note($resource, 'kelas lokal tanpa source_id tidak ikut dinilai payload '
            .'(bukan berasal dari pusat)');
    }

    /**
     * Nisan rombel. Berbeda dari diff-delete, ini menyebut record yang dihapus
     * satu per satu sehingga tidak tunduk pada `delete_boundary`.
     */
    private function applyClassTombstones(SyncReport $report): void
    {
        $resource = self::ROMBELS;

        try {
            $rows = $this->client->fetchDeleted($resource, SyncState::watermarkFor($resource));
        } catch (SyncTransportException $e) {
            Log::warning('Gagal mengambil nisan rombel', ['reason' => $e->getMessage()]);

            return;
        }

        $ids = array_filter(array_column($rows, 'record_id'));

        if ($ids === []) {
            return;
        }

        $classes = Classes::whereIn('source_id', $ids)->withCount('students')->get();

        foreach ($classes as $class) {
            if ($class->students_count > 0) {
                $report->count($resource, 'retained');
                $report->note(
                    $resource,
                    "kelas `{$class->full_name}` dihapus di pusat tapi masih menaungi "
                    ."{$class->students_count} siswa lokal — dipertahankan"
                );

                continue;
            }

            $class->delete();
            $report->count($resource, 'deleted');
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Siswa → students
    // ─────────────────────────────────────────────────────────────────────────

    private function syncStudents(SyncReport $report, ?string $providerVersion): void
    {
        $resource = self::SISWAS;
        $report->resource($resource);

        $watermark = SyncState::watermarkFor($resource);

        $query = ['per_page' => config('sync.per_page', 200)];

        if ($watermark) {
            $query['updated_since'] = $watermark;
        }

        try {
            $payload = $this->client->fetchAll('/api/v1/sync/siswas', $query);
        } catch (SyncTransportException $e) {
            $this->translateTransportException($e);
        }

        $this->assertStudentShape($payload, $resource);

        $classBySource = Classes::whereNotNull('source_id')->pluck('id', 'source_id');
        $classByShape = Classes::all()->mapWithKeys(
            fn ($c) => [$this->shapeKey($c->grade, $c->major, $c->rombel) => $c->id]
        );

        $students = Student::all();
        $bySource = $students->whereNotNull('source_id')->keyBy('source_id');
        $byNis = $students->keyBy('nis');

        $seen = [];

        foreach ($payload->rows as $item) {
            $sourceId = isset($item['id']) ? (int) $item['id'] : null;
            $name = trim((string) ($item['nama_lengkap'] ?? ''));
            $nis = $item['nis'] ?? null;
            $nis = $nis === null ? null : trim((string) $nis);
            $status = $this->normalizeStatus($item['status'] ?? null);

            if ($name === '') {
                $report->skip($resource, 'siswa tanpa nama_lengkap', "id {$sourceId}");

                continue;
            }

            // NIS boleh kosong di pusat, tapi di sini ia kunci unik satu-satunya
            // yang dikenal petugas saat meminjam.
            if ($nis === null || $nis === '') {
                $report->skip($resource, 'siswa belum punya NIS di pusat', $name);

                continue;
            }

            $existing = ($sourceId ? ($bySource[$sourceId] ?? null) : null) ?? ($byNis[$nis] ?? null);

            $classId = $this->resolveClassId($item, $classBySource, $classByShape);

            if ($classId === null && $existing === null) {
                $report->skip(
                    $resource,
                    $status === 'aktif'
                        ? 'kelas aktif siswa belum ada di sini (rombel-nya gagal dipetakan, lihat laporan rombels)'
                        : "siswa berstatus `{$status}` tanpa kelas aktif dan belum pernah ada di sini",
                    "{$nis} — {$name}"
                );

                continue;
            }

            if ($existing === null) {
                $created = Student::create([
                    'source_id' => $sourceId,
                    'name' => $name,
                    'nis' => $nis,
                    'status' => $status,
                    'class_id' => $classId,
                ]);

                if ($sourceId) {
                    $bySource[$sourceId] = $created;
                    $seen[] = $sourceId;
                }

                $byNis[$nis] = $created;
                $report->count($resource, 'created');

                continue;
            }

            $existing->fill(array_filter([
                'source_id' => $sourceId,
                'name' => $name,
                'nis' => $nis,
                'status' => $status,
                // Kelas hanya ditimpa kalau rombel aktifnya berhasil dipetakan;
                // siswa yang lulus tidak lagi punya rombel aktif, dan kelas
                // terakhirnya masih dibutuhkan untuk membaca riwayat peminjaman.
                'class_id' => $classId,
            ], fn ($v) => $v !== null));

            if ($existing->isDirty()) {
                $existing->save();
                $report->count($resource, 'updated');
            }

            if ($sourceId) {
                $seen[] = $sourceId;
            }
        }

        $this->deleteAbsentStudents($payload, $seen, $report);
        $this->applyStudentTombstones($report);

        SyncState::remember($resource, $providerVersion ?? $this->maxUpdatedAt($payload->rows));
    }

    /**
     * Deteksi pergeseran kontrak sebelum menyentuh data.
     *
     * Preseden yang membuat pemeriksaan ini ada: kolom `nama` di pusat pernah
     * di-rename jadi `nama_lengkap`, dan consumer yang membaca `nama` tidak error
     * sama sekali — ia cuma menganggap SETIAP siswa tidak punya nama lalu
     * melewatinya, dan melaporkan "sinkronisasi berhasil".
     */
    private function assertStudentShape(PulledPayload $payload, string $resource): void
    {
        $first = $payload->rows[0] ?? null;

        if ($first === null) {
            return;
        }

        foreach (['id', 'nama_lengkap', 'nis', 'status'] as $field) {
            if (! array_key_exists($field, $first)) {
                throw SyncException::contractDrift(
                    $resource,
                    "field `{$field}` tidak ada pada record pertama (field yang tersedia: "
                    .implode(', ', array_keys($first)).')'
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  \Illuminate\Support\Collection<int|string, int>  $bySource
     * @param  \Illuminate\Support\Collection<string, int>  $byShape
     */
    private function resolveClassId(array $item, $bySource, $byShape): ?int
    {
        $rombel = $item['rombel_aktif_relation'] ?? null;

        if (! is_array($rombel)) {
            return null;
        }

        // Pencocokan lewat id rombel pusat, bukan lewat nama kelas: nama jurusan
        // di kedua aplikasi pernah berbeda ejaan ("Analis Kimia" vs "Kimia
        // Analisis") dan itu diam-diam melahirkan kelas kembar.
        if (isset($rombel['id']) && isset($bySource[(int) $rombel['id']])) {
            return (int) $bySource[(int) $rombel['id']];
        }

        $nomor = $rombel['tingkat'] ?? null;

        if (! is_numeric($nomor)) {
            return null;
        }

        // Tangani kelas gabungan yang sudah dipetakan ke tabel
        if (! is_array($rombel['kelas'] ?? null)) {
            $major = trim((string) ($rombel['nama_rombel'] ?? 'Gabungan'));
            $major = $major === '' ? 'Gabungan' : $major;

            return $byShape[$this->shapeKey(0, $major, (int) $nomor)] ?? null;
        }

        $tingkat = (string) ($rombel['kelas']['tingkat'] ?? '');
        $grade = self::GRADE_MAP[$tingkat] ?? null;
        $major = trim((string) ($rombel['kelas']['jurusan']['nama'] ?? ''));

        if ($grade === null || $major === '') {
            return null;
        }

        return $byShape[$this->shapeKey($grade, $major, (int) $nomor)] ?? null;
    }

    /**
     * @param  array<int, int>  $seen
     */
    private function deleteAbsentStudents(PulledPayload $payload, array $seen, SyncReport $report): void
    {
        $resource = self::SISWAS;

        // Tabel `students` tidak punya kolom yang bisa mewakili irisan apa pun,
        // jadi hanya boundary "seluruh tabel" yang bisa dijalankan di sini. Pada
        // tarikan delta boundary-nya selalu null — delta bukan enumerasi lengkap
        // dari irisan mana pun — sehingga jalur ini praktis hanya hidup di sync
        // pertama atau setelah --reset.
        $scope = $payload->coverage->deleteScope();

        if ($scope === null) {
            $report->note($resource, 'penghapusan dilewati: '.$payload->coverage->reason());

            return;
        }

        // Validasi kolom boundary ada di tabel lokal.
        foreach (array_keys($scope) as $column) {
            if (! \Illuminate\Support\Facades\Schema::hasColumn((new Student)->getTable(), $column)) {
                $report->note(
                    $resource,
                    "penghapusan dilewati: boundary dibatasi `{$column}`, "
                    .'sementara tabel lokal tidak menyimpan kolom itu sehingga '
                    .'irisannya tidak bisa dibedakan'
                );

                return;
            }
        }

        $candidates = Student::query()
            ->whereNotNull('source_id')
            ->whereNotIn('source_id', $seen ?: [0]);

        foreach ($scope as $column => $value) {
            $candidates->where($column, $value);
        }

        foreach ($candidates->withCount('transactions')->get() as $student) {
            $this->removeStudent($student, $report, 'tidak ada lagi di payload pusat');
        }

        $report->note($resource, 'siswa lokal tanpa source_id tidak ikut dinilai payload '
            .'(input manual / data seed, bukan berasal dari pusat)');
    }

    private function applyStudentTombstones(SyncReport $report): void
    {
        $resource = self::SISWAS;

        try {
            $rows = $this->client->fetchDeleted($resource, SyncState::watermarkFor($resource));
        } catch (SyncTransportException $e) {
            Log::warning('Gagal mengambil nisan siswa', ['reason' => $e->getMessage()]);

            return;
        }

        $ids = array_filter(array_column($rows, 'record_id'));

        if ($ids === []) {
            return;
        }

        $students = Student::whereIn('source_id', $ids)->withCount('transactions')->get();

        foreach ($students as $student) {
            $this->removeStudent($student, $report, 'dihapus di pusat');
        }
    }

    /**
     * Hapus kalau aman, tandai kalau tidak.
     *
     * `transactions.student_id` cascade on delete: menghapus siswa yang pernah
     * meminjam ikut menghapus seluruh transaksinya, dan riwayat itu tidak ada
     * duplikatnya di pusat. Untuk baris semacam itu status `dihapus` sudah cukup —
     * ia hilang dari daftar peminjaman tapi rekapnya tetap bisa dibaca.
     */
    private function removeStudent(Student $student, SyncReport $report, string $why): void
    {
        $resource = self::SISWAS;

        if (($student->transactions_count ?? $student->transactions()->count()) > 0) {
            if ($student->status !== 'dihapus') {
                $student->update(['status' => 'dihapus']);
            }

            $report->count($resource, 'retained');
            $report->note(
                $resource,
                "siswa `{$student->nis}` {$why} tapi masih punya riwayat peminjaman — "
                .'ditandai `dihapus`, barisnya dipertahankan'
            );

            return;
        }

        $student->delete();
        $report->count($resource, 'deleted');
    }

    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Samakan ejaan status aktif menjadi satu nilai kanonik.
     *
     * Di pusat, kolom `status` menyimpan dua ejaan untuk hal yang sama: `'1'`
     * (warisan, masih jadi default kolomnya) dan `'aktif'`. Global scope `active`
     * di sana memperlakukan keduanya identik, jadi consumer yang hanya mengenali
     * `'aktif'` akan salah menganggap siswa `'1'` sudah tidak aktif dan menyembunyikannya
     * dari daftar peminjam. Status lain (mis. `'2'` = dihapus di pusat) sengaja
     * disimpan apa adanya supaya tidak ada informasi yang hilang diam-diam.
     */
    private function normalizeStatus(mixed $status): string
    {
        $status = trim((string) ($status ?? ''));

        return in_array($status, ['1', 'aktif', ''], true) ? 'aktif' : $status;
    }

    private function shapeKey(int|string $grade, string $major, int|string $rombel): string
    {
        return strtolower(trim("{$grade}|{$major}|{$rombel}"));
    }

    /**
     * Cadangan penanda waktu kalau `/api/v1/version` tidak boleh diakses token.
     * Tetap jam pusat: diambil dari `updated_at` record yang barusan dikirimnya.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function maxUpdatedAt(array $items): ?string
    {
        $max = null;

        foreach ($items as $item) {
            $value = $item['updated_at'] ?? null;

            if (is_string($value) && ($max === null || $value > $max)) {
                $max = $value;
            }
        }

        return $max;
    }

    /**
     * Terjemahkan SyncTransportException dari paket ke SyncException consumer
     * yang pesannya sudah ditulis untuk dibaca operator.
     *
     * @throws SyncException
     * @return never
     */
    private function translateTransportException(SyncTransportException $e): never
    {
        $baseUrl = (string) config('sync.base_url');

        throw match (true) {
            $e->status === 401 => SyncException::unauthenticated(),
            $e->status === 403 => SyncException::forbidden('manifest'),
            $e->status === 404 => SyncException::resourceUnknown('manifest'),
            $e->status === 429 => SyncException::rateLimited(),
            $e->status === null => SyncException::unreachable($baseUrl, $e->getMessage()),
            default => SyncException::httpError('sync', $e->status, $e->getMessage()),
        };
    }
}
