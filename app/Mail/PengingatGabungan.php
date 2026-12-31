<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class PengingatGabungan extends Mailable
{
    /**
     * @param  array{hari: int, terakhir: string}|null  $upload
     * @param  list<array{judul: string, tanggal: string, sisa: int}>  $jadwal
     * @param  list<array{judul: string, tahap: string, tenggat: string}>  $tahap
     * @param  list<array{judul: string, hari: int}>  $ide
     * @param  list<array{nama: string, tanggal: string, lagi: int, perkiraan: bool}>  $momen
     * @param  array{periode: string, jumlah: int, terbit: int, sampai: string}|null  $target
     * @param  list<int>  $tonggak
     */
    public function __construct(
        public readonly ?array $upload,
        public readonly array $jadwal,
        public readonly array $tahap,
        public readonly array $ide,
        public readonly array $momen,
        public readonly ?array $target,
        public readonly array $tonggak,
    ) {}

    public function envelope(): Envelope
    {
        $jumlah = ($this->upload === null ? 0 : 1) + count($this->jadwal) + count($this->tahap) + count($this->ide)
            + count($this->momen) + ($this->target === null ? 0 : 1) + count($this->tonggak);

        return new Envelope(subject: "Pengingat hari ini: {$jumlah} hal");
    }

    public function content(): Content
    {
        return new Content(view: 'surat.html.pengingat-gabungan', text: 'surat.pengingat-gabungan');
    }
}
