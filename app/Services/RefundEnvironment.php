<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use Google\Cloud\Firestore\FirestoreClient;

final class RefundEnvironment
{
    private const DEMO_COLLECTIONS = [
        'refunds' => 'refunds_demo',
        'audit_logs' => 'refunds_demo_audit',
        'orders' => 'refunds_demo_orders',
        'events' => 'refunds_demo_events',
        'users' => 'refunds_demo_users',
        'tickets' => 'refunds_demo_tickets',
        'payments' => 'refunds_demo_payments',
        'paymentReferences' =>
            'refunds_demo_payment_references',
    ];

    public static function isEmulator(
        FirestoreClient $firestore
    ): bool {
        return app()->environment('testing') &&
            getenv('FIRESTORE_EMULATOR_HOST')
                === '127.0.0.1:8080' &&
            getenv('GOOGLE_CLOUD_PROJECT')
                === 'demo-bluepass-hu04' &&
            $firestore->collection('refunds')->name()
                === 'projects/demo-bluepass-hu04/databases/(default)/documents/refunds';
    }

    public static function isDemoEmulator(
        FirestoreClient $firestore
    ): bool {
        return self::isEmulator($firestore) &&
            config(
                'bluepass.admin_refund_demo_emulator',
                false
            ) === true;
    }

    public static function isIntegration(
        FirestoreClient $firestore
    ): bool {
        if (!app()->environment(['local', 'staging'])) {
            return false;
        }

        $emulator = getenv('FIRESTORE_EMULATOR_HOST');

        if ($emulator !== false && $emulator !== '') {
            return false;
        }

        if (
            config(
                'bluepass.admin_refund_read_enabled',
                false
            ) !== true
        ) {
            return false;
        }

        $project = config(
            'bluepass.admin_refund_demo_project'
        );

        if (
            !is_string($project) ||
            preg_match(
                '/\A[a-z][a-z0-9-]{4,28}[a-z0-9]\z/',
                $project
            ) !== 1
        ) {
            return false;
        }

        return $firestore
            ->collection('refunds_demo')
            ->name()
            === "projects/{$project}/databases/(default)/documents/refunds_demo";
    }

    public static function usesDemoCollections(
        FirestoreClient $firestore
    ): bool {
        return self::isDemoEmulator($firestore) ||
            self::isIntegration($firestore);
    }

    public static function ensureCustomer(
        FirestoreClient $firestore
    ): void {
        if (
            !self::isEmulator($firestore) ||
            self::isDemoEmulator($firestore)
        ) {
            throw new DomainException(
                'El servicio de devoluciones aun no esta habilitado.',
                503
            );
        }
    }

    public static function ensureAdminRead(
        FirestoreClient $firestore
    ): void {
        if (
            !self::isEmulator($firestore) &&
            !self::isIntegration($firestore)
        ) {
            throw new DomainException(
                'La consulta administrativa de devoluciones no esta habilitada.',
                503
            );
        }
    }

    public static function ensureAdminDecision(
        FirestoreClient $firestore
    ): void {
        self::ensureAdminRead($firestore);

        if (self::isEmulator($firestore)) {
            return;
        }

        if (
            config(
                'bluepass.admin_refund_simulation_enabled',
                false
            ) !== true
        ) {
            throw new DomainException(
                'Las decisiones simuladas no estan habilitadas.',
                503
            );
        }
    }

    public static function dataCollection(
        FirestoreClient $firestore,
        string $collection
    ): string {
        self::ensureAdminRead($firestore);

        if (!array_key_exists(
            $collection,
            self::DEMO_COLLECTIONS
        )) {
            throw new DomainException(
                'Coleccion de devoluciones no autorizada.',
                409
            );
        }

        return self::usesDemoCollections($firestore)
            ? self::DEMO_COLLECTIONS[$collection]
            : $collection;
    }

    public static function collection(
        FirestoreClient $firestore
    ): string {
        return self::dataCollection(
            $firestore,
            'refunds'
        );
    }

    public static function auditCollection(
        FirestoreClient $firestore
    ): string {
        self::ensureAdminDecision($firestore);

        return self::dataCollection(
            $firestore,
            'audit_logs'
        );
    }

    public static function mode(
        FirestoreClient $firestore
    ): string {
        self::ensureAdminRead($firestore);

        if (self::isDemoEmulator($firestore)) {
            return 'integration_demo_emulator';
        }

        return self::isEmulator($firestore)
            ? 'emulator'
            : 'integration_demo';
    }

    public static function ensureDemoRecord(
        FirestoreClient $firestore,
        array $refund
    ): void {
        self::ensureAdminRead($firestore);

        if (!self::usesDemoCollections($firestore)) {
            return;
        }

        if (
            ($refund['simulation'] ?? null) !== true ||
            ($refund['integrationDemo'] ?? null) !== true ||
            ($refund['refundConfirmed'] ?? null) !== false ||
            ($refund['commercialPolicyConfirmed'] ?? null) !== false ||
            !array_key_exists('reference', $refund) ||
            $refund['reference'] !== null ||
            !array_key_exists('completedAt', $refund) ||
            $refund['completedAt'] !== null ||
            !in_array(
                $refund['status'] ?? null,
                ['requested', 'approved', 'rejected'],
                true
            )
        ) {
            throw new DomainException(
                'La solicitud no pertenece al entorno de integracion.',
                409
            );
        }
    }

    public static function ensureDemoDocument(
        FirestoreClient $firestore,
        array $document
    ): void {
        self::ensureAdminRead($firestore);

        if (!self::usesDemoCollections($firestore)) {
            return;
        }

        if (
            ($document['simulation'] ?? null) !== true ||
            ($document['integrationDemo'] ?? null) !== true ||
            ($document['demoDataset'] ?? null)
                !== 'bp-refund-demo-v1'
        ) {
            throw new DomainException(
                'El documento no pertenece al conjunto de demostracion.',
                409
            );
        }
    }
}