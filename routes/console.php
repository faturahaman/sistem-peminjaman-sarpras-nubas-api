<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Sinkronisasi master data
|--------------------------------------------------------------------------
|
| Dua jadwal dengan tugas yang berbeda, dan keduanya diperlukan.
|
| 1. Tarikan berkala (delta). Murah: `syncAll()` memprobe GET /api/v1/version
|    lebih dulu dan langsung berhenti kalau pusat belum berubah, jadi jam yang
|    sepi tidak memakan kuota 60 req/menit sama sekali.
|
| 2. Tarikan penuh mingguan sebagai JARING PENGAMAN. Nisan penghapusan hanya
|    tercatat untuk penghapusan per-record lewat aplikasi pusat; penghapusan
|    massal langsung di database tidak menyalakan event Eloquent sehingga tidak
|    meninggalkan jejak apa pun. Tanpa full pull berkala, penghapusan semacam itu
|    tidak pernah sampai ke sini. `--reset` membuang penanda waktu sehingga
|    `updated_since` tidak dikirim dan payload kembali menjadi enumerasi penuh —
|    satu-satunya bentuk yang boleh dipakai diff-delete.
|
| `withoutOverlapping()` adalah pagar kedua di atas Cache::lock di dalam service:
| yang ini mencegah proses kedua bahkan lahir, yang di sana mencegah dua jalan
| masuk mana pun (cron, artisan manual, POST /api/sync) bertabrakan.
*/

Schedule::command('sync:master-data')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('sync:master-data --reset')
    ->weeklyOn(0, '02:00')
    ->withoutOverlapping()
    ->runInBackground();
