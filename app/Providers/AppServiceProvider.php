<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Sekolah\MasterSync\MasterSyncClient;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Konstruktornya menerima skalar, jadi container tidak bisa
        // menyusunnya sendiri. Semua parameternya berasal dari config/sync.php.
        $this->app->bind(MasterSyncClient::class, fn () => new MasterSyncClient(
            baseUrl: (string) config('sync.base_url'),
            token: (string) config('sync.token'),
            timeout: (int) config('sync.timeout', 30),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->batasLajuLogin();
    }

    /**
     * Batas laju khusus endpoint login.
     *
     * HARUS limiter BERNAMA, bukan `throttle:5,1` literal — dan alasannya
     * sudah sempat menggigit. ThrottleRequests menurunkan kunci embernya dari
     * tanda tangan permintaan (domain + IP) TANPA memasukkan angka batasnya,
     * jadi `throttle:5,1` di route dan `throttle:60,1` di grup api berbagi
     * ember yang sama persis: setiap permintaan login menaikkan hitungan DUA
     * kali, dan percobaan ketiga sudah dijawab 429.
     *
     * Limiter bernama mendapat kunci sendiri (nama limiter ikut di-hash), jadi
     * kedua batas berjalan sendiri-sendiri seperti yang dimaksud.
     */
    private function batasLajuLogin(): void
    {
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));
    }
}
