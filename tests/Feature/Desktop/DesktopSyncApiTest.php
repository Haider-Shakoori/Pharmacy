<?php

namespace Tests\Feature\Desktop;

use App\Models\Branch;
use App\Models\BranchStockTransfer;
use App\Models\Customer;
use App\Models\Medicine;
use App\Models\Plan;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\StockLocation;
use App\Models\Subscription;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Access\RbacProvisioner;
use App\Services\Accounting\OperationalAccountingService;
use App\Services\Branches\BranchTransferService;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Inventory\PostGoodsReceiptToInventory;
use App\Services\Inventory\StockMovementService;
use App\Services\Licensing\LicenseKeyService;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Mobile\MobileGoodsReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DesktopSyncApiTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private string $licenseKey;

    private string $accessToken;

    private string $activationId;

    private string $deviceId = '77777777-7777-4777-8777-777777777777';

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        $keyPair = sodium_crypto_sign_keypair();
        config([
            'pharmacy.license.signing_private_key' => base64_encode(
                sodium_crypto_sign_secretkey($keyPair),
            ),
            'pharmacy.license.signing_public_key' => base64_encode(
                sodium_crypto_sign_publickey($keyPair),
            ),
        ]);

        $this->tenant = $this->createTenant([
            'name' => 'Desktop Sync Pharmacy',
            'slug' => 'desktop-sync-pharmacy',
        ]);

        $plan = Plan::query()->create([
            'name' => 'Desktop Sync',
            'code' => 'DESKTOP_SYNC',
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

        $subscription = Subscription::query()->create([
            'business_id' => $this->tenant->business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'auto_renew' => false,
        ]);

        $this->licenseKey = app(LicenseKeyService::class)->rotate($subscription);

        $owner = app(RbacProvisioner::class)->provisionOwner(
            $this->tenant,
            'Desktop Owner',
            'desktop-owner@example.test',
            'secret-password',
        );
        $this->userId = (int) $owner->id;

        $this->seedInventory();

        $activation = $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->licenseKey,
            'device_id' => $this->deviceId,
            'platform' => 'windows',
            'device_name' => 'Main Pharmacy Server',
        ])->assertOk();

        $this->activationId = (string) $activation->json('data.activation_id');

        $login = $this->withToken($activation->json('data.lease_token'))
            ->postJson('/api/v1/desktop/session/login', [
                'device_id' => $this->deviceId,
                'email' => 'desktop-owner@example.test',
                'password' => 'secret-password',
            ])
            ->assertOk();

        $this->accessToken = (string) $login->json('data.access_token');
    }

    public function test_desktop_branch_scope_uses_same_contract_and_respects_cloud_sync_setting(): void
    {
        $route = '/api/v1/desktop/access/branch-scope';
        $this->getJson($route)->assertUnauthorized();
        $before = $this->withToken($this->accessToken)->getJson($route)->assertOk()
            ->assertJsonPath('data.tenant_id', $this->tenant->id)
            ->assertJsonPath('data.user_id', (string) $this->userId)
            ->assertJsonPath('data.mode', 'all')
            ->assertJsonPath('data.enforcement', 'preview_only')
            ->assertJsonPath('data.offline_authorized', false);
        $ids = $this->tenant->run(function (): array {
            $branch = Branch::query()->create(['code' => 'B2', 'name' => 'Other branch', 'is_active' => true]);
            $location = $branch->locations()->create(['code' => 'MAIN', 'name' => 'Branch stock', 'kind' => 'store', 'is_active' => true]);
            $user = User::query()->findOrFail($this->userId);
            $user->forceFill(['branch_access_mode' => 'assigned'])->save();
            $user->branches()->sync([$branch->id]);

            return [$branch->id, $location->id];
        });
        $after = $this->withToken($this->accessToken)->getJson($route)->assertOk()
            ->assertJsonPath('data.branch_ids', [$ids[0]])
            ->assertJsonPath('data.location_ids', [$ids[1]]);
        $this->assertNotSame($before->json('data.revision'), $after->json('data.revision'));
        $this->tenant->business->forceFill(['desktop_cloud_sync_enabled' => false])->save();
        $this->withToken($this->accessToken)->getJson($route)->assertStatus(409)->assertJsonPath('code', 'desktop_sync_disabled');
    }

    public function test_desktop_scoped_sync_does_not_fall_back_to_unrestricted_legacy_streams(): void
    {
        $route = '/api/v1/desktop/access/branch-scope';
        $pull = '/api/v1/desktop/sync/pull/';
        $location = $this->tenant->run(function (): string {
            $branch = Branch::query()->create(['code' => 'B2', 'name' => 'Second branch', 'is_active' => true]);
            $location = $branch->locations()->create(['code' => 'MAIN', 'name' => 'Other main stock', 'kind' => 'store', 'is_active' => true]);
            $user = User::query()->findOrFail($this->userId);
            $user->forceFill(['branch_access_mode' => 'assigned'])->save();
            $user->branches()->sync([$branch->id]);

            return $location->id;
        });
        $this->withToken($this->accessToken)->getJson($pull.'stock_locations')->assertStatus(409)->assertJsonPath('code', 'branch_protocol_required');
        $revision = $this->getJson($route)->assertOk()->json('data.revision');
        $this->withHeader('X-Darmaltoon-Branch-Scope', $revision);
        $this->getJson($pull.'stock_locations')->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $location);
        $this->getJson($pull.'inventory')->assertOk()->assertJsonCount(0, 'data.data');
        $this->getJson($pull.'supplier_payments')->assertStatus(409)->assertJsonPath('code', 'branch_stream_not_supported');
        $event = ['idempotency_key' => 'desktop-branch:1', 'event_type' => 'inventory.adjusted', 'payload' => ['stock_location_code' => 'MAIN']];
        $this->postJson('/api/v1/desktop/sync/push', ['events' => [$event]])->assertOk()->assertJsonPath('data.results.0.code', 'branch_event_not_supported')->assertJsonPath('data.results.0.retryable', true);
    }

    public function test_branch_transfer_stream_only_exposes_authorized_transfers(): void
    {
        $this->freezeTime();
        $ids = $this->tenant->run(function (): array {
            $source = StockLocation::query()->where('code', 'MAIN')->sole();
            $locations = [$source];
            foreach (['B2', 'B3'] as $code) {
                $branch = Branch::query()->create(['code' => $code, 'name' => $code, 'is_active' => true]);
                $locations[] = $branch->locations()->create(['code' => 'MAIN', 'name' => $code.' stock', 'kind' => 'store', 'is_active' => true]);
            }
            $batch = ProductBatch::query()->where('stock_location_id', $source->id)->sole();
            $service = app(BranchTransferService::class);
            $transfer = $service->request($this->userId, ['source_location_id' => $source->id, 'destination_location_id' => $locations[1]->id, 'lines' => [['source_batch_id' => $batch->id, 'quantity' => '2']]], 'sync-transfer');
            $service->transition($this->userId, $transfer->id, 'approve', 'sync-approve');
            $service->transition($this->userId, $transfer->id, 'dispatch', 'sync-dispatch');
            $user = User::query()->findOrFail($this->userId);
            $user->forceFill(['branch_access_mode' => 'assigned'])->save();
            $user->branches()->sync([$locations[1]->branch_id]);

            return [$transfer->id, $locations[2]->branch_id];
        });
        $this->withToken($this->accessToken)->getJson('/api/v1/desktop/sync/pull/branch_transfers')->assertStatus(409);
        $scope = $this->getJson('/api/v1/desktop/access/branch-scope')->assertOk()->json('data.revision');
        $page = $this->withHeader('X-Darmaltoon-Branch-Scope', $scope)->getJson('/api/v1/desktop/sync/pull/branch_transfers')
            ->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $ids[0])
            ->assertJsonPath('data.data.0.lines.0.in_transit_quantity', '2.0000');
        $cursor = $page->json('data.next_cursor');
        $this->assertStringStartsWith('bt1.', $cursor);
        $this->tenant->run(function () use ($ids): void {
            $transfer = BranchStockTransfer::query()->with('lines')->findOrFail($ids[0]);
            app(BranchTransferService::class)->transition($this->userId, $transfer->id, 'receive', 'sync-receive', [['line_id' => $transfer->lines->sole()->id, 'quantity' => '1']]);
        });
        $next = $this->getJson('/api/v1/desktop/sync/pull/branch_transfers?cursor='.urlencode($cursor))->assertOk()
            ->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.status', 'partially_received')
            ->assertJsonPath('data.data.0.lines.0.in_transit_quantity', '1.0000');
        $this->getJson('/api/v1/desktop/sync/pull/branch_transfers?cursor='.urlencode($next->json('data.next_cursor')))->assertOk()->assertJsonCount(0, 'data.data');
        $this->getJson('/api/v1/desktop/sync/pull/inventory?cursor='.urlencode($cursor))->assertUnprocessable();

        $this->tenant->run(fn () => User::query()->findOrFail($this->userId)->branches()->sync([$ids[1]]));
        $scope = $this->getJson('/api/v1/desktop/access/branch-scope')->assertOk()->json('data.revision');
        $this->withHeader('X-Darmaltoon-Branch-Scope', $scope)->getJson('/api/v1/desktop/sync/pull/branch_transfers')->assertOk()->assertJsonCount(0, 'data.data');
    }

    public function test_platform_can_disable_desktop_cloud_sync_without_disabling_local_session(): void
    {
        $this->withToken($this->accessToken)
            ->getJson('/api/v1/desktop/sync/status')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.managed_by', 'platform');

        $this->tenant->business->forceFill([
            'desktop_cloud_sync_enabled' => false,
        ])->save();

        $this->withToken($this->accessToken)
            ->getJson('/api/v1/desktop/sync/status')
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.managed_by', 'platform');

        $this->withToken($this->accessToken)
            ->getJson('/api/v1/desktop/sync/pull/medicines?limit=1')
            ->assertStatus(409)
            ->assertJsonPath('code', 'desktop_sync_disabled');

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/desktop/sync/push', [
                'events' => [[
                    'idempotency_key' => 'sync-disabled:test',
                    'event_type' => 'customer.upsert',
                    'payload' => [
                        'v' => 1,
                        'local_id' => 'disabled-sync-customer',
                        'idempotency_key' => 'sync-disabled:test',
                        'name' => 'Queued Offline Customer',
                        'phone' => null,
                        'email' => null,
                        'credit_limit' => '0.0000',
                        'is_active' => true,
                        'notes' => null,
                    ],
                ]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'desktop_sync_disabled');
    }

    public function test_desktop_sync_pull_rejects_invalid_pagination_parameters(): void
    {
        $maxPageSize = (int) config('pharmacy.performance.sync_max_page_size', 250);

        $this->withToken($this->accessToken)
            ->getJson('/api/v1/desktop/sync/pull/medicines?limit=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('limit');

        $this->withToken($this->accessToken)
            ->getJson('/api/v1/desktop/sync/pull/medicines?limit='.($maxPageSize + 1))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('limit');

        $this->withToken($this->accessToken)
            ->getJson('/api/v1/desktop/sync/pull/medicines?cursor='.str_repeat('a', 1001))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cursor');
    }

    public function test_desktop_sync_push_validates_event_batch_size_and_required_fields(): void
    {
        $this->withToken($this->accessToken)
            ->postJson('/api/v1/desktop/sync/push', ['events' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('events');

        $tooManyEvents = array_fill(0, 26, [
            'idempotency_key' => 'batch-test',
            'event_type' => 'customer.upsert',
            'payload' => ['v' => 1],
        ]);

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/desktop/sync/push', ['events' => $tooManyEvents])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('events');

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/desktop/sync/push', [
                'events' => [['event_type' => 'customer.upsert', 'payload' => ['v' => 1]]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('events.0.idempotency_key');

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/desktop/sync/push', [
                'events' => [['idempotency_key' => 'missing-type', 'payload' => ['v' => 1]]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('events.0.event_type');
    }

    public function test_desktop_sync_cannot_create_or_reactivate_users_and_branches(): void
    {
        [$usersBefore, $branchesBefore] = $this->tenant->run(fn (): array => [
            User::query()->where('is_active', true)->count(),
            Branch::query()->where('is_active', true)->count(),
        ]);
        $events = [];
        foreach (['user.upsert', 'user.reactivated', 'branch.upsert', 'branch.reactivated'] as $type) {
            $events[] = [
                'idempotency_key' => 'quota-resource:'.$type,
                'event_type' => $type,
                'payload' => ['v' => 1, 'id' => 1, 'is_active' => true],
            ];
        }
        $response = $this->withToken($this->accessToken)
            ->postJson('/api/v1/desktop/sync/push', ['events' => $events])
            ->assertOk()
            ->assertJsonCount(4, 'data.results');
        foreach (array_keys($events) as $index) {
            $response->assertJsonPath("data.results.{$index}.status", 'rejected')
                ->assertJsonPath("data.results.{$index}.code", 'unsupported_event');
        }

        $this->tenant->run(function () use ($usersBefore, $branchesBefore): void {
            self::assertSame($usersBefore, User::query()->where('is_active', true)->count());
            self::assertSame($branchesBefore, Branch::query()->where('is_active', true)->count());
        });
    }

    public function test_desktop_session_can_pull_incremental_medicine_stream(): void
    {
        $response = $this->withToken($this->accessToken)
            ->getJson('/api/v1/desktop/sync/pull/medicines?limit=1')
            ->assertOk()
            ->assertJsonPath('data.stream', 'medicines')
            ->assertJsonPath('data.has_more', false);

        $this->assertCount(1, $response->json('data.data'));
        $this->assertSame(
            'DESKTOP-SYNC-001',
            $response->json('data.data.0.medicine_code'),
        );
        $this->assertNotEmpty($response->json('data.next_cursor'));
    }

    public function test_desktop_can_pull_dependency_and_access_streams(): void
    {
        foreach ([
            'branches',
            'stock_locations',
            'permissions',
            'roles',
            'users',
        ] as $stream) {
            $response = $this->withToken($this->accessToken)
                ->getJson("/api/v1/desktop/sync/pull/{$stream}?limit=100")
                ->assertOk()
                ->assertJsonPath('data.stream', $stream);

            $this->assertNotEmpty($response->json('data.data'));
        }

        $users = $this->withToken($this->accessToken)
            ->getJson('/api/v1/desktop/sync/pull/users?limit=100')
            ->assertOk();

        $owner = collect($users->json('data.data'))
            ->firstWhere('email', 'desktop-owner@example.test');

        $this->assertNotNull($owner);
        $this->assertTrue($owner['is_active']);
        $this->assertNotEmpty($owner['roles']);
        $this->assertNotEmpty($owner['permissions']);
    }

    public function test_desktop_master_data_upserts_are_idempotent_by_desktop_source_id(): void
    {
        $medicineEvent = [
            'idempotency_key' => 'medicine:desktop-local-1:upsert:1',
            'event_type' => 'medicine.upsert',
            'payload' => [
                'v' => 1,
                'local_id' => 'desktop-local-1',
                'idempotency_key' => 'medicine:desktop-local-1:upsert:1',
                'medicine_code' => 'DESKTOP-LOCAL-001',
                'barcode' => '99000112233',
                'brand_name' => 'Desktop Local Medicine',
                'generic_name' => 'Local Generic',
                'strength' => '250 mg',
                'dosage_form' => 'Tablet',
                'purchase_unit' => 'box',
                'sale_unit' => 'tablet',
                'units_per_purchase_unit' => '100.0000',
                'reorder_level' => '20.0000',
                'prescription_required' => false,
                'batch_tracking_required' => true,
                'expiry_tracking_required' => true,
                'is_active' => true,
                'notes' => 'Created from desktop sync.',
            ],
        ];

        $firstMedicine = $this->withToken($this->accessToken)
            ->postJson('/api/v1/desktop/sync/push', [
                'events' => [$medicineEvent],
            ])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'accepted');

        $medicineId = $firstMedicine->json('data.results.0.server_id');

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/desktop/sync/push', [
                'events' => [$medicineEvent],
            ])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'accepted')
            ->assertJsonPath('data.results.0.server_id', $medicineId);

        $customerEvent = [
            'idempotency_key' => 'customer:desktop-customer-1:upsert:1',
            'event_type' => 'customer.upsert',
            'payload' => [
                'v' => 1,
                'local_id' => 'desktop-customer-1',
                'idempotency_key' => 'customer:desktop-customer-1:upsert:1',
                'name' => 'Desktop Synced Customer',
                'phone' => '0700888999',
                'email' => 'desktop-customer@example.test',
                'credit_limit' => '700.0000',
                'is_active' => true,
                'notes' => 'Created from desktop sync.',
            ],
        ];

        $firstCustomer = $this->withToken($this->accessToken)
            ->postJson('/api/v1/desktop/sync/push', [
                'events' => [$customerEvent],
            ])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'accepted');

        $customerId = $firstCustomer->json('data.results.0.server_id');

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/desktop/sync/push', [
                'events' => [$customerEvent],
            ])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'accepted')
            ->assertJsonPath('data.results.0.server_id', $customerId);

        $this->tenant->run(function (): void {
            $this->assertSame(
                1,
                Medicine::query()
                    ->where('desktop_source_id', 'desktop-local-1')
                    ->count(),
            );

            $this->assertSame(
                1,
                Customer::query()
                    ->where('desktop_source_id', 'desktop-customer-1')
                    ->count(),
            );
        });
    }

    public function test_latest_customer_edit_wins_across_delayed_desktop_events_and_web_updates(): void
    {
        $baseKey = 'customer:master-version-test:upsert:';
        $base = [
            'v' => 1,
            'local_id' => 'master-version-test',
            'name' => 'Initial Desktop Name',
            'email' => 'version-test@example.test',
            'phone' => null,
            'credit_limit' => '0.0000',
            'is_active' => true,
            'notes' => null,
        ];
        $push = function (int $number, string $name, string $timestamp) use ($baseKey, $base) {
            $key = $baseKey.$number;

            return $this->withToken($this->accessToken)
                ->postJson('/api/v1/desktop/sync/push', [
                    'events' => [[
                        'idempotency_key' => $key,
                        'event_type' => 'customer.upsert',
                        'payload' => array_merge($base, [
                            'idempotency_key' => $key,
                            'name' => $name,
                            'local_updated_at' => $timestamp,
                        ]),
                    ]],
                ])
                ->assertOk()
                ->assertJsonPath('data.results.0.status', 'accepted');
        };

        $push(1, 'Initial Desktop Name', now()->subMinutes(10)->toISOString());
        // Two edits accumulated while offline must be processed in source order,
        // despite the server assigning a later updated_at to the first arrival.
        $push(2, 'Later Offline Desktop Name', now()->subMinutes(5)->toISOString());
        $this->tenant->run(function (): void {
            $record = Customer::query()->where('desktop_source_id', 'master-version-test')->firstOrFail();
            $this->assertSame('Later Offline Desktop Name', $record->name);
            $record->update(['name' => 'Latest Web Name']);
        });

        $push(3, 'Stale Offline Desktop Name', now()->subMinutes(3)->toISOString())
            ->assertJsonPath('data.results.0.code', 'server_newer');

        $this->tenant->run(function (): void {
            $this->assertSame(
                'Latest Web Name',
                Customer::query()->where('desktop_source_id', 'master-version-test')->value('name'),
            );
        });

        $push(4, 'Fresh Desktop Name', now()->addSeconds(2)->toISOString());
        $this->tenant->run(function (): void {
            $this->assertSame(
                'Fresh Desktop Name',
                Customer::query()->where('desktop_source_id', 'master-version-test')->value('name'),
            );
        });
    }

    public function test_latest_medicine_edit_wins_and_web_edit_is_not_overwritten_by_stale_desktop(): void
    {
        $base = [
            'v' => 1,
            'local_id' => 'medicine-master-version-test',
            'medicine_code' => 'MASTER-VERSION-MED',
            'brand_name' => 'First Local Brand',
            'barcode' => null,
            'generic_name' => null,
            'strength' => null,
            'dosage_form' => null,
            'purchase_unit' => 'box',
            'sale_unit' => 'unit',
            'units_per_purchase_unit' => '10.0000',
            'reorder_level' => '0.0000',
            'prescription_required' => false,
            'batch_tracking_required' => true,
            'expiry_tracking_required' => true,
            'is_active' => true,
            'notes' => null,
        ];
        $send = function (int $n, string $name, string $modifiedAt) use ($base) {
            $key = 'medicine:master-version:'.(string) $n;

            return $this->withToken($this->accessToken)
                ->postJson('/api/v1/desktop/sync/push', ['events' => [[
                    'idempotency_key' => $key,
                    'event_type' => 'medicine.upsert',
                    'payload' => array_merge($base, [
                        'idempotency_key' => $key,
                        'brand_name' => $name,
                        'local_updated_at' => $modifiedAt,
                    ]),
                ]]])
                ->assertOk()
                ->assertJsonPath('data.results.0.status', 'accepted');
        };

        $send(1, 'First Local Brand', now()->subMinutes(20)->toISOString());
        $send(2, 'Later Local Brand', now()->subMinutes(10)->toISOString());
        $this->tenant->run(function (): void {
            $medicine = Medicine::query()->where('medicine_code', 'MASTER-VERSION-MED')->firstOrFail();
            $this->assertSame('Later Local Brand', $medicine->brand_name);
            $medicine->update(['brand_name' => 'Newer Web Brand']);
        });

        $send(3, 'Stale Desktop Brand', now()->subMinutes(5)->toISOString())
            ->assertJsonPath('data.results.0.code', 'server_newer');
        $this->tenant->run(function (): void {
            $this->assertSame('Newer Web Brand',
                Medicine::query()->where('medicine_code', 'MASTER-VERSION-MED')->value('brand_name'));
        });

        $send(4, 'Newest Desktop Brand', now()->addSeconds(2)->toISOString());
        $this->tenant->run(function (): void {
            $this->assertSame('Newest Desktop Brand',
                Medicine::query()->where('medicine_code', 'MASTER-VERSION-MED')->value('brand_name'));
        });
    }

    public function test_mobile_purpose_token_is_rejected_by_desktop_sync_boundary(): void
    {
        $now = now();

        $mobileToken = app(OfflineLeaseSigner::class)->sign([
            'v' => 1,
            'purpose' => 'mobile_access',
            'tenant_id' => $this->tenant->id,
            'activation_id' => $this->activationId,
            'device_id' => $this->deviceId,
            'user_id' => $this->userId,
            'issued_at' => $now->getTimestamp(),
            'expires_at' => $now->copy()->addHour()->getTimestamp(),
        ]);

        $this->withToken($mobileToken)
            ->getJson('/api/v1/desktop/sync/pull/medicines?limit=1')
            ->assertUnauthorized();
    }

    public function test_original_desktop_sale_can_reconcile_once_after_branch_access_is_restored(): void
    {
        $references = $this->tenant->run(function (): array {
            return [
                'medicine_id' => Medicine::query()
                    ->where('medicine_code', 'DESKTOP-SYNC-001')
                    ->value('id'),
                'location_id' => StockLocation::query()
                    ->where('code', 'MAIN')
                    ->value('id'),
            ];
        });

        $event = [
            'idempotency_key' => 'sale:desktop-branch-reconcile:completed',
            'event_type' => 'sale.completed',
            'payload' => [
                'v' => 1,
                'local_id' => 'desktop-branch-reconcile',
                'idempotency_key' => 'sale:desktop-branch-reconcile:completed',
                'stock_location_id' => $references['location_id'],
                'customer_id' => null,
                'cashier_user_id' => (string) $this->userId,
                'business_date' => today()->toDateString(),
                'currency' => 'AFN',
                'lines' => [[
                    'medicine_id' => $references['medicine_id'],
                    'quantity' => '2.0000',
                    'unit_price' => '10.0000',
                    'discount_amount' => '0.0000',
                ]],
                'payments' => [[
                    'method' => 'cash',
                    'amount' => '20.0000',
                ]],
            ],
        ];

        [$originalBranch, $alternateBranch] = $this->tenant->run(function () use ($references): array {
            $original = StockLocation::query()->findOrFail($references['location_id']);
            $alternate = Branch::query()->create(['code' => 'ALT', 'name' => 'Alternate', 'is_active' => true]);
            $alternate->locations()->create(['code' => 'MAIN', 'name' => 'Alternate Stock', 'kind' => 'store', 'is_active' => true]);
            User::query()->findOrFail($this->userId)->forceFill(['branch_access_mode' => 'assigned'])->save();

            return [$original->branch_id, $alternate->id];
        });
        $assign = fn (string $branchId) => $this->tenant->run(fn () => User::query()->findOrFail($this->userId)->branches()->sync([$branchId]));
        $readRevision = fn (): string => $this->withToken($this->accessToken)
            ->getJson('/api/v1/desktop/access/branch-scope')->assertOk()->json('data.revision');
        $submit = fn (string $revision) => $this->withToken($this->accessToken)
            ->withHeader('X-Darmaltoon-Branch-Scope', $revision)
            ->postJson('/api/v1/desktop/sync/push', ['events' => [$event]]);

        $assign($originalBranch);
        $previousRevision = $readRevision();
        $assign($alternateBranch);
        $submit($previousRevision)->assertStatus(409)->assertJsonPath('code', 'branch_scope_changed');
        $submit($readRevision())->assertOk()
            ->assertJsonPath('data.results.0.idempotency_key', $event['idempotency_key'])
            ->assertJsonPath('data.results.0.code', 'branch_location_denied')
            ->assertJsonPath('data.results.0.requires_reconciliation', true);
        $this->tenant->run(fn () => $this->assertSame(0, Sale::query()->where('idempotency_key', $event['idempotency_key'])->count()));

        $assign($originalBranch);
        $restoredRevision = $readRevision();
        $posted = $submit($restoredRevision)->assertOk()
            ->assertJsonPath('data.results.0.status', 'accepted')
            ->json('data.results.0.server_id');
        $this->assertNotEmpty($posted);
        $submit($restoredRevision)->assertOk()
            ->assertJsonPath('data.results.0.status', 'accepted')
            ->assertJsonPath('data.results.0.server_id', $posted);
        $this->tenant->run(function () use ($event, $references, $posted): void {
            $sale = Sale::query()->where('idempotency_key', $event['idempotency_key'])->sole();
            $this->assertSame($posted, $sale->id);
            $this->assertSame($references['location_id'], $sale->stock_location_id);
            $this->assertSame($this->userId, (int) $sale->created_by);
            $this->assertSame('18.0000', (string) ProductBatch::query()->where('stock_location_id', $references['location_id'])->sole()->available_quantity);
        });
    }

    public function test_desktop_sale_push_is_idempotent(): void
    {
        $references = $this->tenant->run(function (): array {
            return [
                'medicine_id' => Medicine::query()
                    ->where('medicine_code', 'DESKTOP-SYNC-001')
                    ->value('id'),
                'location_id' => StockLocation::query()
                    ->where('code', 'MAIN')
                    ->value('id'),
            ];
        });

        $event = [
            'idempotency_key' => 'sale:desktop-sync-001:completed',
            'event_type' => 'sale.completed',
            'payload' => [
                'v' => 1,
                'local_id' => 'desktop-sync-001',
                'idempotency_key' => 'sale:desktop-sync-001:completed',
                'stock_location_id' => $references['location_id'],
                'customer_id' => null,
                'cashier_user_id' => (string) $this->userId,
                'business_date' => today()->toDateString(),
                'currency' => 'AFN',
                'lines' => [[
                    'medicine_id' => $references['medicine_id'],
                    'quantity' => '2.0000',
                    'unit_price' => '10.0000',
                    'discount_amount' => '0.0000',
                ]],
                'payments' => [[
                    'method' => 'cash',
                    'amount' => '20.0000',
                ]],
            ],
        ];

        $first = $this->withToken($this->accessToken)
            ->postJson('/api/v1/desktop/sync/push', [
                'events' => [$event],
            ])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'accepted');

        $serverId = $first->json('data.results.0.server_id');

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/desktop/sync/push', [
                'events' => [$event],
            ])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'accepted')
            ->assertJsonPath('data.results.0.server_id', $serverId);

        $this->tenant->run(function () use ($serverId): void {
            $this->assertSame(
                1,
                Sale::query()
                    ->where('idempotency_key', 'sale:desktop-sync-001:completed')
                    ->count(),
            );
            $this->assertNotNull(Sale::query()->find($serverId));
        });
    }

    public function test_desktop_sale_push_resolves_local_reference_ids_by_stable_codes(): void
    {
        $event = [
            'idempotency_key' => 'sale:desktop-local-reference:completed',
            'event_type' => 'sale.completed',
            'payload' => [
                'v' => 1,
                'local_id' => 'desktop-local-reference',
                'idempotency_key' => 'sale:desktop-local-reference:completed',
                'stock_location_id' => 'local-location-uuid',
                'stock_location_code' => 'MAIN',
                'customer_id' => null,
                'cashier_user_id' => (string) $this->userId,
                'business_date' => today()->toDateString(),
                'currency' => 'AFN',
                'lines' => [[
                    'medicine_id' => 'local-medicine-uuid',
                    'medicine_code' => 'DESKTOP-SYNC-001',
                    'quantity' => '1.0000',
                    'unit_price' => '10.0000',
                    'discount_amount' => '0.0000',
                ]],
                'payments' => [[
                    'method' => 'cash',
                    'amount' => '10.0000',
                ]],
            ],
        ];

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/desktop/sync/push', [
                'events' => [$event],
            ])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'accepted');

        $this->tenant->run(function (): void {
            $this->assertSame(
                1,
                Sale::query()
                    ->where('idempotency_key', 'sale:desktop-local-reference:completed')
                    ->count(),
            );
        });
    }

    public function test_desktop_historical_sale_can_sync_when_medicine_is_now_inactive(): void
    {
        $this->tenant->run(function (): void {
            Medicine::query()
                ->where('medicine_code', 'DESKTOP-SYNC-001')
                ->update(['is_active' => false]);
        });

        $event = [
            'idempotency_key' => 'sale:desktop-inactive-reference:completed',
            'event_type' => 'sale.completed',
            'payload' => [
                'v' => 1,
                'local_id' => 'desktop-inactive-reference',
                'idempotency_key' => 'sale:desktop-inactive-reference:completed',
                'stock_location_id' => 'local-location-uuid',
                'stock_location_code' => 'MAIN',
                'customer_id' => null,
                'cashier_user_id' => (string) $this->userId,
                'business_date' => today()->toDateString(),
                'currency' => 'AFN',
                'lines' => [[
                    'medicine_id' => 'local-inactive-medicine-uuid',
                    'medicine_code' => 'DESKTOP-SYNC-001',
                    'quantity' => '1.0000',
                    'unit_price' => '10.0000',
                    'discount_amount' => '0.0000',
                ]],
                'payments' => [[
                    'method' => 'cash',
                    'amount' => '10.0000',
                ]],
            ],
        ];

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/desktop/sync/push', [
                'events' => [$event],
            ])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'accepted');

        $this->tenant->run(function (): void {
            $this->assertSame(
                1,
                Sale::query()
                    ->where('idempotency_key', 'sale:desktop-inactive-reference:completed')
                    ->count(),
            );
        });
    }

    private function seedInventory(): void
    {
        $userId = $this->userId;

        $this->tenant->run(function () use ($userId): void {
            $medicine = Medicine::query()->create([
                'medicine_code' => 'DESKTOP-SYNC-001',
                'brand_name' => 'Desktop Sync Medicine',
                'generic_name' => 'Sync Generic',
                'sale_unit' => 'tablet',
            ]);

            $branch = Branch::query()->create([
                'code' => 'SYNC',
                'name' => 'Sync Branch',
                'is_default' => true,
                'is_active' => true,
            ]);

            $location = StockLocation::query()->create([
                'branch_id' => $branch->id,
                'code' => 'MAIN',
                'name' => 'Main Store',
                'is_default' => true,
                'is_active' => true,
            ]);

            $batch = ProductBatch::query()->create([
                'medicine_id' => $medicine->id,
                'branch_id' => $branch->id,
                'stock_location_id' => $location->id,
                'batch_number' => 'DESKTOP-SYNC-LOT',
                'batch_key' => 'DESKTOP-SYNC-LOT',
                'expires_at' => today()->addMonths(6),
                'status' => 'active',
                'received_quantity' => 20,
                'available_quantity' => 0,
                'purchase_cost' => 4,
                'sale_price' => 10,
            ]);

            app(StockMovementService::class)->record(
                $batch,
                '20',
                'receipt',
                'test',
                'desktop-sync-seed',
                'desktop-sync:seed',
                $userId,
            );
        });
    }

    public function test_linked_native_correction_reposts_once_and_rejects_a_stale_draft(): void
    {
        config([
            'pharmacy.native_purchase_correction_v1' => true,
            'pharmacy.native_desktop_purchase_commands' => true,
            'pharmacy.branch_management.desktop_offline_grants' => true,
        ]);
        $source = $this->tenant->run(function (): array {
            $location = StockLocation::query()->where('code', 'MAIN')->sole();
            $medicine = Medicine::query()->where('medicine_code', 'DESKTOP-SYNC-001')->sole();
            // Exercise the optional batch-number path without disabling the
            // requirement for medicines explicitly configured for batch tracking.
            $medicine->update(['batch_tracking_required' => false]);
            $supplier = Supplier::query()->create(['code' => 'COR-SUP', 'name' => 'Correction supplier', 'is_active' => true]);
            $day = app(DailyClosingService::class)->businessDate();
            $order = PurchaseOrder::query()->create([
                'supplier_id' => $supplier->id, 'stock_location_id' => $location->id, 'number' => 'PO-ORIGINAL-COR',
                'status' => 'approved', 'order_date' => $day, 'currency' => 'AFN', 'subtotal' => '40.0000',
                'discount_total' => '0.0000', 'landed_cost_total' => '0.0000', 'grand_total' => '40.0000',
                'created_by' => $this->userId, 'approved_by' => $this->userId, 'approved_at' => now(),
            ]);
            $line = $order->lines()->create([
                'medicine_id' => $medicine->id, 'description' => $medicine->brand_name, 'ordered_quantity' => '10.0000',
                'received_quantity' => '0.0000', 'unit_cost' => '4.0000', 'discount_amount' => '0.0000',
                'landed_cost_allocated' => '0.0000', 'line_total' => '40.0000',
            ]);
            $receipt = app(MobileGoodsReceiptService::class)->capture(User::query()->findOrFail($this->userId), [
                'purchase_order_id' => $order->id, 'stock_location_id' => $location->id,
                'received_at' => now()->toIso8601String(),
                'lines' => [['purchase_order_line_id' => $line->id, 'received_quantity' => '10.0000',
                    'unit_cost' => '4.0000', 'sale_price' => '10.0000', 'expires_at' => today()->addYear()->toDateString()]],
            ], (string) Str::uuid());
            app(PostGoodsReceiptToInventory::class)->post($receipt, $location, $this->userId);
            $invoice = PurchaseInvoice::query()->create([
                'supplier_id' => $supplier->id, 'purchase_order_id' => $order->id, 'goods_receipt_id' => $receipt->id,
                'invoice_number' => 'PINV-ORIGINAL-COR', 'invoice_date' => $day, 'due_date' => $day, 'currency' => 'AFN',
                'status' => 'open', 'subtotal' => '40.0000', 'discount_total' => '0.0000', 'landed_cost_total' => '0.0000',
                'grand_total' => '40.0000', 'paid_total' => '0.0000', 'balance_due' => '40.0000', 'created_by' => $this->userId,
            ]);
            app(OperationalAccountingService::class)->postPurchaseInvoice($invoice);

            return ['location' => $location->id, 'order' => $order->id, 'invoice' => $invoice->id,
                'receipt' => $receipt->id, 'supplier' => $supplier->id, 'medicine' => $medicine->id, 'day' => $day];
        });
        $scope = $this->withToken($this->accessToken)->getJson('/api/v1/desktop/access/branch-scope')->assertOk()->json('data.revision');
        $this->withHeader('X-Darmaltoon-Branch-Scope', $scope)
            ->getJson('/api/v1/desktop/sync/pull/purchase_orders')->assertOk()
            ->assertJsonPath('data.scope_revision', $scope);
        $key = (string) Str::uuid();
        $original = ['idempotency_key' => $key, 'event_type' => 'purchase.correction.v1', 'payload' => [
            'idempotency_key' => $key, 'actor_id' => (string) $this->userId, 'scope_revision' => $scope,
            'business_date' => $source['day'], 'order_id' => $source['order'], 'invoice_id' => $source['invoice'],
            'supplier_id' => $source['supplier'], 'location_id' => $source['location'],
            'expected_total' => '40.0000', 'expected_receipt_ids' => [$source['receipt']], 'reason' => 'Correct quantity',
        ]];
        $route = '/api/v1/desktop/sync/push';
        $draftId = $this->withHeader('X-Darmaltoon-Branch-Scope', $scope)
            ->postJson($route, ['events' => [$original]])->assertOk()
            ->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $expected = $this->tenant->run(fn (): array => PurchaseOrder::query()->findOrFail($draftId)->lines()->get()
            ->map(fn ($line): array => $line->only(['id', 'medicine_id', 'ordered_quantity', 'unit_cost', 'discount_amount', 'landed_cost_allocated']))->all());
        $key = (string) Str::uuid();
        $complete = ['idempotency_key' => $key, 'event_type' => 'purchase.correction.complete.v1', 'payload' => [
            'idempotency_key' => $key, 'actor_id' => (string) $this->userId, 'scope_revision' => $scope,
            'business_date' => $source['day'], 'purchase_order_id' => $draftId, 'stock_location_id' => $source['location'],
            'expected_total' => '40.0000', 'expected_lines' => $expected, 'due_date' => $source['day'],
            'lines' => [['medicine_id' => $source['medicine'], 'ordered_quantity' => '12.0000', 'unit_cost' => '5.0000',
                'discount_amount' => '0.0000', 'landed_cost_allocated' => '0.0000', 'sale_price' => '10.0000',
                'expires_at' => today()->addYear()->toDateString()]],
        ]];
        $stale = $complete;
        $stale['payload']['expected_lines'][0]['unit_cost'] = '3.0000';
        $this->postJson($route, ['events' => [$stale]])->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $this->tenant->run(function () use ($draftId): void {
            $draft = PurchaseOrder::query()->findOrFail($draftId);
            $this->assertSame('draft', $draft->status);
            $this->assertSame(0, $draft->receipts()->count());
        });
        $invoiceId = $this->postJson($route, ['events' => [$complete]])->assertOk()
            ->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $this->postJson($route, ['events' => [$complete]])->assertOk()
            ->assertJsonPath('data.results.0.server_id', $invoiceId);
        $this->tenant->run(function () use ($draftId, $source, $invoiceId): void {
            $draft = PurchaseOrder::query()->findOrFail($draftId);
            $this->assertSame('received', $draft->status);
            $this->assertSame(1, $draft->receipts()->count());
            $this->assertSame(1, $draft->invoices()->count());
            $this->assertSame('60.0000', PurchaseInvoice::query()->findOrFail($invoiceId)->balance_due);
            $this->assertSame('cancelled', PurchaseInvoice::query()->findOrFail($source['invoice'])->status);
            $this->assertSame('12.0000', ProductBatch::query()->where('purchase_order_id', $draftId)->sole()->available_quantity);
        });
    }
}
