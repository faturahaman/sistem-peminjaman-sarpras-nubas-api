<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // CORS harus jalan di global stack — sebelum routing apapun
        $middleware->prepend(HandleCors::class);

        /*
         * Batas laju untuk SELURUH route api.
         *
         * Sejak Laravel 11 kerangka aplikasi tidak lagi memasang throttle di
         * grup `api` secara otomatis, dan berkas ini tidak pernah memasangnya
         * kembali. Akibatnya setiap endpoint di routes/api.php berjalan tanpa
         * batas apa pun — termasuk `POST /login`, yang berarti tebakan kata
         * sandi bisa dijalankan secepat jaringannya sanggup, tanpa jeda dan
         * tanpa meninggalkan apa pun yang membedakannya dari lalu lintas biasa.
         *
         * Angkanya ditulis literal, bukan lewat RateLimiter bernama: aplikasi
         * ini tidak punya pembedaan per-klien, jadi limiter bernama hanya
         * menambah satu lapisan tak langsung tanpa menambah kemampuan.
         */
        $middleware->throttleApi('60,1');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (\Illuminate\Database\Eloquent\ModelNotFoundException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Resource tidak ditemukan'], 404);
            }
        });
    })->create();
