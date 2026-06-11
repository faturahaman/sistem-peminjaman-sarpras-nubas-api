<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Adds a `name` column to the units table.
     * Default format: {nama_barang}({nomor_urut})
     * Example: Proyektor(1), Proyektor(2), ...
     */
    public function up(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->string('name')->nullable()->after('item_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->dropColumn('name');
        });
    }
};
