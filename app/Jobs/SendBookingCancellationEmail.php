<?php

namespace App\Jobs;

use App\Mail\BookingCancellationMail;
use App\Support\BrevoMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendBookingCancellationEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $backoff = 30;

    public function __construct(
        public string $email,
        public string $customerName,
        public array $bookings,
        public string $cancelledBy,
        public ?string $reason,
    ) {}

    public function handle(): void
    {
        BrevoMailer::send(
            $this->email,
            $this->customerName,
            new BookingCancellationMail($this->customerName, $this->bookings, $this->cancelledBy, $this->reason),
        );
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Booking cancellation email failed.', [
            'booking_ids' => array_column($this->bookings, 'booking_id'),
            'exception' => get_class($exception),
        ]);
    }
}
