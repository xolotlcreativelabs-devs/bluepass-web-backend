<?php

namespace Tests\Feature;

use App\Services\AuditLogger;
use Tests\TestCase;

class StaffAssignmentAuditTest extends TestCase
{
    public function test_admin_can_prepare_assignment_audit(): void
    {
        $audit = (new AuditLogger())
            ->prepareStaffAssignment(
                'created',
                'evento-prueba',
                'vendedor-prueba',
                'personal-prueba',
                'admin-prueba',
                'admin'
            );

        $this->assertIsArray($audit);

        $this->assertSame(
            'created',
            $audit['action']
        );

        $this->assertSame(
            'staffAssignments',
            $audit['resourceType']
        );

        $this->assertSame(
            'evento-prueba:personal-prueba',
            $audit['resourceId']
        );

        $this->assertSame(
            'evento-prueba',
            $audit['eventId']
        );

        $this->assertSame(
            'vendedor-prueba',
            $audit['sellerId']
        );

        $this->assertSame(
            'personal-prueba',
            $audit['staffId']
        );

        $this->assertSame(
            'admin-prueba',
            $audit['actorId']
        );

        $this->assertSame(
            'admin',
            $audit['actorRole']
        );

        $this->assertSame(
            ['staffId', 'status'],
            $audit['changedFields']
        );

        $this->assertNotNull(
            $audit['createdAt']
        );
    }

    public function test_admin_can_prepare_revocation_audit(): void
    {
        $audit = (new AuditLogger())
            ->prepareStaffAssignment(
                'revoked',
                'evento-prueba',
                'vendedor-prueba',
                'personal-prueba',
                'admin-prueba',
                'admin'
            );

        $this->assertIsArray($audit);

        $this->assertSame(
            'revoked',
            $audit['action']
        );

        $this->assertSame(
            ['status'],
            $audit['changedFields']
        );
    }

    public function test_seller_cannot_prepare_assignment_audit(): void
    {
        $audit = (new AuditLogger())
            ->prepareStaffAssignment(
                'created',
                'evento-prueba',
                'vendedor-prueba',
                'personal-prueba',
                'vendedor-prueba',
                'seller'
            );

        $this->assertNull($audit);
    }

    public function test_unauthorized_roles_cannot_prepare_audit(): void
    {
        $logger = new AuditLogger();

        foreach (['customer', 'staff'] as $role) {
            $audit = $logger
                ->prepareStaffAssignment(
                    'created',
                    'evento-prueba',
                    'vendedor-prueba',
                    'personal-prueba',
                    'usuario-prueba',
                    $role
                );

            $this->assertNull($audit);
        }
    }

    public function test_unknown_action_is_rejected(): void
    {
        $audit = (new AuditLogger())
            ->prepareStaffAssignment(
                'deleted',
                'evento-prueba',
                'vendedor-prueba',
                'personal-prueba',
                'admin-prueba',
                'admin'
            );

        $this->assertNull($audit);
    }

    public function test_invalid_identifiers_are_rejected(): void
    {
        $logger = new AuditLogger();

        $this->assertNull(
            $logger->prepareStaffAssignment(
                'created',
                '../evento',
                'vendedor-prueba',
                'personal-prueba',
                'admin-prueba',
                'admin'
            )
        );

        $this->assertNull(
            $logger->prepareStaffAssignment(
                'created',
                'evento-prueba',
                '',
                'personal-prueba',
                'admin-prueba',
                'admin'
            )
        );

        $this->assertNull(
            $logger->prepareStaffAssignment(
                'created',
                'evento-prueba',
                'vendedor-prueba',
                '',
                'admin-prueba',
                'admin'
            )
        );
    }

    public function test_revocation_is_not_allowed_for_other_resources(): void
    {
        $logger = new AuditLogger();

        foreach ([
            'events',
            'news',
            'reviews',
            'users',
        ] as $resource) {
            $this->assertNull(
                $logger->prepare(
                    'revoked',
                    $resource,
                    'recurso-prueba',
                    'admin-prueba',
                    'admin',
                    ['status']
                )
            );
        }
    }

    public function test_assignment_audit_filters_sensitive_fields(): void
    {
        $audit = (new AuditLogger())->prepare(
            'created',
            'staffAssignments',
            'evento-prueba:personal-prueba',
            'admin-prueba',
            'admin',
            [
                'staffId',
                'status',
                'password',
                'token',
                'email',
                'secret',
                'staffId',
            ]
        );

        $this->assertIsArray($audit);

        $this->assertSame(
            ['staffId', 'status'],
            $audit['changedFields']
        );
    }

    public function test_assignment_requires_authorized_fields(): void
    {
        $audit = (new AuditLogger())->prepare(
            'created',
            'staffAssignments',
            'evento-prueba:personal-prueba',
            'admin-prueba',
            'admin',
            [
                'password',
                'token',
            ]
        );

        $this->assertNull($audit);
    }
}