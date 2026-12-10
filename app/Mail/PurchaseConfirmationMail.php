<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class PurchaseConfirmationMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public string $buyerName,
        public string $orderId,
        public int $ticketCount,
        private ?string $ticketPdf = null,
        public bool $guestPurchase = false
    ) {
    }

    /**
     * Construir el correo de confirmacion de compra.
     */
    public function build(): self
    {
        $message = $this
            ->subject('BluePass - Confirmación de compra')
            ->view('emails.purchase-confirmation')
            ->with([
                'buyerName' => $this->buyerName,
                'orderId' => $this->orderId,
                'ticketCount' => $this->ticketCount,
                'hasTicketPdf' => $this->ticketPdf !== null,
                'guestPurchase' => $this->guestPurchase,
            ]);

        if ($this->ticketPdf !== null) {
            $message->attachData(
                $this->ticketPdf,
                'BluePass-' . $this->orderId . '.pdf',
                ['mime' => 'application/pdf']
            );
        }

        return $message;
    }
}
