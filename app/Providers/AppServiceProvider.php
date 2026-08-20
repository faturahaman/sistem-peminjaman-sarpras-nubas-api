<?php

namespace App\Providers;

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
        //
    }
}
