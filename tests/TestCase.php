<?php

namespace Tests;

use App\Services\FirestoreAtomicTransactionGuard;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\TestingFirestoreAtomicTransactionGuard;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(
            FirestoreAtomicTransactionGuard::class,
            TestingFirestoreAtomicTransactionGuard::class
        );
    }
}