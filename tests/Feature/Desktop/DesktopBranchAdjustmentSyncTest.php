<?php

namespace Tests\Feature\Desktop;

use App\Models\Branch;
use App\Models\InventoryAdjustment;
use App\Models\Medicine;
use App\Models\Plan;
use App\Models\ProductBatch;
use App\Models\StockMovement;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Access\RbacProvisioner;
use App\Services\Inventory\InventoryAdjustmentService;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Licensing\LicenseKeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DesktopBranchAdjustmentSyncTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Subscription $subscription;

    private string $licenseKey;

    protected function setUp(): void
    {
        parent::setUp();

        $keyPair = sodium_crypto_sign_keypair();
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($keyPair)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($keyPair)),
        ]);

        $this->tenant = $this->createTenant([
            'name' => 'Desktop Pharmacy',
            'slug' => 'desktop-pharmacy',
        ]);

        $plan = Plan::query()->create([
            'name' => 'Standard',
            'code' => 'STANDARD',
            'price' => 1000,
            'billing_period' => 'monthly',
            'max_android_devices' => 1,
            'max_windows_devices' => 2,
            'max_branches' => 1,
            'offline_grace_days' => 7,
            'features' => ['advanced_reports'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->subscription = Subscription::query()->create([
            'business_id' => $this->tenant->business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'auto_renew' => false,
        ]);

        $this->licenseKey = app(LicenseKeyService::class)->rotate($this->subscription);
    }

    public function test_exact_server_batch_is_required_and_the_scoped_request_replays_without_adjusting_twice(): void
    {
        [$main, $batch, $otherBatch, $actor, $access, $revision] = $this->fixture();
        $route = '/api/v1/desktop/sync/push';
        $headers = ['X-Darmaltoon-Branch-Scope' => $revision];
        $event = $this->event($main, $batch, $actor, '11111111-1111-4111-8111-111111111112');
        $legacyLooking = ['events' => [$event]];
        unset($legacyLooking['events'][0]['payload']['protocol'], $legacyLooking['events'][0]['payload']['server_product_batch_id']);
        $legacyLooking['events'][0]['payload'] += [
            'number' => 'ADJ-LEGACY-LOOKING', 'medicine_code' => 'SYNC1',
            'batch_number' => 'SAME', 'stock_location_code' => $main->code,
        ];

        $this->withToken($access)->postJson($route, ['events' => [$event]], $headers)->assertOk()
            ->assertJsonPath('data.results.0.code', 'branch_event_not_supported');
        config(['pharmacy.branch_management.desktop_adjustment_sync' => true]);
        $this->postJson($route, $legacyLooking)->assertOk()
            ->assertJsonPath('data.results.0.code', 'branch_protocol_required');
        $this->postJson($route, $legacyLooking, $headers)->assertOk()
            ->assertJsonPath('data.results.0.code', 'branch_adjustment_identity_required');
        $this->postJson($route, ['events' => [$event]], ['X-Darmaltoon-Branch-Scope' => str_repeat('0', 64)])
            ->assertConflict()->assertJsonPath('code', 'branch_scope_changed');

        $wrongBatch = $event;
        $wrongBatch['payload']['server_product_batch_id'] = $otherBatch->id;
        $this->postJson($route, ['events' => [$wrongBatch]], $headers)->assertOk()
            ->assertJsonPath('data.results.0.code', 'branch_adjustment_batch_mismatch')
            ->assertJsonPath('data.results.0.requires_reconciliation', true);
        $wrongActor = $event;
        $wrongActor['payload']['actor_user_id'] = (string) ($actor + 999);
        $this->postJson($route, ['events' => [$wrongActor]], $headers)->assertOk()
            ->assertJsonPath('data.results.0.code', 'branch_identity_mismatch');
        $invalid = $event;
        $invalid['payload']['quantity_delta'] = '-11.0000';
        $this->postJson($route, ['events' => [$invalid]], $headers)->assertOk()
            ->assertJsonPath('data.results.0.code', 'branch_adjustment_invalid');
        $this->assertSame(0, $this->tenant->run(fn (): int => InventoryAdjustment::query()->count()));
        $this->assertSame(0, $this->tenant->run(fn (): int => StockMovement::query()->count()));

        $response = $this->postJson($route, ['events' => [$event]], $headers)->assertOk()
            ->assertJsonPath('data.results.0.status', 'accepted');
        $id = $response->json('data.results.0.server_id');
        $this->assertNotEmpty($id);
        $equivalent = $event;
        $equivalent['payload']['quantity_delta'] = '-2';
        $this->postJson($route, ['events' => [$equivalent]], $headers)->assertOk()
            ->assertJsonPath('data.results.0.server_id', $id);
        $changed = $event;
        $changed['payload']['reason'] = 'Different stock correction';
        $this->postJson($route, ['events' => [$changed]], $headers)->assertOk()
            ->assertJsonPath('data.results.0.code', 'branch_idempotency_conflict');
        $this->tenant->run(function () use ($batch, $otherBatch, $id, $event, $actor): void {
            $movement = StockMovement::query()->sole();
            $this->assertSame($event['idempotency_key'], $movement->idempotency_key);
            $this->assertSame($id, $movement->source_id);
            $this->assertSame($actor, (int) $movement->actor_id);
            $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $movement->metadata['desktop_branch_request_sha256']);
            $this->assertSame(1, InventoryAdjustment::query()->count());
            $this->assertSame('8.0000', $batch->fresh()->available_quantity);
            $this->assertSame('10.0000', $otherBatch->fresh()->available_quantity);
        });
    }

    public function test_existing_legacy_adjustment_with_the_same_operation_key_is_never_reapplied_or_adopted(): void
    {
        [$main, $batch, $otherBatch, $actor, $access, $revision] = $this->fixture();
        config(['pharmacy.branch_management.desktop_adjustment_sync' => true]);
        $event = $this->event($main, $batch, $actor, '11111111-1111-4111-8111-111111111113');
        $this->tenant->run(function () use ($batch, $actor, $event): void {
            app(InventoryAdjustmentService::class)->post($batch, '-2.0000', 'correction',
                'Synthetic stock correction', $actor, $event['idempotency_key']);
        });
        $this->withToken($access)->postJson('/api/v1/desktop/sync/push', ['events' => [$event]],
            ['X-Darmaltoon-Branch-Scope' => $revision])->assertOk()
            ->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.code', 'branch_idempotency_conflict')
            ->assertJsonPath('data.results.0.requires_reconciliation', true);
        $this->tenant->run(function () use ($batch): void {
            $movement = StockMovement::query()->sole();
            $this->assertArrayNotHasKey('desktop_branch_request_sha256', $movement->metadata);
            $this->assertSame(1, InventoryAdjustment::query()->count());
            $this->assertSame('8.0000', $batch->fresh()->available_quantity);
        });
    }

    private function fixture(): array
    {
        $main = app(InventoryProvisioner::class)->ensureDefaults($this->tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($this->tenant, 'Owner', 'owner@example.test', 'secret-password');
        [$batch, $otherBatch] = $this->tenant->run(function () use ($main): array {
            $branch = Branch::query()->create(['name' => 'Other branch', 'code' => 'OTH', 'is_active' => true]);
            $other = $branch->locations()->create(['name' => 'Other stock', 'code' => 'OTH', 'kind' => 'store', 'is_active' => true]);
            $medicine = Medicine::query()->create(['medicine_code' => 'SYNC1', 'brand_name' => 'Synthetic Medicine', 'sale_unit' => 'tablet']);
            $batch = fn ($location): ProductBatch => ProductBatch::query()->create([
                'medicine_id' => $medicine->id, 'branch_id' => $location->branch_id, 'stock_location_id' => $location->id,
                'batch_number' => 'SAME', 'batch_key' => 'SAME', 'status' => 'active',
                'received_quantity' => 10, 'available_quantity' => 10, 'purchase_cost' => 3, 'sale_price' => 5,
            ]);

            return [$batch($main), $batch($other)];
        });

        $device = '11111111-1111-4111-8111-111111111111';
        $lease = $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->licenseKey, 'device_id' => $device, 'platform' => 'windows', 'device_name' => 'Counter',
        ])->assertOk()->json('data.lease_token');
        $access = $this->withToken($lease)->postJson('/api/v1/desktop/session/login', [
            'device_id' => $device, 'email' => 'owner@example.test', 'password' => 'secret-password',
        ])->assertOk()->json('data.access_token');
        $revision = $this->withToken($access)->getJson('/api/v1/desktop/access/branch-scope')->assertOk()->json('data.revision');

        return [$main, $batch, $otherBatch, (int) $owner->id, $access, $revision];
    }

    private function event($location, ProductBatch $batch, int $actor, string $local): array
    {
        $key = 'inventory-adjustment:'.$local.':posted';

        return [
            'idempotency_key' => $key, 'event_type' => 'inventory.adjusted',
            'payload' => [
                'protocol' => 'branch_inventory_adjustment_v1',
                'tenant_id' => (string) $this->tenant->id, 'actor_user_id' => (string) $actor,
                'branch_id' => $location->branch_id, 'stock_location_id' => $location->id,
                'server_product_batch_id' => $batch->id, 'idempotency_key' => $key, 'local_id' => $local,
                'quantity_delta' => '-2.0000', 'reason_code' => 'correction', 'reason' => 'Synthetic stock correction',
            ],
        ];
    }
}
