<?php

return [
    // Kosong: model tidak dipanggil.
    'kunci' => env('ANTHROPIC_API_KEY'),
    'alamat' => 'https://api.anthropic.com',
    'model' => 'claude-haiku-5-5',
    'effort' => 'low',
    // Thinking ikut dihitung dalam batas ini.
    'maks_token' => 2000,
    // Usul rencana memuat sampai 7 butir ditambah thinking.
    'maks_token_rencana' => 4000,
    'batas_waktu' => 60,
    // 0: satu pesanan biaya = satu permintaan, dan sebab gagalnya tidak tercampur antar percobaan.
    'percobaan_ulang' => 0,

    // USD per 1 juta token (= mikro USD per token). Haiku 5.5: tarif prompt sampai 100 ribu token.
    'harga' => [
        'claude-haiku-5-5' => ['masuk' => 0.10, 'keluar' => 0.50, 'cache_tulis' => 0.125, 'cache_baca' => 0.01],
        'claude-sonnet-5-6' => ['masuk' => 2.00, 'keluar' => 10.00, 'cache_tulis' => 2.50, 'cache_baca' => 0.10],
    ],

    // Per bulan UTC, dalam mikro USD.
    'batas_global' => 20_000_000,
    'batas_pengguna' => 2_000_000,

    'chat' => [
        // Jumlah pesan per pengguna menurut zona waktunya.
        'kuota_harian' => 30,
        'kuota_bulanan' => 200,
        'putaran_alat' => 5,
        // Per putaran: panggilan selebihnya dijawab galat, hasil selebihnya tidak diteruskan.
        'alat_per_putaran' => 4,
        'byte_hasil_per_putaran' => 6000,
        'riwayat' => 10,
    ],
];
