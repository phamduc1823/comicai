<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PaymentTestMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public ?User $admin = null,
        public ?string $timestamp = null
    ) {
        $this->timestamp = $timestamp ?? now()->toDateTimeString();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '[BlueToon] Thử nghiệm cấu hình email thông báo nạp Coin',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.payment_test_mail',
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
