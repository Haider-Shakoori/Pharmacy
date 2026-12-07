<?php

namespace Tests\Feature\Desktop;

use App\Models\Branch;
use App\Models\InventoryAdjustment;
use App\Models\Medicine;
use App\Models\Permission;
use App\Models\Plan;
use App\Models\ProductBatch;
use App\Models\StockMovement;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Access\RbacProvisioner;
use App\Services\Inventory\InventoryAdjustmentService;
use App\Services\Inventory\InventoryBatchSnapshot;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Licensing\LicenseKeyService;
use App\Services\Licensing\SignedTokenVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
            ->assertJsonPath('data.results.0.code', 'branch_event_not_supported')
            ->assertJsonMissingPath('data.results.0.acceptance_receipt');
        config(['pharmacy.branch_management.desktop_adjustment_sync' => true]);
        $this->postJson($route, $legacyLooking)->assertOk()
            ->assertJsonPath('data.results.0.code', 'branch_protocol_required');
        $this->postJson($route, $legacyLooking, $headers)->assertOk()
            ->assertJsonPath('data.results.0.code', 'branch_adjustment_identity_required');
        $this->postJson($route, ['events' => [$event]], ['X-Darmaltoon-Branch-Scope' => str_repeat('0', 64)])
            ->assertConflict()->assertJsonPath('code', 'branch_scope_changed');

        $invalidProofInputs = $event;
        unset($invalidProofInputs['payload']['original_payload_sha256']);
        $this->postJson($route, ['events' => [$invalidProofInputs]], $headers)->assertOk()
            ->assertJsonPath('data.results.0.code', 'branch_adjustment_identity_required')
            ->assertJsonMissingPath('data.results.0.acceptance_receipt');
        $invalidProofInputs = $event;
        $invalidProofInputs['payload']['database_instance_id'] = '00000000-0000-0000-0000-000000000000';
        $this->postJson($route, ['events' => [$invalidProofInputs]], $headers)->assertOk()
            ->assertJsonPath('data.results.0.code', 'branch_adjustment_identity_required')
            ->assertJsonMissingPath('data.results.0.acceptance_receipt');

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
        $acceptanceId = $response->json('data.results.0.acceptance_id');
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $acceptanceId);
        $verifier = app(SignedTokenVerifier::class);
        $firstReceipt = $response->json('data.results.0.acceptance_receipt');
        $claims = $verifier->verify($firstReceipt, purpose: 'desktop_branch_adjustment_acceptance');
        $sessionClaims = $verifier->verify($access, purpose: 'desktop_access');
        $this->assertSame(1, $claims['v']);
        $this->assertSame(1, $claims['schema_version']);
        $this->assertSame($acceptanceId, $claims['acceptance_id']);
        $this->assertSame($revision, $claims['scope_revision']);
        $this->assertSame($id, $claims['server_id']);
        $this->assertSame((string) $actor, $claims['user_id']);
        $this->assertSame($sessionClaims['activation_id'], $claims['activation_id']);
        $this->assertSame($sessionClaims['device_id'], $claims['device_id']);
        $this->assertSame('windows', $claims['platform']);
        foreach (['tenant_id', 'database_instance_id', 'branch_id', 'stock_location_id', 'server_product_batch_id',
            'idempotency_key', 'local_id', 'original_payload_sha256'] as $field) {
            $this->assertSame($event['payload'][$field], $claims[$field]);
        }
        $this->assertSame(300, $claims['expires_at'] - $claims['issued_at']);
        $this->assertArrayNotHasKey('reason', $claims);
        $this->assertArrayNotHasKey('quantity_delta', $claims);
        $this->assertArrayNotHasKey('payload', $claims);

        $equivalent = $event;
        $equivalent['payload']['quantity_delta'] = '-2';
        $equivalent['payload']['original_payload_sha256'] = strtolower($equivalent['payload']['original_payload_sha256']);
        $this->travel(5)->seconds();
        $retryResponse = $this->postJson($route, ['events' => [$equivalent]], $headers)->assertOk()
            ->assertJsonPath('data.results.0.server_id', $id)
            ->assertJsonPath('data.results.0.acceptance_id', $acceptanceId);
        $retryReceipt = $retryResponse->json('data.results.0.acceptance_receipt');
        $retryClaims = $verifier->verify($retryReceipt, purpose: 'desktop_branch_adjustment_acceptance');
        $this->assertNotSame($firstReceipt, $retryReceipt);
        $this->assertGreaterThan($claims['expires_at'], $retryClaims['expires_at']);
        $this->assertSame($claims['acceptance_id'], $retryClaims['acceptance_id']);

        foreach (['database_instance_id' => 'f8532f25-04eb-46fc-9ef1-74dd632fc380',
            'original_payload_sha256' => str_repeat('F', 64)] as $field => $differentValue) {
            $different = $event;
            $different['payload'][$field] = $differentValue;
            $this->postJson($route, ['events' => [$different]], $headers)->assertOk()
                ->assertJsonPath('data.results.0.code', 'branch_idempotency_conflict')
                ->assertJsonMissingPath('data.results.0.acceptance_receipt');
        }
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
            ->assertJsonPath('data.results.0.requires_reconciliation', true)
            ->assertJsonMissingPath('data.results.0.acceptance_receipt');
        $this->tenant->run(function () use ($batch): void {
            $movement = StockMovement::query()->sole();
            $this->assertArrayNotHasKey('desktop_branch_request_sha256', $movement->metadata);
            $this->assertSame(1, InventoryAdjustment::query()->count());
            $this->assertSame('8.0000', $batch->fresh()->available_quantity);
        });
    }

    public function test_adjustment_replay_during_location_revocation_does_not_release_a_receipt_or_change_stock(): void
    {
        [$main, $batch, $otherBatch, $actor, $access, $revision] = $this->fixture();
        config(['pharmacy.branch_management.desktop_adjustment_sync' => true]);
        $route = '/api/v1/desktop/sync/push';
        $headers = ['X-Darmaltoon-Branch-Scope' => $revision];
        $event = $this->event($main, $batch, $actor, '11111111-1111-4111-8111-111111111114');
        $accepted = $this->withToken($access)->postJson($route, ['events' => [$event]], $headers)
            ->assertOk()->assertJsonPath('data.results.0.status', 'accepted');
        $acceptanceId = $accepted->json('data.results.0.acceptance_id');
        $serverId = $accepted->json('data.results.0.server_id');

        $this->tenant->run(fn () => $main->newQuery()->whereKey($main->id)->update(['is_active' => false]));
        $restrictedRevision = $this->getJson('/api/v1/desktop/access/branch-scope')->assertOk()->json('data.revision');
        $this->assertNotSame($revision, $restrictedRevision);
        $this->postJson($route, ['events' => [$event]], $headers)->assertConflict()
            ->assertJsonPath('code', 'branch_scope_changed')
            ->assertJsonMissingPath('data.results.0.acceptance_receipt');
        $this->postJson($route, ['events' => [$event]], ['X-Darmaltoon-Branch-Scope' => $restrictedRevision])
            ->assertOk()->assertJsonPath('data.results.0.code', 'branch_location_denied')
            ->assertJsonMissingPath('data.results.0.acceptance_id')
            ->assertJsonMissingPath('data.results.0.acceptance_receipt');

        $this->tenant->run(fn () => $main->newQuery()->whereKey($main->id)->update(['is_active' => true]));
        $restoredRevision = $this->getJson('/api/v1/desktop/access/branch-scope')->assertOk()->json('data.revision');
        $restored = $this->postJson($route, ['events' => [$event]], ['X-Darmaltoon-Branch-Scope' => $restoredRevision])
            ->assertOk()->assertJsonPath('data.results.0.status', 'accepted')
            ->assertJsonPath('data.results.0.acceptance_id', $acceptanceId)
            ->assertJsonPath('data.results.0.server_id', $serverId);
        $claims = app(SignedTokenVerifier::class)->verify($restored->json('data.results.0.acceptance_receipt'),
            purpose: 'desktop_branch_adjustment_acceptance');
        $this->assertSame($restoredRevision, $claims['scope_revision']);
        $this->tenant->run(function () use ($batch, $otherBatch, $event): void {
            $this->assertSame($event['idempotency_key'], StockMovement::query()->sole()->idempotency_key);
            $this->assertSame(1, InventoryAdjustment::query()->count());
            $this->assertSame('8.0000', $batch->fresh()->available_quantity);
            $this->assertSame('10.0000', $otherBatch->fresh()->available_quantity);
        });
    }

    public function test_exact_batch_identity_requires_current_location_and_returns_no_operational_fields(): void
    {
        [$main, $batch, $otherBatch, , $access, $revision] = $this->fixture();
        $base = '/api/v1/desktop/branches/'.$main->branch_id.'/locations/'.$main->id.'/inventory-batches/';
        $headers = ['X-Darmaltoon-Branch-Scope' => $revision];
        $target = $base.$batch->id.'/identity';

        config(['pharmacy.branch_management.desktop_read_models' => true]);
        $this->withToken($access)->getJson($target, $headers)->assertNotFound();
        config(['pharmacy.branch_management.desktop_adjustment_sync' => true]);
        $this->getJson($target, ['X-Darmaltoon-Branch-Scope' => str_repeat('0', 64)])->assertForbidden();
        $this->getJson($base.$otherBatch->id.'/identity', $headers)->assertNotFound();
        $this->getJson($target, $headers)->assertOk()
            ->assertExactJson(['data' => [
                'protocol' => 'desktop_branch_batch_identity_v1',
                'scope_revision' => $revision,
                'branch_id' => $main->branch_id,
                'stock_location_id' => $main->id,
                'id' => $batch->id,
            ]]);
        $this->tenant->run(function () use ($batch): void {
            $this->assertSame('10.0000', $batch->fresh()->available_quantity);
            $this->assertSame(0, StockMovement::query()->count());
        });
    }

    public function test_administrator_batch_approval_is_exact_durable_renewable_and_revocable(): void
    {
        [$main, $batch, , , $access, $revision] = $this->fixture();
        $url = '/api/v1/desktop/branches/'.$main->branch_id.'/batch-import-approvals';
        $headers = ['X-Darmaltoon-Branch-Scope' => $revision];
        $input = $this->approvalInput($batch, $main->id);
        $this->withToken($access)->postJson($url, $input, $headers)->assertNotFound();
        config(['pharmacy.branch_management.desktop_batch_import_approvals' => true]);
        $response = $this->postJson($url, $input, $headers)->assertOk();
        $id = $response->json('data.source_record');
        $token = $response->json('data.approval_token');
        $parts = explode('.', $token);
        $payload = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $signature = base64_decode(strtr($parts[2], '-_', '+/'), true);
        $this->assertTrue(sodium_crypto_sign_verify_detached($signature, $payload,
            base64_decode(config('pharmacy.license.signing_public_key'), true)));
        $claims = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($id, $claims['Ticket']['Evidence']['LocalAuditReference']);
        $this->assertSame(2, $claims['Ticket']['Evidence']['Kind']);
        $this->assertSame($input['local_medicine_id'], $claims['Ticket']['LocalMedicineId']);
        $this->assertSame($batch->medicine_id, $claims['Ticket']['ServerMedicineId']);
        $this->assertSame(strtoupper(hash('sha256', $input['batch_content_json'])), $claims['BatchContentSha256']);
        $this->postJson($url, $input, $headers)->assertOk()->assertJsonPath('data.source_record', $id);
        $this->travel(2)->seconds();
        $renewed = $this->getJson($url.'/'.$id, $headers)->assertOk()->json('data.approval_token');
        $this->assertNotSame($token, $renewed);
        $this->postJson($url, [...$input, 'local_medicine_id' => 'different'], $headers)->assertConflict();
        $this->postJson($url.'/'.$id.'/revoke', [], $headers)->assertOk();
        $this->postJson($url.'/'.$id.'/revoke', [], $headers)->assertOk();
        $this->getJson($url.'/'.$id, $headers)->assertForbidden();
        $this->postJson($url, $input, $headers)->assertConflict();
        $this->tenant->run(function () use ($batch): void {
            $this->assertSame(1, DB::table('desktop_batch_import_approvals')->count());
            $this->assertGreaterThanOrEqual(2, DB::table('desktop_batch_import_approval_issuances')->count());
            $this->assertSame('10.0000', $batch->fresh()->available_quantity);
            $this->assertSame(0, StockMovement::query()->count());
        });
        // Public synthetic fixture consumed by the Desktop interoperability regression.
        fwrite(STDOUT, "\nBATCH_APPROVAL_CONTRACT=".base64_encode(json_encode([
            'public_key' => config('pharmacy.license.signing_public_key'), 'token' => $token,
            'expected' => $claims, 'remote_payload_json' => $input['remote_payload_json'],
            'batch_content_json' => $input['batch_content_json'],
        ], JSON_THROW_ON_ERROR))."\n");
    }

    public function test_batch_approval_rechecks_administrator_permission_and_scope(): void
    {
        [$main, $batch, , $actor, $access, $revision] = $this->fixture();
        config(['pharmacy.branch_management.desktop_batch_import_approvals' => true]);
        $url = '/api/v1/desktop/branches/'.$main->branch_id.'/batch-import-approvals';
        $input = $this->approvalInput($batch, $main->id);
        $headers = ['X-Darmaltoon-Branch-Scope' => $revision];
        $this->withToken($access)->postJson($url, $input, ['X-Darmaltoon-Branch-Scope' => str_repeat('0', 64)])->assertForbidden();
        $id = $this->postJson($url, $input, $headers)->assertOk()->json('data.source_record');
        $this->tenant->run(function () use ($actor): void {
            $user = User::query()->findOrFail($actor);
            foreach ($user->roles as $role) {
                $role->permissions()->detach(Permission::query()->where('code', 'users.manage')->value('id'));
            }
        });
        $newRevision = $this->getJson('/api/v1/desktop/access/branch-scope')->assertOk()->json('data.revision');
        $this->getJson($url.'/'.$id, ['X-Darmaltoon-Branch-Scope' => $newRevision])->assertForbidden();
        $this->postJson($url, $input, ['X-Darmaltoon-Branch-Scope' => $newRevision])->assertForbidden();
        $this->tenant->run(function () use ($actor): void {
            $user = User::query()->findOrFail($actor);
            $permission = Permission::query()->where('code', 'users.manage')->value('id');
            $user->roles->first()->permissions()->syncWithoutDetaching([$permission]);
        });
        $restored = $this->getJson('/api/v1/desktop/access/branch-scope')->assertOk()->json('data.revision');
        $this->getJson($url.'/'.$id, ['X-Darmaltoon-Branch-Scope' => $restored])->assertOk()->assertJsonPath('data.source_record', $id);
        $this->tenant->business->forceFill(['desktop_cloud_sync_enabled' => false])->save();
        $this->getJson($url.'/'.$id, ['X-Darmaltoon-Branch-Scope' => $restored])->assertForbidden();
    }

    public function test_batch_approval_rejects_other_branch_and_medicine_but_preserves_historical_linkage(): void
    {
        [$main, $batch, $otherBatch, , $access, $revision] = $this->fixture();
        config(['pharmacy.branch_management.desktop_batch_import_approvals' => true]);
        $url = '/api/v1/desktop/branches/'.$main->branch_id.'/batch-import-approvals';
        $headers = ['X-Darmaltoon-Branch-Scope' => $revision];
        $input = $this->approvalInput($batch, $main->id);
        $this->withToken($access)->postJson($url, [...$input, 'server_batch_id' => $otherBatch->id], $headers)->assertConflict();
        $this->postJson($url, [...$input, 'server_medicine_id' => (string) Str::ulid()], $headers)->assertConflict();
        $id = $this->postJson($url, $input, $headers)->assertOk()->json('data.source_record');
        $this->tenant->run(fn () => $batch->forceFill(['available_quantity' => 9])->save());
        $this->getJson($url.'/'.$id, $headers)->assertOk()->assertJsonPath('data.source_record', $id);
        $this->postJson($url, $input, $headers)->assertConflict();
        $this->tenant->run(function () use ($batch): void {
            $this->assertSame('9.0000', $batch->fresh()->available_quantity);
            $this->assertSame(0, StockMovement::query()->count());
        });
    }

    private function approvalInput(ProductBatch $batch, string $location): array
    {
        return $this->tenant->run(function () use ($batch, $location): array {
            $batch = $batch->fresh();
            $remote = InventoryBatchSnapshot::forBatch($batch);
            $local = [
                'Id' => '11111111-2222-4333-8444-555555555555', 'MedicineId' => '22222222-2222-4333-8444-555555555555',
                'SupplierId' => null, 'PurchaseOrderId' => null, 'GoodsReceiptId' => null,
                'BranchId' => $batch->branch_id, 'StockLocationId' => $location,
                'BatchNumber' => $batch->batch_number, 'BatchKey' => $batch->batch_key, 'ManufacturedAt' => null,
                'ExpiresAt' => null, 'Status' => 'active', 'ReceivedQuantity' => 10, 'AvailableQuantity' => 10,
                'PurchaseCost' => 3, 'SalePrice' => 5, 'LastMovementAt' => null,
                'CreatedAt' => rtrim(rtrim($batch->created_at->copy()->utc()->format('Y-m-d\\TH:i:s.u'), '0'), '.').'+00:00',
                'UpdatedAt' => rtrim(rtrim($batch->updated_at->copy()->utc()->format('Y-m-d\\TH:i:s.u'), '0'), '.').'+00:00',
            ];

            return [
                'confirmation' => 'approve_exact_batch_mapping', 'request_key' => '33333333-2222-4333-8444-555555555555',
                'database_instance_id' => '44444444-2222-4333-8444-555555555555',
                'local_batch_id' => $local['Id'], 'local_medicine_id' => $local['MedicineId'],
                'server_batch_id' => $batch->id, 'server_medicine_id' => $batch->medicine_id, 'stock_location_id' => $location,
                'remote_payload_json' => json_encode($remote, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'batch_content_json' => json_encode($local, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'cursor_before' => null,
            ];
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
                'database_instance_id' => 'b6cfe086-2c92-4776-b4e2-dac91169206d',
                'original_payload_sha256' => strtoupper(hash('sha256', 'Synthetic pending adjustment '.$local)),
                'quantity_delta' => '-2.0000', 'reason_code' => 'correction', 'reason' => 'Synthetic stock correction',
            ],
        ];
    }
}
