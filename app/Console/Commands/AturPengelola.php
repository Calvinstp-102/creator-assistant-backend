<?php

namespace App\Console\Commands;

use App\Models\Akun\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Satu-satunya jalan mengisi users.pengelola. */
class AturPengelola extends Command
{
    protected $signature = 'pengelola:atur {email?} {--cabut : mencabut tanda pengelola}';

    protected $description = 'Menandai atau mencabut pengelola; tanpa email menampilkan jumlah akun';

    public function handle(): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));

        if ($email === '') {
            $this->info('Jumlah akun: '.User::count().', pengelola: '.User::where('pengelola', true)->count().'.');

            return self::SUCCESS;
        }

        $user = User::where('email', $email)->first();

        if ($user === null) {
            $this->error('Akun tidak ditemukan.');

            return self::FAILURE;
        }

        $cabut = (bool) $this->option('cabut');
        $user->forceFill(['pengelola' => ! $cabut])->save();

        $this->info('Akun '.$this->samarkan($user->email).($cabut ? ' bukan lagi pengelola.' : ' sekarang pengelola.'));

        return self::SUCCESS;
    }

    private function samarkan(string $email): string
    {
        return Str::substr($email, 0, 1).'***@'.Str::substr(Str::after($email, '@'), 0, 1).'***';
    }
}
