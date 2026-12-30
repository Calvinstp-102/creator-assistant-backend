<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class PengingatUpload extends Mailable
{
    public function __construct(public readonly int $hari, public readonly string $terakhirTerbit) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Sudah {$this->hari} hari tanpa episode terbit");
    }

    public function content(): Content
    {
        return new Content(text: 'surat.pengingat-upload');
    }
}
