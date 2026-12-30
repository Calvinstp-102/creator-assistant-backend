<?php

use Illuminate\Support\Facades\Schedule;

// Di laptop, Task Scheduler menjalankan "rawat" yang mencakup semua ini.
Schedule::command('kanal:hapus-kedaluwarsa')->hourly();
Schedule::command('kanal:kosongkan-judul')->hourly();
Schedule::command('undangan:hapus-kedaluwarsa')->hourly();
Schedule::command('statistik:hapus-kedaluwarsa')->hourly();
Schedule::command('rekam:jalan')->everyThreeHours();
Schedule::command('laporan:kirim')->hourly();
Schedule::command('pengingat:jalan')->hourly();
