<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\RefundEnvironment;
use DomainException;
use Google\Cloud\Firestore\CollectionReference;
use Google\Cloud\Firestore\FirestoreClient;
use Mockery;
use Tests\TestCase;

class RefundEnvironmentTest extends TestCase
{
    private array $environmentBackup = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'FIRESTORE_EMULATOR_HOST',
            'GOOGLE_CLOUD_PROJECT',
        ] as $key) {
            $this->environmentBackup[$key] =
                getenv($key);
        }

        putenv('FIRESTORE_EMULATOR_HOST');
        putenv('GOOGLE_CLOUD_PROJECT');

        $this->app->detectEnvironment(
            fn () => 'local'
        );

        config([
            'bluepass.admin_refund_read_enabled' => false,
            'bluepass.admin_refund_simulation_enabled' => false,
            'bluepass.admin_refund_demo_project' =>
                'bluepass-integration-test',
        ]);
    }

    private function client(
        string $project = 'bluepass-integration-test'
    ): FirestoreClient {
        $client = Mockery::mock(
            FirestoreClient::class
        );

        $client->shouldReceive('collection')
            ->with(Mockery::type('string'))
            ->andReturnUsing(
                function (string $collection) use (
                    $project
                ) {
                    $reference = Mockery::mock(
                        CollectionReference::class
                    );

                    $reference->shouldReceive('name')
                        ->andReturn(
                            "projects/{$project}/databases/(default)/documents/{$collection}"
                        );

                    return $reference;
                }
            );

        return $client;
    }

    private function enableReads(): void
    {
        config([
            'bluepass.admin_refund_read_enabled' => true,
        ]);
    }

    private function enableDecisions(): void
    {
        $this->enableReads();

        config([
            'bluepass.admin_refund_simulation_enabled'
                => true,
        ]);
    }

    private function demoRefund(): array
    {
        return [
            'status' => 'requested',
            'simulation' => true,
            'integrationDemo' => true,
            'refundConfirmed' => false,
            'commercialPolicyConfirmed' => false,
            'reference' => null,
            'completedAt' => null,
        ];
    }

    public function test_reads_are_disabled_by_default(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionCode(503);

        RefundEnvironment::ensureAdminRead(
            $this->client()
        );
    }

    public function test_enabled_reads_use_demo_mode(): void
    {
        $this->enableReads();

        $this->assertSame(
            'integration_demo',
            RefundEnvironment::mode($this->client())
        );
    }

    public function test_project_mismatch_is_rejected(): void
    {
        $this->enableDecisions();

        $this->expectException(DomainException::class);
        $this->expectExceptionCode(503);

        RefundEnvironment::ensureAdminRead(
            $this->client('different-project')
        );
    }

    public function test_production_is_rejected(): void
    {
        $this->enableDecisions();

        $this->app->detectEnvironment(
            fn () => 'production'
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionCode(503);

        RefundEnvironment::ensureAdminDecision(
            $this->client()
        );
    }

    public function test_customer_operations_remain_blocked(): void
    {
        $this->enableDecisions();

        $this->expectException(DomainException::class);
        $this->expectExceptionCode(503);

        RefundEnvironment::ensureCustomer(
            $this->client()
        );
    }

    public function test_reads_do_not_enable_decisions(): void
    {
        $this->enableReads();

        $this->expectException(DomainException::class);
        $this->expectExceptionCode(503);

        RefundEnvironment::ensureAdminDecision(
            $this->client()
        );
    }

    public function test_explicitly_enabled_decisions_are_allowed(): void
    {
        $this->enableDecisions();

        $client = $this->client();

        RefundEnvironment::ensureAdminDecision(
            $client
        );

        $this->assertSame(
            'refunds_demo_audit',
            RefundEnvironment::auditCollection(
                $client
            )
        );
    }

    public function test_commercial_collections_are_isolated(): void
    {
        $this->enableDecisions();

        $client = $this->client();

        $collections = [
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

        foreach ($collections as $source => $expected) {
            $this->assertSame(
                $expected,
                RefundEnvironment::dataCollection(
                    $client,
                    $source
                )
            );
        }
    }

    public function test_unknown_collection_is_rejected(): void
    {
        $this->enableDecisions();

        $this->expectException(DomainException::class);
        $this->expectExceptionCode(409);

        RefundEnvironment::dataCollection(
            $this->client(),
            'unknown_collection'
        );
    }

    public function test_valid_demo_refund_is_accepted(): void
    {
        $this->enableDecisions();

        $client = $this->client();

        RefundEnvironment::ensureDemoRecord(
            $client,
            $this->demoRefund()
        );

        $this->assertTrue(
            RefundEnvironment::isIntegration($client)
        );
    }

    public function test_real_refund_is_rejected(): void
    {
        $this->enableDecisions();

        $refund = $this->demoRefund();

        $refund['integrationDemo'] = false;

        $this->expectException(DomainException::class);
        $this->expectExceptionCode(409);

        RefundEnvironment::ensureDemoRecord(
            $this->client(),
            $refund
        );
    }

    public function test_confirmed_refund_is_rejected(): void
    {
        $this->enableDecisions();

        $refund = $this->demoRefund();

        $refund['refundConfirmed'] = true;

        $this->expectException(DomainException::class);
        $this->expectExceptionCode(409);

        RefundEnvironment::ensureDemoRecord(
            $this->client(),
            $refund
        );
    }

    public function test_completed_refund_is_rejected(): void
    {
        $this->enableDecisions();

        $refund = $this->demoRefund();

        $refund['status'] = 'completed';

        $this->expectException(DomainException::class);
        $this->expectExceptionCode(409);

        RefundEnvironment::ensureDemoRecord(
            $this->client(),
            $refund
        );
    }

    public function test_refund_with_reference_is_rejected(): void
    {
        $this->enableDecisions();

        $refund = $this->demoRefund();

        $refund['reference'] = 'fake-reference';

        $this->expectException(DomainException::class);
        $this->expectExceptionCode(409);

        RefundEnvironment::ensureDemoRecord(
            $this->client(),
            $refund
        );
    }

    protected function tearDown(): void
    {
        try {
            foreach (
                $this->environmentBackup as $key => $value
            ) {
                if ($value === false) {
                    putenv($key);
                } else {
                    putenv($key . '=' . $value);
                }
            }

        } finally {
            parent::tearDown();
        }
    }
}