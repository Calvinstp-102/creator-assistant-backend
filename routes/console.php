<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('kanal:hapus-kedaluwarsa')->hourly();
Schedule::command('kanal:kosongkan-judul')->hourly();
Schedule::command('undangan:hapus-kedaluwarsa')->hourly();
