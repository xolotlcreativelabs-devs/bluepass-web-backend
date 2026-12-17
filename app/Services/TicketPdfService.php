<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use DomainException;
use Dompdf\Dompdf;
use Dompdf\Options;
use Google\Cloud\Core\Timestamp;
use Illuminate\Support\Facades\Crypt;

class TicketPdfService
{
    public function __construct(
        private TicketQrImageService $qrService,
        private TicketQrToken $qrToken
    ) {
    }

    /**
     * Generar un PDF con uno o varios boletos.
     */
    public function generate(
        string $orderId,
        array $order,
        array $event,
        array $tickets,
        bool $includeClaimCode = false
    ): string {
        if (
            ($order['status'] ?? null) !== 'paid' ||
            $tickets === [] ||
            count($tickets) > 10
        ) {
            throw new DomainException(
                'Los boletos no estan disponibles.',
                409
            );
        }

        $entries = [];

        foreach ($tickets as $entry) {
            $ticketId = $entry['id'];
            $ticket = $entry['ticket'];

            if (
                ($ticket['orderId'] ?? null) !== $orderId ||
                ($ticket['eventId'] ?? null) !==
                    ($order['eventId'] ?? null) ||
                ($ticket['userId'] ?? null) !==
                    ($order['userId'] ?? null) ||
                ($ticket['status'] ?? null) !== 'valid' ||
                ($ticket['usedAt'] ?? null) !== null ||
                !in_array(
                    $ticketId,
                    $order['issuedTicketIds'] ?? [],
                    true
                )
            ) {
                throw new DomainException(
                    'Uno de los boletos no esta disponible.',
                    409
                );
            }

            $encrypted = $ticket['qrTokenEncrypted'] ?? null;
            $hash = $ticket['qrTokenHash'] ?? null;

            if (
                !is_string($encrypted) ||
                $encrypted === '' ||
                !is_string($hash)
            ) {
                throw new DomainException(
                    'El codigo QR no esta disponible.',
                    409
                );
            }

            $token = Crypt::decryptString($encrypted);

            if (!$this->qrToken->verify($token, $hash)) {
                throw new DomainException(
                    'La credencial QR es inconsistente.',
                    409
                );
            }

            // BLUEPASS_PDF_ACCESS_PRESENTATION

            $presenter = app(CommercialAccessPresenter::class);

            $presenter->validateTicketOrder($ticket, $order);

            $entries[] = [
                ...$presenter->ticket($ticket),

                'id' => $ticketId,
                'position' => $ticket['position'] ?? null,
                'typeName' => $entry['typeName'] ?? 'Entrada',
                'qrImage' => $this->qrService->dataUri($token),
            ];
        }

        $timezone = $event['timezone'] ?? 'America/Mexico_City';

        if (
            !is_string($timezone) ||
            !in_array(
                $timezone,
                DateTimeZone::listIdentifiers(),
                true
            )
        ) {
            $timezone = 'America/Mexico_City';
        }

        $html = view('tickets.pdf', [
            'orderId' => $orderId,
            'eventName' => $event['name'] ?? 'Evento BluePass',
            'eventVenue' => $event['venue'] ?? 'Por confirmar',
            'eventDate' => $this->formatDate(
                $event['date'] ?? null,
                $timezone
            ),
            'timezone' => $timezone,
            'buyerName' => $order['buyer']['name']
                ?? 'Comprador presencial',
            'entries' => $entries,
            'claimCode' => $includeClaimCode
                ? (new PresentialClaimCodeService())->printable($order)
                : null,
        ])->render();

        // No permitir recursos remotos ni scripts.
        $options = new Options();

        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');

        $pdf = new Dompdf($options);

        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();

        return $pdf->output();
    }

    private function formatDate(
        mixed $value,
        string $timezone
    ): string {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        if (!$value instanceof DateTimeInterface) {
            return 'Por confirmar';
        }

        return DateTimeImmutable::createFromInterface($value)
            ->setTimezone(new DateTimeZone($timezone))
            ->format('d/m/Y H:i');
    }
}
