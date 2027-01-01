<?php

namespace App\Console\Commands;

use App\Models\Akun\Undangan;
use App\Models\Akun\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class BuatUndangan extends Command
{
    protected $signature = 'undangan:buat {email}';

    protected $description = 'Membuat tautan undangan sekali pakai';

    public function handle(): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));

        if (Validator::make(['email' => $email], ['email' => 'required|email|max:255'])->fails()) {
            $this->error('Alamat email tidak valid.');

            return self::FAILURE;
        }

        if (User::where('email', $email)->exists()) {
            $this->error('Email ini sudah punya akun.');

            return self::FAILURE;
        }

        $token = bin2hex(random_bytes(32));

        // Hanya undangan terbaru yang berlaku.
        Undangan::where('email', $email)->delete();
        Undangan::create([
            'email' => $email,
            'token_hash' => Undangan::hash($token),
            'kedaluwarsa_pada' => now()->addDays(Undangan::HARI_BERLAKU),
        ]);

        $this->line('Tautan undangan (tampil sekali, berlaku '.Undangan::HARI_BERLAKU.' hari):');
        $this->line(rtrim((string) config('services.frontend.url'), '/')."/undangan#{$token}");

        return self::SUCCESS;
    }
}
