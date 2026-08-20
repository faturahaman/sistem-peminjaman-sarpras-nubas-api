<?php

namespace App\Console\Commands;

use App\Models\SyncState;
use App\Services\MasterDataSyncService;
use App\Support\Sync\SyncException;
use App\Support\Sync\SyncReport;
use Illuminate\Console\Command;
use Sekolah\MasterSync\Exceptions\SyncTransportException;

class SyncMasterData extends Command
{
    protected $signature = 'sync:master-data
                            {--reset : Buang penanda waktu sinkronisasi sehingga seluruh data ditarik ulang}
                            {--force : Tarik walaupun aplikasi pusat melaporkan tidak ada perubahan}';

    protected $description = 'Tarik data Kelas (Rombel) dan Siswa dari aplikasi Manajemen Guru & Siswa';

    public function handle(MasterDataSyncService $syncService): int
    {
        if ($this->option('reset')) {
            $this->warn('--reset: penanda waktu dibuang, seluruh data akan ditarik ulang.');

            foreach ([MasterDataSyncService::ROMBELS, MasterDataSyncService::SISWAS, 'provider'] as $resource) {
                SyncState::forget($resource);
            }
        }

        $this->info('Menarik master data dari aplikasi pusat...');

        try {
            $report = $syncService->syncAll(force: (bool) $this->option('force'));
        } catch (SyncException $e) {
            // Pesannya sudah menyebutkan tindakan yang perlu diambil.
            $this->newLine();
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->render($report);

        return self::SUCCESS;
    }

    private function render(SyncReport $report): void
    {
        $data = $report->toArray();

        $this->newLine();

        foreach ($data['notes'] as $note) {
            $this->line("  <fg=gray>•</> {$note}");
        }

        if ($data['skipped']) {
            return;
        }

        $rows = [];

        foreach ($data['resources'] as $resource => $stats) {
            $rows[] = [
                $resource,
                $stats['created'],
                $stats['updated'],
                $stats['deleted'],
                $stats['retained'],
                $stats['skipped'],
            ];
        }

        $this->table(['Resource', 'Baru', 'Diperbarui', 'Dihapus', 'Dipertahankan', 'Dilewati'], $rows);

        // Bagian yang dilewati justru yang paling perlu dibaca: itulah data yang
        // TIDAK masuk. Tanpa alasannya, "sinkronisasi berhasil" bisa berarti nol
        // record tersimpan — persis yang terjadi saat kolom `nama` di pusat
        // di-rename dan consumer ini diam-diam melewati seluruh siswa.
        foreach ($data['resources'] as $resource => $stats) {
            foreach ($stats['notes'] as $note) {
                $this->line("  <fg=gray>[{$resource}] {$note}</>");
            }

            foreach ($stats['reasons'] as $reason => $detail) {
                $this->warn("  [{$resource}] {$detail['count']}x {$reason}");

                foreach ($detail['samples'] as $sample) {
                    $this->line("      <fg=gray>- {$sample}</>");
                }
            }
        }
    }
}
