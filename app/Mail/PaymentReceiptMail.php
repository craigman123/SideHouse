<?php

namespace App\Mail;

use App\Models\Receipt;
use App\Models\PaymentReference;
use App\Models\CouponRedemption;
use App\Support\QrCodeGenerator;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

class PaymentReceiptMail extends Mailable
{
    use Queueable, SerializesModels;

    public Receipt $receipt;
    public PaymentReference $paymentReference;
    public Collection $bookings;
    public ?CouponRedemption $couponRedemption;
    private string $qrPng;

    public function __construct(Receipt $receipt, Collection $bookings)
    {
        $this->receipt = $receipt;
        $this->paymentReference = $receipt->paymentReference;
        $this->bookings = $bookings;
        $redemption = $this->paymentReference->couponRedemption;
        $this->couponRedemption = $redemption?->status === CouponRedemption::STATUS_REDEEMED
            ? $redemption
            : null;
        $this->qrPng = QrCodeGenerator::png($receipt->receipt_token);
    }

    public function build()
    {
        return $this->subject('Your Payment Receipt')
            ->view('emails.mail-payment-reciept')
            ->with([
                'receipt'          => $this->receipt,
                'paymentReference' => $this->paymentReference,
                'bookings'         => $this->bookings,
                'couponRedemption' => $this->couponRedemption,
            ])
            ->withSymfonyMessage(function (Email $message): void {
                $message->addPart(
                    (new DataPart($this->qrPng, 'receipt-qr.png', 'image/png'))
                        ->asInline()
                        ->setContentId('receipt-qr@sidehouse')
                );
            });
    }
}
