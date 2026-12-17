<?php

namespace Tests\Unit;

use App\Services\FirestoreTransactionService;
use Google\Cloud\Core\Exception\AbortedException;
use Google\Cloud\Firestore\FirestoreClient;
use InvalidArgumentException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class FirestoreTransactionServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        try {
            Mockery::close();
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Ejecutar correctamente una transaccion.
     */
    public function test_successful_transaction_returns_result(): void
    {
        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $callback = static fn () => [
            'success' => true,
        ];

        $firestore->shouldReceive('runTransaction')
            ->once()
            ->with(
                Mockery::type(\Closure::class),
                ['maxRetries' => 1]
            )
            ->andReturn([
                'success' => true,
            ]);

        $service = new FirestoreTransactionService();

        $result = $service->run(
            $firestore,
            $callback
        );

        $this->assertSame(
            ['success' => true],
            $result
        );
    }

    /**
     * Reintentar una transaccion abortada.
     */
    public function test_aborted_transaction_is_retried(): void
    {
        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $callback = static fn () => 'correcto';

        $firestore->shouldReceive('runTransaction')
            ->once()
            ->ordered()
            ->with(
                Mockery::type(\Closure::class),
                ['maxRetries' => 1]
            )
            ->andThrow(
                new AbortedException(
                    'Conflicto temporal'
                )
            );

        $firestore->shouldReceive('runTransaction')
            ->once()
            ->ordered()
            ->with(
                Mockery::type(\Closure::class),
                ['maxRetries' => 1]
            )
            ->andReturn('correcto');

        $result = (new FirestoreTransactionService())
            ->run(
                $firestore,
                $callback
            );

        $this->assertSame(
            'correcto',
            $result
        );
    }

    /**
     * Recuperarse de varios conflictos consecutivos.
     */
    public function test_multiple_aborted_transactions_are_retried(): void
    {
        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $callback = static fn () => true;

        $firestore->shouldReceive('runTransaction')
            ->twice()
            ->ordered()
            ->with(
                Mockery::type(\Closure::class),
                ['maxRetries' => 1]
            )
            ->andThrow(
                new AbortedException(
                    'Conflicto temporal'
                )
            );

        $firestore->shouldReceive('runTransaction')
            ->once()
            ->ordered()
            ->with(
                Mockery::type(\Closure::class),
                ['maxRetries' => 1]
            )
            ->andReturn(true);

        $result = (new FirestoreTransactionService())
            ->run(
                $firestore,
                $callback
            );

        $this->assertTrue($result);
    }

    /**
     * Respetar el limite de intentos.
     */
    public function test_aborted_exception_is_propagated_after_limit(): void
    {
        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $callback = static fn () => true;

        $firestore->shouldReceive('runTransaction')
            ->times(3)
            ->with(
                Mockery::type(\Closure::class),
                ['maxRetries' => 1]
            )
            ->andThrow(
                new AbortedException(
                    'Conflicto persistente'
                )
            );

        $this->expectException(
            AbortedException::class
        );

        $this->expectExceptionMessage(
            'Conflicto persistente'
        );

        (new FirestoreTransactionService())
            ->run(
                $firestore,
                $callback,
                3
            );
    }

    /**
     * No reintentar errores de otro tipo.
     */
    public function test_unexpected_exception_is_not_retried(): void
    {
        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $callback = static fn () => true;

        $firestore->shouldReceive('runTransaction')
            ->once()
            ->with(
                Mockery::type(\Closure::class),
                ['maxRetries' => 1]
            )
            ->andThrow(
                new RuntimeException(
                    'Error inesperado'
                )
            );

        $this->expectException(
            RuntimeException::class
        );

        $this->expectExceptionMessage(
            'Error inesperado'
        );

        (new FirestoreTransactionService())
            ->run(
                $firestore,
                $callback
            );
    }

    /**
     * Permitir un unico intento sin reintentos externos.
     */
    public function test_single_attempt_does_not_retry(): void
    {
        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $callback = static fn () => true;

        $firestore->shouldReceive('runTransaction')
            ->once()
            ->with(
                Mockery::type(\Closure::class),
                ['maxRetries' => 1]
            )
            ->andThrow(
                new AbortedException(
                    'Transaccion abortada'
                )
            );

        $this->expectException(
            AbortedException::class
        );

        (new FirestoreTransactionService())
            ->run(
                $firestore,
                $callback,
                1
            );
    }

    /**
     * Rechazar una cantidad de intentos inferior al minimo.
     */
    public function test_zero_attempts_is_rejected(): void
    {
        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $firestore->shouldNotReceive(
            'runTransaction'
        );

        $this->expectException(
            InvalidArgumentException::class
        );

        (new FirestoreTransactionService())
            ->run(
                $firestore,
                static fn () => true,
                0
            );
    }

    /**
     * Rechazar una cantidad excesiva de intentos.
     */
    public function test_excessive_attempts_are_rejected(): void
    {
        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $firestore->shouldNotReceive(
            'runTransaction'
        );

        $this->expectException(
            InvalidArgumentException::class
        );

        (new FirestoreTransactionService())
            ->run(
                $firestore,
                static fn () => true,
                6
            );
    }

    /**
     * Comprobar el limite predeterminado de cuatro intentos.
     */
    public function test_default_attempt_limit_is_four(): void
    {
        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $callback = static fn () => true;

        $firestore->shouldReceive('runTransaction')
            ->times(4)
            ->with(
                Mockery::type(\Closure::class),
                ['maxRetries' => 1]
            )
            ->andThrow(
                new AbortedException(
                    'Conflicto persistente'
                )
            );

        $this->expectException(
            AbortedException::class
        );

        (new FirestoreTransactionService())
            ->run(
                $firestore,
                $callback
            );
    }
}