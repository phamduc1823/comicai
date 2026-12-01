<?php

namespace App\Mail;

use App\Models\CoinPaymentOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class NewCoinPaymentOrderAdminMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public CoinPaymentOrder $order
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "[BlueToon] Yêu cầu nạp Coin mới – #{$this->order->order_code}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.new_coin_payment_order',
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
