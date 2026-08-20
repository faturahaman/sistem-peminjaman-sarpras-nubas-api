<?php

namespace App\Support\Sync;

/**
 * Laporan terstruktur satu kali sinkronisasi.
 *
 * Ada karena versi sebelumnya hanya mengembalikan `['synced' => N]`: record yang
 * gagal dipetakan di-`continue` diam-diam, sehingga "berhasil, 0 siswa diproses"
 * tampak persis sama dengan "berhasil, memang tidak ada yang berubah". Setiap
 * record yang tidak ikut masuk sekarang wajib meninggalkan alasannya di sini.
 */
final class SyncReport
{
    /** @var array<string, array<string, mixed>> */
    private array $resources = [];

    /** @var array<int, string> */
    private array $notes = [];

    private bool $skipped = false;

    public function resource(string $name): self
    {
        $this->resources[$name] ??= [
            'created' => 0,
            'updated' => 0,
            'deleted' => 0,
            'retained' => 0,
            'skipped' => 0,
            'reasons' => [],
            'notes' => [],
        ];

        return $this;
    }

    public function count(string $resource, string $metric, int $by = 1): self
    {
        $this->resource($resource);
        $this->resources[$resource][$metric] += $by;

        return $this;
    }

    /**
     * Catat satu record yang tidak ikut tersimpan beserta alasannya.
     * Alasan diagregasi supaya 300 siswa yang gagal karena hal yang sama tidak
     * menghasilkan 300 baris laporan yang tak terbaca.
     */
    public function skip(string $resource, string $reason, ?string $sample = null): self
    {
        $this->count($resource, 'skipped');

        $bucket = &$this->resources[$resource]['reasons'][$reason];
        $bucket ??= ['count' => 0, 'samples' => []];
        $bucket['count']++;

        if ($sample !== null && count($bucket['samples']) < 5) {
            $bucket['samples'][] = $sample;
        }

        return $this;
    }

    /** Catatan tingkat resource — mis. alasan penghapusan tidak dijalankan. */
    public function note(string $resource, string $note): self
    {
        $this->resource($resource);

        if (! in_array($note, $this->resources[$resource]['notes'], true)) {
            $this->resources[$resource]['notes'][] = $note;
        }

        return $this;
    }

    /** Catatan tingkat sinkronisasi — mis. gerbang versi tidak tersedia. */
    public function globalNote(string $note): self
    {
        if (! in_array($note, $this->notes, true)) {
            $this->notes[] = $note;
        }

        return $this;
    }

    /** Tandai bahwa tarikan memang sengaja dilewati karena pusat belum berubah. */
    public function markSkipped(string $reason): self
    {
        $this->skipped = true;

        return $this->globalNote($reason);
    }

    public function wasSkipped(): bool
    {
        return $this->skipped;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'skipped' => $this->skipped,
            'notes' => $this->notes,
            'resources' => $this->resources,
            'summary' => $this->summary(),
        ];
    }

    /** @return array<string, int> */
    public function summary(): array
    {
        $totals = ['created' => 0, 'updated' => 0, 'deleted' => 0, 'retained' => 0, 'skipped' => 0];

        foreach ($this->resources as $stats) {
            foreach ($totals as $metric => $_) {
                $totals[$metric] += $stats[$metric];
            }
        }

        return $totals;
    }
}
