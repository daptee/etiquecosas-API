<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderRetiredMail extends Mailable
{
    use Queueable, SerializesModels;

    public $sale;

    public function __construct($sale)
    {
        $this->sale = $sale;
    }

    /**
     * Estado 7 = "Retirado" (retiro en local). Cualquier otro caso (estado 4) = "Entregado".
     */
    protected function isRetired(): bool
    {
        return (int) $this->sale->sale_status_id === 7;
    }

    public function envelope(): Envelope
    {
        $label = $this->isRetired() ? 'Pedido retirado' : 'Pedido entregado';

        return new Envelope(
            subject: "{$label} - Pedido #{$this->sale->id}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.orderRetired',
            with: [
                'sale' => $this->sale,
                'isRetired' => $this->isRetired(),
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
