<?php

namespace App\Support\Sync;

use RuntimeException;

/**
 * Kegagalan sinkronisasi yang pesannya memang untuk dibaca operator.
 *
 * Tiap konstruktor statis menjawab "apa yang harus saya lakukan sekarang",
 * bukan sekadar melaporkan kode HTTP. Sebagian besar kegagalan sync di
 * ekosistem ini berujung pada satu tindakan yang sama — terbitkan ulang token
 * dari menu Klien API (Integrasi) — dan itu jauh lebih cepat ketemu kalau
 * pesannya menyebutkannya langsung.
 */
class SyncException extends RuntimeException
{
    public static function tokenMissing(): self
    {
        return new self(
            'GURU_SISWA_API_TOKEN belum diisi. Terbitkan token di aplikasi '
            .'Manajemen Guru & Siswa lewat menu "Klien API (Integrasi)" (role teknisi) '
            .'atau `php artisan sync:client:create api-inventaris '
            .'--scopes=rombels:read,siswas:read,version:read`.'
        );
    }

    public static function unauthenticated(): self
    {
        return new self(
            'Ditolak 401 oleh aplikasi pusat: token tidak dikenali atau klien API-nya '
            .'sudah dinonaktifkan. Token menempel pada satu Klien API — kalau klien itu '
            .'di-generate ulang, dihapus, atau database pusat direset, token lama mati '
            .'permanen. Terbitkan token baru dan pasang ke GURU_SISWA_API_TOKEN.'
        );
    }

    public static function forbidden(string $resource): self
    {
        return new self(
            "Ditolak 403 untuk resource `{$resource}`: token yang dipakai tidak membawa "
            ."scope `{$resource}:read`. Edit scope klien API-nya di aplikasi pusat "
            .'(ingat: mengubah scope menerbitkan ulang token, jadi .env di sini wajib '
            .'ikut diperbarui).'
        );
    }

    public static function rateLimited(): self
    {
        return new self(
            'Ditolak 429: batas 60 request/menit per klien API terlampaui. '
            .'Tunggu satu menit lalu ulangi.'
        );
    }

    public static function resourceUnknown(string $resource): self
    {
        return new self(
            "Aplikasi pusat tidak mengenal resource `{$resource}` (404). Registry "
            .'`config/sync_resources.php` di sana kemungkinan berubah — cek '
            .'GET /api/v1/manifest untuk daftar resource yang berlaku sekarang.'
        );
    }

    public static function unreachable(string $url, string $detail): self
    {
        return new self(
            "Aplikasi pusat tidak bisa dihubungi di {$url} ({$detail}). Pastikan ia "
            .'berjalan — secara default `php artisan serve --port=8001` — dan '
            .'GURU_SISWA_API_URL menunjuk ke alamat yang benar.'
        );
    }

    public static function httpError(string $path, int $status, string $body): self
    {
        return new self(
            "Aplikasi pusat membalas HTTP {$status} untuk {$path}: "
            .mb_strimwidth(trim($body), 0, 300, '…')
        );
    }

    public static function malformed(string $path): self
    {
        return new self(
            "Respons {$path} bukan JSON yang bisa dibaca. Biasanya ini berarti "
            .'permintaan mendarat di halaman HTML (URL salah, atau aplikasi pusat '
            .'sedang menampilkan error page), bukan di API-nya.'
        );
    }

    public static function contractVersionMismatch(int $remote, int $local): self
    {
        return new self(
            "Kontrak sinkronisasi di pusat sudah versi {$remote}, sementara aplikasi ini "
            ."dibangun untuk versi {$local}. Bentuk blok `meta` — termasuk arti "
            .'`delete_boundary` — bisa sudah bergeser, dan salah membacanya berisiko '
            .'menghapus data lokal. Perbarui App\\Support\\Sync lebih dulu, lalu naikkan '
            .'`contract_version` di config/sync.php.'
        );
    }

    public static function alreadyRunning(): self
    {
        return new self(
            'Sinkronisasi lain sedang berjalan. Tarikan penuh bisa memakan beberapa '
            .'menit; tunggu sampai selesai lalu ulangi. Menjalankan dua sekaligus '
            .'berarti dua diff-delete bekerja di atas data yang sama.'
        );
    }

    public static function contractDrift(string $resource, string $detail): self
    {
        return new self(
            "Payload `{$resource}` tidak sesuai kontrak yang dipahami aplikasi ini: {$detail}. "
            .'Sinkronisasi dihentikan sebelum menyentuh data lokal.'
        );
    }
}
