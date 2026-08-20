<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Penanda waktu tarikan terakhir yang sukses penuh, per resource pusat.
 *
 * `watermark` selalu diisi jam PUSAT (nilai `version` dari GET /api/v1/version),
 * tidak pernah `now()` lokal. Kalau jam mesin ini lebih cepat beberapa detik dari
 * pusat, `updated_since` yang lahir dari jam lokal akan melompati record yang
 * berubah di sela itu — dan karena tarikan berikutnya bergerak maju lagi, record
 * itu tidak pernah terbawa sampai ada yang menyentuhnya lagi di pusat.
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
