<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Envelope;

class PasskeyAddedNoticeMail extends Mailable
{
    public function __construct(
        public readonly string $name,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'A passkey was added to your account');
    }

    public function build(): self
    {
        return $this->view('emails.passkey-added')
            ->with(['name' => $this->name]);
    }
}
