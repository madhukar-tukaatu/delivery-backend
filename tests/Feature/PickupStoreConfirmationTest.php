<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Support\CourierStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Pickup\Jobs\SendPickupCallback;
use Modules\Pickup\Models\PickupRequest;
use Modules\Pickup\Services\GatewayPickupService;
use Modules\Pickup\Support\PickupShipmentStatus;
use Modules\Pickup\Support\PickupStatus;
use Modules\Shipment\Models\Shipment;
use Tests\TestCase;

final class PickupStoreConfirmationTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->admin = User::query()->where('role', 'super_admin')->orderBy('id')->firstOrFail();
        $this->actingAs($this->admin, 'sanctum');
    }

    /** @return array{0: PickupRequest, 1: Shipment, 2: int} */
    private function createUnconfirmedPickup(
        string $pickupStatus = PickupStatus::ON_WAY_TO_BRANCH,
        string $shipmentStatus = CourierStatus::PICKED_UP
    ): array {
        $merchantId = (int) DB::table('merchants')->orderBy('id')->value('id');
        $branchId = (int) DB::table('branches')->orderBy('id')->value('id');

        $pickupId = DB::table('pickup_requests')->insertGetId([
            'request_number' => 'PR-SC-' . strtoupper(substr(uniqid(), -6)) . random_int(10, 99),
            'merchant_id' => $merchantId,
            'branch_id' => $branchId,
            'pickup_branch_id' => $branchId,
            'assigned_to' => $this->admin->id,
            'pickup_name' => 'Store Confirmation Test',
            'pickup_phone' => '9800000000',
            'pickup_address' => 'Test Address',
            'parcel_quantity' => 1,
            'status' => $pickupStatus,
            'store_confirmed' => false,
            'store_confirmation_status' => null,
            'store_confirmed_at' => null,
            'requested_at' => now(),
            'picked_up_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $shipmentId = DB::table('shipments')->insertGetId([
            'tracking_number' => 'TST-SC-' . strtoupper(uniqid()) . random_int(10, 99),
            'merchant_id' => $merchantId,
            'service_type' => 'standard',
            'status' => $shipmentStatus,
            'merchant_status' => CourierStatus::merchantStatus($shipmentStatus),
            'origin_branch_id' => $branchId,
            'destination_branch_id' => $branchId,
            'current_branch_id' => null,
            'weight' => 1,
            'receiver_name' => 'Store Confirm Receiver',
            'receiver_phone' => '9800000000',
            'delivery_address' => 'Test Delivery Address',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('pickup_request_shipments')->insert([
            'pickup_request_id' => $pickupId,
            'shipment_id' => $shipmentId,
            'added_at' => now(),
            'status' => PickupShipmentStatus::PENDING,
            'collection_status' => PickupShipmentStatus::PENDING,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            PickupRequest::query()->findOrFail($pickupId),
            Shipment::query()->findOrFail($shipmentId),
            $merchantId,
        ];
    }

    public function test_start_transit_is_restricted_when_store_has_not_confirmed_collection(): void
    {
        [$pickup] = $this->createUnconfirmedPickup(
            pickupStatus: PickupStatus::COLLECTED,
            shipmentStatus: CourierStatus::PICKED_UP
        );

        $resp = $this->postJson(
            "/api/v1/staff/pickups/{$pickup->id}/start-transit"
        );

        $resp->assertStatus(422)
            ->assertJsonPath('message', 'The store has not confirmed the collection.');
    }

    public function test_store_confirmation_fires_webhook_updates_tables_and_allows_validation(): void
    {
        Queue::fake();

        [$pickup, $shipment, $merchantId] = $this->createUnconfirmedPickup(
            pickupStatus: PickupStatus::ARRIVED,
            shipmentStatus: CourierStatus::PICKUP_ASSIGNED
        );

        $updated = $this->app->make(GatewayPickupService::class)->confirmByStore(
            merchantId: $merchantId,
            requestNumber: $pickup->request_number,
            data: [
                'status' => 'confirmed',
                'confirmed_shipments' => [$shipment->tracking_number],
                'confirmed_by' => 'Store Manager',
                'note' => 'All handed over',
            ]
        );

        $this->assertTrue((bool) $updated->store_confirmed);
        $this->assertSame('confirmed', $updated->store_confirmation_status);
        $this->assertSame(PickupStatus::COLLECTED, $updated->status);

        $pivot = DB::table('pickup_request_shipments')
            ->where('pickup_request_id', $pickup->id)
            ->where('shipment_id', $shipment->id)
            ->first();
        $this->assertSame(PickupShipmentStatus::COLLECTED, $pivot->status);
        $this->assertSame(PickupShipmentStatus::COLLECTED, $pivot->collection_status);
        $this->assertNotNull($pivot->collected_at);

        $freshShipment = Shipment::query()->findOrFail($shipment->id);
        $this->assertSame(CourierStatus::PICKED_UP, $freshShipment->status);

        Queue::assertPushed(SendPickupCallback::class, function (SendPickupCallback $job) use ($merchantId, $pickup) {
            return $job->merchantId === $merchantId
                && ($job->payload['event'] ?? null) === 'pickup.store_confirmed'
                && ($job->payload['pickup']['request_number'] ?? null) === $pickup->request_number
                && ($job->payload['pickup']['store_confirmed'] ?? false) === true;
        });

        // Now branch validation succeeds
        $this->postJson(
            "/api/v1/admin/pickups/{$pickup->id}/shipments/{$shipment->id}/receive"
        )->assertOk();
    }

    public function test_inbound_tukaatu_webhook_confirms_pickup_and_updates_db(): void
    {
        Queue::fake();

        [$pickup, $shipment] = $this->createUnconfirmedPickup(
            pickupStatus: PickupStatus::ARRIVED,
            shipmentStatus: CourierStatus::PICKUP_ASSIGNED
        );

        $this->postJson(
            '/api/v1/express/callback',
            [
                'event' => 'pickup.store_confirmed',
                'request_number' => $pickup->request_number,
                'status' => 'confirmed',
                'confirmed_shipments' => [$shipment->tracking_number],
                'confirmed_by' => 'Tukaatu Dev Store',
                'note' => 'Confirmed via Tukaatu webhook',
            ],
            [
                'X-Tukaatu-Event' => 'pickup.store_confirmed',
            ]
        )->assertOk()
            ->assertJsonPath('data.store_confirmed', true)
            ->assertJsonPath('data.store_confirmation_status', 'confirmed');

        $freshPickup = PickupRequest::query()->findOrFail($pickup->id);
        $this->assertTrue((bool) $freshPickup->store_confirmed);
        $this->assertSame(PickupStatus::COLLECTED, $freshPickup->status);

        $freshShipment = Shipment::query()->findOrFail($shipment->id);
        $this->assertSame(CourierStatus::PICKED_UP, $freshShipment->status);
    }
}
