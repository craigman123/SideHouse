<?php

namespace App\Jobs;

use App\Mail\MembershipCardGiveawayMail;
use App\Support\BrevoMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendMembershipCardGiveawayEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(
        public string $email,
        public string $customerName,
        public string $cardName,
        public ?string $expiresAt,
        public int $giveawayId,
        public string $planType = 'card',
    ) {}

    public function handle(): void
    {
        BrevoMailer::send(
            $this->email,
            $this->customerName,
            new MembershipCardGiveawayMail(
                $this->customerName,
                $this->cardName,
                $this->expiresAt,
                $this->planType,
            ),
        );
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Membership card giveaway email failed.', [
            'giveaway_id' => $this->giveawayId,
            'exception' => $exception::class,
        ]);
    }
}
