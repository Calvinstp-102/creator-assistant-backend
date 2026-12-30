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
     */
    public function __construct(
        public readonly ?array $upload,
        public readonly array $jadwal,
        public readonly array $tahap,
        public readonly array $ide,
    ) {}

    public function envelope(): Envelope
    {
        $jumlah = ($this->upload === null ? 0 : 1) + count($this->jadwal) + count($this->tahap) + count($this->ide);

        return new Envelope(subject: "Pengingat hari ini: {$jumlah} hal");
    }

    public function content(): Content
    {
        return new Content(text: 'surat.pengingat-gabungan');
    }
}
