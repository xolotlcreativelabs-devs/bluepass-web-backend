<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\NewsCategoryController;
use App\Services\NewsCategoryService;
use Google\Cloud\Firestore\CollectionReference;
use Google\Cloud\Firestore\DocumentSnapshot;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\QuerySnapshot;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class NewsCategoryTest extends TestCase
{
    public function test_categories_are_dynamic_and_unique(): void
    {
        $firestore = $this->mockCategories([
            'Musica',
            'Musica',
            ' Cultura ',
            'Deportes',
            null,
            '',
            123,
        ]);

        $service = new NewsCategoryService();

        $this->assertSame([
            'Cultura',
            'Deportes',
            'Musica',
        ], $service->categories($firestore));
    }

    public function test_category_resolution_ignores_case(): void
    {
        $firestore = $this->mockCategories([
            'Cultura',
            'Deportes',
        ]);

        $service = new NewsCategoryService();

        $this->assertSame(
            'Cultura',
            $service->resolve($firestore, ' CULTURA ')
        );
    }

    public function test_unknown_category_cannot_be_resolved(): void
    {
        $firestore = $this->mockCategories([
            'Cultura',
            'Deportes',
        ]);

        $service = new NewsCategoryService();

        $this->assertNull(
            $service->resolve($firestore, 'Inexistente')
        );
    }

    public function test_legacy_news_can_have_no_category(): void
    {
        $service = new NewsCategoryService();

        $this->assertNull($service->clean(null));
        $this->assertNull($service->clean(''));
        $this->assertNull($service->clean(123));
        $this->assertNull($service->clean('A'));
        $this->assertNull($service->clean(str_repeat('A', 81)));
    }

    public function test_category_filter_ignores_case(): void
    {
        $service = new NewsCategoryService();

        $this->assertTrue(
            $service->matches('Cultura', 'CULTURA')
        );

        $this->assertTrue(
            $service->matches(' Deportes ', 'deportes')
        );

        $this->assertFalse(
            $service->matches('Cultura', 'Deportes')
        );

        $this->assertFalse(
            $service->matches(null, 'Cultura')
        );
    }

    public function test_admin_can_consult_categories(): void
    {
        $firestore = $this->mockCategories([
            'Teatro',
            'Cultura',
            'Teatro',
        ]);

        $request = $this->makeRequest('admin');

        $controller = new NewsCategoryController();

        $response = $controller->index(
            $request,
            $firestore,
            new NewsCategoryService()
        );

        $this->assertSame(200, $response->getStatusCode());

        $data = $response->getData(true);

        $this->assertSame(
            ['Cultura', 'Teatro'],
            $data['categories']
        );

        $this->assertSame(2, $data['total']);
    }

    public function test_customer_cannot_consult_categories(): void
    {
        $this->assertDenied('customer', 403);
    }

    public function test_seller_cannot_consult_categories(): void
    {
        $this->assertDenied('seller', 403);
    }

    public function test_unauthenticated_user_cannot_consult_categories(): void
    {
        $this->assertDenied(null, 401);
    }

    public function test_category_query_handles_firestore_failure(): void
    {
        $firestore = Mockery::mock(FirestoreClient::class);

        $firestore->shouldReceive('collection')
            ->once()
            ->with('events')
            ->andThrow(new \RuntimeException('Error simulado'));

        $controller = new NewsCategoryController();

        $response = $controller->index(
            $this->makeRequest('admin'),
            $firestore,
            new NewsCategoryService()
        );

        $this->assertSame(500, $response->getStatusCode());
    }

    public function test_empty_category_catalog_is_supported(): void
    {
        $firestore = $this->mockCategories([]);

        $service = new NewsCategoryService();

        $this->assertSame(
            [],
            $service->categories($firestore)
        );
    }

    public function test_public_news_list_returns_categories(): void
    {
        $snapshots = [];

        foreach ([
            'news-category-1' => ['category' => 'Cultura'],
            'news-category-2' => [],
        ] as $id => $extra) {
            $snapshot = Mockery::mock(DocumentSnapshot::class);

            $snapshot->shouldReceive('exists')
                ->andReturn(true);

            $snapshot->shouldReceive('id')
                ->andReturn($id);

            $snapshot->shouldReceive('data')
                ->andReturn(array_merge([
                    'title' => 'Noticia de prueba',
                    'content' => 'Contenido de prueba BluePass.',
                    'status' => 'published',
                ], $extra));

            $snapshots[] = $snapshot;
        }

        $documents = Mockery::mock(QuerySnapshot::class);

        $documents->shouldReceive('getIterator')
            ->andReturn(new \ArrayIterator($snapshots));

        $collection = Mockery::mock(CollectionReference::class);

        $collection->shouldReceive('where')
            ->once()
            ->with('status', '=', 'published')
            ->andReturnSelf();

        $collection->shouldReceive('limit')
            ->once()
            ->with(20)
            ->andReturnSelf();

        $collection->shouldReceive('documents')
            ->once()
            ->andReturn($documents);

        $firestore = Mockery::mock(FirestoreClient::class);

        $firestore->shouldReceive('collection')
            ->once()
            ->with('news')
            ->andReturn($collection);

        $this->app->instance(
            FirestoreClient::class,
            $firestore
        );

        $this->getJson('/api/news')
            ->assertOk()
            ->assertJsonCount(2, 'news')
            ->assertJsonStructure([
                'news' => [
                    '*' => ['id', 'category'],
                ],
            ])
            ->assertJsonPath('news.0.category', 'Cultura')
            ->assertJsonPath('news.1.category', null);
    }

    private function assertDenied(
        ?string $role,
        int $expectedStatus
    ): void {
        $firestore = Mockery::mock(FirestoreClient::class);

        $firestore->shouldNotReceive('collection');

        $controller = new NewsCategoryController();

        $response = $controller->index(
            $this->makeRequest($role),
            $firestore,
            new NewsCategoryService()
        );

        $this->assertSame(
            $expectedStatus,
            $response->getStatusCode()
        );
    }

    private function makeRequest(?string $role): Request
    {
        $request = Request::create(
            '/api/admin/news/categories',
            'GET'
        );

        if ($role !== null) {
            $request->attributes->set(
                'firebase_uid',
                'usuario-prueba'
            );

            $request->attributes->set(
                'firebase_role',
                $role
            );
        }

        return $request;
    }

    private function mockCategories(
        array $categories
    ): FirestoreClient {
        $snapshots = [];

        foreach ($categories as $category) {
            $snapshot = Mockery::mock(DocumentSnapshot::class);

            $snapshot->shouldReceive('exists')
                ->andReturn(true);

            $snapshot->shouldReceive('data')
                ->andReturn([
                    'category' => $category,
                ]);

            $snapshots[] = $snapshot;
        }

        $query = Mockery::mock(QuerySnapshot::class);

        $query->shouldReceive('getIterator')
            ->andReturn(new \ArrayIterator($snapshots));

        $collection = Mockery::mock(CollectionReference::class);

        $collection->shouldReceive('documents')
            ->once()
            ->andReturn($query);

        $firestore = Mockery::mock(FirestoreClient::class);

        $firestore->shouldReceive('collection')
            ->once()
            ->with('events')
            ->andReturn($collection);

        return $firestore;
    }
}
