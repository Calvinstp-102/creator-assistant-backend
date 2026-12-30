<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class PengingatJadwal extends Mailable
{
    /**
     * @param  non-empty-list<array{kalender_item_id: int, judul: string, jadwal_pada: string, sisa_hari: int}>  $episode
     */
    public function __construct(public readonly array $episode) {}

    public function envelope(): Envelope
    {
        $jumlah = count($this->episode);

        return new Envelope(subject: "Pengingat jadwal: {$jumlah} episode segera tayang");
    }

    public function content(): Content
    {
        return new Content(text: 'surat.pengingat-jadwal');
    }
}
