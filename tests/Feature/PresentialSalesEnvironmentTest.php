<?php

namespace Tests\Feature;

use App\Services\PresentialSalesEnvironment;
use DomainException;
use Tests\TestCase;

class PresentialSalesEnvironmentTest extends TestCase
{
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'FIRESTORE_EMULATOR_HOST',
            'GOOGLE_CLOUD_PROJECT',
        ] as $variable) {
            $this->originalEnvironment[$variable] =
                getenv($variable);
        }
    }

    private function setEmulator(
        ?string $host,
        ?string $project
    ): void {
        putenv(
            $host === null
                ? 'FIRESTORE_EMULATOR_HOST'
                : 'FIRESTORE_EMULATOR_HOST=' . $host
        );

        putenv(
            $project === null
                ? 'GOOGLE_CLOUD_PROJECT'
                : 'GOOGLE_CLOUD_PROJECT=' . $project
        );
    }

    public function test_authorized_emulator_is_enabled(): void
    {
        $this->setEmulator(
            '127.0.0.1:8080',
            'demo-bluepass-hu04'
        );

        config([
            'bluepass.presential_sales_enabled' => false,
        ]);

        $this->assertTrue(
            PresentialSalesEnvironment::isEnabled()
        );

        $this->assertTrue(
            PresentialSalesEnvironment::isSimulation()
        );
    }

    public function test_unexpected_emulator_project_is_blocked(): void
    {
        $this->setEmulator(
            '127.0.0.1:8080',
            'unexpected-project'
        );

        config([
            'bluepass.presential_sales_enabled' => true,
        ]);

        $this->assertFalse(
            PresentialSalesEnvironment::isEnabled()
        );
    }

    public function test_unexpected_emulator_host_is_blocked(): void
    {
        $this->setEmulator(
            '127.0.0.1:9090',
            'demo-bluepass-hu04'
        );

        config([
            'bluepass.presential_sales_enabled' => true,
        ]);

        $this->assertFalse(
            PresentialSalesEnvironment::isEnabled()
        );
    }

    public function test_testing_cannot_enable_real_sales(): void
    {
        $this->setEmulator(null, null);

        config([
            'bluepass.presential_sales_enabled' => true,
        ]);

        $this->assertFalse(
            PresentialSalesEnvironment::isEnabled()
        );

        $this->assertFalse(
            PresentialSalesEnvironment::isSimulation()
        );
    }

    public function test_real_sales_are_disabled_by_default(): void
    {
        $this->setEmulator(null, null);

        $this->app->instance('env', 'local');

        config([
            'bluepass.presential_sales_enabled' => false,
        ]);

        $this->assertFalse(
            PresentialSalesEnvironment::isEnabled()
        );
    }

    public function test_real_sales_can_be_enabled(): void
    {
        $this->setEmulator(null, null);

        $this->app->instance('env', 'local');

        config([
            'bluepass.presential_sales_enabled' => true,
        ]);

        $this->assertTrue(
            PresentialSalesEnvironment::isEnabled()
        );

        $this->assertFalse(
            PresentialSalesEnvironment::isSimulation()
        );
    }

    public function test_disabled_environment_rejects_operations(): void
    {
        $this->setEmulator(null, null);

        config([
            'bluepass.presential_sales_enabled' => false,
        ]);

        $this->expectException(DomainException::class);

        $this->expectExceptionCode(503);

        PresentialSalesEnvironment::ensureEnabled();
    }

    public function test_guest_sales_are_enabled_in_emulator(): void
    {
        $this->setEmulator(
            '127.0.0.1:8080',
            'demo-bluepass-hu04'
        );

        config([
            'bluepass.presential_guest_sales_enabled' => false,
        ]);

        $this->assertTrue(
            PresentialSalesEnvironment::guestSalesEnabled()
        );
    }

    public function test_guest_sales_require_explicit_enablement(): void
    {
        $this->setEmulator(null, null);

        $this->app->instance('env', 'local');

        config([
            'bluepass.presential_sales_enabled' => true,
            'bluepass.presential_guest_sales_enabled' => false,
        ]);

        $this->assertTrue(
            PresentialSalesEnvironment::isEnabled()
        );

        $this->assertFalse(
            PresentialSalesEnvironment::guestSalesEnabled()
        );

        config([
            'bluepass.presential_guest_sales_enabled' => true,
        ]);

        $this->assertTrue(
            PresentialSalesEnvironment::guestSalesEnabled()
        );

        config([
            'bluepass.presential_sales_enabled' => false,
        ]);

        $this->assertFalse(
            PresentialSalesEnvironment::guestSalesEnabled()
        );
    }

    public function test_testing_blocks_real_guest_sales(): void
    {
        $this->setEmulator(null, null);

        config([
            'bluepass.presential_sales_enabled' => true,
            'bluepass.presential_guest_sales_enabled' => true,
        ]);

        $this->assertFalse(
            PresentialSalesEnvironment::guestSalesEnabled()
        );
    }

    public function test_recovery_remains_enabled_without_sales(): void
    {
        $this->setEmulator(null, null);

        $this->app->instance('env', 'local');

        config([
            'bluepass.presential_sales_enabled' => false,
            'bluepass.presential_guest_sales_enabled' => false,
            'bluepass.presential_purchase_recovery_enabled' => true,
        ]);

        $this->assertFalse(
            PresentialSalesEnvironment::isEnabled()
        );

        $this->assertFalse(
            PresentialSalesEnvironment::guestSalesEnabled()
        );

        $this->assertTrue(
            PresentialSalesEnvironment::purchaseRecoveryEnabled()
        );
    }

    public function test_testing_blocks_real_purchase_recovery(): void
    {
        $this->setEmulator(null, null);

        config([
            'bluepass.presential_purchase_recovery_enabled' => true,
        ]);

        $this->assertFalse(
            PresentialSalesEnvironment::purchaseRecoveryEnabled()
        );
    }

    public function test_recovery_is_disabled_by_default(): void
    {
        $this->setEmulator(null, null);

        $this->app->instance('env', 'local');

        config([
            'bluepass.presential_purchase_recovery_enabled' => false,
        ]);

        $this->assertFalse(
            PresentialSalesEnvironment::purchaseRecoveryEnabled()
        );
    }

    protected function tearDown(): void
    {
        foreach (
            $this->originalEnvironment as $key => $value
        ) {
            putenv(
                $value === false
                    ? $key
                    : $key . '=' . $value
            );
        }

        parent::tearDown();
    }
}
