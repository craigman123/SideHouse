<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class BookingCancellationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $customerName,
        public array $bookings,
        public string $cancelledBy,
        public ?string $reason,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your booking is now cancelled');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.booking-cancelled',
            with: [
                'customerName' => $this->customerName,
                'bookings' => $this->bookings,
                'cancelledBy' => $this->cancelledBy,
                'reason' => $this->reason,
            ],
        );
    }
}
