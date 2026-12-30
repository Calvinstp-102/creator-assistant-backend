<?php

namespace App\Ai;

use Closure;

/** Untuk uji: tidak ada panggilan jaringan. */
class PenyediaTiruan implements PenyediaAi
{
    public bool $siap = true;

    /** @var list<array{sistem: string, isi: string}> */
    public array $panggilan = [];

    /** @var (Closure(string): JawabanAi)|null */
    public ?Closure $jawab = null;

    public function siap(): bool
    {
        return $this->siap;
    }

    public function hasilkan(string $sistem, string $isi): JawabanAi
    {
        $this->panggilan[] = ['sistem' => $sistem, 'isi' => $isi];

        return $this->jawab === null
            ? new JawabanAi('Ada catatan baru untuk kanal Anda. Angkanya ada di tabel.', 'end_turn', 300, 40)
            : ($this->jawab)($isi);
    }
}
