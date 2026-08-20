<?php

/*
|--------------------------------------------------------------------------
| Konsumen Sinkronisasi Master Data
|--------------------------------------------------------------------------
|
| api-inventaris adalah CONSUMER dari `manajemen-guru-siswa`. Kontraknya
| dijelaskan di manajemen-guru-nilai-docs/docs/api-sync.md; berkas ini adalah
| satu-satunya tempat parameter sambungannya dideklarasikan.
|
| Yang WAJIB dipahami sebelum menyentuh berkas ini:
|
|   - Endpoint kanonik adalah `/api/v1/...`. Alias tanpa versi (`/api/...`)
|     masih hidup demi klien lama, tapi integrasi baru tidak boleh memakainya.
|   - Token adalah token Sanctum per-klien yang membawa scope `{resource}:read`.
|     Ia diterbitkan dari sisi provider (menu "Klien API (Integrasi)" atau
|     `php artisan sync:client:create`), bukan dikarang di sini.
|   - Hak menghapus record lokal TIDAK ditentukan oleh absennya sebuah record
|     di payload, melainkan oleh `meta.delete_boundary`. Logika ini ditangani
|     oleh Sekolah\MasterSync\PayloadCoverage dari paket sekolah/master-sync-client.
|
*/

return [

    'base_url' => env('GURU_SISWA_API_URL', 'http://127.0.0.1:8001'),

    'token' => env('GURU_SISWA_API_TOKEN'),

    'timeout' => (int) env('GURU_SISWA_API_TIMEOUT', 30),

    /*
     * Provider mengklem per_page maksimum 200. Meminta lebih tidak error,
     * hanya diturunkan diam-diam — jadi angka ini sengaja disamakan dengan
     * batas atasnya supaya jumlah request seminimal mungkin.
     * Dikirim sebagai query param ke MasterSyncClient::fetchAll().
     */
    'per_page' => 200,

    /*
     * Dinaikkan provider setiap bentuk blok `meta` berubah (lihat
     * ManifestController::CONTRACT_VERSION). Kalau angka di manifest melampaui
     * yang kita pahami, pembacaan `delete_boundary` bisa saja sudah bergeser
     * artinya — dan salah baca kontrak itu berujung penghapusan data lokal.
     * Karena itu defaultnya berhenti, bukan lanjut sambil berharap.
     */
    'contract_version' => 1,

    'strict_contract_version' => (bool) env('SYNC_STRICT_CONTRACT_VERSION', true),

    /*
     * Resource di provider yang dipetakan ke tabel lokal.
     * Kunci = nama resource di registry provider (juga nama scope-nya).
     */
    'resources' => [
        'rombels' => 'classes',
        'siswas' => 'students',
    ],

];
