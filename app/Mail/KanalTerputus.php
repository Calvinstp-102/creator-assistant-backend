<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Carbon;

/** Tanpa judul kanal: metadata platform tidak disalin ke email. */
class KanalTerputus extends Mailable
{
    public function __construct(public readonly Carbon $dihapusPada) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Kanal YouTube Anda terputus');
    }

    public function content(): Content
    {
        return new Content(view: 'surat.html.kanal-terputus', text: 'surat.kanal-terputus');
    }
}
