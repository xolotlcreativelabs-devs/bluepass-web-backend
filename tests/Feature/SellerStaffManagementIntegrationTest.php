<?php

namespace Tests\Feature;

use App\Services\SellerStaffManagementService;
use Google\Cloud\Firestore\FirestoreClient;
use Tests\TestCase;

class SellerStaffManagementIntegrationTest extends TestCase
{
    public function test_seller_manages_own_event_staff(): void
    {
        $this->assertSame('127.0.0.1:8080', getenv('FIRESTORE_EMULATOR_HOST'));
        $this->assertSame('demo-bluepass-hu04', getenv('GOOGLE_CLOUD_PROJECT'));

        $db = new FirestoreClient([
            'projectId' => 'demo-bluepass-hu04',
            'transport' => 'rest',
        ]);

        $suffix = bin2hex(random_bytes(8));

        $seller = 'seller-' . $suffix;
        $foreign = 'foreign-' . $suffix;
        $staff = 'staff-' . $suffix;
        $event = 'event-' . $suffix;

        $users = $db->collection('users');
        $eventRef = $db->collection('events')->document($event);
        $assignment = $eventRef->collection('staffAssignments')->document($staff);

        $service = new SellerStaffManagementService();

        try {
            foreach ([$seller => 'seller', $foreign => 'seller', $staff => 'staff'] as $uid => $role) {
                $users->document($uid)->set([
                    'authSubject' => $uid,
                    'name' => 'Usuario de prueba',
                    'email' => $uid . '@example.com',
                    'role' => $role,
                    'status' => 'active',
                ]);
            }

            $eventRef->set([
                'sellerId' => $seller,
                'name' => 'Evento de prueba',
                'status' => 'draft',
            ]);

            $denied = $service->change($db, $foreign, $event, $staff, 'created');
            $this->assertSame(404, $denied['code']);

            $created = $service->change($db, $seller, $event, $staff, 'created');
            $this->assertSame(201, $created['code']);
            $this->assertSame('active', $assignment->snapshot()->data()['status']);

            $duplicate = $service->change($db, $seller, $event, $staff, 'created');
            $this->assertFalse($duplicate['changed']);

            $revoked = $service->change($db, $seller, $event, $staff, 'revoked');
            $this->assertSame(200, $revoked['code']);
            $this->assertSame('inactive', $assignment->snapshot()->data()['status']);

            $reactivated = $service->change($db, $seller, $event, $staff, 'reactivated');
            $this->assertSame(200, $reactivated['code']);
            $this->assertSame('active', $assignment->snapshot()->data()['status']);

            $denied = $service->change($db, $foreign, $event, $staff, 'revoked');
            $this->assertSame(404, $denied['code']);

            $this->assertSame('active', $assignment->snapshot()->data()['status']);

            $audits = $db->collection('audit_logs')
                ->where('actorId', '=', $seller)
                ->documents();

            $count = 0;

            foreach ($audits as $audit) {
                $count++;
                $this->assertSame('seller', $audit->data()['actorRole']);
            }

            $this->assertSame(3, $count);

            $service->change($db, $seller, $event, $staff, 'revoked');

            $users->document($foreign)->update([
                ['path' => 'role', 'value' => 'admin'],
            ]);

            $request = \Illuminate\Http\Request::create('/', 'PATCH');

            $request->attributes->set('firebase_uid', $foreign);
            $request->attributes->set('firebase_role', 'admin');

            $controller = new \App\Http\Controllers\Api\EventStaffRevocationController();

            $response = $controller->update($request, $event, $staff, $db);

            $this->assertSame(200, $response->getStatusCode());

            $this->assertSame(
                'admin',
                $assignment->snapshot()->data()['revokedByRole']
            );

            $blocked = $service->change($db, $seller, $event, $staff, 'reactivated');

            $this->assertSame(403, $blocked['code']);

            $this->assertSame(
                'inactive',
                $assignment->snapshot()->data()['status']
            );
        } finally {
            $assignment->delete();
            $eventRef->delete();

            foreach ([$seller, $foreign, $staff] as $uid) {
                $users->document($uid)->delete();
            }

            foreach ($db->collection('audit_logs')->where('eventId', '=', $event)->documents() as $audit) {
                $audit->reference()->delete();
            }
        }
    }
}