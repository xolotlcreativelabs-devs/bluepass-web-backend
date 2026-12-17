<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SeatMapTemplateService
{
    public function __construct(
        private FirestoreTransactionService $transactions,
        private SeatMapDraftValidator $validator,
        private SeatMapService $seatMaps,
    ) {
    }

    private function userRef(
        FirestoreClient $firestore,
        string $uid
    ) {
        return $firestore
            ->collection('users')
            ->document($uid);
    }

    private function collection(
        FirestoreClient $firestore,
        string $uid
    ) {
        return $this->userRef($firestore, $uid)
            ->collection('seatMapTemplates');
    }

    private function authorized(
        array $user,
        string $uid
    ): bool {
        return
            ($user['authSubject'] ?? null) === $uid &&
            ($user['role'] ?? null) === 'seller' &&
            ($user['status'] ?? null) === 'active';
    }

    private function denied(): array
    {
        return [
            'code' => 403,
            'message' => 'Vendedor no autorizado.',
        ];
    }

    private function missing(): array
    {
        return [
            'code' => 404,
            'message' => 'El diseno no existe.',
        ];
    }

    private function conflict(int $revision): array
    {
        return [
            'code' => 409,
            'message' => 'Existe una version mas reciente.',
            'currentRevision' => $revision,
        ];
    }

    private function now(): Timestamp
    {
        return new Timestamp(new DateTimeImmutable());
    }

    private function date(mixed $value): ?string
    {
        return $value instanceof Timestamp
            ? $value->get()->format(DATE_ATOM)
            : null;
    }

    private function format(
        string $id,
        array $data
    ): array {
        if (
            !is_string($data['documentJson'] ?? null) ||
            !is_int($data['revision'] ?? null)
        ) {
            throw new RuntimeException(
                'Diseno almacenado inconsistente.'
            );
        }

        $document = json_decode(
            $data['documentJson'],
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $general = 0;
        $numbered = 0;

        foreach ($document['elements'] as $element) {
            if ($element['kind'] === 'general') {
                $general += (int) ($element['capacity'] ?? 0);
            }

            if ($element['kind'] === 'numbered') {
                $numbered +=
                    (int) $element['rows'] *
                    (int) $element['columns'];
            }
        }

        return [
            'id' => $id,
            'name' => $data['name'],
            'description' => $data['description'] ?? '',
            'schemaVersion' => 1,
            'revision' => $data['revision'],
            'document' => $document,
            'elementCount' => count($document['elements']),
            'capacity' => [
                'general' => $general,
                'numbered' => $numbered,
                'total' => $general + $numbered,
            ],
            'createdAt' => $this->date(
                $data['createdAt'] ?? null
            ),
            'updatedAt' => $this->date(
                $data['updatedAt'] ?? null
            ),
        ];
    }

    private function validateInput(array $input): array
    {
        $validator = Validator::make($input, [
            'name' => [
                'required',
                'string',
                'min:3',
                'max:120',
            ],
            'description' => [
                'sometimes',
                'nullable',
                'string',
                'max:1000',
            ],
            'revision' => [
                'required',
                'integer',
                'min:0',
                'max:2147483646',
            ],
            'document' => [
                'required',
                'array',
            ],
        ]);

        $validator->after(function ($validator) use ($input) {
            if (array_diff(
                array_keys($input),
                ['name', 'description', 'revision', 'document']
            )) {
                $validator->errors()->add(
                    'document',
                    'Campos no permitidos.'
                );
            }

            if (
                is_string($input['name'] ?? null) &&
                mb_strlen(trim($input['name'])) < 3
            ) {
                $validator->errors()->add(
                    'name',
                    'El nombre debe contener al menos tres caracteres.'
                );
            }
        });

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $validated = $this->validator->validate([
            'revision' => $input['revision'],
            'document' => $input['document'],
        ]);

        $document = $validated['document'];

        foreach ($document['elements'] as &$element) {
            // Los disenos reutilizables nunca guardan
            // referencias comerciales de otro evento.
            $element['ticketTypeId'] = null;
        }

        unset($element);

        return [
            'name' => trim($input['name']),
            'description' => trim($input['description'] ?? ''),
            'revision' => $validated['revision'],
            'document' => $document,
        ];
    }

    public function index(
        FirestoreClient $firestore,
        string $uid
    ): array {
        $user = $this->userRef(
            $firestore,
            $uid
        )->snapshot();

        if (
            !$user->exists() ||
            !$this->authorized($user->data(), $uid)
        ) {
            return $this->denied();
        }

        $templates = [];

        foreach (
            $this->collection($firestore, $uid)
                ->orderBy('updatedAt', 'DESC')
                ->limit(51)
                ->documents() as $snapshot
        ) {
            if (!$snapshot->exists()) {
                continue;
            }

            $data = $snapshot->data();

            if (($data['sellerId'] ?? null) !== $uid) {
                continue;
            }

            $templates[] = $this->format(
                $snapshot->id(),
                $data
            );
        }

        return [
            'code' => 200,
            'templates' => array_slice($templates, 0, 50),
            'hasMore' => count($templates) > 50,
        ];
    }

    public function show(
        FirestoreClient $firestore,
        string $uid,
        string $id
    ): array {
        $userRef = $this->userRef($firestore, $uid);

        $ref = $this->collection(
            $firestore,
            $uid
        )->document($id);

        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $userRef,
                $ref,
                $uid,
                $id
            ): array {
                $user = $transaction->snapshot($userRef);

                if (
                    !$user->exists() ||
                    !$this->authorized($user->data(), $uid)
                ) {
                    return $this->denied();
                }

                $snapshot = $transaction->snapshot($ref);

                if (
                    !$snapshot->exists() ||
                    ($snapshot->data()['sellerId'] ?? null) !== $uid
                ) {
                    return $this->missing();
                }

                return [
                    'code' => 200,
                    'template' => $this->format(
                        $id,
                        $snapshot->data()
                    ),
                ];
            }
        );
    }

    public function save(
        FirestoreClient $firestore,
        string $uid,
        array $input,
        ?string $id = null
    ): array {
        $input = $this->validateInput($input);

        $creating = $id === null;

        $collection = $this->collection(
            $firestore,
            $uid
        );

        $ref = $creating
            ? $collection->newDocument()
            : $collection->document($id);

        $id = $ref->id();

        $userRef = $this->userRef($firestore, $uid);

        $auditRef = $firestore
            ->collection('audit_logs')
            ->newDocument();

        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $uid,
                $id,
                $ref,
                $input,
                $creating,
                $userRef,
                $auditRef
            ): array {
                $user = $transaction->snapshot($userRef);

                if (
                    !$user->exists() ||
                    !$this->authorized($user->data(), $uid)
                ) {
                    return $this->denied();
                }

                $snapshot = $transaction->snapshot($ref);

                $previous = $snapshot->exists()
                    ? $snapshot->data()
                    : null;

                if (!$creating && $previous === null) {
                    return $this->missing();
                }

                if (
                    $previous !== null &&
                    ($previous['sellerId'] ?? null) !== $uid
                ) {
                    return $this->missing();
                }

                $revision = $previous['revision'] ?? 0;

                if ($revision !== $input['revision']) {
                    return $this->conflict($revision);
                }

                $now = $this->now();

                $data = [
                    'schemaVersion' => 1,
                    'sellerId' => $uid,
                    'name' => $input['name'],
                    'description' => $input['description'],
                    'revision' => $revision + 1,
                    'documentJson' => json_encode(
                        $input['document'],
                        JSON_THROW_ON_ERROR |
                        JSON_UNESCAPED_UNICODE
                    ),
                    'elementCount' => count(
                        $input['document']['elements']
                    ),
                    'createdAt' => $previous['createdAt'] ?? $now,
                    'updatedAt' => $now,
                ];

                if ($creating) {
                    $transaction->create($ref, $data);
                } else {
                    $transaction->set($ref, $data);
                }

                $transaction->create($auditRef, [
                    'schemaVersion' => 1,
                    'resourceType' => 'seatMapTemplates',
                    'resourceId' => $id,
                    'action' => $creating ? 'created' : 'updated',
                    'actorId' => $uid,
                    'actorRole' => 'seller',
                    'result' => 'success',
                    'previousRevision' => $revision,
                    'newRevision' => $revision + 1,
                    'createdAt' => $now,
                ]);

                return [
                    'code' => $creating ? 201 : 200,
                    'template' => $this->format($id, $data),
                ];
            }
        );
    }

    public function duplicate(
        FirestoreClient $firestore,
        string $uid,
        string $id,
        array $input
    ): array {
        $validated = Validator::make($input, [
            'name' => [
                'required',
                'string',
                'min:3',
                'max:120',
            ],
        ])->validate();

        $source = $this->show(
            $firestore,
            $uid,
            $id
        );

        if ($source['code'] !== 200) {
            return $source;
        }

        $template = $source['template'];

        return $this->save(
            $firestore,
            $uid,
            [
                'name' => $validated['name'],
                'description' => $template['description'],
                'revision' => 0,
                'document' => $template['document'],
            ]
        );
    }

    public function delete(
        FirestoreClient $firestore,
        string $uid,
        string $id,
        array $input
    ): array {
        $validated = Validator::make($input, [
            'revision' => [
                'required',
                'integer',
                'min:1',
                'max:2147483647',
            ],
        ])->validate();

        $userRef = $this->userRef($firestore, $uid);

        $ref = $this->collection(
            $firestore,
            $uid
        )->document($id);

        $auditRef = $firestore
            ->collection('audit_logs')
            ->newDocument();

        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $userRef,
                $ref,
                $auditRef,
                $uid,
                $id,
                $validated
            ): array {
                $user = $transaction->snapshot($userRef);

                if (
                    !$user->exists() ||
                    !$this->authorized($user->data(), $uid)
                ) {
                    return $this->denied();
                }

                $snapshot = $transaction->snapshot($ref);

                if (
                    !$snapshot->exists() ||
                    ($snapshot->data()['sellerId'] ?? null) !== $uid
                ) {
                    return $this->missing();
                }

                $revision = $snapshot->data()['revision'];

                if ($revision !== (int) $validated['revision']) {
                    return $this->conflict($revision);
                }

                $transaction->delete($ref);

                $transaction->create($auditRef, [
                    'schemaVersion' => 1,
                    'resourceType' => 'seatMapTemplates',
                    'resourceId' => $id,
                    'action' => 'deleted',
                    'actorId' => $uid,
                    'actorRole' => 'seller',
                    'result' => 'success',
                    'previousRevision' => $revision,
                    'createdAt' => $this->now(),
                ]);

                return [
                    'code' => 200,
                    'deleted' => true,
                    'id' => $id,
                ];
            }
        );
    }

    public function apply(
        FirestoreClient $firestore,
        string $uid,
        string $eventId,
        array $input
    ): array {
        $validated = Validator::make($input, [
            'templateId' => [
                'required',
                'string',
                'regex:/\A[A-Za-z0-9_-]{1,128}\z/',
            ],
            'templateRevision' => [
                'required',
                'integer',
                'min:1',
            ],
            'revision' => [
                'required',
                'integer',
                'min:0',
                'max:2147483646',
            ],
        ])->validate();

        $source = $this->show(
            $firestore,
            $uid,
            $validated['templateId']
        );

        if ($source['code'] !== 200) {
            return $source;
        }

        $template = $source['template'];

        if (
            $template['revision'] !==
            (int) $validated['templateRevision']
        ) {
            return [
                'code' => 409,
                'message' => 'El diseno seleccionado fue modificado.',
                'currentTemplateRevision' => $template['revision'],
            ];
        }

        $document = $template['document'];

        foreach ($document['elements'] as &$element) {
            $element['ticketTypeId'] = null;
        }

        unset($element);

        // Guardar una copia independiente, conservando
        // permisos y control de revision del evento.
        return $this->seatMaps->save(
            $firestore,
            $uid,
            $eventId,
            [
                'revision' => (int) $validated['revision'],
                'document' => $document,
            ]
        );
    }
}