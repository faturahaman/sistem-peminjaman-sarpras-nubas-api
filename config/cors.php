<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing (CORS)
|--------------------------------------------------------------------------
|
| Frontend (Vite) dan backend (Laravel) berjalan di origin yang berbeda, jadi
| daftar di bawah ini menentukan front-end mana yang boleh memanggil API ini.
|
| Nilainya WAJIB ikut berubah saat aplikasi dipasang di luar mesin pengembang.
| Aplikasi ini dipakai di dalam jaringan sekolah, bukan di internet, sehingga
| origin sebenarnya biasanya berupa alamat LAN — misalnya
| `http://192.168.1.10:5173` atau `http://sarpras.local`. Sebelumnya nilai ini
| dipatok mati ke `http://localhost:5173`, yang artinya begitu dipasang di
| server sekolah setiap permintaan dari browser petugas langsung diblokir
| browser-nya sendiri, dengan pesan yang tidak menyebut file ini sama sekali.
|
| Isi lewat CORS_ALLOWED_ORIGINS di .env, dipisah koma kalau lebih dari satu:
|
|   CORS_ALLOWED_ORIGINS=http://192.168.1.10:5173,http://sarpras.local
|
| Jangan diisi `*`. Bukan karena aplikasi ini terekspos internet — ia tidak —
| melainkan karena `*` menghapus satu-satunya batas yang tersisa di jaringan
| yang dipakai bersama seluruh warga sekolah.
*/

$origins = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:5173'))
)));

return [

    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => $origins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    // Token dikirim lewat header Authorization, bukan cookie — jadi kredensial
    // lintas-origin tidak perlu diizinkan.
    'supports_credentials' => false,

];
