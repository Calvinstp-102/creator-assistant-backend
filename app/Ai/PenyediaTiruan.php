<?php

namespace App\Ai;

use Closure;

/** Untuk uji: tidak ada panggilan jaringan. */
class PenyediaTiruan implements PenyediaAi
{
    public bool $siap = true;

    /** @var list<array{sistem: string, isi: string, maks_token: int|null, batas_waktu: int|null}> */
    public array $panggilan = [];

    /** @var (Closure(string): JawabanAi)|null */
    public ?Closure $jawab = null;

    /** @var list<array{sistem: string, pesan: list<array<string, mixed>>, alat: list<array<string, mixed>>, maks_token: int|null}> */
    public array $putaranDipanggil = [];

    /** @var (Closure(list<array<string, mixed>>): PutaranAi)|null */
    public ?Closure $putar = null;

    public function siap(): bool
    {
        return $this->siap;
    }

    public function hasilkan(string $sistem, string $isi, ?int $maksToken = null, ?int $batasWaktu = null): JawabanAi
    {
        $this->panggilan[] = ['sistem' => $sistem, 'isi' => $isi, 'maks_token' => $maksToken, 'batas_waktu' => $batasWaktu];

        return $this->jawab === null
            ? new JawabanAi('Ada catatan baru untuk kanal Anda. Angkanya ada di tabel.', 'end_turn', 300, 40)
            : ($this->jawab)($isi);
    }

    public function putaran(string $sistem, array $pesan, array $alat, ?int $maksToken = null, ?int $batasWaktu = null): PutaranAi
    {
        $this->putaranDipanggil[] = ['sistem' => $sistem, 'pesan' => $pesan, 'alat' => $alat, 'maks_token' => $maksToken];

        return $this->putar === null
            ? self::teks('Data masih kurang untuk menjawab itu.')
            : ($this->putar)($pesan);
    }

    public static function teks(string $teks, string $stop = 'end_turn'): PutaranAi
    {
        return new PutaranAi(new JawabanAi($teks, $stop, 300, 40), [['type' => 'text', 'text' => $teks]]);
    }

    /** @param  array<string, mixed>  $input */
    public static function alat(string $nama, array $input = [], string $id = 'alat_1'): PutaranAi
    {
        return new PutaranAi(
            new JawabanAi('', 'tool_use', 300, 40),
            [['type' => 'tool_use', 'id' => $id, 'name' => $nama, 'input' => (object) $input]],
            [['id' => $id, 'nama' => $nama, 'input' => $input]],
        );
    }
}
