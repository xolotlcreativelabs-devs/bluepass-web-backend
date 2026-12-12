<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\FirestoreTransactionService;
use App\Services\RefundEnvironment;
use App\Services\TicketIdGenerator;
use DateTimeImmutable;
use DomainException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Console\Command;
use Throwable;

class SeedRefundDemo extends Command
{
    protected $signature = 'bluepass:refunds-demo-seed
        {--execute : Confirmar la creacion de datos ficticios}';

    protected $description =
        'Generar datos aislados para la integracion administrativa de devoluciones';

    private const PREFIX = 'bp-refund-demo-v1';

    public function handle(
        FirestoreClient $firestore,
        FirestoreTransactionService $transactions,
        TicketIdGenerator $ticketIds
    ): int {
        try {
            $emulator = RefundEnvironment::isEmulator(
                $firestore
            );

            if (!$emulator) {
                RefundEnvironment::ensureAdminDecision(
                    $firestore
                );
            }

            $this->info(
                'Generador de devoluciones ficticias BluePass'
            );

            $this->line(
                'Entorno: ' . (
                    $emulator
                        ? 'emulador'
                        : 'integracion'
                )
            );

            $this->line('Solicitudes pendientes: 8');
            $this->line('Solicitudes aprobadas: 2');
            $this->line('Solicitudes rechazadas: 2');

            $this->line(
                'Solo se utilizaran colecciones refunds_demo.'
            );

            if (!$this->option('execute')) {
                $this->warn(
                    'Vista previa. No se realizaron escrituras.'
                );

                return self::SUCCESS;
            }

            $created = 0;
            $skipped = 0;

            for ($i = 1; $i <= 12; $i++) {
                $documents = $this->buildDocuments(
                    $i,
                    $ticketIds
                );

                $result = $transactions->run(
                    $firestore,
                    function (
                        Transaction $transaction
                    ) use (
                        $firestore,
                        $documents
                    ): bool {
                        $references = [];

                        $existing = 0;

                        foreach ($documents as $document) {
                            $reference = $firestore
                                ->collection(
                                    $document['collection']
                                )
                                ->document(
                                    $document['id']
                                );

                            $snapshot =
                                $transaction->snapshot(
                                    $reference
                                );

                            if ($snapshot->exists()) {
                                $existing++;

                                $data = $snapshot->data();

                                if (
                                    ($data['demoDataset'] ?? null)
                                        !== self::PREFIX ||
                                    ($data['integrationDemo'] ?? null)
                                        !== true
                                ) {
                                    throw new DomainException(
                                        'Existe un documento ajeno al conjunto demo.'
                                    );
                                }
                            }

                            $references[] = [
                                'reference' => $reference,
                                'data' => $document['data'],
                            ];
                        }

                        if ($existing === count($documents)) {
                            $this->verifyExistingDecision(
                                $transaction,
                                $firestore,
                                $documents
                            );

                            return false;
                        }

                        if ($existing !== 0) {
                            throw new DomainException(
                                'Existe un conjunto demo incompleto. No se sobrescribiran documentos.'
                            );
                        }

                        foreach ($references as $item) {
                            $transaction->create(
                                $item['reference'],
                                $item['data']
                            );
                        }

                        return true;
                    }
                );

                if ($result) {
                    $created++;
                } else {
                    $skipped++;
                }
            }

            $this->info(
                "Solicitudes creadas: {$created}"
            );

            $this->info(
                "Solicitudes existentes conservadas: {$skipped}"
            );

            $this->info(
                'No se modificaron colecciones comerciales.'
            );

            return self::SUCCESS;

        } catch (Throwable $exception) {
            $this->error(
                'No fue posible completar la generacion demo.'
            );

            $this->error(
                get_class($exception)
            );

            if ($exception instanceof DomainException) {
                $this->error(
                    $exception->getMessage()
                );
            }

            return self::FAILURE;
        }
    }

    private function verifyExistingDecision(
        Transaction $transaction,
        FirestoreClient $firestore,
        array $documents
    ): void {
        $refundId = null;

        foreach ($documents as $document) {
            if ($document['collection'] === 'refunds_demo') {
                $refundId = $document['id'];

                break;
            }
        }

        if ($refundId === null) {
            throw new DomainException(
                'El conjunto no contiene una solicitud demo.'
            );
        }

        $refund = $transaction->snapshot(
            $firestore
                ->collection('refunds_demo')
                ->document($refundId)
        )->data();

        if (
            ($refund['simulation'] ?? null) !== true ||
            ($refund['integrationDemo'] ?? null) !== true ||
            ($refund['demoDataset'] ?? null) !== self::PREFIX ||
            ($refund['refundConfirmed'] ?? null) !== false ||
            ($refund['commercialPolicyConfirmed'] ?? null) !== false ||
            ($refund['reference'] ?? null) !== null ||
            ($refund['completedAt'] ?? null) !== null
        ) {
            throw new DomainException(
                'La solicitud demo contiene valores inconsistentes.'
            );
        }

        $status = $refund['status'] ?? null;

        $audit = $transaction->snapshot(
            $firestore
                ->collection('refunds_demo_audit')
                ->document(
                    hash(
                        'sha256',
                        'refund-decision:' . $refundId
                    )
                )
        );

        if ($status === 'requested') {
            if (
                $audit->exists() ||
                ($refund['decidedBy'] ?? null) !== null ||
                ($refund['decidedAt'] ?? null) !== null
            ) {
                throw new DomainException(
                    'La solicitud pendiente contiene una decision inconsistente.'
                );
            }

            return;
        }

        if (
            !in_array(
                $status,
                ['approved', 'rejected'],
                true
            ) ||
            !$audit->exists()
        ) {
            throw new DomainException(
                'La solicitud revisada no tiene una auditoria valida.'
            );
        }

        $data = $audit->data();

        if (
            ($data['resourceId'] ?? null) !== $refundId ||
            ($data['action'] ?? null) !== 'updated' ||
            ($data['actorRole'] ?? null) !== 'admin' ||
            ($data['actorId'] ?? null)
                !== ($refund['decidedBy'] ?? null) ||
            ($data['previousStatus'] ?? null)
                !== 'requested' ||
            ($data['newStatus'] ?? null) !== $status ||
            ($data['simulation'] ?? null) !== true ||
            ($data['integrationDemo'] ?? null) !== true ||
            ($data['demoDataset'] ?? null) !== self::PREFIX ||
            !($refund['decidedAt'] ?? null) instanceof Timestamp
        ) {
            throw new DomainException(
                'La auditoria administrativa demo es inconsistente.'
            );
        }
    }

    private function buildDocuments(
        int $index,
        TicketIdGenerator $generator
    ): array {
        $suffix = str_pad(
            (string) $index,
            2,
            '0',
            STR_PAD_LEFT
        );

        $base = self::PREFIX . '-' . $suffix;

        $orderId = $base . '-order';
        $eventId = $base . '-event';
        $buyerId = $base . '-buyer';
        $sellerId = $base . '-seller';

        $refundId = hash(
            'sha256',
            'refund:' . $orderId
        );

        $paymentReference =
            $base . '-payment';

        $paymentId = hash(
            'sha256',
            $paymentReference
        );

        $quantity = ($index % 3) + 1;

        $unitPrice = 20000 + ($index * 2500);

        $subtotal = $unitPrice * $quantity;

        $fees = 1500 * $quantity;

        $total = $subtotal + $fees;

        $issuedIds = $generator->generateForOrder(
            $orderId,
            $quantity
        );

        $createdAt = $this->timestamp(
            "-{$index} days -2 hours"
        );

        $paidAt = $this->timestamp(
            "-{$index} days -1 hour"
        );

        $requestedAt = $this->timestamp(
            "-{$index} days"
        );

        $now = $this->timestamp('now');

        $status = match (true) {
            $index <= 8 => 'requested',
            $index <= 10 => 'approved',
            default => 'rejected',
        };

        $buyers = [
            'Ana Demo',
            'Carlos Demo',
            'Mariana Demo',
            'Diego Demo',
            'Valeria Demo',
            'Daniel Demo',
            'Sofia Demo',
            'Luis Demo',
            'Elena Demo',
            'Miguel Demo',
            'Andrea Demo',
            'Javier Demo',
        ];

        $events = [
            'Festival BluePass',
            'Noche de musica',
            'Expo gastronomica',
            'Encuentro cultural',
            'Festival de verano',
            'Concierto acustico',
            'Funcion de teatro',
            'Encuentro deportivo',
            'Festival de luces',
            'Expo entretenimiento',
            'Noche de comedia',
            'Concierto especial',
        ];

        $reasons = [
            'No podre asistir al evento por motivos personales.',
            'Solicito la devolucion por un cambio de planes.',
            'No tengo disponibilidad para asistir al evento.',
            'Solicito una revision administrativa de mi compra.',
        ];

        $buyerName = $buyers[$index - 1];

        $eventName =
            $events[$index - 1] . ' (DEMO)';

        $reason =
            $reasons[($index - 1) % count($reasons)];

        $decisionReason = match ($status) {
            'approved' =>
                'Solicitud aprobada para demostracion administrativa.',
            'rejected' =>
                'Solicitud rechazada para demostracion administrativa.',
            default => null,
        };

        $documents = [];

        $documents[] = $this->document(
            'refunds_demo_users',
            $buyerId,
            [
                'name' => $buyerName,
                'authSubject' => $buyerId,
                'role' => 'customer',
                'status' => 'active',
                'createdAt' => $createdAt,
            ]
        );

        $documents[] = $this->document(
            'refunds_demo_events',
            $eventId,
            [
                'name' => $eventName,
                'sellerId' => $sellerId,
                'status' => 'published',
                'date' => $this->timestamp('+30 days'),
                'createdAt' => $createdAt,
            ]
        );

        $documents[] = $this->document(
            'refunds_demo_orders',
            $orderId,
            [
                'userId' => $buyerId,
                'eventId' => $eventId,
                'sellerId' => $sellerId,
                'channel' => 'online',
                'status' => 'paid',
                'ticketTypeId' => 'general',
                'quantity' => $quantity,
                'unitPrice' => $unitPrice,
                'subtotal' => $subtotal,
                'fees' => $fees,
                'total' => $total,
                'currency' => 'MXN',

                'buyer' => [
                    'name' => $buyerName,
                ],

                'items' => [
                    [
                        'ticketTypeId' => 'general',
                        'quantity' => $quantity,
                        'unitPrice' => $unitPrice,
                        'subtotal' => $subtotal,
                        'currency' => 'MXN',
                    ],
                ],

                'paymentReference' =>
                    $paymentReference,

                'issuedTicketIds' => $issuedIds,

                'createdAt' => $createdAt,
                'paidAt' => $paidAt,
                'updatedAt' => $paidAt,
            ]
        );

        $documents[] = $this->document(
            'refunds_demo_payment_references',
            $paymentId,
            [
                'orderId' => $orderId,
                'paymentReference' =>
                    $paymentReference,
                'createdAt' => $paidAt,
            ]
        );

        foreach ($issuedIds as $position => $ticketId) {
            $documents[] = $this->document(
                'refunds_demo_tickets',
                $ticketId,
                [
                    'orderId' => $orderId,
                    'eventId' => $eventId,
                    'userId' => $buyerId,
                    'ticketTypeId' => 'general',
                    'position' => $position + 1,
                    'status' => 'valid',
                    'usedAt' => null,
                    'issuedAt' => $paidAt,
                ]
            );
        }

        $documents[] = $this->document(
            'refunds_demo',
            $refundId,
            [
                'orderId' => $orderId,
                'paymentId' => $paymentId,
                'paymentSource' => 'paymentReferences',
                'userId' => $buyerId,
                'eventId' => $eventId,
                'sellerId' => $sellerId,
                'reason' => $reason,
                'status' => $status,
                'amount' => $total,
                'currency' => 'MXN',
                'ticketIds' => $issuedIds,
                'reference' => null,

                'decisionReason' => $decisionReason,

                'decidedBy' =>
                    $status === 'requested'
                        ? null
                        : 'bp-demo-admin',

                'decidedAt' =>
                    $status === 'requested'
                        ? null
                        : $now,

                'completedAt' => null,
                'refundConfirmed' => false,
                'commercialPolicyConfirmed' => false,
                'createdAt' => $requestedAt,
                'updatedAt' =>
                    $status === 'requested'
                        ? $requestedAt
                        : $now,
            ]
        );

        $documents[] = $this->document(
            'refunds_demo_audit',
            hash(
                'sha256',
                'refund-created:' . $refundId
            ),
            [
                'action' => 'created',
                'resourceType' => 'refunds',
                'resourceId' => $refundId,
                'actorId' => $buyerId,
                'actorRole' => 'customer',
                'orderId' => $orderId,
                'eventId' => $eventId,
                'sellerId' => $sellerId,
                'newStatus' => 'requested',
                'result' => 'success',
                'schemaVersion' => 1,
                'createdAt' => $requestedAt,
            ]
        );

        // Las decisiones iniciales son datos ficticios.
        if ($status !== 'requested') {
            $documents[] = $this->document(
                'refunds_demo_audit',
                hash(
                    'sha256',
                    'refund-decision:' . $refundId
                ),
                [
                    'action' => 'updated',
                    'resourceType' => 'refunds',
                    'resourceId' => $refundId,
                    'actorId' => 'bp-demo-admin',
                    'actorRole' => 'admin',
                    'orderId' => $orderId,
                    'eventId' => $eventId,
                    'sellerId' => $sellerId,
                    'previousStatus' => 'requested',
                    'newStatus' => $status,
                    'result' => 'success',
                    'schemaVersion' => 1,
                    'createdAt' => $now,
                ]
            );
        }

        return $documents;
    }

    private function document(
        string $collection,
        string $id,
        array $data
    ): array {
        return [
            'collection' => $collection,
            'id' => $id,
            'data' => array_merge(
                $data,
                [
                    'demoDataset' => self::PREFIX,
                    'integrationDemo' => true,
                    'simulation' => true,
                ]
            ),
        ];
    }

    private function timestamp(
        string $value
    ): Timestamp {
        return new Timestamp(
            new DateTimeImmutable($value)
        );
    }
}