<?php

namespace Tests\Unit;

use App\Services\PresentialBuyerService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class PresentialBuyerServiceTest extends TestCase
{
    private PresentialBuyerService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new PresentialBuyerService();
    }

    public function test_legacy_registered_buyer(): void
    {
        $buyer = $this->service->normalize([
            'buyerId' => 'customer-123',
            'items' => [],
        ]);

        $this->assertSame('registered', $buyer['mode']);
        $this->assertSame('customer-123', $buyer['id']);
    }

    public function test_explicit_registered_buyer(): void
    {
        $buyer = $this->service->normalize([
            'buyerMode' => 'registered',
            'buyerId' => 'customer-123',
            'items' => [],
        ]);

        $this->assertSame('registered', $buyer['mode']);
        $this->assertSame('customer-123', $buyer['id']);
    }

    public function test_guest_email_is_normalized(): void
    {
        $buyer = $this->service->normalize([
            'buyerMode' => 'guest',
            'buyerName' => ' Juan Perez ',
            'buyerEmail' => ' JUAN@EXAMPLE.COM ',
            'items' => [],
        ]);

        $this->assertSame('guest', $buyer['mode']);
        $this->assertSame('Juan Perez', $buyer['name']);
        $this->assertSame('juan@example.com', $buyer['email']);
        $this->assertNull($buyer['id']);
    }

    public function test_guest_name_is_optional(): void
    {
        $buyer = $this->service->normalize([
            'buyerMode' => 'guest',
            'buyerEmail' => 'juan@example.com',
            'items' => [],
        ]);

        $this->assertSame('Invitado', $buyer['name']);
    }

    public function test_anonymous_buyer_requires_no_email(): void
    {
        $buyer = $this->service->normalize([
            'buyerMode' => 'anonymous',
            'items' => [],
        ]);

        $this->assertSame('anonymous', $buyer['mode']);
        $this->assertSame('', $buyer['email']);
        $this->assertNull($buyer['id']);
    }

    public function test_guest_requires_valid_email(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->normalize([
            'buyerMode' => 'guest',
            'buyerEmail' => 'correo-invalido',
            'items' => [],
        ]);
    }

    public function test_guest_requires_email(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->normalize([
            'buyerMode' => 'guest',
            'items' => [],
        ]);
    }

    public function test_invalid_mode_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->normalize([
            'buyerMode' => 'invalid',
            'items' => [],
        ]);
    }

    public function test_registered_buyer_requires_id(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->normalize([
            'buyerMode' => 'registered',
            'items' => [],
        ]);
    }

    public function test_internal_id_cannot_be_registered_buyer(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->normalize([
            'buyerMode' => 'registered',
            'buyerId' => $this->service->internalId('order-123'),
            'items' => [],
        ]);
    }

    public function test_guest_cannot_supply_account_id(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->normalize([
            'buyerMode' => 'guest',
            'buyerId' => 'another-customer',
            'buyerEmail' => 'juan@example.com',
            'items' => [],
        ]);
    }

    public function test_anonymous_cannot_supply_email(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->normalize([
            'buyerMode' => 'anonymous',
            'buyerEmail' => 'juan@example.com',
            'items' => [],
        ]);
    }

    public function test_internal_id_is_stable_and_unique(): void
    {
        $first = $this->service->internalId('order-1');
        $second = $this->service->internalId('order-2');

        $this->assertSame(
            $first,
            $this->service->internalId('order-1')
        );

        $this->assertNotSame($first, $second);

        $this->assertTrue(
            PresentialBuyerService::isInternalId($first)
        );

        $this->assertLessThanOrEqual(128, strlen($first));
    }

    public function test_valid_guest_order(): void
    {
        $input = $this->service->normalize([
            'buyerMode' => 'guest',
            'buyerName' => 'Juan Perez',
            'buyerEmail' => 'juan@example.com',
            'items' => [],
        ]);

        $buyer = $this->service->unassignedBuyer(
            $input,
            'order-123'
        );

        $this->assertTrue(
            $this->service->validUnassignedOrder([
                'channel' => 'presencial',
                'buyerMode' => 'guest',
                'userId' => $buyer['id'],
                'buyer' => $buyer,
            ], 'order-123')
        );
    }

    public function test_valid_anonymous_order(): void
    {
        $input = $this->service->normalize([
            'buyerMode' => 'anonymous',
            'items' => [],
        ]);

        $buyer = $this->service->unassignedBuyer(
            $input,
            'order-123'
        );

        $this->assertTrue(
            $this->service->validUnassignedOrder([
                'channel' => 'presencial',
                'buyerMode' => 'anonymous',
                'userId' => $buyer['id'],
                'buyer' => $buyer,
            ], 'order-123')
        );
    }

    public function test_guest_reference_cannot_belong_to_another_order(): void
    {
        $input = $this->service->normalize([
            'buyerMode' => 'guest',
            'buyerEmail' => 'juan@example.com',
            'items' => [],
        ]);

        $buyer = $this->service->unassignedBuyer(
            $input,
            'order-1'
        );

        $this->assertFalse(
            $this->service->validUnassignedOrder([
                'channel' => 'presencial',
                'buyerMode' => 'guest',
                'userId' => $buyer['id'],
                'buyer' => $buyer,
            ], 'order-2')
        );
    }

    public function test_claimed_order_is_not_unassigned(): void
    {
        $input = $this->service->normalize([
            'buyerMode' => 'guest',
            'buyerEmail' => 'juan@example.com',
            'items' => [],
        ]);

        $buyer = $this->service->unassignedBuyer(
            $input,
            'order-123'
        );

        $this->assertFalse(
            $this->service->validUnassignedOrder([
                'channel' => 'presencial',
                'buyerMode' => 'guest',
                'userId' => $buyer['id'],
                'buyer' => $buyer,
                'claimedAt' => '2026-12-09T18:00:00Z',
            ], 'order-123')
        );
    }

    public function test_fingerprint_detects_email_changes(): void
    {
        $first = $this->service->normalize([
            'buyerMode' => 'guest',
            'buyerEmail' => 'juan@example.com',
            'items' => [],
        ]);

        $second = $this->service->normalize([
            'buyerMode' => 'guest',
            'buyerEmail' => 'otro@example.com',
            'items' => [],
        ]);

        $this->assertNotSame(
            $this->service->fingerprint($first),
            $this->service->fingerprint($second)
        );
    }

    public function test_fingerprint_accepts_normalized_email(): void
    {
        $first = $this->service->normalize([
            'buyerMode' => 'guest',
            'buyerEmail' => 'JUAN@EXAMPLE.COM',
            'items' => [],
        ]);

        $second = $this->service->normalize([
            'buyerMode' => 'guest',
            'buyerEmail' => 'juan@example.com',
            'items' => [],
        ]);

        $this->assertSame(
            $this->service->fingerprint($first),
            $this->service->fingerprint($second)
        );
    }
}
