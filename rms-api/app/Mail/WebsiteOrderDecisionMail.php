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
        return $this
            ->subject($this->subjectLine())
            ->view('emails.orders.website-decision');
    }

    public function subjectLine(): string
    {
        return ($this->decision === 'accept' ? 'Order accepted' : 'Order update') . ' - ' . $this->order->order_number;
    }
}
