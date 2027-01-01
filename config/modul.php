<?php

/*
 * Sakelar modul. Harus diubah bersama frontend/src/modules.ts.
 * Akun dan kanal wajib, jadi tidak punya sakelar. Episode butuh rencana: rencana mati = episode mati.
 * Mematikan modul hanya menutup rute dan pekerjaan terjadwalnya; data tetap ada.
 */
return [
    'dashboard' => true,
    'laporan' => true,
    'tanya' => true,
    'rencana' => true,
    'episode' => true,
];
