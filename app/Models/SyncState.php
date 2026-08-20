<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Penanda waktu tarikan terakhir yang sukses penuh, per resource pusat.
 *
 * `watermark` selalu diisi jam PUSAT, tidak pernah `now()` lokal. Kalau jam mesin
 * ini lebih cepat beberapa detik dari pusat, `updated_since` yang lahir dari jam
 * lokal akan melompati record yang berubah di sela itu — dan karena tarikan
 * berikutnya bergerak maju lagi, record itu tidak pernah terbawa sampai ada yang
 * menyentuhnya lagi di pusat.
 *
 * Ada dua jenis kunci di tabel ini, dan sumbernya SENGAJA berbeda:
 *
 *   - Kunci resource (`rombels`, `siswas`) diisi dari `max(updated_at)` record
 *     yang benar-benar diterima resource itu, dikurangi margin tumpang-tindih.
 *   - Kunci `provider` diisi dari `version` GET /api/v1/version.
 *
 * Jangan menukar keduanya. `version` adalah maksimum lintas SELURUH master data,
 * jadi memakainya sebagai penanda per-resource membuat satu perubahan guru
 * memajukan penanda siswa melewati perubahan siswa yang belum sempat terbawa.
 * Ia hanya sah untuk menjawab "apakah ada yang berubah di pusat sama sekali".
 */
class SyncState extends Model
{
    protected $fillable = ['resource', 'watermark', 'last_synced_at'];

    protected $casts = ['last_synced_at' => 'datetime'];

    public static function watermarkFor(string $resource): ?string
    {
        return static::where('resource', $resource)->value('watermark');
    }

    /**
     * Simpan penanda baru. Watermark null tidak menimpa yang lama: tarikan yang
     * sukses tanpa sempat membaca versi pusat lebih baik mengulang sedikit data
     * ketimbang memajukan penanda ke nilai yang tidak diketahui asalnya.
     */
    public static function remember(string $resource, ?string $watermark): void
    {
        $state = static::firstOrNew(['resource' => $resource]);

        if ($watermark !== null) {
            $state->watermark = $watermark;
        }

        $state->last_synced_at = now();
        $state->save();
    }

    public static function forget(string $resource): void
    {
        static::where('resource', $resource)->delete();
    }
}
