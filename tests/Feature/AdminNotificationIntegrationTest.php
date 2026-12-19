<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AdminNotificationController;
use App\Services\FirestoreProtectedTransactionRunner;
use App\Services\AdminNotificationService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\Request;
use Tests\TestCase;

class AdminNotificationIntegrationTest extends TestCase
{
    public function test_admin_notification_inbox(): void
    {
        $this->assertSame(
            '127.0.0.1:8080',
            getenv('FIRESTORE_EMULATOR_HOST')
        );

        $this->assertSame(
            'demo-bluepass-hu04',
            getenv('GOOGLE_CLOUD_PROJECT')
        );

        $firestore = new FirestoreClient([
            'projectId' => 'demo-bluepass-hu04',
            'transport' => 'rest',
        ]);

        $admin = 'admin-test-' . bin2hex(random_bytes(8));
        $foreign = 'foreign-test-' . bin2hex(random_bytes(8));

        $inbox = $firestore
            ->collection('admin_notifications')
            ->document($admin)
            ->collection('items');

        $controller = new AdminNotificationController();

        try {
            FirestoreProtectedTransactionRunner::run(
                $firestore,
                function ($transaction) use ($firestore, $admin) {
                    for ($i = 0; $i < 21; $i++) {
                        AdminNotificationService::create(
                            $firestore,
                            $transaction,
                            $admin,
                            'operation-' . $i,
                            'event_published',
                            ['eventId' => 'event-test'],
                            new \Google\Cloud\Core\Timestamp(
                                new \DateTimeImmutable()
                            )
                        );
                    }
                }
            );

            $response = $controller->index(
                $this->requestFor($admin),
                $firestore
            );

            $this->assertSame(200, $response->getStatusCode());

            $data = $response->getData(true);

            $this->assertCount(20, $data['notifications']);
            $this->assertSame(21, $data['unreadCount']);
            $this->assertTrue($data['hasMore']);

            $first = $data['notifications'][0];
            $id = $first['id'];

            $this->assertSame('event_published', $first['type']);
            $this->assertSame('Evento publicado', $first['title']);
            $this->assertSame('unread', $first['status']);

            // Consultar la siguiente pagina.
            $next = $controller->index(
                $this->requestFor(
                    $admin,
                    ['cursor' => $data['nextCursor']]
                ),
                $firestore
            );

            $this->assertSame(200, $next->getStatusCode());

            $page = $next->getData(true);

            $this->assertCount(1, $page['notifications']);
            $this->assertFalse($page['hasMore']);
            $this->assertNotContains(
                $page['notifications'][0]['id'],
                array_column($data['notifications'], 'id')
            );

            // Otro administrador no puede consultar los avisos.
            $foreignList = $controller->index(
                $this->requestFor($foreign),
                $firestore
            );

            $this->assertSame(200, $foreignList->getStatusCode());
            $this->assertCount(
                0,
                $foreignList->getData(true)['notifications']
            );

            $denied = $controller->markRead(
                $this->requestFor($foreign),
                $firestore,
                $id
            );

            $this->assertSame(404, $denied->getStatusCode());

            // El propietario puede marcar el aviso como leido.
            $read = $controller->markRead(
                $this->requestFor($admin),
                $firestore,
                $id
            );

            $this->assertSame(200, $read->getStatusCode());

            $record = $inbox->document($id)->snapshot()->data();

            $this->assertSame('read', $record['status']);
            $this->assertNotNull($record['readAt']);

            $updated = $controller->index(
                $this->requestFor($admin),
                $firestore
            );

            $this->assertSame(
                20,
                $updated->getData(true)['unreadCount']
            );

        } finally {
            foreach ($inbox->documents() as $document) {
                if ($document->exists()) {
                    $document->reference()->delete();
                }
            }
        }
    }

    private function requestFor(
        string $uid,
        array $query = []
    ): Request {
        $request = Request::create(
            '/api/admin/notifications',
            'GET',
            $query
        );

        $request->attributes->set('firebase_uid', $uid);
        $request->attributes->set('firebase_role', 'admin');

        return $request;
    }
}