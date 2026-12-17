<?php

namespace Tests\Feature;

use App\Services\CommercialAccessPresenter;
use DomainException;
use Tests\TestCase;

class CommercialAccessPresenterTest extends TestCase
{
    private function numberedTicket(): array
    {
        $key = 'vip-left:A:1';

        return [
            'schemaVersion' => 1,
            'source' => 'seat_map',
            'mapRevision' => 1,
            'accessKind' => 'numbered',
            'ticketTypeId' => 'map_vip',
            'position' => 1,
            'seat' => [
                'seatId' => 'seat_' . hash('sha256', $key),
                'seatKey' => $key,
                'elementId' => 'vip-left',
                'sectionName' => 'VIP',
                'row' => 'A',
                'number' => 1,
                'label' => 'A1',
                'privateField' => 'must-not-be-exposed',
            ],
            'qrTokenEncrypted' => 'private-credential',
        ];
    }

    private function commercialOrder(): array
    {
        $seat = $this->numberedTicket()['seat'];

        return [
            'schemaVersion' => 1,
            'source' => 'seat_map',
            'mapRevision' => 1,
            'quantity' => 2,
            'generalQuantity' => 1,
            'numberedQuantity' => 1,
            'items' => [
                [
                    'ticketTypeId' => 'map_vip',
                    'quantity' => 2,
                    'generalQuantity' => 1,
                    'seatIds' => [$seat['seatId']],
                ],
            ],
        ];
    }

    public function test_legacy_access_remains_compatible(): void
    {
        $service = new CommercialAccessPresenter();

        $this->assertSame([], $service->ticket([
            'status' => 'valid',
        ]));

        $this->assertSame([], $service->order([
            'quantity' => 1,
        ]));
    }

    public function test_numbered_access_has_public_seat_details(): void
    {
        $result = app(
            CommercialAccessPresenter::class
        )->ticket($this->numberedTicket());

        $this->assertSame('numbered', $result['accessKind']);
        $this->assertSame('VIP', $result['seat']['sectionName']);
        $this->assertSame('A', $result['seat']['row']);
        $this->assertSame(1, $result['seat']['number']);
        $this->assertSame('A1', $result['seat']['label']);
    }

    public function test_private_fields_are_not_exposed(): void
    {
        $result = app(
            CommercialAccessPresenter::class
        )->ticket($this->numberedTicket());

        $this->assertArrayNotHasKey(
            'qrTokenEncrypted',
            $result
        );

        $this->assertArrayNotHasKey(
            'privateField',
            $result['seat']
        );

        $this->assertArrayNotHasKey(
            'seatKey',
            $result['seat']
        );
    }

    public function test_general_access_has_no_assigned_seat(): void
    {
        $ticket = $this->numberedTicket();

        $ticket['accessKind'] = 'general';
        $ticket['seat'] = null;

        $result = app(
            CommercialAccessPresenter::class
        )->ticket($ticket);

        $this->assertSame('general', $result['accessKind']);
        $this->assertNull($result['seat']);
    }

    public function test_general_access_rejects_assigned_seat(): void
    {
        $ticket = $this->numberedTicket();

        $ticket['accessKind'] = 'general';

        $this->expectException(DomainException::class);

        app(
            CommercialAccessPresenter::class
        )->ticket($ticket);
    }

    public function test_numbered_access_rejects_missing_seat(): void
    {
        $ticket = $this->numberedTicket();

        $ticket['seat'] = null;

        $this->expectException(DomainException::class);

        app(
            CommercialAccessPresenter::class
        )->ticket($ticket);
    }

    public function test_numbered_access_rejects_modified_identity(): void
    {
        $ticket = $this->numberedTicket();

        $ticket['seat']['number'] = 2;

        $this->expectException(DomainException::class);

        app(
            CommercialAccessPresenter::class
        )->ticket($ticket);
    }

    public function test_order_exposes_commercial_quantities(): void
    {
        $result = app(
            CommercialAccessPresenter::class
        )->order($this->commercialOrder());

        $this->assertSame('seat_map', $result['source']);
        $this->assertSame(1, $result['generalQuantity']);
        $this->assertSame(1, $result['numberedQuantity']);
    }

    public function test_order_rejects_inconsistent_quantities(): void
    {
        $order = $this->commercialOrder();

        $order['generalQuantity'] = 2;

        $this->expectException(DomainException::class);

        app(
            CommercialAccessPresenter::class
        )->order($order);
    }

    public function test_order_rejects_duplicate_seats(): void
    {
        $order = $this->commercialOrder();

        $seatId = $order['items'][0]['seatIds'][0];

        $order['quantity'] = 3;
        $order['numberedQuantity'] = 2;

        $order['items'][0]['quantity'] = 3;
        $order['items'][0]['seatIds'] = [
            $seatId,
            $seatId,
        ];

        $this->expectException(DomainException::class);

        app(
            CommercialAccessPresenter::class
        )->order($order);
    }

    public function test_ticket_matches_commercial_order(): void
    {
        app(
            CommercialAccessPresenter::class
        )->validateTicketOrder(
            $this->numberedTicket(),
            $this->commercialOrder()
        );

        $this->addToAssertionCount(1);
    }

    public function test_ticket_rejects_foreign_map_revision(): void
    {
        $ticket = $this->numberedTicket();

        $ticket['mapRevision'] = 2;

        $this->expectException(DomainException::class);

        app(
            CommercialAccessPresenter::class
        )->validateTicketOrder(
            $ticket,
            $this->commercialOrder()
        );
    }

    public function test_ticket_rejects_incorrect_position(): void
    {
        $ticket = $this->numberedTicket();

        $ticket['position'] = 2;

        $this->expectException(DomainException::class);

        app(
            CommercialAccessPresenter::class
        )->validateTicketOrder(
            $ticket,
            $this->commercialOrder()
        );
    }

    // BLUEPASS_POSITION_REGRESSION_TESTS

    public function test_general_ticket_matches_second_position(): void
    {
        $ticket = $this->numberedTicket();

        $ticket['position'] = 2;
        $ticket['accessKind'] = 'general';
        $ticket['seat'] = null;

        app(
            CommercialAccessPresenter::class
        )->validateTicketOrder(
            $ticket,
            $this->commercialOrder()
        );

        $this->addToAssertionCount(1);
    }

    public function test_general_ticket_cannot_replace_numbered_ticket(): void
    {
        $ticket = $this->numberedTicket();

        $ticket['position'] = 1;
        $ticket['accessKind'] = 'general';
        $ticket['seat'] = null;

        $this->expectException(DomainException::class);

        app(
            CommercialAccessPresenter::class
        )->validateTicketOrder(
            $ticket,
            $this->commercialOrder()
        );
    }

    public function test_ticket_position_cannot_exceed_order_quantity(): void
    {
        $ticket = $this->numberedTicket();

        $ticket['position'] = 3;

        $this->expectException(DomainException::class);

        app(
            CommercialAccessPresenter::class
        )->validateTicketOrder(
            $ticket,
            $this->commercialOrder()
        );
    }

    public function test_numbered_ticket_cannot_use_another_type(): void
    {
        $ticket = $this->numberedTicket();

        $ticket['ticketTypeId'] = 'map_other';

        $this->expectException(DomainException::class);

        app(
            CommercialAccessPresenter::class
        )->validateTicketOrder(
            $ticket,
            $this->commercialOrder()
        );
    }

}