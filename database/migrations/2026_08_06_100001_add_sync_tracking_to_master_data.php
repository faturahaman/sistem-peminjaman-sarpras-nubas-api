<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dua kolom yang membuat kontrak sinkronisasi bisa dijalankan sepenuhnya.
     *
     * `source_id` — id record di aplikasi pusat.
     *   Tanpa ini, nisan (`/sync/{resource}/deleted`) tidak bisa dipakai: ia
     *   menyebut record lewat id pusat, sementara di sini record dikenali lewat
     *   NIS dan kombinasi grade+major+rombel. Ia juga membuat pemetaan siswa ke
     *   kelas berhenti bergantung pada pencocokan nama jurusan — "Analis Kimia"
     *   di sini vs "Kimia Analisis" di pusat sudah pernah melahirkan dua baris
     *   kelas untuk rombongan yang sama.
     *
     * `status` pada siswa — status di pusat (aktif / inaktif / lulus / dihapus).
     *   Pusat SENGAJA tetap mengirim siswa non-aktif supaya consumer sadar
     *   perubahan statusnya. Tanpa kolom ini, satu-satunya cara menindaklanjuti
     *   adalah menghapus barisnya — dan baris siswa di sini digantungi riwayat
     *   peminjaman lewat foreign key cascade.
     */
    public function up(): void
    {
        Schema::table('classes', function (Blueprint $table) {
            $table->unsignedBigInteger('source_id')->nullable()->unique()->after('id');
        });

        Schema::table('students', function (Blueprint $table) {
            $table->unsignedBigInteger('source_id')->nullable()->unique()->after('id');

            // Baris yang sudah ada lahir dari input manual/seeder, bukan dari
            // pusat — memperlakukannya sebagai aktif adalah keadaan sebelumnya.
            $table->string('status')->default('aktif')->index()->after('nis');
        });
    }

    public function down(): void
    {
        Schema::table('classes', function (Blueprint $table) {
            $table->dropUnique(['source_id']);
            $table->dropColumn('source_id');
        });

        Schema::table('students', function (Blueprint $table) {
            $table->dropUnique(['source_id']);
            $table->dropIndex(['status']);
            $table->dropColumn(['source_id', 'status']);
        });
    }
};
