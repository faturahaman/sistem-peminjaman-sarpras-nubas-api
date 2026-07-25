<?php

namespace App\Console\Commands;

use App\Services\MasterDataSyncService;
use Illuminate\Console\Command;

class SyncMasterData extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'sync:master-data {--reset : Reset timestamp sinkronisasi siswa (Full Sync)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sinkronisasi data Kelas (Rombel) dan Siswa dari aplikasi Manajemen Guru & Siswa';

    /**
     * Execute the console command.
     */
    public function handle(MasterDataSyncService $syncService)
    {
        $this->info('Memulai sinkronisasi Master Data...');

        if ($this->option('reset')) {
            $this->warn('Opsi --reset diaktifkan. Timestamp Differential Sync akan dihapus.');
            \Illuminate\Support\Facades\Cache::forget('last_sync_siswa');
        }

        try {
            $this->info('1. Menyinkronkan data Kelas (Rombel)...');
            $rombelResult = $syncService->syncClasses();
            $this->info("Berhasil! {$rombelResult['synced']} kelas diproses.");

            $this->info('2. Menyinkronkan data Siswa...');
            $siswaResult = $syncService->syncStudents();
            $this->info("Berhasil! {$siswaResult['synced']} siswa diproses.");

            $this->info('Sinkronisasi Master Data selesai seluruhnya.');
        } catch (\Exception $e) {
            $this->error('Sinkronisasi Gagal: ' . $e->getMessage());
            return 1;
        }

        return 0;
    }
}
