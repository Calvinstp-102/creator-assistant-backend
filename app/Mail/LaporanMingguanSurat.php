<?php

namespace App\Mail;

use App\Http\Controllers\Umum\Helper\Tanggal;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class LaporanMingguanSurat extends Mailable
{
    /**
     * @param  array<string, int|null>  $ini
     * @param  array<string, int|null>|null  $lalu
     * @param  list<string|null>  $judul
     */
    public function __construct(
        public readonly string $minggu,
        public readonly string $sampai,
        public readonly array $ini,
        public readonly ?array $lalu,
        public readonly array $judul,
        public readonly string $narasi,
        public readonly bool $dariAi,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Laporan mingguan '.Tanggal::indonesia($this->minggu).' sampai '.Tanggal::indonesia($this->sampai));
    }

    public function content(): Content
    {
        return new Content(view: 'surat.html.laporan-mingguan', text: 'surat.laporan-mingguan');
    }
}
