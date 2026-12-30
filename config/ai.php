<?php

return [
    // Kosong: model tidak dipanggil.
    'kunci' => env('ANTHROPIC_API_KEY'),
    'alamat' => 'https://api.anthropic.com',
    'model' => 'claude-haiku-5-5',
    'effort' => 'low',
    // Thinking ikut dihitung dalam batas ini.
    'maks_token' => 2000,
    'batas_waktu' => 60,
    // 0: satu pesanan biaya = satu permintaan, dan sebab gagalnya tidak tercampur antar percobaan.
    'percobaan_ulang' => 0,

    // USD per 1 juta token (= mikro USD per token), Haiku 5.5 untuk prompt sampai 100 ribu token.
    'harga' => [
        'masuk' => 0.10,
        'keluar' => 0.50,
        'cache_tulis' => 0.125,
        'cache_baca' => 0.01,
    ],

    // Per bulan UTC, dalam mikro USD.
    'batas_global' => 20_000_000,
    'batas_pengguna' => 2_000_000,
];
