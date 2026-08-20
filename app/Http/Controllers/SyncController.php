<?php

namespace App\Http\Controllers;

use App\Services\MasterDataSyncService;
use App\Support\Sync\SyncException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Sekolah\MasterSync\Exceptions\SyncTransportException;

class SyncController extends Controller
{
    public function sync(Request $request, MasterDataSyncService $syncService)
    {
        // Tarikan penuh (384 siswa, halaman 200) memang melewati batas eksekusi
        // default kalau aplikasi pusat sedang lambat.
        set_time_limit(300);

        try {
            $report = $syncService->syncAll(force: $request->boolean('force'));

            return response()->json([
                'status' => 'success',
                'message' => $report->wasSkipped()
                    ? 'Data di aplikasi pusat belum berubah — tidak ada yang perlu ditarik.'
                    : 'Sinkronisasi selesai.',
                'data' => $report->toArray(),
            ]);
        } catch (SyncException $e) {
            // Kegagalan yang pesannya memang sudah untuk dibaca operator:
            // token dicabut, scope kurang, pusat mati, kontraknya bergeser.
            Log::warning('Sinkronisasi master data gagal', ['reason' => $e->getMessage()]);

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        } catch (SyncTransportException $e) {
            // Kegagalan transport dari paket yang tidak sempat diterjemahkan
            // menjadi SyncException (mis. saat fetchDeleted gagal di luar try).
            Log::warning('Sinkronisasi master data gagal (transport)', ['reason' => $e->getMessage()]);

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal terhubung ke aplikasi pusat: '.$e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Sinkronisasi master data gagal tak terduga', [
                'exception' => $e,
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal melakukan sinkronisasi: '.$e->getMessage(),
            ], 500);
        }
    }
}
