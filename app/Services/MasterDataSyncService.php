<?php

namespace App\Services;

use App\Models\Classes;
use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MasterDataSyncService
{
    protected string $baseUrl;
    protected string $token;
    protected int $timeout = 30;

    public function __construct()
    {
        $this->baseUrl = rtrim(config('services.guru_siswa.url', 'http://127.0.0.1:8001'), '/');
        $this->token = config('services.guru_siswa.token');
    }

    public function syncAll(): array
    {
        if (empty($this->token)) {
            throw new \Exception('GURU_SISWA_API_TOKEN is not configured.');
        }

        return [
            'classes' => $this->syncClasses(),
            'students' => $this->syncStudents(),
        ];
    }

    public function syncClasses(): array
    {
        $page = 1;
        $totalUpserted = 0;
        
        do {
            $response = Http::withToken($this->token)
                ->timeout($this->timeout)
                ->get($this->baseUrl . '/api/sync/rombels', ['page' => $page]);

            if (!$response->successful()) {
                throw new \Exception('Failed to fetch rombels: ' . $response->body());
            }

            $data = $response->json();
            $items = $data['data'] ?? [];
            if (empty($items)) break;

            $upsertData = [];
            foreach ($items as $item) {
                $romanGrade = $item['kelas']['tingkat'] ?? '';
                $gradeMap = ['X' => 10, 'XI' => 11, 'XII' => 12, 'XIII' => 13];
                $grade = $gradeMap[$romanGrade] ?? 10;
                
                $major = $item['kelas']['jurusan']['nama'] ?? 'Unknown';
                $rombelNum = $item['tingkat'] ?? 1;

                $upsertData[] = [
                    'grade' => $grade,
                    'major' => trim($major),
                    'rombel' => (int) $rombelNum,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            if (!empty($upsertData)) {
                Classes::upsert($upsertData, ['grade', 'major', 'rombel'], ['updated_at']);
                $totalUpserted += count($upsertData);
            }

            $page++;
            $lastPage = $data['last_page'] ?? 1;
        } while ($page <= $lastPage);

        return ['status' => 'success', 'synced' => $totalUpserted];
    }

    public function syncStudents(): array
    {
        // Load all local classes for quick lookup
        $localClasses = Classes::all()->mapWithKeys(function ($c) {
            return [$c->full_name => $c->id];
        })->toArray();

        $page = 1;
        $totalUpserted = 0;
        $lastSyncTime = Cache::get('last_sync_siswa');
        
        $currentSyncStart = now()->toIso8601String();

        do {
            $query = ['page' => $page];
            if ($lastSyncTime) {
                $query['updated_since'] = $lastSyncTime;
            }

            $response = Http::withToken($this->token)
                ->timeout($this->timeout)
                ->get($this->baseUrl . '/api/sync/siswas', $query);

            if (!$response->successful()) {
                throw new \Exception('Failed to fetch siswas: ' . $response->body());
            }

            $data = $response->json();
            $items = $data['data'] ?? [];
            if (empty($items)) break;

            $upsertData = [];
            foreach ($items as $item) {
                $nis = $item['nis'] ?? null;
                $name = $item['nama'] ?? null;
                
                if (!$nis || !$name) continue;

                // Find active rombel from payload
                $rel = $item['rombel_aktif_relation'] ?? null;
                $activeClassId = null;

                if ($rel) {
                    $romanGrade = $rel['kelas']['tingkat'] ?? '';
                    $gradeMap = ['X' => 10, 'XI' => 11, 'XII' => 12, 'XIII' => 13];
                    $grade = $gradeMap[$romanGrade] ?? 10;
                    $major = $rel['kelas']['jurusan']['nama'] ?? '';
                    $rombelNum = $rel['tingkat'] ?? 1;

                    $kelasName = "{$grade} {$major} {$rombelNum}";

                    if (isset($localClasses[$kelasName])) {
                        $activeClassId = $localClasses[$kelasName];
                    }
                }

                // If no active class found locally, we skip the student because class_id is required
                if (!$activeClassId) continue;

                $upsertData[] = [
                    'nis' => (string) $nis,
                    'name' => $name,
                    'class_id' => $activeClassId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            if (!empty($upsertData)) {
                Student::upsert($upsertData, ['nis'], ['name', 'class_id', 'updated_at']);
                $totalUpserted += count($upsertData);
            }

            $page++;
            $lastPage = $data['last_page'] ?? 1;
        } while ($page <= $lastPage);

        // Update cache so next time we only fetch differential data
        Cache::put('last_sync_siswa', $currentSyncStart);

        return ['status' => 'success', 'synced' => $totalUpserted];
    }
}
