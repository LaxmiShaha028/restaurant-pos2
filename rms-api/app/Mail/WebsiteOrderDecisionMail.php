<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class WebsiteOrderDecisionMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public Order $order,
        public string $decision,
        public ?string $reason = null,
        public ?string $restaurantName = null,
    ) {
    }

    public function build(): static
    {
        $paymentMethodLabels = [
            Order::METHOD_CASH => 'Cash',
            Order::METHOD_CARD => 'Card',
            Order::METHOD_BKASH => 'bKash',
            Order::METHOD_NAGAD => 'Nagad',
            Order::METHOD_BANK_TRANSFER => 'Bank transfer',
            Order::METHOD_STRIPE => 'Stripe',
            Order::METHOD_MIXED => 'Mixed payment',
        ];
        $paymentStatusLabels = [
            Order::PAYMENT_DUE => 'Due',
            Order::PAYMENT_PARTIALLY_PAID => 'Partially paid',
            Order::PAYMENT_PAID => 'Paid',
        ];

        return $this
            ->subject($this->subjectLine())
            ->view('emails.orders.website-decision')
            ->with([
                'paymentMethodLabel' => $paymentMethodLabels[$this->order->payment_method]
                    ?? ucfirst(str_replace('_', ' ', (string) $this->order->payment_method)),
                'paymentStatusLabel' => $paymentStatusLabels[$this->order->payment_status]
                    ?? ucfirst(str_replace('_', ' ', (string) $this->order->payment_status)),
            ]);
    }

    public function subjectLine(): string
    {
        return ($this->decision === 'accept' ? 'Order accepted' : 'Order update') . ' - ' . $this->order->order_number;
    }
}
