<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ReviewController;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\Request;
use Tests\TestCase;

class BuyerReviewQueryTest extends TestCase
{
    private FirestoreClient $firestore;
    private ReviewController $controller;

    private string $eventId;
    private string $buyerId;
    private string $otherBuyerId;
    private string $sellerId;
    private string $orderId;
    private string $ticketId;
    private string $paymentReference;

    protected function setUp(): void
    {
        parent::setUp();

        // Ejecutar exclusivamente con el emulador.
        if (
            getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
        ) {
            $this->fail(
                'Estas pruebas requieren Firestore Emulator.'
            );
        }

        $this->firestore = new FirestoreClient([
            'projectId' => 'demo-bluepass-hu04',
            'transport' => 'rest',
        ]);

        $this->controller = new ReviewController();

        $suffix = bin2hex(random_bytes(8));

        $this->eventId = 'review-event-' . $suffix;
        $this->buyerId = 'review-buyer-' . $suffix;
        $this->otherBuyerId = 'review-other-' . $suffix;
        $this->sellerId = 'review-seller-' . $suffix;
        $this->orderId = 'review-order-' . $suffix;
        $this->ticketId = 'review-ticket-' . $suffix;
        $this->paymentReference = 'review-payment-' . $suffix;

        $now = new DateTimeImmutable();

        $this->eventDocument()->set([
            'name' => 'Concierto de prueba BluePass',
            'status' => 'published',
            'visibility' => 'public',
            'isPrivate' => false,
            'sellerId' => $this->sellerId,
            'date' => new Timestamp(
                $now->modify('-5 days')
            ),
            'endAt' => new Timestamp(
                $now->modify('-4 days')
            ),
        ]);

        $this->orderDocument()->set([
            'userId' => $this->buyerId,
            'eventId' => $this->eventId,
            'sellerId' => $this->sellerId,
            'status' => 'paid',
            'paymentReference' => $this->paymentReference,
            'issuedTicketIds' => [
                $this->ticketId,
            ],
            'paidAt' => new Timestamp(
                $now->modify('-10 days')
            ),
        ]);

        $this->ticketDocument()->set([
            'userId' => $this->buyerId,
            'eventId' => $this->eventId,
            'orderId' => $this->orderId,
            'ticketTypeId' => 'general',
            'status' => 'valid',
            'issuedAt' => new Timestamp(
                $now->modify('-10 days')
            ),
        ]);

        $this->paymentDocument()->set([
            'orderId' => $this->orderId,
            'paymentReference' => $this->paymentReference,
            'createdAt' => new Timestamp(
                $now->modify('-10 days')
            ),
        ]);
    }

    /**
     * Obtener referencias a los documentos de prueba.
     */
    private function eventDocument()
    {
        return $this->firestore
            ->collection('events')
            ->document($this->eventId);
    }

    private function orderDocument()
    {
        return $this->firestore
            ->collection('orders')
            ->document($this->orderId);
    }

    private function ticketDocument()
    {
        return $this->firestore
            ->collection('tickets')
            ->document($this->ticketId);
    }

    private function paymentDocument()
    {
        return $this->firestore
            ->collection('paymentReferences')
            ->document(
                hash('sha256', $this->paymentReference)
            );
    }

    private function reviewDocument(?string $uid = null)
    {
        return $this->eventDocument()
            ->collection('reviews')
            ->document($uid ?? $this->buyerId);
    }

    /**
     * Construir una solicitud autenticada simulada.
     */
    private function request(
        string $endpoint,
        ?string $uid = null,
        string $role = 'customer',
        array $parameters = [],
        bool $authenticated = true
    ): Request {
        $request = Request::create(
            '/api/events/' .
                $this->eventId .
                '/reviews/' .
                $endpoint,
            'GET',
            $parameters
        );

        if ($authenticated) {
            $request->attributes->set(
                'firebase_uid',
                $uid ?? $this->buyerId
            );

            $request->attributes->set(
                'firebase_role',
                $role
            );

            $request->attributes->set(
                'firebase_profile',
                [
                    'name' => 'Comprador de prueba',
                ]
            );
        }

        return $request;
    }

    private function eligibility(
        ?string $uid = null,
        string $role = 'customer',
        array $parameters = [],
        bool $authenticated = true
    ) {
        return $this->controller->eligibility(
            $this->request(
                'eligibility',
                $uid,
                $role,
                $parameters,
                $authenticated
            ),
            $this->eventId,
            $this->firestore
        );
    }

    private function ownReview(
        ?string $uid = null,
        string $role = 'customer',
        array $parameters = [],
        bool $authenticated = true
    ) {
        return $this->controller->me(
            $this->request(
                'me',
                $uid,
                $role,
                $parameters,
                $authenticated
            ),
            $this->eventId,
            $this->firestore
        );
    }

    /**
     * Crear una resena para las consultas.
     */
    private function createReview(
        string $status = 'published',
        ?string $uid = null,
        array $changes = []
    ): void {
        $uid = $uid ?? $this->buyerId;

        $now = new Timestamp(
            new DateTimeImmutable()
        );

        $this->reviewDocument($uid)->set(
            array_merge([
                'eventId' => $this->eventId,
                'userId' => $uid,
                'sellerId' => $this->sellerId,
                'authorName' => 'Comprador de prueba',
                'rating' => 5,
                'comment' => 'Excelente evento BluePass.',
                'status' => $status,
                'createdAt' => $now,
                'updatedAt' => $now,
            ], $changes)
        );
    }

    private function assertEligibility(
        $response,
        bool $canCreate,
        bool $canEdit,
        bool $hasReview,
        ?string $reason
    ): void {
        $this->assertSame(
            200,
            $response->getStatusCode(),
            $response->getContent()
        );

        $data = $response->getData(true);

        $this->assertSame(
            $this->eventId,
            $data['eventId']
        );

        $this->assertSame([
            'canCreate' => $canCreate,
            'canEdit' => $canEdit,
            'hasReview' => $hasReview,
            'reason' => $reason,
        ], $data['eligibility']);
    }

    /**
     * Comprobar la elegibilidad para publicar.
     */
    public function test_paid_buyer_can_create_review(): void
    {
        $this->assertEligibility(
            $this->eligibility(),
            true,
            false,
            false,
            null
        );

        $this->assertFalse(
            $this->reviewDocument()->snapshot()->exists()
        );
    }

    public function test_buyer_with_review_can_edit(): void
    {
        $this->createReview();

        $this->assertEligibility(
            $this->eligibility(),
            false,
            true,
            true,
            null
        );
    }

    public function test_hidden_review_can_be_edited(): void
    {
        $this->createReview('hidden');

        $this->assertEligibility(
            $this->eligibility(),
            false,
            true,
            true,
            null
        );

        $this->assertSame(
            'hidden',
            $this->reviewDocument()
                ->snapshot()
                ->data()['status']
        );
    }

    public function test_buyer_without_purchase_is_not_eligible(): void
    {
        $this->assertEligibility(
            $this->eligibility($this->otherBuyerId),
            false,
            false,
            false,
            'no_eligible_purchase'
        );
    }

    public function test_pending_order_is_not_eligible(): void
    {
        $this->orderDocument()->update([
            [
                'path' => 'status',
                'value' => 'pending',
            ],
        ]);

        $this->assertEligibility(
            $this->eligibility(),
            false,
            false,
            false,
            'no_eligible_purchase'
        );
    }

    public function test_cancelled_ticket_is_not_eligible(): void
    {
        $this->ticketDocument()->update([
            [
                'path' => 'status',
                'value' => 'cancelled',
            ],
        ]);

        $this->assertEligibility(
            $this->eligibility(),
            false,
            false,
            false,
            'no_eligible_purchase'
        );
    }

    public function test_used_ticket_is_eligible(): void
    {
        $this->ticketDocument()->update([
            [
                'path' => 'status',
                'value' => 'used',
            ],
        ]);

        $this->assertEligibility(
            $this->eligibility(),
            true,
            false,
            false,
            null
        );
    }

    public function test_missing_payment_reference_is_rejected(): void
    {
        $this->paymentDocument()->delete();

        $this->assertEligibility(
            $this->eligibility(),
            false,
            false,
            false,
            'no_eligible_purchase'
        );
    }

    public function test_inconsistent_payment_reference_is_rejected(): void
    {
        $this->paymentDocument()->update([
            [
                'path' => 'orderId',
                'value' => 'another-order',
            ],
        ]);

        $this->assertEligibility(
            $this->eligibility(),
            false,
            false,
            false,
            'no_eligible_purchase'
        );
    }

    public function test_ticket_must_belong_to_paid_order(): void
    {
        $this->orderDocument()->update([
            [
                'path' => 'issuedTicketIds',
                'value' => [],
            ],
        ]);

        $this->assertEligibility(
            $this->eligibility(),
            false,
            false,
            false,
            'no_eligible_purchase'
        );
    }

    public function test_order_must_belong_to_event_seller(): void
    {
        $this->orderDocument()->update([
            [
                'path' => 'sellerId',
                'value' => 'another-seller',
            ],
        ]);

        $this->assertEligibility(
            $this->eligibility(),
            false,
            false,
            false,
            'no_eligible_purchase'
        );
    }

    public function test_future_event_is_not_eligible(): void
    {
        $now = new DateTimeImmutable();

        $this->eventDocument()->update([
            [
                'path' => 'date',
                'value' => new Timestamp(
                    $now->modify('+3 days')
                ),
            ],
            [
                'path' => 'endAt',
                'value' => new Timestamp(
                    $now->modify('+4 days')
                ),
            ],
        ]);

        $this->assertEligibility(
            $this->eligibility(),
            false,
            false,
            false,
            'event_not_finished'
        );
    }

    public function test_invalid_event_seller_is_rejected(): void
    {
        $this->eventDocument()->update([
            [
                'path' => 'sellerId',
                'value' => '',
            ],
        ]);

        $this->assertEligibility(
            $this->eligibility(),
            false,
            false,
            false,
            'invalid_event_seller'
        );
    }

    public function test_review_without_eligible_purchase_cannot_be_edited(): void
    {
        $this->createReview();

        $this->ticketDocument()->update([
            [
                'path' => 'status',
                'value' => 'cancelled',
            ],
        ]);

        $this->assertEligibility(
            $this->eligibility(),
            false,
            false,
            true,
            'no_eligible_purchase'
        );

        $this->assertSame(
            200,
            $this->ownReview()->getStatusCode()
        );
    }

    /**
     * Comprobar la consulta de la resena propia.
     */
    public function test_buyer_without_review_receives_null(): void
    {
        $response = $this->ownReview();

        $this->assertSame(
            200,
            $response->getStatusCode()
        );

        $body = $response->getData(true);

        $this->assertSame(
            $this->eventId,
            $body['eventId']
        );

        $this->assertArrayHasKey(
            'review',
            $body
        );

        $this->assertNull($body['review']);
    }

    public function test_buyer_can_consult_own_review(): void
    {
        $this->createReview();

        $response = $this->ownReview();

        $this->assertSame(
            200,
            $response->getStatusCode()
        );

        $review = $response->getData(true)['review'];

        $this->assertSame(
            $this->buyerId,
            $review['id']
        );

        $this->assertSame(
            $this->eventId,
            $review['eventId']
        );

        $this->assertSame(
            5,
            $review['rating']
        );

        $this->assertSame(
            'Excelente evento BluePass.',
            $review['comment']
        );

        $this->assertSame(
            'published',
            $review['status']
        );

        $this->assertNotNull(
            $review['createdAt']
        );

        $this->assertNotNull(
            $review['updatedAt']
        );
    }

    public function test_buyer_can_consult_own_hidden_review(): void
    {
        $this->createReview('hidden');

        $response = $this->ownReview();

        $this->assertSame(
            200,
            $response->getStatusCode()
        );

        $this->assertSame(
            'hidden',
            $response->getData(true)['review']['status']
        );
    }

    public function test_buyer_cannot_consult_another_buyers_review(): void
    {
        $this->createReview('hidden');

        $response = $this->ownReview(
            $this->otherBuyerId
        );

        $this->assertSame(
            200,
            $response->getStatusCode()
        );

        $this->assertNull(
            $response->getData(true)['review']
        );
    }

    public function test_review_queries_do_not_expose_internal_fields(): void
    {
        $this->createReview();

        $response = $this->ownReview();

        $this->assertSame(
            200,
            $response->getStatusCode()
        );

        $review = $response->getData(true)['review'];

        foreach ([
            'userId',
            'sellerId',
            'paymentReference',
            'orderId',
            'qrToken',
        ] as $field) {
            $this->assertArrayNotHasKey(
                $field,
                $review
            );
        }
    }

    public function test_inconsistent_review_is_rejected(): void
    {
        $this->createReview(
            'published',
            null,
            [
                'userId' => $this->otherBuyerId,
            ]
        );

        $this->assertSame(
            409,
            $this->ownReview()->getStatusCode()
        );

        $this->assertSame(
            409,
            $this->eligibility()->getStatusCode()
        );
    }

    public function test_invalid_review_content_is_rejected(): void
    {
        $this->createReview(
            'published',
            null,
            [
                'rating' => 10,
            ]
        );

        $this->assertSame(
            409,
            $this->ownReview()->getStatusCode()
        );
    }

    /**
     * Comprobar permisos y proteccion de datos.
     */
    public function test_private_event_is_not_accessible(): void
    {
        $this->eventDocument()->update([
            [
                'path' => 'visibility',
                'value' => 'private',
            ],
        ]);

        $this->assertSame(
            404,
            $this->eligibility()->getStatusCode()
        );

        $this->assertSame(
            404,
            $this->ownReview()->getStatusCode()
        );
    }

    public function test_event_marked_as_private_is_not_accessible(): void
    {
        $this->eventDocument()->update([
            [
                'path' => 'isPrivate',
                'value' => true,
            ],
        ]);

        $this->assertSame(
            404,
            $this->eligibility()->getStatusCode()
        );

        $this->assertSame(
            404,
            $this->ownReview()->getStatusCode()
        );
    }

    public function test_unpublished_event_is_not_accessible(): void
    {
        $this->eventDocument()->update([
            [
                'path' => 'status',
                'value' => 'unpublished',
            ],
        ]);

        $this->assertSame(
            404,
            $this->eligibility()->getStatusCode()
        );

        $this->assertSame(
            404,
            $this->ownReview()->getStatusCode()
        );
    }

    public function test_missing_event_returns_not_found(): void
    {
        $this->eventDocument()->delete();

        $this->assertSame(
            404,
            $this->eligibility()->getStatusCode()
        );

        $this->assertSame(
            404,
            $this->ownReview()->getStatusCode()
        );
    }

    public function test_missing_identity_is_rejected(): void
    {
        $this->assertSame(
            401,
            $this->eligibility(
                authenticated: false
            )->getStatusCode()
        );

        $this->assertSame(
            401,
            $this->ownReview(
                authenticated: false
            )->getStatusCode()
        );
    }

    public function test_seller_and_admin_cannot_query_buyer_reviews(): void
    {
        foreach (['seller', 'admin'] as $role) {
            $this->assertSame(
                403,
                $this->eligibility(
                    role: $role
                )->getStatusCode()
            );

            $this->assertSame(
                403,
                $this->ownReview(
                    role: $role
                )->getStatusCode()
            );
        }
    }

    public function test_invalid_buyer_identifier_is_rejected(): void
    {
        $this->assertSame(
            403,
            $this->eligibility(
                'invalid/buyer'
            )->getStatusCode()
        );

        $this->assertSame(
            403,
            $this->ownReview(
                'invalid/buyer'
            )->getStatusCode()
        );
    }

    public function test_query_parameters_cannot_override_buyer_identity(): void
    {
        $parameters = [
            'userId' => $this->otherBuyerId,
        ];

        $this->assertSame(
            422,
            $this->eligibility(
                parameters: $parameters
            )->getStatusCode()
        );

        $this->assertSame(
            422,
            $this->ownReview(
                parameters: $parameters
            )->getStatusCode()
        );
    }

    public function test_private_responses_disable_cache(): void
    {
        foreach ([
            $this->eligibility(),
            $this->ownReview(),
        ] as $response) {
            $cache = $response->headers->get(
                'Cache-Control',
                ''
            );

            $this->assertStringContainsString(
                'private',
                $cache
            );

            $this->assertStringContainsString(
                'no-store',
                $cache
            );
        }
    }

    /**
     * Verificar la autenticacion desde las rutas HTTP.
     */
    public function test_http_endpoints_require_authentication(): void
    {
        $this->getJson(
            '/api/events/' .
                $this->eventId .
                '/reviews/eligibility'
        )->assertStatus(401);

        $this->getJson(
            '/api/events/' .
                $this->eventId .
                '/reviews/me'
        )->assertStatus(401);
    }

    /**
     * Comprobar el flujo completo de publicacion y edicion.
     */
    public function test_eligibility_matches_publish_and_edit_flow(): void
    {
        $this->assertEligibility(
            $this->eligibility(),
            true,
            false,
            false,
            null
        );

        $request = Request::create(
            '/api/events/' . $this->eventId . '/reviews',
            'POST',
            [
                'rating' => 5,
                'comment' => 'Excelente experiencia en el evento.',
            ]
        );

        $request->attributes->set(
            'firebase_uid',
            $this->buyerId
        );

        $request->attributes->set(
            'firebase_role',
            'customer'
        );

        $response = $this->controller->store(
            $request,
            $this->eventId,
            $this->firestore
        );

        $this->assertSame(
            201,
            $response->getStatusCode(),
            $response->getContent()
        );

        $this->assertEligibility(
            $this->eligibility(),
            false,
            true,
            true,
            null
        );

        $request = Request::create(
            '/api/events/' .
                $this->eventId .
                '/reviews/me',
            'PATCH',
            [
                'rating' => 4,
                'comment' => 'Una experiencia muy recomendable.',
            ]
        );

        $request->attributes->set(
            'firebase_uid',
            $this->buyerId
        );

        $request->attributes->set(
            'firebase_role',
            'customer'
        );

        $response = $this->controller->update(
            $request,
            $this->eventId,
            $this->firestore
        );

        $this->assertSame(
            200,
            $response->getStatusCode(),
            $response->getContent()
        );

        $review = $this->ownReview()
            ->getData(true)['review'];

        $this->assertSame(
            4,
            $review['rating']
        );

        $this->assertSame(
            'Una experiencia muy recomendable.',
            $review['comment']
        );
    }

    /**
     * Eliminar exclusivamente los datos de estas pruebas.
     */
    protected function tearDown(): void
    {
        try {
            if (
                isset($this->firestore) &&
                isset($this->eventId)
            ) {
                $this->reviewDocument(
                    $this->buyerId
                )->delete();

                $this->reviewDocument(
                    $this->otherBuyerId
                )->delete();

                $this->paymentDocument()->delete();

                $this->ticketDocument()->delete();

                $this->orderDocument()->delete();

                $this->eventDocument()->delete();
            }
        } finally {
            parent::tearDown();
        }
    }
}