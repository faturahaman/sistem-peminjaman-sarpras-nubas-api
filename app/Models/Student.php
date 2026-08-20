<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Student extends Model
{
    use HasFactory;

    protected $fillable = ['source_id', 'name', 'nis', 'status', 'class_id'];

    protected $casts = ['source_id' => 'integer'];

    /**
     * Status siswa menurut aplikasi pusat, dengan `aktif` sebagai satu-satunya
     * ejaan aktif di sini (pusat memakai dua: `'1'` warisan dan `'aktif'` —
     * penyeragamannya dilakukan MasterDataSyncService::normalizeStatus()).
     * Nilai lain berasal apa adanya dari pusat, ditambah `dihapus` untuk siswa
     * yang hilang di sana tapi barisnya dipertahankan di sini karena masih
     * digantungi riwayat peminjaman.
     *
     * Hanya siswa aktif yang boleh muncul sebagai calon peminjam — pusat sengaja
     * tetap mengirim siswa non-aktif justru supaya consumer bisa menyaringnya.
     */
    public function scopeActive($query)
    {
        return $query->where('status', 'aktif');
    }

    public function class(): BelongsTo
    {
        return $this->belongsTo(Classes::class, 'class_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }
}
