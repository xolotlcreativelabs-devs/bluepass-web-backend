<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\NewsImageController;
use App\Services\AuditLogger;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Storage\Bucket;
use Google\Cloud\Storage\StorageObject;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Kreait\Firebase\Contract\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class NewsCoverIntegrationTest extends TestCase
{
    private ?FirestoreClient $firestore = null;

    private string $newsId;

    private string $uid;

    private array $uploadedPaths = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (
            !app()->environment('testing') ||
            getenv('FIRESTORE_EMULATOR_HOST') !==
                '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT') !==
                'demo-bluepass-hu04'
        ) {
            $this->fail(
                'Estas pruebas requieren Firestore Emulator.'
            );
        }

        $db = app(FirestoreClient::class);

        $this->assertStringStartsWith(
            'projects/demo-bluepass-hu04/databases/',
            $db->collection('news')->name()
        );

        $this->firestore = $db;

        $this->newsId = 'news-cover-test-' .
            bin2hex(random_bytes(10));

        $this->uid = 'admin-cover-test-' .
            bin2hex(random_bytes(10));

        $this->firestore
            ->collection('news')
            ->document($this->newsId)
            ->create([
                'title' => 'Noticia de prueba',
                'content' => 'Prueba de portada BluePass',
                'authorId' => $this->uid,
                'status' => 'draft',
                'imagePath' => null,
                'imageMimeType' => null,
                'imageUrl' => null,
            ]);
    }

    public function test_first_cover_is_saved_with_real_transaction(): void
    {
        $storage = $this->mockStorage();

        $response = $this->uploadCover($storage);

        $this->assertSame(
            200,
            $response->getStatusCode()
        );

        $data = $this->readNews();

        $this->assertCount(1, $this->uploadedPaths);

        $this->assertSame(
            $this->uploadedPaths[0],
            $data['imagePath']
        );

        $this->assertSame(
            'image/png',
            $data['imageMimeType']
        );

        $this->assertSame(
            '/api/news/' . $this->newsId . '/images/cover',
            $data['imageUrl']
        );

        $this->assertSame('draft', $data['status']);

        $this->assertInstanceOf(
            Timestamp::class,
            $data['updatedAt']
        );

        $this->assertCoverAudit();
    }

    public function test_closed_stream_does_not_prevent_saving_cover(): void
    {
        $storage = $this->mockStorage(
            closeStream: true
        );

        $response = $this->uploadCover($storage);

        $this->assertSame(
            200,
            $response->getStatusCode()
        );

        $data = $this->readNews();

        $this->assertSame(
            $this->uploadedPaths[0],
            $data['imagePath']
        );

        $this->assertCoverAudit();
    }

    public function test_replacement_preserves_news_and_updates_cover(): void
    {
        $oldPath = 'news/' . $this->newsId .
            '/cover/anterior.png';

        $this->firestore
            ->collection('news')
            ->document($this->newsId)
            ->update([
                [
                    'path' => 'imagePath',
                    'value' => $oldPath,
                ],
                [
                    'path' => 'imageMimeType',
                    'value' => 'image/png',
                ],
            ]);

        $storage = $this->mockStorage(
            oldPath: $oldPath
        );

        $response = $this->uploadCover($storage);

        $this->assertSame(
            200,
            $response->getStatusCode()
        );

        $data = $this->readNews();

        $this->assertSame(
            $this->uploadedPaths[0],
            $data['imagePath']
        );

        $this->assertNotSame(
            $oldPath,
            $data['imagePath']
        );

        $this->assertSame(
            'Noticia de prueba',
            $data['title']
        );

        $this->assertSame('draft', $data['status']);

        $this->assertCoverAudit();
    }

    public function test_failed_audit_preserves_previous_cover(): void
    {
        $oldPath = 'news/' . $this->newsId .
            '/cover/anterior.png';

        $this->firestore
            ->collection('news')
            ->document($this->newsId)
            ->update([
                [
                    'path' => 'imagePath',
                    'value' => $oldPath,
                ],
                [
                    'path' => 'imageMimeType',
                    'value' => 'image/png',
                ],
            ]);

        $storage = $this->mockStorage();

        $auditLogger = Mockery::mock(AuditLogger::class);

        $auditLogger->shouldReceive('prepare')
            ->once()
            ->andReturn(null);

        $response = $this->uploadCover(
            $storage,
            $auditLogger
        );

        $this->assertSame(
            500,
            $response->getStatusCode()
        );

        $this->assertSame(
            $oldPath,
            $this->readNews()['imagePath']
        );

        $this->assertCount(0, $this->readAudits());
    }

    private function uploadCover(
        Storage $storage,
        ?AuditLogger $auditLogger = null
    ) {
        $request = Request::create(
            '/api/news/' . $this->newsId . '/images/cover',
            'POST',
            [],
            [],
            ['image' => $this->validImage()]
        );

        $request->attributes->set(
            'firebase_uid',
            $this->uid
        );

        $request->attributes->set(
            'firebase_role',
            'admin'
        );

        return (new NewsImageController())->uploadCover(
            $request,
            $this->newsId,
            $this->firestore,
            $storage,
            $auditLogger ?? new AuditLogger()
        );
    }

    private function mockStorage(
        bool $closeStream = false,
        ?string $oldPath = null
    ): Storage {
        $bucket = Mockery::mock(Bucket::class);

        $bucket->shouldReceive('upload')
            ->once()
            ->andReturnUsing(
                function ($stream, $options) use ($closeStream) {
                    $this->assertTrue(is_resource($stream));

                    $path = $options['name'];

                    $this->assertStringStartsWith(
                        'news/' . $this->newsId . '/cover/',
                        $path
                    );

                    $this->assertSame(
                        'image/png',
                        $options['metadata']['contentType']
                    );

                    $this->uploadedPaths[] = $path;

                    if ($closeStream) {
                        fclose($stream);
                    }

                    return Mockery::mock(
                        StorageObject::class
                    );
                }
            );

        if ($oldPath !== null) {
            $oldObject = Mockery::mock(
                StorageObject::class
            );

            $oldObject->shouldReceive('exists')
                ->once()
                ->andReturn(true);

            $oldObject->shouldReceive('delete')
                ->once();

            $bucket->shouldReceive('object')
                ->once()
                ->with($oldPath)
                ->andReturn($oldObject);
        } else {
            $bucket->shouldNotReceive('object');
        }

        $storage = Mockery::mock(Storage::class);

        $storage->shouldReceive('getBucket')
            ->times($oldPath === null ? 1 : 2)
            ->andReturn($bucket);

        return $storage;
    }

    private function readNews(): array
    {
        return $this->firestore
            ->collection('news')
            ->document($this->newsId)
            ->snapshot()
            ->data();
    }

    private function readAudits(): array
    {
        $audits = [];

        foreach (
            $this->firestore
                ->collection('audit_logs')
                ->where('resourceId', '=', $this->newsId)
                ->documents() as $document
        ) {
            $audits[] = $document->data();
        }

        return $audits;
    }

    private function assertCoverAudit(): void
    {
        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $audit = $audits[0];

        $this->assertSame('updated', $audit['action']);
        $this->assertSame('news', $audit['resourceType']);
        $this->assertSame($this->newsId, $audit['resourceId']);
        $this->assertSame($this->uid, $audit['actorId']);
        $this->assertSame('admin', $audit['actorRole']);
        $this->assertSame('success', $audit['result']);
        $this->assertSame(1, $audit['schemaVersion']);

        $this->assertSame([
            'imagePath',
            'imageMimeType',
            'imageUrl',
        ], $audit['changedFields']);

        $this->assertInstanceOf(
            Timestamp::class,
            $audit['createdAt']
        );
    }

    private function validImage(): UploadedFile
    {
        $contents = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91Jpz'.
            'AAAAFklEQVR4nGP8z8DAwMDAxMDAwMDAAAANHQEDasKb6QAA'.
            'AABJRU5ErkJggg==',
            true
        );

        return UploadedFile::fake()->createWithContent(
            'portada.png',
            $contents
        );
    }

    protected function tearDown(): void
    {
        try {
            if (
                $this->firestore !== null &&
                isset($this->newsId) &&
                app()->environment('testing') &&
                getenv('FIRESTORE_EMULATOR_HOST') ===
                    '127.0.0.1:8080' &&
                getenv('GOOGLE_CLOUD_PROJECT') ===
                    'demo-bluepass-hu04' &&
                str_starts_with(
                    $this->newsId,
                    'news-cover-test-'
                )
            ) {
                foreach (
                    $this->firestore
                        ->collection('audit_logs')
                        ->where(
                            'resourceId',
                            '=',
                            $this->newsId
                        )
                        ->documents() as $document
                ) {
                    $document->reference()->delete();
                }

                $this->firestore
                    ->collection('news')
                    ->document($this->newsId)
                    ->delete();
            }
        } finally {
            parent::tearDown();
        }
    }
}
