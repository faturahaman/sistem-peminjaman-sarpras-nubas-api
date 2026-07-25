<?php

namespace App\Http\Controllers;

use App\Services\MasterDataSyncService;
use Illuminate\Http\Request;

class SyncController extends Controller
{
    public function sync(MasterDataSyncService $syncService)
    {
        // Increase time limit for this specific request if it takes a while
        set_time_limit(300);

        try {
            $result = $syncService->syncAll();
            
            return response()->json([
                'status' => 'success',
                'message' => 'Sinkronisasi berhasil',
                'data' => $result,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal melakukan sinkronisasi: ' . $e->getMessage()
            ], 500);
        }
    }
}
