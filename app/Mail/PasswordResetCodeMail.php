<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Envelope;

class PasswordResetCodeMail extends Mailable
{
    public function __construct(
        public readonly string $code,
        public readonly int $ttlMinutes,
        public readonly string $name,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your Side House password reset code');
    }

    public function build(): self
    {
        return $this->view('emails.password-reset-code')->with([
            'code' => $this->code,
            'ttlMinutes' => $this->ttlMinutes,
            'name' => $this->name,
        ]);
    }
}
