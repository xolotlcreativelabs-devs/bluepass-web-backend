<?php

declare(strict_types=1);

namespace App\Services;

use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use DateTimeImmutable;

final class AdminInvitationService
{
    public function __construct(
        private FirestoreClient $firestore
    ) {}

    private function run(callable $callback): mixed
    {
        return FirestoreProtectedTransactionRunner::run(
            $this->firestore,
            $callback
        );
    }

    private function invitations()
    {
        return $this->firestore->collection('adminInvitations');
    }

    private function users()
    {
        return $this->firestore->collection('users');
    }

    private function emailHasProfile(
        Transaction $transaction,
        string $email
    ): bool {
        $query = $this->users()
            ->where('email', '=', $email)
            ->limit(1);

        foreach ($transaction->runQuery($query) as $document) {
            if ($document->exists()) {
                return true;
            }
        }

        return false;
    }

    private function audit(
        Transaction $transaction,
        string $action,
        string $id,
        string $actor,
        string $result = 'success'
    ): void {
        $transaction->create(
            $this->firestore->collection('audit_logs')->newDocument(),
            AdminInvitationSecurity::audit(
                $action, $id, $actor, $result
            )
        );
    }

    private function error(int $status, string $message): array
    {
        return [
            'httpStatus' => $status,
            'message' => $message,
        ];
    }

    private function issuerVersion(array $profile): ?string
    {
        $updatedAt = $profile['updatedAt'] ?? null;

        if (!$updatedAt instanceof Timestamp) {
            return null;
        }

        return $updatedAt->get()->format('Y-m-d\TH:i:s.uP');
    }

    private function validIssuer(
        string $uid,
        array $profile,
        array $invitation
    ): bool {
        $version = $this->issuerVersion($profile);
        $expected = $invitation['issuerVersion'] ?? null;

        return AdminInvitationSecurity::activeAdmin($uid, $profile) &&
            $version !== null &&
            is_string($expected) &&
            hash_equals($expected, $version);
    }

    private function pending(array $data, int $now): bool
    {
        return ($data['status'] ?? null) === 'pending' &&
            is_int($data['expiresAt'] ?? null) &&
            $data['expiresAt'] > $now;
    }

    private function publicData(
        string $id,
        array $data
    ): array {
        $status = $data['status'];

        if (
            $status === 'pending' &&
            $data['expiresAt'] <= time()
        ) {
            $status = 'expired';
        }

        return [
            'id' => $id,
            'email' => $data['email'],
            'status' => $status,
            'createdAt' => gmdate(DATE_ATOM, $data['createdAt']),
            'expiresAt' => gmdate(DATE_ATOM, $data['expiresAt']),
        ];
    }

    public function create(
        string $adminId,
        string $email,
        string $token,
        ?string $recipientUid = null
    ): array {
        $id = AdminInvitationSecurity::tokenHash($token);

        $reference = $this->invitations()->document($id);

        $recipientRef = $this->firestore
            ->collection('adminInvitationRecipients')
            ->document(hash('sha256', $email));

        $ownerRef = $this->firestore
            ->collection('adminInvitationOwners')
            ->document($adminId);

        return $this->run(function (
            Transaction $transaction
        ) use (
            $adminId, $email, $id,
            $reference, $recipientRef, $ownerRef, $recipientUid
        ): array {
            $now = time();

            $actor = $transaction->snapshot(
                $this->users()->document($adminId)
            );

            if (
                !$actor->exists() ||
                !AdminInvitationSecurity::activeAdmin(
                    $adminId, $actor->data()
                )
            ) {
                return $this->error(403, 'Administrador no autorizado.');
            }

            // Una identidad de Firebase no equivale a una cuenta
            // registrada en BluePass.
            if ($recipientUid !== null) {
                $recipientProfile = $transaction->snapshot(
                    $this->users()->document($recipientUid)
                );

                if ($recipientProfile->exists()) {
                    return $this->error(
                        409,
                        'El correo ya pertenece a una cuenta registrada.'
                    );
                }
            }

            if ($this->emailHasProfile($transaction, $email)) {
                return $this->error(
                    409,
                    'El correo ya pertenece a una cuenta registrada.'
                );
            }

            $issuerVersion = $this->issuerVersion($actor->data());

            if ($issuerVersion === null) {
                return $this->error(
                    409,
                    'El perfil administrativo requiere actualizacion.'
                );
            }

            $decision = AdminInvitationRateLimiter::inspect(
                $this->firestore,
                $transaction,
                $adminId,
                $email,
                $now
            );

            if (!$decision['allowed']) {
                $this->audit(
                    $transaction,
                    'admin_invitation_rate_limited',
                    $id,
                    $adminId,
                    'blocked'
                );

                return [
                    'httpStatus' => 429,
                    'message' => 'Has enviado demasiadas invitaciones. Intentalo mas tarde.',
                    'code' => 'ADMIN_INVITATION_RATE_LIMIT',
                    'limit' => $decision['limit'],
                    'remaining' => 0,
                    'retryAfter' => $decision['retryAfter'],
                ];
            }

            $recipient = $transaction->snapshot($recipientRef);
            $owner = $transaction->snapshot($ownerRef);

            $previousId = $recipient->exists()
                ? ($recipient->data()['invitationId'] ?? null)
                : null;

            if (AdminInvitationSecurity::validId($previousId)) {
                $previous = $transaction->snapshot(
                    $this->invitations()->document($previousId)
                );

                if (
                    $previous->exists() &&
                    $this->pending($previous->data(), $now)
                ) {
                    return $this->error(
                        409,
                        'Ya existe una invitacion activa para este correo.'
                    );
                }
            }

            $history = $owner->exists()
                ? ($owner->data()['invitationIds'] ?? [])
                : [];

            $active = [];

            foreach ($history as $previous) {
                if (!AdminInvitationSecurity::validId($previous)) {
                    continue;
                }

                $snapshot = $transaction->snapshot(
                    $this->invitations()->document($previous)
                );

                if (
                    $snapshot->exists() &&
                    $this->pending($snapshot->data(), $now)
                ) {
                    $active[] = $previous;
                }
            }

            if (
                count($active) >= (int) config(
                    'bluepass_admin_invitations.max_active_per_administrator',
                    5
                )
            ) {
                return $this->error(
                    409,
                    'Has alcanzado el limite de invitaciones activas.'
                );
            }

            $data = [
                'email' => $email,
                'recipientUid' => $recipientUid,
                'createdBy' => $adminId,
                'issuerVersion' => $issuerVersion,
                'status' => 'pending',
                'createdAt' => $now,
                'expiresAt' => $now + (int) config(
                    'bluepass_admin_invitations.expiration_seconds',
                    900
                ),
                'acceptedBy' => null,
                'acceptedAt' => null,
                'revokedAt' => null,
            ];

            $active[] = $id;

            AdminInvitationRateLimiter::consume(
                $transaction, $decision
            );

            $transaction->create($reference, $data);

            $transaction->set($recipientRef, [
                'invitationId' => $id,
            ]);

            $transaction->set($ownerRef, [
                'invitationIds' => $active,
            ]);

            $this->audit(
                $transaction,
                'admin_invitation_created',
                $id,
                $adminId
            );

            return [
                'httpStatus' => 201,
                'message' => 'Invitacion creada.',
                'invitation' => $this->publicData($id, $data),
            ];
        });
    }

    public function index(string $adminId): array
    {
        $items = [];

        $documents = $this->invitations()
            ->where('createdBy', '=', $adminId)
            ->limit(100)
            ->documents();

        foreach ($documents as $document) {
            if ($document->exists()) {
                $items[] = $this->publicData(
                    $document->id(),
                    $document->data()
                );
            }
        }

        usort(
            $items,
            static fn (array $a, array $b): int =>
                strcmp($b['createdAt'], $a['createdAt'])
        );

        return [
            'httpStatus' => 200,
            'invitations' => $items,
            'count' => count($items),
        ];
    }

    public function revoke(
        string $adminId,
        string $id,
        bool $deliveryFailed = false
    ): array {
        return $this->run(function (
            Transaction $transaction
        ) use ($adminId, $id, $deliveryFailed): array {
            $reference = $this->invitations()->document($id);

            $actor = $transaction->snapshot(
                $this->users()->document($adminId)
            );

            $snapshot = $transaction->snapshot($reference);

            if (
                !$deliveryFailed &&
                (
                    !$actor->exists() ||
                    !AdminInvitationSecurity::activeAdmin(
                        $adminId, $actor->data()
                    )
                )
            ) {
                return $this->error(403, 'Administrador no autorizado.');
            }

            if (
                !$snapshot->exists() ||
                ($snapshot->data()['createdBy'] ?? null) !== $adminId
            ) {
                return $this->error(404, 'Invitacion no encontrada.');
            }

            $data = $snapshot->data();

            if (($data['status'] ?? null) !== 'pending') {
                return $this->error(
                    409, 'La invitacion ya no esta disponible.'
                );
            }

            $transaction->update($reference, [
                [
                    'path' => 'status',
                    'value' => $deliveryFailed
                        ? 'delivery_failed'
                        : 'revoked',
                ],
                [
                    'path' => 'revokedAt',
                    'value' => time(),
                ],
            ]);

            $this->audit(
                $transaction,
                $deliveryFailed
                    ? 'admin_invitation_delivery_failed'
                    : 'admin_invitation_revoked',
                $id,
                $adminId,
                $deliveryFailed ? 'failed' : 'success'
            );

            return [
                'httpStatus' => 200,
                'message' => 'Invitacion cancelada.',
            ];
        });
    }

    public function validateToken(string $token): array
    {
        $id = AdminInvitationSecurity::tokenHash($token);

        $snapshot = $this->invitations()
            ->document($id)
            ->snapshot();

        if (
            !$snapshot->exists() ||
            !$this->pending($snapshot->data(), time())
        ) {
            return $this->error(
                410, 'Invitacion invalida o expirada.'
            );
        }

        $data = $snapshot->data();

        $issuer = $this->users()
            ->document($data['createdBy'])
            ->snapshot();

        if (
            !$issuer->exists() ||
            !$this->validIssuer(
                $data['createdBy'], $issuer->data(), $data
            )
        ) {
            return $this->error(
                410, 'Invitacion invalida o expirada.'
            );
        }

        return [
            'httpStatus' => 200,
            'valid' => true,
            'expiresAt' => gmdate(DATE_ATOM, $data['expiresAt']),
        ];
    }

    public function accept(
        string $token,
        array $identity,
        string $name
    ): array {
        $id = AdminInvitationSecurity::tokenHash($token);

        return $this->run(function (
            Transaction $transaction
        ) use ($id, $identity, $name): array {
            $reference = $this->invitations()->document($id);
            $snapshot = $transaction->snapshot($reference);

            if (
                !$snapshot->exists() ||
                !$this->pending($snapshot->data(), time())
            ) {
                return $this->error(
                    410, 'Invitacion invalida o expirada.'
                );
            }

            $data = $snapshot->data();
            $uid = $identity['uid'];

            $expectedUid = $data['recipientUid'] ?? null;

            if (
                $expectedUid !== null &&
                (
                    !is_string($expectedUid) ||
                    !hash_equals($expectedUid, $uid)
                )
            ) {
                return $this->error(
                    403,
                    'La identidad no corresponde a la invitacion.'
                );
            }

            if (
                !hash_equals(
                    $data['email'],
                    $identity['email']
                )
            ) {
                return $this->error(
                    403, 'El correo no corresponde a la invitacion.'
                );
            }

            $issuer = $transaction->snapshot(
                $this->users()->document($data['createdBy'])
            );

            if (
                !$issuer->exists() ||
                !$this->validIssuer(
                    $data['createdBy'], $issuer->data(), $data
                )
            ) {
                return $this->error(
                    410, 'Invitacion invalida o expirada.'
                );
            }

            $userRef = $this->users()->document($uid);
            $user = $transaction->snapshot($userRef);

            if ($user->exists()) {
                return $this->error(
                    409, 'La identidad ya tiene un perfil registrado.'
                );
            }

            if ($this->emailHasProfile(
                $transaction,
                $identity['email']
            )) {
                return $this->error(
                    409,
                    'El correo ya pertenece a una cuenta registrada.'
                );
            }

            $now = new Timestamp(new DateTimeImmutable());

            $transaction->create($userRef, [
                'name' => $name,
                'email' => $identity['email'],
                'authSubject' => $uid,
                'role' => 'admin',
                'status' => 'active',
                'createdAt' => $now,
                'updatedAt' => $now,
            ]);

            $transaction->update($reference, [
                ['path' => 'status', 'value' => 'accepted'],
                ['path' => 'acceptedBy', 'value' => $uid],
                ['path' => 'acceptedAt', 'value' => time()],
            ]);

            $this->audit(
                $transaction,
                'admin_invitation_accepted',
                $id,
                $uid
            );

            return [
                'httpStatus' => 201,
                'message' => 'Cuenta administrativa creada correctamente.',
                'user' => [
                    'id' => $uid,
                    'name' => $name,
                    'email' => $identity['email'],
                    'role' => 'admin',
                    'status' => 'active',
                ],
            ];
        });
    }
}
