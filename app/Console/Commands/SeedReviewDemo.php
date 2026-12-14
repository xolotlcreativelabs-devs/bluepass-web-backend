<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\AuditLogger;
use App\Services\FirestoreTransactionService;
use DateTimeImmutable;
use DomainException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Console\Command;
use Throwable;

class SeedReviewDemo extends Command
{
    protected $signature = 'bluepass:reviews-demo-seed
        {--execute : Confirmar la creacion de datos ficticios}';

    protected $description =
        'Generar datos DEMO para la moderacion administrativa de resenas';

    private const PREFIX = 'bp-review-demo-v1';

    private const EMULATOR_PROJECT = 'demo-bluepass-hu04';

    private const INTEGRATION_PROJECT = 'servidor-prueba-e2bba';

    private const MAX_GROUP_WRITES = 15;

    public function handle(
        FirestoreClient $firestore,
        AuditLogger $auditLogger,
        FirestoreTransactionService $transactions
    ): int {
        $environment = null;

        try {
            $environment = $this->validateEnvironment(
                $firestore
            );

            $groups = $this->buildGroups(
                $auditLogger
            );

            $totalDocuments = 0;

            foreach ($groups as $group) {
                $totalDocuments += count(
                    $group['documents']
                );
            }

            $this->info(
                'Generador de resenas DEMO BluePass'
            );

            $this->line(
                'Entorno: ' . $environment
            );

            $this->line('Eventos: 6');
            $this->line('Vendedores: 3');
            $this->line('Compradores ficticios: 5');
            $this->line('Moderadores ficticios: 1');
            $this->line('Resenas publicadas iniciales: 22');
            $this->line('Resenas ocultas iniciales: 8');
            $this->line('Auditorias iniciales: 8');
            $this->line('Total de resenas: 30');
            $this->line('Promedio inicial: 3.30');

            $this->line(
                'Documentos previstos: ' .
                $totalDocuments
            );

            $this->line(
                'Transacciones previstas: ' .
                count($groups)
            );

            foreach ($groups as $group) {
                $this->line(
                    ' - ' .
                    $group['name'] .
                    ': ' .
                    count($group['documents']) .
                    ' documentos'
                );
            }

            // El generador permanece limitado al emulador
            // hasta verificar el aislamiento administrativo.
            if (
                $environment === 'integracion' &&
                $this->option('execute')
            ) {
                throw new DomainException(
                    'Las escrituras DEMO en Firebase real permanecen bloqueadas hasta verificar el aislamiento.'
                );
            }

            $this->validateGroups(
                $firestore,
                $groups
            );

            if (!$this->option('execute')) {
                $this->warn(
                    'Vista previa. No se realizaron escrituras.'
                );

                return self::SUCCESS;
            }

            $created = 0;
            $existing = 0;

            foreach ($groups as $group) {
                $result = $this->persistGroup(
                    $firestore,
                    $transactions,
                    $group
                );

                $created += $result['created'];

                $existing += $result['existing'];

                $this->info(
                    $group['name'] .
                    ' | Creados: ' .
                    $result['created'] .
                    ' | Conservados: ' .
                    $result['existing']
                );
            }

            $this->newLine();

            $this->info(
                'Generacion DEMO completada.'
            );

            $this->info(
                'Documentos creados: ' .
                $created
            );

            $this->info(
                'Documentos existentes conservados: ' .
                $existing
            );

            $this->info(
                'Documentos procesados: ' .
                ($created + $existing)
            );

            $this->info(
                'No se sobrescribieron documentos existentes.'
            );

            $this->info(
                'No se generaron compras, pagos ni boletos.'
            );

            return self::SUCCESS;

        } catch (Throwable $exception) {
            $this->error(
                'No fue posible completar la generacion DEMO.'
            );

            $this->error(
                'Tipo de excepcion: ' .
                get_class($exception)
            );

            if ($environment === 'emulador') {
                $this->error(
                    'Codigo: ' .
                    $exception->getCode()
                );

                $this->error(
                    'Detalle: ' .
                    $exception->getMessage()
                );

                $previous = $exception->getPrevious();

                while ($previous !== null) {
                    $this->error(
                        'Causa anterior: ' .
                        get_class($previous)
                    );

                    $this->error(
                        $previous->getMessage()
                    );

                    $previous = $previous->getPrevious();
                }
            } elseif (
                $exception instanceof DomainException
            ) {
                $this->error(
                    $exception->getMessage()
                );
            }

            return self::FAILURE;
        }
    }

    private function validateEnvironment(
        FirestoreClient $firestore
    ): string {
        $collectionName = $firestore
            ->collection('events')
            ->name();

        $host = getenv(
            'FIRESTORE_EMULATOR_HOST'
        );

        $project = getenv(
            'GOOGLE_CLOUD_PROJECT'
        );

        if ($host !== false && $host !== '') {
            if (
                !app()->environment('testing', 'local') ||
                $host !== '127.0.0.1:8080' ||
                $project !== self::EMULATOR_PROJECT ||
                $collectionName !==
                    'projects/' .
                    self::EMULATOR_PROJECT .
                    '/databases/(default)/documents/events'
            ) {
                throw new DomainException(
                    'Configuracion del emulador no autorizada.'
                );
            }

            return 'emulador';
        }

        if (
            !app()->environment('local') ||
            $collectionName !==
                'projects/' .
                self::INTEGRATION_PROJECT .
                '/databases/(default)/documents/events'
        ) {
            throw new DomainException(
                'El proyecto Firebase no esta autorizado.'
            );
        }

        return 'integracion';
    }

    private function validateGroups(
        FirestoreClient $firestore,
        array $groups
    ): void {
        $paths = [];

        foreach ($groups as $group) {
            $documents = $group['documents'];

            if (
                count($documents) === 0 ||
                count($documents) > self::MAX_GROUP_WRITES
            ) {
                throw new DomainException(
                    'El grupo supera el limite seguro de escrituras.'
                );
            }

            $existing = 0;

            foreach ($documents as $document) {
                $path = $document['path'];

                if (isset($paths[$path])) {
                    throw new DomainException(
                        'Existe una ruta duplicada en el generador.'
                    );
                }

                $paths[$path] = true;

                $snapshot = $firestore
                    ->document($path)
                    ->snapshot();

                if (!$snapshot->exists()) {
                    continue;
                }

                $this->validateExistingDocument(
                    $snapshot->data(),
                    $document['data']
                );

                $existing++;
            }

            if (
                $existing !== 0 &&
                $existing !== count($documents)
            ) {
                throw new DomainException(
                    'Grupo DEMO incompleto: ' .
                    $group['name'] .
                    '. No se realizaran escrituras.'
                );
            }
        }
    }

    private function persistGroup(
        FirestoreClient $firestore,
        FirestoreTransactionService $transactions,
        array $group
    ): array {
        $documents = $group['documents'];

        if (
            count($documents) === 0 ||
            count($documents) > self::MAX_GROUP_WRITES
        ) {
            throw new DomainException(
                'Cantidad de escrituras no autorizada.'
            );
        }

        return $transactions->run(
            $firestore,
            function (
                Transaction $transaction
            ) use (
                $firestore,
                $documents,
                $group
            ): array {
                $pending = [];

                $existing = 0;

                // Primero realizar todas las lecturas.
                foreach ($documents as $document) {
                    $reference = $firestore
                        ->document(
                            $document['path']
                        );

                    $snapshot = $transaction
                        ->snapshot($reference);

                    if ($snapshot->exists()) {
                        $this->validateExistingDocument(
                            $snapshot->data(),
                            $document['data']
                        );

                        $existing++;

                        continue;
                    }

                    $pending[] = [
                        'reference' => $reference,
                        'data' => $document['data'],
                    ];
                }

                // No sobrescribir documentos ni reconstruir
                // grupos parcialmente modificados.
                if (
                    $existing > 0 &&
                    count($pending) > 0
                ) {
                    throw new DomainException(
                        'Grupo DEMO incompleto: ' .
                        $group['name']
                    );
                }

                // Todas las lecturas terminaron.
                // Cada grupo utiliza menos de 20 escrituras.
                foreach ($pending as $item) {
                    $transaction->create(
                        $item['reference'],
                        $item['data']
                    );
                }

                return [
                    'created' => count($pending),
                    'existing' => $existing,
                ];
            }
        );
    }

    private function validateExistingDocument(
        array $data,
        array $expected
    ): void {
        if (
            ($data['demoDataset'] ?? null)
                !== self::PREFIX ||
            ($data['integrationDemo'] ?? null)
                !== true ||
            ($data['simulation'] ?? null)
                !== true
        ) {
            throw new DomainException(
                'Se encontro un documento ajeno al conjunto DEMO.'
            );
        }

        foreach ([
            'eventId',
            'userId',
            'sellerId',
            'role',
            'resourceId',
            'resourceType',
            'actorId',
            'actorRole',
            'action',
            'rating',
            'comment',
        ] as $field) {
            if (
                array_key_exists(
                    $field,
                    $expected
                ) &&
                ($data[$field] ?? null)
                    !== $expected[$field]
            ) {
                throw new DomainException(
                    'Existe un documento DEMO inconsistente: ' .
                    $field
                );
            }
        }

        if (
            isset($expected['role']) &&
            ($data['status'] ?? null) !== 'inactive'
        ) {
            throw new DomainException(
                'Se encontro un usuario DEMO que no esta inactivo.'
            );
        }

        if (
            array_key_exists(
                'visibility',
                $expected
            ) &&
            (
                ($data['visibility'] ?? null)
                    !== 'private' ||
                ($data['status'] ?? null)
                    !== 'draft' ||
                ($data['isPrivate'] ?? null)
                    !== true
            )
        ) {
            throw new DomainException(
                'Se encontro un evento DEMO sin aislamiento.'
            );
        }

        if (
            isset($expected['rating']) &&
            !in_array(
                $data['status'] ?? null,
                ['published', 'hidden'],
                true
            )
        ) {
            throw new DomainException(
                'Estado de resena DEMO no valido.'
            );
        }

        if (
            isset($expected['rating']) &&
            ($expected['status'] ?? null) === 'hidden' &&
            ($data['status'] ?? null) !== 'hidden'
        ) {
            throw new DomainException(
                'Una resena inicialmente oculta presenta un estado inconsistente.'
            );
        }

        if (
            isset($expected['resourceType']) &&
            ($data['result'] ?? null) !== 'success'
        ) {
            throw new DomainException(
                'La auditoria DEMO no contiene un resultado valido.'
            );
        }
    }

    private function buildGroups(
        AuditLogger $auditLogger
    ): array {
        $groups = [];

        $userDocuments = [];

        $now = new DateTimeImmutable();

        $sellerNames = [
            'Producciones Musicales DEMO',
            'Experiencias Culturales DEMO',
            'Organizacion Deportiva DEMO',
        ];

        $buyerNames = [
            'Ana DEMO',
            'Carlos DEMO',
            'Mariana DEMO',
            'Diego DEMO',
            'Valeria DEMO',
        ];

        $events = [
            [
                'name' => 'Festival de Musica DEMO',
                'category' => 'Música',
                'seller' => 1,
            ],
            [
                'name' => 'Concierto Acustico DEMO',
                'category' => 'Música',
                'seller' => 1,
            ],
            [
                'name' => 'Encuentro Cultural DEMO',
                'category' => 'Cultura',
                'seller' => 2,
            ],
            [
                'name' => 'Funcion de Teatro DEMO',
                'category' => 'Teatro',
                'seller' => 2,
            ],
            [
                'name' => 'Torneo Deportivo DEMO',
                'category' => 'Deportes',
                'seller' => 3,
            ],
            [
                'name' => 'Exhibicion Deportiva DEMO',
                'category' => 'Deportes',
                'seller' => 3,
            ],
        ];

        $comments = [
            1 => [
                'La organizacion no cumplio mis expectativas.',
                'La experiencia requiere muchas mejoras.',
                'El acceso al evento fue demasiado lento.',
            ],
            2 => [
                'Hubo problemas durante el acceso al evento.',
                'Esperaba una mejor organizacion general.',
                'Algunos servicios no fueron satisfactorios.',
            ],
            3 => [
                'Fue una experiencia aceptable en general.',
                'El evento estuvo bien, pero puede mejorar.',
                'La organizacion fue regular.',
            ],
            4 => [
                'Muy buena experiencia durante el evento.',
                'La organizacion fue buena y el acceso sencillo.',
                'Disfrute el evento y volveria a asistir.',
            ],
            5 => [
                'Excelente evento, totalmente recomendado.',
                'Una experiencia increible de principio a fin.',
                'Muy buena organizacion y excelente atencion.',
            ],
        ];

        // [Calificacion, ocultar inicialmente]
        $ratings = [
            [1, true],
            [1, true],
            [1, true],
            [1, false],
            [1, false],

            [2, true],
            [2, true],
            [2, false],
            [2, false],
            [2, false],

            [3, true],
            [3, false],
            [3, false],
            [3, false],
            [3, false],

            [4, true],
            [4, false],
            [4, false],
            [4, false],
            [4, false],
            [4, false],

            [5, true],
            [5, false],
            [5, false],
            [5, false],
            [5, false],
            [5, false],
            [5, false],
            [5, false],
            [5, false],
        ];

        usort(
            $ratings,
            static function (
                array $a,
                array $b
            ): int {
                return [
                    $a[1] ? 0 : 1,
                    $a[0],
                ] <=> [
                    $b[1] ? 0 : 1,
                    $b[0],
                ];
            }
        );

        $distributedRatings = [];

        for ($i = 0; $i < 30; $i++) {
            $distributedRatings[] =
                $ratings[($i * 7) % 30];
        }

        $adminId = self::PREFIX . '-admin';

        $userDocuments[] = $this->document(
            'users/' . $adminId,
            [
                'name' => 'Moderador DEMO',
                'role' => 'admin',
                'status' => 'inactive',
                'createdAt' => new Timestamp($now),
                'updatedAt' => new Timestamp($now),
            ]
        );

        foreach (
            $sellerNames as $index => $name
        ) {
            $sellerId = self::PREFIX .
                '-seller-' .
                ($index + 1);

            $userDocuments[] = $this->document(
                'users/' . $sellerId,
                [
                    'name' => $name,
                    'role' => 'seller',
                    'status' => 'inactive',
                    'createdAt' => new Timestamp($now),
                    'updatedAt' => new Timestamp($now),
                ]
            );
        }

        foreach (
            $buyerNames as $index => $name
        ) {
            $buyerId = self::PREFIX .
                '-buyer-' .
                ($index + 1);

            $userDocuments[] = $this->document(
                'users/' . $buyerId,
                [
                    'name' => $name,
                    'role' => 'customer',
                    'status' => 'inactive',
                    'createdAt' => new Timestamp($now),
                    'updatedAt' => new Timestamp($now),
                ]
            );
        }

        // Primera transaccion: nueve perfiles ficticios.
        $groups[] = [
            'name' => 'Usuarios DEMO',
            'documents' => $userDocuments,
        ];

        foreach ($events as $eventIndex => $event) {
            $documents = [];

            $eventId = self::PREFIX .
                '-event-' .
                ($eventIndex + 1);

            $sellerId = self::PREFIX .
                '-seller-' .
                $event['seller'];

            $days = 10 + ($eventIndex * 3);

            $eventStart = $now->modify(
                "-{$days} days"
            );

            $eventEnd = $eventStart->modify(
                '+4 hours'
            );

            $documents[] = $this->document(
                'events/' . $eventId,
                [
                    'name' => $event['name'],

                    'description' =>
                        'Evento ficticio para pruebas administrativas.',

                    'category' => $event['category'],

                    'sellerId' => $sellerId,

                    'status' => 'draft',

                    'visibility' => 'private',

                    'isPrivate' => true,

                    'date' => new Timestamp(
                        $eventStart
                    ),

                    'endAt' => new Timestamp(
                        $eventEnd
                    ),

                    'timezone' =>
                        'America/Mexico_City',

                    'venue' => 'Recinto DEMO',

                    'createdAt' => new Timestamp(
                        $eventStart->modify('-30 days')
                    ),

                    'updatedAt' =>
                        new Timestamp($now),
                ]
            );

            foreach (
                $buyerNames as $buyerIndex => $buyerName
            ) {
                $reviewIndex =
                    ($eventIndex * 5) + $buyerIndex;

                [$rating, $hidden] =
                    $distributedRatings[$reviewIndex];

                $buyerId = self::PREFIX .
                    '-buyer-' .
                    ($buyerIndex + 1);

                $createdAt = $eventEnd->modify(
                    '+' .
                    ($buyerIndex + 1) .
                    ' hours'
                );

                $updatedAt = $hidden
                    ? $now
                    : $createdAt;

                $comment = $comments[$rating][
                    $reviewIndex %
                    count($comments[$rating])
                ];

                $documents[] = $this->document(
                    'events/' .
                    $eventId .
                    '/reviews/' .
                    $buyerId,
                    [
                        'eventId' => $eventId,

                        'userId' => $buyerId,

                        'sellerId' => $sellerId,

                        'authorName' => $buyerName,

                        'rating' => $rating,

                        'comment' =>
                            '[DEMO] ' . $comment,

                        'status' => $hidden
                            ? 'hidden'
                            : 'published',

                        'createdAt' => new Timestamp(
                            $createdAt
                        ),

                        'updatedAt' => new Timestamp(
                            $updatedAt
                        ),
                    ]
                );

                if (!$hidden) {
                    continue;
                }

                $resourceId = $eventId .
                    ':' .
                    $buyerId;

                $audit = $auditLogger->prepare(
                    'hidden',
                    'reviews',
                    $resourceId,
                    $adminId,
                    'admin',
                    ['status']
                );

                if ($audit === null) {
                    throw new DomainException(
                        'No fue posible preparar la auditoria DEMO.'
                    );
                }

                $audit['createdAt'] =
                    new Timestamp($now);

                $auditId = hash(
                    'sha256',
                    self::PREFIX .
                    ':moderation:' .
                    $resourceId
                );

                $documents[] = $this->document(
                    'audit_logs/' . $auditId,
                    $audit
                );
            }

            // Cada evento, sus cinco resenas y sus
            // auditorias forman una transaccion independiente.
            $groups[] = [
                'name' => $event['name'],
                'documents' => $documents,
            ];
        }

        return $groups;
    }

    private function document(
        string $path,
        array $data
    ): array {
        return [
            'path' => $path,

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
}