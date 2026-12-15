<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\UserProfileController;
use App\Services\AuditLogger;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\Request;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use Tests\TestCase;

class SellerProfileAuditTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $userIds = [];

    private string $sellerId;

    protected function setUp(): void
    {
        parent::setUp();

        // Impedir conexiones con Firebase real.
        if (
            getenv('FIRESTORE_EMULATOR_HOST')
                !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT')
                !== 'demo-bluepass-hu04'
        ) {
            $this->fail(
                'Estas pruebas requieren Firestore Emulator.'
            );
        }

        $this->firestore = new FirestoreClient([
            'projectId' => 'demo-bluepass-hu04',
            'transport' => 'rest',
        ]);

        $this->app->instance(
            FirestoreClient::class,
            $this->firestore
        );

        $this->sellerId = $this->createUser(
            'seller'
        );

        $this->authenticate(
            $this->sellerId
        );
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->firestore)) {
                foreach ($this->userIds as $userId) {
                    $audits = $this->firestore
                        ->collection('audit_logs')
                        ->where(
                            'actorId',
                            '=',
                            $userId
                        )
                        ->documents();

                    foreach ($audits as $audit) {
                        if ($audit->exists()) {
                            $audit->reference()->delete();
                        }
                    }

                    $this->firestore
                        ->collection('users')
                        ->document($userId)
                        ->delete();
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    private function createUser(
        string $role
    ): string {
        $id = 'seller-profile-audit-' .
            bin2hex(random_bytes(8));

        $this->userIds[] = $id;

        $now = new Timestamp(
            new DateTimeImmutable()
        );

        $this->firestore
            ->collection('users')
            ->document($id)
            ->create([
                'name' => 'Nombre original',
                'email' => $id . '@example.com',
                'authSubject' => $id,
                'role' => $role,
                'status' => 'active',
                'createdAt' => $now,
                'updatedAt' => $now,
            ]);

        return $id;
    }

    private function authenticate(
        string $uid
    ): void {
        $token = Mockery::mock(
            UnencryptedToken::class
        );

        $token->shouldReceive('claims')
            ->andReturn(
                new DataSet([
                    'sub' => $uid,
                    'auth_time' => time() - 60,
                ], '')
            );

        $user = UserRecord::fromResponseData([
            'localId' => $uid,
            'email' => $uid . '@example.com',
            'emailVerified' => true,
            'disabled' => false,
            'createdAt' => '2026-11-12T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('seller-audit-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(
            Auth::class,
            $auth
        );

        $this->withToken(
            'seller-audit-test-token'
        );
    }

    private function readProfile(
        ?string $uid = null
    ): array {
        $uid ??= $this->sellerId;

        return $this->firestore
            ->collection('users')
            ->document($uid)
            ->snapshot()
            ->data();
    }

    private function readAudits(
        ?string $uid = null
    ): array {
        $uid ??= $this->sellerId;

        $documents = $this->firestore
            ->collection('audit_logs')
            ->where(
                'actorId',
                '=',
                $uid
            )
            ->documents();

        $audits = [];

        foreach ($documents as $document) {
            if ($document->exists()) {
                $audits[] = $document->data();
            }
        }

        return $audits;
    }

    private function updateName(
        string $name = 'Nombre actualizado',
        string $endpoint = '/api/seller/profile'
    ) {
        return $this->patchJson(
            $endpoint,
            [
                'name' => $name,
            ]
        );
    }

    /**
     * Simular un cambio de cuenta posterior al middleware.
     */
    private function updateWithStaleProfile(
        array $profile
    ) {
        $request = Request::create(
            '/api/seller/profile',
            'PATCH',
            [
                'name' => 'Nombre actualizado',
            ]
        );

        $request->attributes->set(
            'firebase_uid',
            $this->sellerId
        );

        $request->attributes->set(
            'firebase_role',
            'seller'
        );

        $request->attributes->set(
            'firebase_profile',
            $profile
        );

        return (new UserProfileController())
            ->update(
                $request,
                $this->firestore
            );
    }

    public function test_seller_profile_update_creates_audit(): void
    {
        $this->updateName()
            ->assertStatus(200)
            ->assertJsonPath('changed', true)
            ->assertJsonPath(
                'user.name',
                'Nombre actualizado'
            );

        $this->assertSame(
            'Nombre actualizado',
            $this->readProfile()['name']
        );

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $audit = $audits[0];

        $this->assertSame(
            'updated',
            $audit['action']
        );

        $this->assertSame(
            'sellerProfiles',
            $audit['resourceType']
        );

        $this->assertSame(
            $this->sellerId,
            $audit['resourceId']
        );

        $this->assertSame(
            $this->sellerId,
            $audit['actorId']
        );

        $this->assertSame(
            'seller',
            $audit['actorRole']
        );

        $this->assertSame(
            ['name'],
            $audit['changedFields']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $audit['createdAt']
        );
    }

    public function test_general_profile_endpoint_also_creates_seller_audit(): void
    {
        $this->updateName(
            endpoint: '/api/users/me'
        )->assertStatus(200)
            ->assertJsonPath('changed', true);

        $this->assertCount(
            1,
            $this->readAudits()
        );
    }

    public function test_same_name_does_not_create_audit(): void
    {
        $before = $this->readProfile();

        $this->updateName('Nombre original')
            ->assertStatus(200)
            ->assertJsonPath(
                'changed',
                false
            );

        $this->assertEquals(
            $before,
            $this->readProfile()
        );

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }

    public function test_repeated_update_creates_only_one_audit(): void
    {
        $this->updateName()
            ->assertStatus(200)
            ->assertJsonPath(
                'changed',
                true
            );

        $this->updateName()
            ->assertStatus(200)
            ->assertJsonPath(
                'changed',
                false
            );

        $this->assertCount(
            1,
            $this->readAudits()
        );
    }

    public function test_trimmed_name_does_not_create_duplicate_audit(): void
    {
        $this->updateName('  Nombre original  ')
            ->assertStatus(200)
            ->assertJsonPath(
                'changed',
                false
            );

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }

    public function test_invalid_name_does_not_create_audit(): void
    {
        $this->updateName('A')
            ->assertStatus(422);

        $this->assertCount(
            0,
            $this->readAudits()
        );

        $this->assertSame(
            'Nombre original',
            $this->readProfile()['name']
        );
    }

    public function test_protected_fields_do_not_create_audit(): void
    {
        $this->patchJson(
            '/api/seller/profile',
            [
                'name' => 'Nombre actualizado',
                'role' => 'admin',
            ]
        )->assertStatus(422);

        $this->assertCount(
            0,
            $this->readAudits()
        );

        $this->assertSame(
            'seller',
            $this->readProfile()['role']
        );
    }

    public function test_update_preserves_protected_profile_fields(): void
    {
        $before = $this->readProfile();

        $this->updateName()
            ->assertStatus(200);

        $after = $this->readProfile();

        foreach ([
            'email',
            'authSubject',
            'role',
            'status',
            'createdAt',
        ] as $field) {
            $this->assertEquals(
                $before[$field],
                $after[$field]
            );
        }
    }

    public function test_other_seller_profile_is_not_modified(): void
    {
        $otherSeller = $this->createUser(
            'seller'
        );

        $before = $this->readProfile(
            $otherSeller
        );

        $this->updateName()
            ->assertStatus(200);

        $this->assertEquals(
            $before,
            $this->readProfile($otherSeller)
        );

        $this->assertCount(
            0,
            $this->readAudits($otherSeller)
        );
    }

    public function test_audit_does_not_include_personal_values(): void
    {
        $this->updateName()
            ->assertStatus(200);

        $audit = $this->readAudits()[0];

        $this->assertEqualsCanonicalizing(
            [
                'result',
                'schemaVersion',
                'action',
                'resourceType',
                'resourceId',
                'actorId',
                'actorRole',
                'changedFields',
                'createdAt',
            ],
            array_keys($audit)
        );
    }

    public function test_suspended_seller_is_rejected_inside_transaction(): void
    {
        $staleProfile = $this->readProfile();

        $this->firestore
            ->collection('users')
            ->document($this->sellerId)
            ->update([
                [
                    'path' => 'status',
                    'value' => 'suspended',
                ],
            ]);

        $response = $this->updateWithStaleProfile(
            $staleProfile
        );

        $this->assertSame(
            403,
            $response->getStatusCode()
        );

        $this->assertSame(
            'Nombre original',
            $this->readProfile()['name']
        );

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }

    public function test_inactive_seller_is_rejected_inside_transaction(): void
    {
        $staleProfile = $this->readProfile();

        $this->firestore
            ->collection('users')
            ->document($this->sellerId)
            ->update([
                [
                    'path' => 'status',
                    'value' => 'inactive',
                ],
            ]);

        $response = $this->updateWithStaleProfile(
            $staleProfile
        );

        $this->assertSame(
            403,
            $response->getStatusCode()
        );

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }

    public function test_changed_role_is_rejected_inside_transaction(): void
    {
        $staleProfile = $this->readProfile();

        $this->firestore
            ->collection('users')
            ->document($this->sellerId)
            ->update([
                [
                    'path' => 'role',
                    'value' => 'customer',
                ],
            ]);

        $response = $this->updateWithStaleProfile(
            $staleProfile
        );

        $this->assertSame(
            403,
            $response->getStatusCode()
        );

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }

    public function test_changed_identity_is_rejected_inside_transaction(): void
    {
        $staleProfile = $this->readProfile();

        $this->firestore
            ->collection('users')
            ->document($this->sellerId)
            ->update([
                [
                    'path' => 'authSubject',
                    'value' => 'otra-identidad',
                ],
            ]);

        $response = $this->updateWithStaleProfile(
            $staleProfile
        );

        $this->assertSame(
            403,
            $response->getStatusCode()
        );

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }

    public function test_deleted_profile_is_not_recreated(): void
    {
        $staleProfile = $this->readProfile();

        $reference = $this->firestore
            ->collection('users')
            ->document($this->sellerId);

        $reference->delete();

        $response = $this->updateWithStaleProfile(
            $staleProfile
        );

        $this->assertSame(
            404,
            $response->getStatusCode()
        );

        $this->assertFalse(
            $reference->snapshot()->exists()
        );

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }

    public function test_customer_update_does_not_create_seller_audit(): void
    {
        $customer = $this->createUser(
            'customer'
        );

        $this->authenticate($customer);

        $this->patchJson(
            '/api/users/me',
            [
                'name' => 'Comprador actualizado',
            ]
        )->assertStatus(200);

        $this->assertCount(
            0,
            $this->readAudits($customer)
        );
    }

    public function test_seller_cannot_prepare_audit_for_another_seller(): void
    {
        $audit = (new AuditLogger())
            ->prepareSellerProfile(
                'otro-vendedor',
                $this->sellerId
            );

        $this->assertNull($audit);
    }

    public function test_admin_cannot_prepare_seller_profile_audit(): void
    {
        $audit = (new AuditLogger())->prepare(
            'updated',
            'sellerProfiles',
            $this->sellerId,
            $this->sellerId,
            'admin',
            ['name']
        );

        $this->assertNull($audit);
    }

    public function test_seller_profile_audit_rejects_other_actions(): void
    {
        $audit = (new AuditLogger())->prepare(
            'created',
            'sellerProfiles',
            $this->sellerId,
            $this->sellerId,
            'seller',
            ['name']
        );

        $this->assertNull($audit);
    }

    public function test_seller_profile_audit_filters_sensitive_fields(): void
    {
        $audit = (new AuditLogger())->prepare(
            'updated',
            'sellerProfiles',
            $this->sellerId,
            $this->sellerId,
            'seller',
            [
                'name',
                'name',
                'email',
                'password',
                'role',
                'status',
            ]
        );

        $this->assertNotNull($audit);

        $this->assertSame(
            ['name'],
            $audit['changedFields']
        );
    }

    public function test_seller_profile_audit_requires_authorized_fields(): void
    {
        $audit = (new AuditLogger())->prepare(
            'updated',
            'sellerProfiles',
            $this->sellerId,
            $this->sellerId,
            'seller',
            ['role', 'email']
        );

        $this->assertNull($audit);
    }

    public function test_profile_response_disables_cache(): void
    {
        $response = $this->updateName()
            ->assertStatus(200);

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get(
                'Cache-Control'
            )
        );
    }
}