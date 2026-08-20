<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Penanda waktu sinkronisasi per resource.
     *
     * Sebelumnya penanda ini disimpan di Cache (`last_sync_siswa`). Dua alasan
     * ia pindah ke tabel: `php artisan cache:clear` — perintah rutin yang tidak
     * ada hubungannya dengan sinkronisasi — diam-diam memicu full sync
     * berikutnya, dan isinya tidak bisa diperiksa saat menelusuri masalah
     * "kenapa siswa ini tidak ikut terbarui".
     */
    public function up(): void
    {
        Schema::create('sync_states', function (Blueprint $table) {
            $table->id();

            // Nama resource di registry pusat ('siswas', 'rombels'), atau
            // 'provider' untuk versi global lintas seluruh master data.
            $table->string('resource')->unique();

            // JAM PUSAT, bukan jam mesin ini: nilai `version` dari
            // GET /api/v1/version pada tarikan terakhir yang sukses penuh.
            // Dipakai apa adanya sebagai `updated_since` berikutnya.
            $table->string('watermark')->nullable();

            $table->timestamp('last_synced_at')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_states');
    }
};
