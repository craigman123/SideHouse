<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class MembershipCardGiveawayMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $customerName,
        public string $cardName,
        public string $expiresAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'You received a Side House membership card');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.membership-card-giveaway',
            with: [
                'customerName' => $this->customerName,
                'cardName' => $this->cardName,
                'expiresAt' => $this->expiresAt,
            ],
        );
    }
}
