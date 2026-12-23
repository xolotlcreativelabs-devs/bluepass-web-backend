<?php

namespace Tests\Feature;

use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Support\Facades\Http;
use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Exception\Auth\UserNotFound;
use Kreait\Firebase\Factory;
use Tests\TestCase;

class DeleteAccountFirebaseEmulatorTest extends TestCase
{
    public function test_google_admin_can_register_with_password_after_deletion(): void
    {
        $project = 'demo-bluepass-hu04';

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('127.0.0.1:9099', getenv('FIREBASE_AUTH_EMULATOR_HOST'));
        $this->assertSame('127.0.0.1:8080', getenv('FIRESTORE_EMULATOR_HOST'));
        $this->assertSame($project, getenv('GOOGLE_CLOUD_PROJECT'));

        $auth = (new Factory())
            ->withProjectId($project)
            ->createAuth();

        $firestore = new FirestoreClient([
            'projectId' => $project,
            'transport' => 'rest',
        ]);

        $this->app->instance(Auth::class, $auth);
        $this->app->instance(FirestoreClient::class, $firestore);

        $suffix = bin2hex(random_bytes(12));
        $email = 'delete-google-' . $suffix . '@example.test';

        $base = 'http://127.0.0.1:9099'
            . '/identitytoolkit.googleapis.com/v1/accounts:';

        $oldUid = null;
        $newUid = null;
        $backupUid = null;

        try {
            $google = Http::post(
                $base . 'signInWithIdp?key=demo-key',
                [
                    'postBody' => http_build_query([
                        'providerId' => 'google.com',
                        'id_token' => json_encode([
                            'sub' => 'google-' . $suffix,
                            'email' => $email,
                            'email_verified' => true,
                            'name' => 'BluePass Test',
                        ]),
                    ]),
                    'requestUri' => 'http://localhost',
                    'returnSecureToken' => true,
                ]
            )->throw()->json();

            $oldUid = $google['localId'];

            $identity = $auth->getUser($oldUid);

            $this->assertSame($email, $identity->email);

            $providers = array_map(
                fn ($provider) => $provider->providerId,
                $identity->providerData
            );

            $this->assertContains('google.com', $providers);

            $backup = $auth->createUser([
                'email' => 'backup-' . $suffix . '@example.test',
                'password' => 'BluePassTest!2026',
                'emailVerified' => true,
            ]);

            $backupUid = $backup->uid;

            foreach ([
                $oldUid => $email,
                $backupUid => $backup->email,
            ] as $uid => $profileEmail) {
                $firestore->collection('users')
                    ->document($uid)
                    ->set([
                        'name' => 'BluePass Test',
                        'email' => $profileEmail,
                        'role' => 'admin',
                        'status' => 'active',
                        'authSubject' => $uid,
                    ]);
            }

            $this->withToken($google['idToken'])
                ->deleteJson('/api/users/me')
                ->assertOk();

            $this->assertFalse(
                $firestore->collection('users')
                    ->document($oldUid)
                    ->snapshot()
                    ->exists()
            );

            try {
                $auth->getUser($oldUid);
                $this->fail('La identidad sigue existiendo.');
            } catch (UserNotFound $exception) {
                $this->assertTrue(true);
            }

            try {
                $auth->getUserByEmail($email);
                $this->fail('El correo sigue ocupado.');
            } catch (UserNotFound $exception) {
                $this->assertTrue(true);
            }

            $previousSession = $this
                ->withToken($google['idToken'])
                ->getJson('/api/users/me');

            $this->assertContains(
                $previousSession->getStatusCode(),
                [401, 403]
            );

            $refresh = Http::asForm()->post(
                'http://127.0.0.1:9099/securetoken.googleapis.com/v1/token?key=demo-key',
                [
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $google['refreshToken'],
                ]
            );

            $this->assertContains($refresh->status(), [400, 401, 403]);

            $password = Http::post(
                $base . 'signUp?key=demo-key',
                [
                    'email' => $email,
                    'password' => 'BluePassTest!2026',
                    'returnSecureToken' => true,
                ]
            )->throw()->json();

            $newUid = $password['localId'];

            $this->assertNotSame($oldUid, $newUid);

            $this->assertSame(
                $email,
                $auth->getUser($newUid)->email
            );

        } finally {
            foreach ([$oldUid, $newUid, $backupUid] as $uid) {
                if (!$uid) {
                    continue;
                }

                $firestore->collection('users')
                    ->document($uid)
                    ->delete();

                foreach (
                    $firestore->collection('audit_logs')
                        ->where('actorId', '=', $uid)
                        ->documents() as $document
                ) {
                    $document->reference()->delete();
                }

                try {
                    $auth->deleteUser($uid);
                } catch (UserNotFound $exception) {
                    // Identity already deleted.
                }
            }
        }
    }
}