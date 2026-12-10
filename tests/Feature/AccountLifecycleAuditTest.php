<?php

namespace Tests\Feature;

use App\Services\AuditLogger;
use Tests\TestCase;

class AccountLifecycleAuditTest extends TestCase
{
    public function test_customer_registration_audit_is_normalized(): void
    {
        $audit = (new AuditLogger())->prepareAccountLifecycle(
            'account_registration',
            'customer-test'
        );

        $this->assertNotNull($audit);

        $this->assertSame(
            'account_registration',
            $audit['action']
        );

        $this->assertSame('users', $audit['resourceType']);
        $this->assertSame('customer-test', $audit['resourceId']);
        $this->assertSame('customer-test', $audit['actorId']);
        $this->assertSame('customer', $audit['actorRole']);
        $this->assertSame('success', $audit['result']);
        $this->assertSame(1, $audit['schemaVersion']);
        $this->assertArrayHasKey('createdAt', $audit);

        $this->assertSame(
            ['role', 'status'],
            $audit['changedFields']
        );
    }

    public function test_customer_deletion_audit_is_normalized(): void
    {
        $audit = (new AuditLogger())->prepareAccountLifecycle(
            'account_deletion',
            'customer-test'
        );

        $this->assertNotNull($audit);

        $this->assertSame(
            'account_deletion',
            $audit['action']
        );

        $this->assertSame('users', $audit['resourceType']);
        $this->assertSame('customer-test', $audit['resourceId']);
        $this->assertSame('customer-test', $audit['actorId']);
        $this->assertSame('customer', $audit['actorRole']);
        $this->assertSame('success', $audit['result']);
        $this->assertSame(1, $audit['schemaVersion']);
        $this->assertArrayHasKey('createdAt', $audit);
    }

    public function test_unknown_account_action_is_rejected(): void
    {
        $logger = new AuditLogger();

        foreach ([
            'updated',
            'published',
            'admin_override',
            'unknown',
        ] as $action) {
            $this->assertNull(
                $logger->prepareAccountLifecycle(
                    $action,
                    'customer-test'
                )
            );
        }
    }

    public function test_invalid_account_identifiers_are_rejected(): void
    {
        $logger = new AuditLogger();

        foreach ([
            '',
            ' ',
            'private@example.test',
            'users/customer',
            str_repeat('x', 129),
        ] as $uid) {
            $this->assertNull(
                $logger->prepareAccountLifecycle(
                    'account_registration',
                    $uid
                )
            );
        }
    }

    public function test_account_audit_excludes_sensitive_information(): void
    {
        $audit = (new AuditLogger())->prepareAccountLifecycle(
            'account_registration',
            'customer-test'
        );

        $this->assertEqualsCanonicalizing(
            [
                'action',
                'resourceType',
                'resourceId',
                'actorId',
                'actorRole',
                'changedFields',
                'result',
                'schemaVersion',
                'createdAt',
            ],
            array_keys($audit)
        );

        foreach ([
            'name',
            'email',
            'password',
            'idToken',
            'authorization',
            'qrValue',
            'cardNumber',
        ] as $field) {
            $this->assertArrayNotHasKey($field, $audit);
            $this->assertNotContains(
                $field,
                $audit['changedFields']
            );
        }
    }

    public function test_customer_cannot_use_administrative_audit(): void
    {
        $audit = (new AuditLogger())->prepare(
            'updated',
            'users',
            'customer-test',
            'customer-test',
            'customer',
            ['role', 'status']
        );

        $this->assertNull($audit);
    }

    public function test_admin_audit_remains_available(): void
    {
        $audit = (new AuditLogger())->prepare(
            'updated',
            'users',
            'customer-test',
            'admin-test',
            'admin',
            ['role', 'status']
        );

        $this->assertNotNull($audit);
        $this->assertSame('admin', $audit['actorRole']);
        $this->assertSame('success', $audit['result']);
    }
}