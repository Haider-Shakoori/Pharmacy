<?php

namespace Tests\Feature\Mobile;

use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\Customer;
use App\Models\CustomerSettlement;
use App\Models\DailyClosing;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\LicenseActivation;
use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Services\Access\RbacProvisioner;
use App\Services\Accounting\OperationalAccountingService;
use App\Services\Branches\BranchScopeService;
use App\Services\Branches\BranchSyncGateway;
use App\Services\DailyClosing\BusinessDateResolver;
use App\Services\Inventory\PostGoodsReceiptToInventory;
use App\Services\Inventory\StockMovementService;
use App\Services\Licensing\SignedTokenVerifier;
use App\Services\Mobile\MobileAccessService;
use App\Services\Mobile\MobileGoodsReceiptService;
use App\Services\Mobile\MobileLanAuthority;
use App\Services\Mobile\MobileSyncCursor;
use App\Services\Mobile\MobileSyncPullService;
use App\Services\Mobile\MobileSyncPushService;
use App\Services\Mobile\StandaloneLicenseIssuer;
use App\Services\Purchasing\RecordSupplierPayment;
use App\Services\Settings\PharmacySettings;
use App\Services\Subscriptions\TrialProvisioner;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class MobileSyncApiTest extends TestCase
{
    use RefreshDatabase;

    private string $licenseKey;

    private string $accessToken;

    private string $deviceId = '33333333-3333-4333-8333-333333333333';

    private $tenant;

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
            'name' => 'Sync Pharmacy',
            'slug' => 'sync-pharmacy',
        ]);

        $this->licenseKey = app(TrialProvisioner::class)
            ->provision($this->tenant);

        $this->tenant->run(function (): void {
            $roles = app(RbacProvisioner::class)
                ->ensureForTenant($this->tenant);

            $cashier = User::query()->create([
                'name' => 'Mobile Cashier',
                'email' => 'mobile@sync.test',
                'password' => 'password',
                'is_active' => true,
            ]);
            $cashier->roles()->sync([$roles['cashier']->id]);

            $medicine = Medicine::query()->create([
                'medicine_code' => 'SYNC-001',
                'brand_name' => 'Sync Medicine',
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
                'batch_number' => 'SYNC-LOT',
                'batch_key' => 'SYNC-LOT',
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
                'sync-seed',
                'sync:seed',
                $cashier->id,
            );

            Customer::query()->create([
                'name' => 'Offline Customer',
                'phone' => '0700000000',
                'credit_limit' => 0,
                'is_active' => true,
            ]);
        });

        $registration = $this->postJson('/api/v1/mobile/register', [
            'license_key' => $this->licenseKey,
            'device_id' => $this->deviceId,
            'email' => 'mobile@sync.test',
            'password' => 'password',
        ])->assertOk();

        $this->accessToken = $registration->json('data.access_token');
    }

    public function test_sale_recovery_status_is_authenticated_and_does_not_create_sales(): void
    {
        $location = $this->tenant->run(fn () => (string) StockLocation::query()->sole()->id);
        $payload = ['idempotency_key' => 'sale:recovery-fixture:completed', 'stock_location_id' => $location];
        $url = '/api/v1/mobile/sync/sale-recovery-status';

        $this->postJson($url, $payload)->assertUnauthorized();
        $this->withToken($this->accessToken)->postJson($url, $payload)->assertOk()
            ->assertJsonPath('data.status', 'unposted')
            ->assertJsonPath('data.idempotency_key', $payload['idempotency_key']);
        $this->postJson($url, array_replace($payload, ['stock_location_id' => 'missing-location']))->assertForbidden();
        $this->tenant->run(fn () => $this->assertSame(0, Sale::query()->count()));
    }

    public function test_released_sync_gateway_keeps_outer_authority_transaction_and_requires_single_event(): void
    {
        $request = Request::create('/');
        $request->headers->set('Authorization', 'Bearer '.$this->accessToken);
        $context = app(MobileAccessService::class)->authenticate($request);
        $event = ['idempotency_key' => 'boundary-fixture', 'event_type' => 'fixture', 'payload' => []];
        $accepted = ['idempotency_key' => 'boundary-fixture', 'status' => 'accepted'];

        $this->mock(MobileSyncPushService::class, function ($mock) use ($accepted): void {
            $mock->shouldReceive('push')->once()->andReturnUsing(function () use ($accepted): array {
                $this->assertSame(1, DB::connection('tenant')->transactionLevel());

                return [$accepted];
            });
        });
        $this->mock(MobileSyncPullService::class, function ($mock): void {
            $mock->shouldReceive('pull')->once()->andReturnUsing(function (): array {
                $this->assertSame(1, DB::connection('tenant')->transactionLevel());

                return ['data' => []];
            });
        });

        $this->tenant->run(function () use ($context, $event, $accepted): void {
            $gateway = app(BranchSyncGateway::class);
            DB::connection('tenant')->transaction(function () use ($gateway, $context, $event, $accepted): void {
                $this->assertSame([$accepted], $gateway->push($context, [$event], null, releasedMobile: true));
                $this->assertSame(['data' => []], $gateway->pull($context, 'medicines', null, 10, null, releasedMobile: true));
                try {
                    $gateway->push($context, [$event, $event], null, releasedMobile: true);
                    $this->fail('Released synchronization must reject a multi-event transaction.');
                } catch (LogicException $exception) {
                    $this->assertStringContainsString('one event', $exception->getMessage());
                }
            });

            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('outer tenant transaction');
            $gateway->pull($context, 'medicines', null, 10, null, releasedMobile: true);
        });
    }

    public function test_released_branch_financial_pull_requires_receipt_bound_invoice_and_matching_payment_location(): void
    {
        $refs = $this->tenant->run(function (): array {
            $user = User::query()->where('email', 'mobile@sync.test')->sole();
            $roles = app(RbacProvisioner::class)->ensureForTenant($this->tenant);
            $user->roles()->sync([$roles['owner']->id]);
            $location = StockLocation::query()->sole();
            $user->forceFill(['branch_access_mode' => 'assigned'])->save();
            $user->branches()->sync([$location->branch_id]);
            $foreign = Branch::query()->create(['code' => 'FIN-OTHER', 'name' => 'Foreign', 'is_active' => true]);
            $foreignLocation = $foreign->locations()->create(['code' => 'MAIN', 'name' => 'Foreign stock', 'kind' => 'store', 'is_active' => true]);
            $supplier = Supplier::query()->create(['code' => 'FIN-SUP', 'name' => 'Financial supplier', 'is_active' => true]);
            $invoice = function (string $name, ?StockLocation $stock, string $status = 'posted') use ($supplier, $user): PurchaseInvoice {
                $order = PurchaseOrder::query()->create([
                    'supplier_id' => $supplier->id, 'stock_location_id' => $stock?->id,
                    'number' => 'PO-'.$name, 'status' => 'draft', 'order_date' => today(),
                    'currency' => 'AFN', 'created_by' => $user->id,
                ]);
                $receipt = $stock === null ? null : GoodsReceipt::query()->create([
                    'purchase_order_id' => $order->id, 'supplier_id' => $supplier->id,
                    'stock_location_id' => $stock->id, 'receipt_number' => 'GR-'.$name,
                    'status' => $status, 'received_at' => now(), 'created_by' => $user->id,
                ]);

                return PurchaseInvoice::query()->create([
                    'supplier_id' => $supplier->id, 'purchase_order_id' => $order->id,
                    'goods_receipt_id' => $receipt?->id, 'invoice_number' => 'INV-'.$name,
                    'invoice_date' => today(), 'status' => 'open', 'currency' => 'AFN',
                    'subtotal' => 100, 'grand_total' => 100, 'balance_due' => 100, 'created_by' => $user->id,
                ]);
            };
            $local = $invoice('LOCAL', $location);
            $other = $invoice('OTHER', $foreignLocation);
            $unowned = $invoice('UNOWNED', null);
            $draft = $invoice('DRAFT', $location, 'draft');
            $payment = function (string $name, PurchaseInvoice $invoice, StockLocation $stock) use ($supplier, $user): SupplierPayment {
                return SupplierPayment::query()->create([
                    'purchase_invoice_id' => $invoice->id, 'supplier_id' => $supplier->id,
                    'stock_location_id' => $stock->id, 'payment_number' => 'PAY-'.$name,
                    'amount' => 10, 'currency' => 'AFN', 'method' => 'cash',
                    'paid_at' => now(), 'created_by' => $user->id,
                ]);
            };
            $valid = $payment('LOCAL', $local, $location);
            $payment('FOREIGN', $other, $foreignLocation);
            $payment('WRONG-LOCATION', $other, $location);
            $payment('UNOWNED', $unowned, $location);
            $payment('DRAFT', $draft, $location);

            return ['invoice' => $local->id, 'payment' => $valid->id, 'location' => $location->id];
        });
        $revision = $this->withToken($this->accessToken)->getJson('/api/v1/mobile/access/branch-scope')->assertOk()->json('data.revision');
        $headers = ['X-Darmaltoon-Branch-Scope' => $revision];
        $this->getJson('/api/v1/mobile/sync/pull/purchase_invoices', $headers)->assertConflict()
            ->assertJsonPath('code', 'branch_stream_not_supported');

        $request = Request::create('/');
        $request->headers->set('Authorization', 'Bearer '.$this->accessToken);
        $context = app(MobileAccessService::class)->authenticate($request);
        $mock = $this->mock(MobileAccessService::class);
        $mock->shouldReceive('usesReleasedProtocol')->andReturn(true);
        $mock->shouldReceive('mutate')->andReturnUsing(fn ($request, $operation) => $context->tenant->run(
            fn () => DB::connection('tenant')->transaction(fn () => $operation($context)),
        ));
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
        $this->getJson('/api/v1/mobile/sync/pull/purchase_invoices', $headers)->assertConflict()
            ->assertJsonPath('code', 'branch_stream_not_supported');
        config(['pharmacy.branch_management.mobile_operations' => true]);
        foreach (['purchase_invoices' => 'invoice', 'supplier_payments' => 'payment'] as $stream => $key) {
            $this->getJson('/api/v1/mobile/sync/pull/'.$stream, $headers)->assertOk()
                ->assertJsonCount(1, 'data.data')
                ->assertJsonPath('data.data.0.id', $refs[$key])
                ->assertJsonPath('data.data.0.stock_location_id', $refs['location']);
        }
    }

    public function test_released_scoped_extended_transactions_require_exact_persisted_branch_references(): void
    {
        $refs = $this->tenant->run(function (): array {
            $user = User::query()->where('email', 'mobile@sync.test')->sole();
            $roles = app(RbacProvisioner::class)->ensureForTenant($this->tenant);
            $user->roles()->sync([$roles['owner']->id]);
            $batch = ProductBatch::query()->sole();
            $batch->update(['expires_at' => today()->subDay()]);
            $user->forceFill(['branch_access_mode' => 'assigned'])->save();
            $user->branches()->sync([$batch->branch_id]);
            $other = Branch::query()->create(['code' => 'OTHER-EXT', 'name' => 'Other branch', 'is_active' => true]);
            $location = $other->locations()->create(['code' => 'MAIN', 'name' => 'Other stock', 'kind' => 'store', 'is_active' => true]);
            $foreign = ProductBatch::query()->create([
                'medicine_id' => $batch->medicine_id, 'branch_id' => $other->id, 'stock_location_id' => $location->id,
                'batch_number' => 'EXT-OTHER', 'batch_key' => 'EXT-OTHER', 'expires_at' => today()->subDay(),
                'status' => 'active', 'received_quantity' => 10, 'available_quantity' => 0, 'purchase_cost' => 4, 'sale_price' => 10,
            ]);
            app(StockMovementService::class)->record($foreign, '10', 'receipt', 'test', 'ext-seed', 'ext:seed', $user->id);
            $customer = Customer::query()->sole();
            $date = app(BusinessDateResolver::class)->resolve($this->tenant);
            $sale = Sale::query()->create([
                'sale_number' => 'EXT-LOCAL', 'stock_location_id' => $batch->stock_location_id, 'customer_id' => $customer->id,
                'business_date' => $date, 'status' => 'completed', 'currency' => 'AFN', 'subtotal' => '100', 'grand_total' => '100',
                'due_total' => '100', 'payment_status' => 'credit', 'created_by' => $user->id,
            ]);
            $foreignSale = Sale::query()->create([
                'sale_number' => 'EXT-FOREIGN', 'stock_location_id' => $location->id, 'customer_id' => $customer->id,
                'business_date' => $date, 'status' => 'completed', 'currency' => 'AFN', 'subtotal' => '100', 'grand_total' => '100',
                'due_total' => '100', 'payment_status' => 'credit', 'created_by' => $user->id,
            ]);

            return ['user' => (string) $user->id, 'batch' => $batch->id, 'location' => $batch->stock_location_id,
                'foreign_batch' => $foreign->id, 'foreign_location' => $location->id, 'sale' => $sale->id,
                'foreign_sale' => $foreignSale->id, 'customer' => (string) $customer->id, 'day' => $date];
        });
        $revision = $this->withToken($this->accessToken)->getJson('/api/v1/mobile/access/branch-scope')->assertOk()->json('data.revision');
        $this->withHeader('X-Darmaltoon-Branch-Scope', $revision);
        $post = fn (array $event) => $this->postJson('/api/v1/mobile/sync/push', ['events' => [$event]])->assertOk();
        $key = (string) Str::uuid();
        $writeOff = ['event_type' => 'mobile.inventory.write_off', 'idempotency_key' => $key, 'payload' => [
            'idempotency_key' => $key, 'actor_id' => $refs['user'], 'batch_id' => $refs['batch'],
            'stock_location_id' => $refs['location'], 'quantity' => '20', 'reason' => 'Expired test stock',
        ]];
        $post($writeOff)->assertJsonPath('data.results.0.code', 'branch_event_not_supported');
        config(['pharmacy.branch_management.mobile_extended_transactions' => true,
            'pharmacy.branch_management.mobile_offline_grants' => true, 'pharmacy.branch_management.mobile_operations' => true]);
        $post($writeOff)->assertJsonPath('data.results.0.code', 'branch_event_not_supported');

        // Exercise the exact released-controller transaction boundary with a
        // controlled authenticated session. Device-proof E2E is a separate gate.
        $access = app(MobileAccessService::class);
        $request = Request::create('/');
        $request->headers->set('Authorization', 'Bearer '.$this->accessToken);
        $context = $access->authenticate($request);
        $mock = \Mockery::mock(MobileAccessService::class);
        $mock->shouldReceive('usesReleasedProtocol')->andReturn(true);
        $mock->shouldReceive('mutate')->andReturnUsing(fn ($request, $operation) => $context->tenant->run(
            fn () => DB::connection('tenant')->transaction(fn () => $operation($context)),
        ));
        $this->app->instance(MobileAccessService::class, $mock);
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
        $forged = $writeOff;
        $forged['payload']['batch_id'] = $refs['foreign_batch'];
        $post($forged)->assertJsonPath('data.results.0.code', 'branch_reference_denied')
            ->assertJsonPath('data.results.0.requires_reconciliation', true);
        $forged['payload']['stock_location_id'] = $refs['foreign_location'];
        $post($forged)->assertJsonPath('data.results.0.code', 'branch_location_denied');
        $wrongActor = $writeOff;
        $wrongActor['payload']['actor_id'] = '999999';
        $post($wrongActor)->assertJsonPath('data.results.0.code', 'branch_identity_mismatch');
        $id = $post($writeOff)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($writeOff)->assertJsonPath('data.results.0.server_id', $id);

        $paymentKey = (string) Str::uuid();
        $payment = ['event_type' => 'mobile.customer.payment', 'idempotency_key' => $paymentKey, 'payload' => [
            'idempotency_key' => $paymentKey, 'actor_id' => $refs['user'], 'invoice_id' => $refs['sale'],
            'party_id' => $refs['customer'], 'stock_location_id' => $refs['location'], 'business_date' => $refs['day'],
            'currency' => 'AFN', 'amount' => '30', 'expected_balance' => '100', 'method' => 'cash',
        ]];
        $foreign = $payment;
        $foreign['payload']['invoice_id'] = $refs['foreign_sale'];
        $post($foreign)->assertJsonPath('data.results.0.code', 'branch_reference_denied');
        $paymentId = $post($payment)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($payment)->assertJsonPath('data.results.0.server_id', $paymentId);
        $this->tenant->run(function () use ($refs): void {
            $this->assertSame('0.0000', ProductBatch::findOrFail($refs['batch'])->available_quantity);
            $this->assertSame('10.0000', ProductBatch::findOrFail($refs['foreign_batch'])->available_quantity);
            $this->assertSame('70.0000', Sale::findOrFail($refs['sale'])->due_total);
            $this->assertSame('100.0000', Sale::findOrFail($refs['foreign_sale'])->due_total);
            $this->assertSame(1, CustomerSettlement::where('sale_id', $refs['sale'])->count());
        });

        $purchase = $this->tenant->run(function () use ($refs): array {
            $supplier = Supplier::query()->create(['code' => 'BRANCH-CMD-SUP', 'name' => 'Branch supplier', 'is_active' => true]);

            return ['supplier' => $supplier->id, 'medicine' => ProductBatch::findOrFail($refs['batch'])->medicine_id];
        });
        $command = function (string $type, array $payload) use ($refs): array {
            $key = (string) Str::uuid();

            return ['idempotency_key' => $key, 'event_type' => $type, 'payload' => [
                'idempotency_key' => $key, 'actor_id' => $refs['user'], 'stock_location_id' => $refs['location'], ...$payload,
            ]];
        };
        $orderCommand = $command('mobile.branch.purchase.create', [
            'supplier_id' => $purchase['supplier'], 'order_date' => $refs['day'], 'currency' => 'AFN',
            'lines' => [['medicine_id' => $purchase['medicine'], 'ordered_quantity' => '10', 'unit_cost' => '4']],
        ]);
        $orderId = $post($orderCommand)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($orderCommand)->assertJsonPath('data.results.0.server_id', $orderId);
        $modified = $orderCommand;
        $modified['payload']['lines'][0]['ordered_quantity'] = '11';
        $post($modified)->assertJsonPath('data.results.0.code', 'branch_idempotency_conflict');
        $forged = $command('mobile.branch.purchase.transition', ['purchase_order_id' => $orderId, 'operation' => 'submit', 'stock_location_id' => $refs['foreign_location']]);
        $post($forged)->assertJsonPath('data.results.0.status', 'rejected');
        $post($command('mobile.branch.purchase.transition', ['purchase_order_id' => $orderId, 'operation' => 'submit']))->assertJsonPath('data.results.0.status', 'accepted');
        $post($command('mobile.branch.purchase.transition', ['purchase_order_id' => $orderId, 'operation' => 'approve']))->assertJsonPath('data.results.0.status', 'accepted');
        $lineId = $this->tenant->run(fn () => PurchaseOrder::findOrFail($orderId)->lines()->sole()->id);
        $capture = $command('mobile.branch.receipt.capture', ['purchase_order_id' => $orderId, 'received_at' => now()->toISOString(),
            'lines' => [['purchase_order_line_id' => $lineId, 'received_quantity' => '10', 'unit_cost' => '4',
                'sale_price' => '10', 'batch_number' => 'BRANCH-CMD-LOT', 'expires_at' => today()->addMonths(6)->toDateString()]],
        ]);
        $receiptId = $post($capture)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($capture)->assertJsonPath('data.results.0.server_id', $receiptId);
        $this->tenant->run(function () use ($refs, $receiptId): void {
            $receipt = GoodsReceipt::findOrFail($receiptId);
            $this->assertSame($refs['location'], $receipt->stock_location_id);
            $this->assertNull($receipt->inventory_posted_at);
            $this->assertEquals(0, ProductBatch::where('stock_location_id', $refs['location'])->sum('available_quantity'));
            try {
                app(PostGoodsReceiptToInventory::class)->post($receipt, StockLocation::findOrFail($refs['foreign_location']), (int) $refs['user']);
                $this->fail('A pinned receipt must not post to another branch.');
            } catch (ValidationException) {
                $this->assertNull($receipt->fresh()->inventory_posted_at);
            }
        });
        $receiptPost = $command('mobile.branch.receipt.post', ['goods_receipt_id' => $receiptId]);
        $post($receiptPost)->assertJsonPath('data.results.0.server_id', $receiptId);
        $post($receiptPost)->assertJsonPath('data.results.0.server_id', $receiptId);
        $batch = $this->tenant->run(fn () => ProductBatch::where('goods_receipt_id', $receiptId)->sole()->id);
        $adjust = $command('mobile.branch.inventory.adjust', ['batch_id' => $batch, 'expected_quantity' => '10',
            'quantity_delta' => '-2', 'reason_code' => 'count_correction', 'reason' => 'Count corrected', 'business_date' => $refs['day']]);
        $adjustId = $post($adjust)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($adjust)->assertJsonPath('data.results.0.server_id', $adjustId);
        $saleKey = 'sale:branch-command:completed';
        $sale = ['event_type' => 'sale.completed', 'idempotency_key' => $saleKey, 'payload' => [
            'idempotency_key' => $saleKey, 'local_id' => 'branch-command', 'cashier_user_id' => $refs['user'], 'stock_location_id' => $refs['location'],
            'lines' => [['medicine_id' => $purchase['medicine'], 'quantity' => '2', 'unit_price' => '10']],
            'payments' => [['method' => 'cash', 'amount' => '20']],
        ]];
        $saleId = $post($sale)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $saleLine = $this->tenant->run(fn () => Sale::findOrFail($saleId)->lines()->sole()->id);
        $return = $command('mobile.branch.sale.return', ['sale_id' => $saleId, 'business_date' => $refs['day'], 'reason' => 'Customer return',
            'lines' => [['sale_line_id' => $saleLine, 'quantity' => '1']], 'refunds' => [['method' => 'cash', 'amount' => '10']]]);
        $returnId = $post($return)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($return)->assertJsonPath('data.results.0.server_id', $returnId);
        $this->tenant->run(function () use ($refs, $orderId, $receiptId, $batch, $returnId): void {
            $this->assertSame('received', PurchaseOrder::findOrFail($orderId)->status);
            $this->assertSame($refs['location'], GoodsReceipt::findOrFail($receiptId)->stock_location_id);
            $this->assertSame('7.0000', ProductBatch::findOrFail($batch)->available_quantity);
            $this->assertSame('10.0000', ProductBatch::findOrFail($refs['foreign_batch'])->available_quantity);
            $this->assertSame($refs['location'], SaleReturn::findOrFail($returnId)->stock_location_id);
        });

        // Reconcile a separate, untouched unpaid purchase and repost its linked draft.
        config(['pharmacy.native_purchase_correction_v1' => true]);
        $original = $post($command('mobile.branch.purchase.create', [
            'supplier_id' => $purchase['supplier'], 'order_date' => $refs['day'], 'currency' => 'AFN',
            'lines' => [['medicine_id' => $purchase['medicine'], 'ordered_quantity' => '5', 'unit_cost' => '4']],
        ]))->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        foreach (['submit', 'approve'] as $operation) {
            $post($command('mobile.branch.purchase.transition', ['purchase_order_id' => $original, 'operation' => $operation]))
                ->assertJsonPath('data.results.0.status', 'accepted');
        }
        $originalLine = $this->tenant->run(fn () => PurchaseOrder::findOrFail($original)->lines()->sole()->id);
        $originalReceipt = $post($command('mobile.branch.receipt.capture', [
            'purchase_order_id' => $original, 'received_at' => now()->toISOString(),
            'lines' => [['purchase_order_line_id' => $originalLine, 'received_quantity' => '5', 'unit_cost' => '4',
                'sale_price' => '10', 'batch_number' => 'CORRECTION-ORIGINAL', 'expires_at' => today()->addMonths(6)->toDateString()]],
        ]))->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($command('mobile.branch.receipt.post', ['goods_receipt_id' => $originalReceipt]))->assertJsonPath('data.results.0.status', 'accepted');
        $originalInvoice = $post($command('mobile.branch.purchase.invoice', [
            'purchase_order_id' => $original, 'goods_receipt_id' => $originalReceipt,
            'invoice_date' => $refs['day'], 'due_date' => $refs['day'],
        ]))->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $correction = $command('purchase.correction.v1', [
            'order_id' => $original, 'invoice_id' => $originalInvoice, 'supplier_id' => $purchase['supplier'],
            'location_id' => $refs['location'], 'scope_revision' => $revision, 'business_date' => $refs['day'],
            'expected_total' => '20', 'expected_receipt_ids' => [$originalReceipt], 'reason' => 'Correct quantity',
        ]);
        $draft = $post($correction)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($correction)->assertJsonPath('data.results.0.server_id', $draft);
        $snapshot = $this->tenant->run(fn () => PurchaseOrder::findOrFail($draft)->lines()->get()
            ->map(fn ($line) => $line->only(['id', 'medicine_id', 'ordered_quantity', 'unit_cost', 'discount_amount', 'landed_cost_allocated']))->all());
        $complete = $command('purchase.correction.complete.v1', [
            'purchase_order_id' => $draft, 'scope_revision' => $revision, 'business_date' => $refs['day'],
            'expected_total' => '20', 'expected_lines' => $snapshot, 'due_date' => $refs['day'],
            'lines' => [['medicine_id' => $purchase['medicine'], 'ordered_quantity' => '6', 'unit_cost' => '4',
                'discount_amount' => '0', 'landed_cost_allocated' => '0', 'sale_price' => '10',
                'batch_number' => 'CORRECTION-REPOST', 'expires_at' => today()->addMonths(6)->toDateString()]],
        ]);
        $stale = $complete;
        $stale['payload']['expected_total'] = '21';
        $post($stale)->assertJsonPath('data.results.0.status', 'rejected');
        $replacementInvoice = $post($complete)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($complete)->assertJsonPath('data.results.0.server_id', $replacementInvoice);
        $this->tenant->run(function () use ($original, $originalReceipt, $originalInvoice, $draft, $replacementInvoice): void {
            $this->assertSame('cancelled', PurchaseOrder::findOrFail($original)->status);
            $this->assertSame('cancelled', PurchaseInvoice::findOrFail($originalInvoice)->status);
            $this->assertSame('0.0000', ProductBatch::where('goods_receipt_id', $originalReceipt)->sole()->available_quantity);
            $this->assertSame('received', PurchaseOrder::findOrFail($draft)->status);
            $invoice = PurchaseInvoice::findOrFail($replacementInvoice);
            $this->assertSame('24.0000', $invoice->balance_due);
            $this->assertSame('6.0000', ProductBatch::where('goods_receipt_id', $invoice->goods_receipt_id)->sole()->available_quantity);
            $this->assertSame(1, PurchaseInvoice::where('purchase_order_id', $draft)->count());
        });
    }

    public function test_mobile_branch_operations_require_release_and_current_branch_authority(): void
    {
        $scope = $this->withToken($this->accessToken)->getJson('/api/v1/mobile/access/branch-scope')->assertOk()->json('data');
        $branch = $scope['branch_ids'][0];
        $path = '/api/v1/mobile/branches/'.$branch.'/financial-report?from=2026-01-01&to=2026-01-31';
        $this->withHeader('X-Darmaltoon-Branch-Scope', $scope['revision'])->getJson($path)->assertNotFound();
        config(['pharmacy.branch_management.mobile_operations' => true]);
        $this->getJson($path)->assertForbidden();

        // Use the existing authenticated fixture to exercise the controller
        // under an explicit released-authority adapter. Real device-proof
        // enrollment/refresh and MySQL lock behavior are separate E2E gates.
        $access = app(MobileAccessService::class);
        $request = Request::create('/');
        $request->headers->set('Authorization', 'Bearer '.$this->accessToken);
        $context = $access->authenticate($request);
        $mock = \Mockery::mock(MobileAccessService::class);
        $mock->shouldReceive('usesReleasedProtocol')->andReturn(true);
        $mock->shouldReceive('mutate')->andReturnUsing(fn ($request, $operation) => $context->tenant->run(
            fn () => DB::connection('tenant')->transaction(fn () => $operation($context)),
        ));
        $this->app->instance(MobileAccessService::class, $mock);
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
        $this->getJson($path)->assertForbidden();
        $this->tenant->run(function (): void {
            $owner = app(RbacProvisioner::class)->ensureForTenant($this->tenant)['owner'];
            User::query()->where('email', 'mobile@sync.test')->sole()->roles()->sync([$owner->id]);
        });
        $fresh = $this->tenant->run(fn () => app(BranchScopeService::class)->forUser($context->userId));
        $this->getJson($path)->assertForbidden();
        $this->withHeader('X-Darmaltoon-Branch-Scope', $fresh['revision'])->getJson($path)->assertOk()
            ->assertJsonPath('data.branch_id', $branch)->assertJsonPath('data.scope_revision', $fresh['revision'])
            ->assertJsonCount(1, 'data.rows');
        $foreign = (string) Str::ulid();
        $this->getJson('/api/v1/mobile/branches/'.$foreign.'/financial-report?from=2026-01-01&to=2026-01-31')->assertForbidden();
        $this->postJson('/api/v1/mobile/branches/'.$branch.'/transfers', [
            'action_key' => 'branch:mobile:test', 'source_location_id' => $foreign,
            'destination_location_id' => $fresh['location_ids'][0], 'lines' => [['source_batch_id' => $foreign, 'quantity' => '1']],
        ])->assertForbidden();
    }

    public function test_branch_scope_is_current_authenticated_and_preview_only(): void
    {
        $route = '/api/v1/mobile/access/branch-scope';
        $this->getJson($route)->assertUnauthorized();
        $before = $this->withToken($this->accessToken)->getJson($route.'?user_id=999&tenant_id=foreign')
            ->assertOk()->assertJsonPath('data.tenant_id', $this->tenant->id)
            ->assertJsonPath('data.mode', 'all')
            ->assertJsonPath('data.enforcement', 'preview_only')
            ->assertJsonPath('data.offline_authorized', false);
        $revision = $before->json('data.revision');
        $this->withToken($this->accessToken)->getJson($route)->assertJsonPath('data.revision', $revision);
        $ids = $this->tenant->run(function (): array {
            $branch = Branch::query()->create(['code' => 'B2', 'name' => 'Other branch', 'is_active' => true]);
            $location = $branch->locations()->create(['code' => 'MAIN', 'name' => 'Other stock', 'is_active' => true, 'kind' => 'store']);
            $user = User::query()->where('email', 'mobile@sync.test')->sole();
            $user->forceFill(['branch_access_mode' => 'assigned'])->save();
            $user->branches()->sync([$branch->id]);

            return [$branch->id, $location->id, (string) $user->id];
        });
        $after = $this->withToken($this->accessToken)->getJson($route)
            ->assertOk()->assertJsonPath('data.user_id', $ids[2])
            ->assertJsonPath('data.mode', 'assigned')
            ->assertJsonPath('data.branch_ids', [$ids[0]])
            ->assertJsonPath('data.location_ids', [$ids[1]]);
        $this->assertNotSame($revision, $after->json('data.revision'));
        $this->tenant->run(function () use ($ids): void {
            $user = User::query()->findOrFail($ids[2]);
            $service = app(BranchScopeService::class);
            $scope = $service->forUser($user->id);
            $service->assertCurrentLocation($user->id, $scope['revision'], $ids[1]);
            $user->branches()->detach();
            $this->assertSame([], $service->forUser($user->id)['location_ids']);
            try {
                $service->assertCurrentLocation($user->id, $scope['revision'], $ids[1]);
                $this->fail('Stale scope accepted.');
            } catch (AuthorizationException) {
            }
        });
        $this->withToken($this->accessToken)->getJson($route)->assertOk()->assertJsonPath('data.location_ids', []);
        LicenseActivation::query()->where('device_id', $this->deviceId)->update(['revoked_at' => now()]);
        $this->withToken($this->accessToken)->getJson($route)->assertUnauthorized();
    }

    public function test_branch_sync_filters_inventory_binds_cursor_and_protects_pending_sales(): void
    {
        $scopeRoute = '/api/v1/mobile/access/branch-scope';
        $pull = '/api/v1/mobile/sync/pull/';
        $push = '/api/v1/mobile/sync/push';
        $ids = $this->tenant->run(function (): array {
            $user = User::query()->where('email', 'mobile@sync.test')->sole();
            $first = StockLocation::query()->where('code', 'MAIN')->sole();
            $branch = Branch::query()->create(['code' => 'B2', 'name' => 'Other branch', 'is_active' => true]);
            $second = $branch->locations()->create(['code' => 'MAIN', 'name' => 'Other stock', 'is_active' => true, 'kind' => 'store']);
            $medicine = Medicine::query()->where('medicine_code', 'SYNC-001')->sole();
            $batch = ProductBatch::query()->create([
                'medicine_id' => $medicine->id, 'branch_id' => $branch->id, 'stock_location_id' => $second->id,
                'batch_number' => 'OTHER', 'batch_key' => 'OTHER', 'expires_at' => today()->addMonths(6),
                'status' => 'active', 'received_quantity' => 20, 'available_quantity' => 0, 'purchase_cost' => 4, 'sale_price' => 10,
            ]);
            app(StockMovementService::class)->record($batch, '20', 'receipt', 'test', 'branch-seed', 'branch:seed', $user->id);
            $user->forceFill(['branch_access_mode' => 'assigned'])->save();
            $user->branches()->sync([$first->branch_id]);

            return ['a' => $first->id, 'a_branch' => $first->branch_id, 'b' => $second->id, 'b_branch' => $branch->id, 'medicine' => $medicine->id, 'user' => (string) $user->id];
        });
        $this->withToken($this->accessToken)->getJson($pull.'inventory')->assertStatus(409)->assertJsonPath('code', 'branch_protocol_required');
        $revision = $this->withToken($this->accessToken)->getJson($scopeRoute)->assertOk()->json('data.revision');
        $this->withHeader('X-Darmaltoon-Branch-Scope', $revision);
        $page = $this->getJson($pull.'inventory?limit=1')->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.stock_location_id', $ids['a'])->assertJsonPath('data.scope_revision', $revision);
        $cursor = $page->json('data.next_cursor');
        $this->assertStringStartsWith('bs1.', $cursor);
        $this->getJson($pull.'inventory?cursor='.urlencode($cursor))->assertOk()->assertJsonCount(0, 'data.data');
        $this->getJson($pull.'stock_locations?cursor='.urlencode($cursor))->assertUnprocessable();
        $this->getJson($pull.'inventory?cursor='.urlencode(substr($cursor, 0, -1).($cursor[-1] === '0' ? '1' : '0')))->assertUnprocessable();
        $this->getJson($pull.'purchase_invoices')->assertStatus(409)->assertJsonPath('code', 'branch_stream_not_supported');
        $this->getJson($pull.'users')->assertStatus(409);
        $event = [
            'idempotency_key' => 'sale:branch-safe:completed', 'event_type' => 'sale.completed',
            'payload' => ['v' => 1, 'local_id' => 'branch-safe', 'idempotency_key' => 'sale:branch-safe:completed',
                'stock_location_id' => $ids['b'], 'stock_location_code' => 'MAIN', 'cashier_user_id' => $ids['user'],
                'lines' => [['medicine_id' => $ids['medicine'], 'quantity' => '2', 'unit_price' => '10']],
                'payments' => [['method' => 'cash', 'amount' => '20']]],
        ];
        $this->postJson($push, ['events' => [$event]])->assertOk()
            ->assertJsonPath('data.results.0.code', 'branch_location_denied')
            ->assertJsonPath('data.results.0.retryable', true)
            ->assertJsonPath('data.results.0.requires_reconciliation', true);
        $codeOnly = $event;
        unset($codeOnly['payload']['stock_location_id']);
        $this->postJson($push, ['events' => [$codeOnly]])->assertJsonPath('data.results.0.code', 'branch_location_denied');
        $unsupported = $event;
        $unsupported['event_type'] = 'goods_receipt.create';
        $this->postJson($push, ['events' => [$unsupported]])->assertJsonPath('data.results.0.code', 'branch_event_not_supported');
        $this->tenant->run(function (): void {
            $this->assertSame(0, Sale::query()->count());
            $this->assertEquals(40, ProductBatch::query()->sum('available_quantity'));
        });
        $event['payload']['stock_location_id'] = $ids['a'];
        $accepted = $this->postJson($push, ['events' => [$event]])->assertOk()->assertJsonPath('data.results.0.status', 'accepted');
        $serverId = $accepted->json('data.results.0.server_id');
        $this->postJson($push, ['events' => [$event]])->assertJsonPath('data.results.0.server_id', $serverId);
        $this->tenant->run(function () use ($ids): void {
            $this->assertSame(1, Sale::query()->count());
            $this->assertEquals(18, ProductBatch::query()->where('stock_location_id', $ids['a'])->sum('available_quantity'));
            $this->assertEquals(20, ProductBatch::query()->where('stock_location_id', $ids['b'])->sum('available_quantity'));
            User::query()->findOrFail($ids['user'])->branches()->sync([$ids['b_branch']]);
        });
        $this->getJson($pull.'inventory?cursor='.urlencode($cursor))->assertStatus(409)->assertJsonPath('code', 'branch_scope_changed');
        $this->postJson($push, ['events' => [$event]])->assertStatus(409)->assertJsonPath('code', 'branch_scope_changed');
        $newRevision = $this->getJson($scopeRoute)->assertOk()->json('data.revision');
        $this->withHeader('X-Darmaltoon-Branch-Scope', $newRevision);
        $this->getJson($pull.'inventory?cursor='.urlencode($cursor))->assertUnprocessable();
        $this->getJson($pull.'inventory')->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.stock_location_id', $ids['b']);
        $this->getJson($pull.'sales')->assertJsonCount(0, 'data.data');
        $event['payload']['stock_location_id'] = $ids['b'];
        $this->postJson($push, ['events' => [$event]])->assertJsonPath('data.results.0.code', 'branch_idempotency_conflict');
        $this->tenant->run(function (): void {
            $this->assertSame(1, Sale::query()->count());
            $this->assertEquals(38, ProductBatch::query()->sum('available_quantity'));
        });
    }

    public function test_activation_and_login_are_separate_and_existing_device_never_needs_license_again(): void
    {
        $count = LicenseActivation::query()->count();
        $activation = $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->licenseKey, 'device_id' => $this->deviceId, 'platform' => 'android',
        ])->assertOk()->assertJsonMissingPath('data.access_token')->assertJsonMissingPath('data.user');
        $proof = $activation->json('data.lease_token');
        $credentials = ['email' => 'mobile@sync.test', 'password' => 'password'];
        $this->postJson('/api/v1/mobile/session/login', $credentials)->assertUnauthorized();
        $this->withToken($proof)->postJson('/api/v1/mobile/session/login', [...$credentials, 'password' => 'wrong'])->assertUnprocessable();
        $login = $this->withToken($proof)->postJson('/api/v1/mobile/session/login', $credentials)->assertOk()->assertJsonPath('data.activation_id', $activation->json('data.activation_id'))->assertJsonPath('data.tenant.id', $this->tenant->id);
        $token = $login->json('data.access_token');
        $this->withToken($token)->postJson('/api/v1/mobile/session/login', $credentials)->assertOk()->assertJsonPath('data.activation_id', $activation->json('data.activation_id'));
        $this->withToken($token)->getJson('/api/v1/mobile/sync/pull/medicines')->assertOk();
        $this->assertSame($count, LicenseActivation::query()->count());
        LicenseActivation::query()->where('device_id', $this->deviceId)->update(['revoked_at' => now()]);
        $this->withToken($proof)->postJson('/api/v1/mobile/session/login', $credentials)->assertUnauthorized();
        $this->withToken($token)->postJson('/api/v1/mobile/session/login', $credentials)->assertUnauthorized();
    }

    public function test_revoked_device_cannot_pull_or_refresh_with_existing_token(): void
    {
        $this->withToken($this->accessToken)
            ->getJson('/api/v1/mobile/sync/pull/medicines?limit=1')
            ->assertOk();

        LicenseActivation::query()
            ->where('device_id', $this->deviceId)
            ->update(['revoked_at' => now()]);

        $this->withToken($this->accessToken)
            ->getJson('/api/v1/mobile/sync/pull/medicines?limit=1')
            ->assertUnauthorized();

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/mobile/session/refresh')
            ->assertUnauthorized();
    }

    public function test_deactivated_pharmacy_user_cannot_sync_or_refresh_existing_session(): void
    {
        $this->withToken($this->accessToken)
            ->getJson('/api/v1/mobile/sync/pull/medicines?limit=1')
            ->assertOk();

        $this->tenant->run(function (): void {
            User::query()->where('email', 'mobile@sync.test')->update(['is_active' => false]);
        });

        $this->withToken($this->accessToken)
            ->getJson('/api/v1/mobile/sync/pull/medicines?limit=1')
            ->assertUnauthorized();

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/mobile/session/refresh')
            ->assertUnauthorized();
    }

    public function test_mobile_catalog_pull_does_not_leak_another_tenants_medicines(): void
    {
        $otherTenant = $this->createTenant([
            'name' => 'Separate Pharmacy',
            'slug' => 'separate-mobile-pharmacy',
        ]);
        $otherTenant->run(function (): void {
            Medicine::query()->create([
                'medicine_code' => 'OTHER-TENANT-ONLY',
                'brand_name' => 'Other Tenant Secret Medicine',
                'sale_unit' => 'tablet',
            ]);
        });

        $response = $this->withToken($this->accessToken)
            ->getJson('/api/v1/mobile/sync/pull/medicines?limit=250')
            ->assertOk();

        $codes = collect($response->json('data.data'))->pluck('medicine_code')->all();
        $this->assertContains('SYNC-001', $codes);
        $this->assertNotContains('OTHER-TENANT-ONLY', $codes);
    }

    public function test_mobile_sync_cannot_create_or_reactivate_users_and_branches(): void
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
            ->postJson('/api/v1/mobile/sync/push', ['events' => $events])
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

    public function test_mobile_sync_rejects_duplicate_event_keys_in_one_batch(): void
    {
        $event = [
            'idempotency_key' => 'duplicate:mobile-event-001',
            'event_type' => 'sale.completed',
            'payload' => ['local_id' => 'mobile-event-001'],
        ];

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/mobile/sync/push', [
                'events' => [$event, $event],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'events.0.idempotency_key',
                'events.1.idempotency_key',
            ]);
    }

    public function test_duplicate_batch_keys_do_not_partially_create_sales(): void
    {
        $references = $this->tenant->run(function (): array {
            return [
                'medicine_id' => Medicine::query()
                    ->where('medicine_code', 'SYNC-001')->value('id'),
                'location_id' => StockLocation::query()
                    ->where('code', 'MAIN')->value('id'),
            ];
        });

        $key = 'sale:duplicate-batch-001:completed';
        $event = [
            'idempotency_key' => $key,
            'event_type' => 'sale.completed',
            'payload' => [
                'v' => 1,
                'local_id' => 'duplicate-batch-001',
                'idempotency_key' => $key,
                'stock_location_id' => $references['location_id'],
                'customer_id' => null,
                'cashier_user_id' => '1',
                'business_date' => today()->toDateString(),
                'currency' => 'AFN',
                'lines' => [[
                    'medicine_id' => $references['medicine_id'],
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
            ->postJson('/api/v1/mobile/sync/push', ['events' => [$event, $event]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'events.0.idempotency_key',
                'events.1.idempotency_key',
            ]);

        $this->tenant->run(function () use ($key): void {
            $this->assertSame(0, Sale::query()->where('idempotency_key', $key)->count());
        });
    }

    public function test_mobile_sync_rejects_sale_payload_key_mismatch_without_creating_sale(): void
    {
        $key = 'sale:mismatched-mobile-key:completed';
        $this->withToken($this->accessToken)
            ->postJson('/api/v1/mobile/sync/push', [
                'events' => [[
                    'idempotency_key' => $key,
                    'event_type' => 'sale.completed',
                    'payload' => [
                        'local_id' => 'mismatched-mobile-key',
                        'idempotency_key' => 'sale:another-key:completed',
                    ],
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.results.0.idempotency_key', $key)
            ->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.code', 'idempotency_mismatch')
            ->assertJsonPath('data.results.0.retryable', false);

        $this->tenant->run(function () use ($key): void {
            $this->assertSame(0, Sale::query()->where('idempotency_key', $key)->count());
        });
    }

    public function test_mobile_sync_rejects_sale_claimed_by_another_cashier_without_side_effects(): void
    {
        $key = 'sale:foreign-cashier-001:completed';

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/mobile/sync/push', [
                'events' => [[
                    'idempotency_key' => $key,
                    'event_type' => 'sale.completed',
                    'payload' => [
                        'local_id' => 'foreign-cashier-001',
                        'idempotency_key' => $key,
                        'cashier_user_id' => 'different-user',
                    ],
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.code', 'cashier_mismatch')
            ->assertJsonPath('data.results.0.retryable', false);

        $this->tenant->run(function () use ($key): void {
            $this->assertSame(0, Sale::query()->where('idempotency_key', $key)->count());
        });
    }

    public function test_adjusted_sale_requires_versioned_contract_and_enabled_policy(): void
    {
        $refs = $this->tenant->run(function (): array {
            $user = User::query()->where('email', 'mobile@sync.test')->sole();
            $roles = app(RbacProvisioner::class)->ensureForTenant($this->tenant);
            $user->roles()->sync([$roles['owner']->id]);

            return ['user' => (string) $user->id, 'medicine' => Medicine::query()->where('medicine_code', 'SYNC-001')->sole()->id,
                'location' => StockLocation::query()->where('code', 'MAIN')->sole()->id];
        });
        $key = 'sale:walk-in-adjusted-test:completed';
        $event = ['event_type' => 'sale.completed', 'idempotency_key' => $key, 'payload' => [
            'idempotency_key' => $key, 'cashier_user_id' => $refs['user'], 'stock_location_id' => $refs['location'],
            'lines' => [['medicine_id' => $refs['medicine'], 'quantity' => '2', 'original_line_total' => '20', 'adjusted_line_total' => '25']],
            'payments' => [['method' => 'cash', 'amount' => '25']],
            'walk_in_adjustment_v1' => ['original_total' => '20', 'target_total' => '25'],
        ]];
        $this->withToken($this->accessToken);
        $post = fn (array $event) => $this->postJson('/api/v1/mobile/sync/push', ['events' => [$event]])->assertOk();
        $post($event)->assertJsonPath('data.results.0.code', 'adjustment_contract_mismatch');
        $event['event_type'] = 'sale.walk_in_adjusted.v1';
        $post($event)->assertJsonPath('data.results.0.status', 'rejected');
        config(['pharmacy.native_walk_in_adjustment_v1' => true]);
        $post($event)->assertJsonPath('data.results.0.status', 'rejected');
        $this->tenant->run(fn () => app(PharmacySettings::class)->record($this->tenant)->update(['sales_policy' => ['allow_walk_in_total_override' => true]]));
        $id = $post($event)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($event)->assertJsonPath('data.results.0.server_id', $id);
        $event['payload']['walk_in_adjustment_v1']['target_total'] = '26';
        $post($event)->assertJsonPath('data.results.0.status', 'rejected');
        $this->tenant->run(function () use ($id, $key): void {
            $sale = Sale::query()->findOrFail($id);
            $this->assertSame('25.0000', $sale->grand_total);
            $this->assertSame('0.0000', $sale->change_total);
            $this->assertSame(1, Sale::query()->where('idempotency_key', $key)->count());
        });
    }

    public function test_scoped_adjusted_sale_preserves_business_date_and_rejects_changed_replay(): void
    {
        $refs = $this->tenant->run(function (): array {
            $user = User::query()->where('email', 'mobile@sync.test')->sole();
            $roles = app(RbacProvisioner::class)->ensureForTenant($this->tenant);
            $user->roles()->sync([$roles['owner']->id]);
            $location = StockLocation::query()->where('code', 'MAIN')->sole();
            $user->forceFill(['branch_access_mode' => 'assigned'])->save();
            $user->branches()->sync([$location->branch_id]);
            app(PharmacySettings::class)->record($this->tenant)->update(['sales_policy' => ['allow_walk_in_total_override' => true]]);

            return ['user' => (string) $user->id, 'location' => $location->id,
                'medicine' => Medicine::query()->where('medicine_code', 'SYNC-001')->sole()->id,
                'day' => app(BusinessDateResolver::class)->resolve($this->tenant)];
        });
        config(['pharmacy.native_walk_in_adjustment_v1' => true]);
        $revision = $this->withToken($this->accessToken)->getJson('/api/v1/mobile/access/branch-scope')->assertOk()->json('data.revision');
        $this->withHeader('X-Darmaltoon-Branch-Scope', $revision);
        $key = 'sale:scoped-adjustment:completed';
        $day = CarbonImmutable::parse($refs['day'])->subDay()->toDateString();
        $event = ['event_type' => 'sale.walk_in_adjusted.v1', 'idempotency_key' => $key, 'payload' => [
            'idempotency_key' => $key, 'cashier_user_id' => $refs['user'], 'stock_location_id' => $refs['location'],
            'business_date' => $day,
            'lines' => [['medicine_id' => $refs['medicine'], 'quantity' => '2', 'original_line_total' => '20', 'adjusted_line_total' => '25']],
            'payments' => [['method' => 'cash', 'amount' => '25']],
            'walk_in_adjustment_v1' => ['original_total' => '20', 'target_total' => '25'],
        ]];
        $post = fn (array $event) => $this->postJson('/api/v1/mobile/sync/push', ['events' => [$event]])->assertOk();
        $future = $event;
        $future['payload']['business_date'] = CarbonImmutable::parse($refs['day'])->addDay()->toDateString();
        $post($future)->assertJsonPath('data.results.0.status', 'rejected');
        $id = $post($event)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($event)->assertJsonPath('data.results.0.server_id', $id);
        $changed = $event;
        $changed['payload']['business_date'] = $refs['day'];
        $post($changed)->assertJsonPath('data.results.0.status', 'rejected');
        $this->tenant->run(function () use ($id, $day, $key): void {
            $sale = Sale::query()->findOrFail($id);
            $this->assertSame($day, $sale->business_date->toDateString());
            $this->assertSame('25.0000', $sale->grand_total);
            $this->assertSame(1, Sale::query()->where('idempotency_key', $key)->count());
        });
    }

    public function test_mobile_sale_push_is_idempotent_and_returns_acknowledgement(): void
    {
        $references = $this->tenant->run(function (): array {
            return [
                'medicine_id' => Medicine::query()
                    ->where('medicine_code', 'SYNC-001')
                    ->value('id'),
                'location_id' => StockLocation::query()
                    ->where('code', 'MAIN')
                    ->value('id'),
            ];
        });

        $event = [
            'idempotency_key' => 'sale:mobile-sync-001:completed',
            'event_type' => 'sale.completed',
            'payload' => [
                'v' => 1,
                'local_id' => 'mobile-sync-001',
                'idempotency_key' => 'sale:mobile-sync-001:completed',
                'stock_location_id' => $references['location_id'],
                'customer_id' => null,
                'cashier_user_id' => '1',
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
            ->postJson('/api/v1/mobile/sync/push', [
                'events' => [$event],
            ])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'accepted');

        $serverId = $first->json('data.results.0.server_id');

        $recovery = [
            'idempotency_key' => $event['idempotency_key'],
            'stock_location_id' => (string) $references['location_id'],
        ];
        $url = '/api/v1/mobile/sync/sale-recovery-status';
        $this->withToken($this->accessToken)->postJson($url, $recovery)->assertOk()
            ->assertJsonPath('data.status', 'existing')
            ->assertJsonPath('data.idempotency_key', $event['idempotency_key'])
            ->assertHeader('Cache-Control', 'no-store, private');

        $second = $this->withToken($this->accessToken)
            ->postJson('/api/v1/mobile/sync/push', [
                'events' => [$event],
            ])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'accepted')
            ->assertJsonPath('data.results.0.server_id', $serverId);

        $this->tenant->run(function () use ($serverId): void {
            $this->assertSame(
                1,
                Sale::query()
                    ->where('idempotency_key', 'sale:mobile-sync-001:completed')
                    ->count(),
            );
            $this->assertNotNull(Sale::query()->find($serverId));
        });

        $otherLocation = $this->tenant->run(function () use ($references): string {
            $location = StockLocation::query()->findOrFail($references['location_id']);

            return (string) StockLocation::query()->create([
                'branch_id' => $location->branch_id,
                'code' => 'SECOND',
                'name' => 'Second store',
                'is_active' => true,
            ])->id;
        });
        $this->postJson($url, array_replace($recovery, ['stock_location_id' => $otherLocation]))
            ->assertConflict();
        $this->tenant->run(function () use ($serverId): void {
            $other = User::query()->create([
                'name' => 'Other Cashier',
                'email' => 'other@sync.test',
                'password' => 'password',
                'is_active' => true,
            ]);
            Sale::query()->findOrFail($serverId)->update(['created_by' => $other->id]);
        });
        $this->postJson($url, $recovery)->assertConflict();
        $this->tenant->run(fn () => $this->assertSame(1, Sale::query()->count()));
    }

    public function test_unbalanced_offline_sale_is_rejected_without_creating_sale(): void
    {
        $references = $this->tenant->run(function (): array {
            return [
                'medicine_id' => Medicine::query()->where('medicine_code', 'SYNC-001')->value('id'),
                'location_id' => StockLocation::query()->where('code', 'MAIN')->value('id'),
                'cashier_id' => User::query()->where('email', 'mobile@sync.test')->value('id'),
            ];
        });

        $key = 'sale:unbalanced-mobile-001:completed';
        $response = $this->withToken($this->accessToken)
            ->postJson('/api/v1/mobile/sync/push', [
                'events' => [[
                    'idempotency_key' => $key,
                    'event_type' => 'sale.completed',
                    'payload' => [
                        'v' => 1,
                        'local_id' => 'unbalanced-mobile-001',
                        'idempotency_key' => $key,
                        'stock_location_id' => $references['location_id'],
                        'customer_id' => null,
                        'cashier_user_id' => (string) $references['cashier_id'],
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
                            'amount' => '5.0000',
                        ]],
                    ],
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.retryable', false);

        $this->assertNotEmpty($response->json('data.results.0.code'));
        $this->tenant->run(function () use ($key): void {
            $this->assertSame(0, Sale::query()->where('idempotency_key', $key)->count());
        });
    }

    public function test_offline_sale_with_insufficient_server_stock_returns_stock_conflict(): void
    {
        $references = $this->tenant->run(function (): array {
            return [
                'medicine_id' => Medicine::query()
                    ->where('medicine_code', 'SYNC-001')
                    ->value('id'),
                'location_id' => StockLocation::query()
                    ->where('code', 'MAIN')
                    ->value('id'),
            ];
        });

        $event = [
            'idempotency_key' => 'sale:mobile-stock-conflict:completed',
            'event_type' => 'sale.completed',
            'payload' => [
                'v' => 1,
                'local_id' => 'mobile-stock-conflict',
                'idempotency_key' => 'sale:mobile-stock-conflict:completed',
                'stock_location_id' => $references['location_id'],
                'customer_id' => null,
                'cashier_user_id' => '1',
                'business_date' => today()->toDateString(),
                'currency' => 'AFN',
                'lines' => [[
                    'medicine_id' => $references['medicine_id'],
                    'quantity' => '25.0000',
                    'unit_price' => '10.0000',
                    'discount_amount' => '0.0000',
                    'batch_allocations' => [],
                ]],
                'payments' => [[
                    'method' => 'cash',
                    'amount' => '250.0000',
                ]],
            ],
        ];

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/mobile/sync/push', [
                'events' => [$event],
            ])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.code', 'stock_conflict')
            ->assertJsonPath('data.results.0.retryable', false);

        $this->tenant->run(function (): void {
            $this->assertSame(
                0,
                Sale::query()
                    ->where('idempotency_key', 'sale:mobile-stock-conflict:completed')
                    ->count(),
            );
        });
    }

    public function test_sync_pull_rejects_pages_above_low_bandwidth_limit(): void
    {
        $this->withToken($this->accessToken)
            ->getJson('/api/v1/mobile/sync/pull/medicines?limit=251')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('limit');
    }

    public function test_incremental_pull_returns_catalog_and_cursor(): void
    {
        foreach (['medicines', 'inventory', 'customers'] as $stream) {
            $response = $this->withToken($this->accessToken)
                ->getJson('/api/v1/mobile/sync/pull/'.$stream.'?limit=1')
                ->assertOk()
                ->assertJsonPath('data.stream', $stream);

            $this->assertCount(1, $response->json('data.data'));
            $this->assertNotEmpty($response->json('data.next_cursor'));
        }
    }

    public function test_supplier_sync_pull_is_tenant_scoped_and_cursor_paginated(): void
    {
        $this->tenant->run(function (): void {
            Supplier::query()->create([
                'code' => 'SUP-A',
                'name' => 'Alpha Medical',
                'phone' => '0700000001',
                'is_active' => true,
            ]);
            $second = Supplier::query()->create([
                'code' => 'SUP-B',
                'name' => 'Beta Medical',
                'is_active' => false,
            ]);
            $second->timestamps = false;
            $second->updated_at = now()->addMinutes(5);
            $second->save();
        });

        $first = $this->withToken($this->accessToken)
            ->getJson('/api/v1/mobile/sync/pull/suppliers?limit=1')
            ->assertOk()
            ->assertJsonPath('data.stream', 'suppliers')
            ->assertJsonPath('data.has_more', true);

        $this->assertCount(1, $first->json('data.data'));
        $this->assertArrayHasKey('is_active', $first->json('data.data.0'));
        $cursor = $first->json('data.next_cursor');
        $this->assertNotEmpty($cursor);

        $second = $this->withToken($this->accessToken)
            ->getJson('/api/v1/mobile/sync/pull/suppliers?limit=1&cursor='.urlencode($cursor))
            ->assertOk()
            ->assertJsonPath('data.stream', 'suppliers');

        $this->assertCount(1, $second->json('data.data'));
        $this->assertNotSame(
            $first->json('data.data.0.id'),
            $second->json('data.data.0.id'),
        );
    }

    public function test_purchase_order_pull_includes_lines_and_amounts(): void
    {
        $this->tenant->run(function (): void {
            $supplier = Supplier::query()->create([
                'code' => 'PO-SUP',
                'name' => 'Purchase Test Supplier',
                'is_active' => true,
            ]);
            $order = PurchaseOrder::query()->create([
                'supplier_id' => $supplier->id,
                'number' => 'PO-MOBILE-001',
                'created_by' => User::query()->where('email', 'mobile@sync.test')->value('id'),
                'status' => 'draft',
                'order_date' => today(),
                'currency' => 'AFN',
                'subtotal' => '100.0000',
                'discount_total' => '0.0000',
                'landed_cost_total' => '0.0000',
                'grand_total' => '100.0000',
            ]);
            $order->lines()->create([
                'medicine_id' => Medicine::query()->where('medicine_code', 'SYNC-001')->value('id'),
                'description' => 'Sync Medicine',
                'ordered_quantity' => '10.0000',
                'received_quantity' => '0.0000',
                'unit_cost' => '10.0000',
                'discount_amount' => '0.0000',
                'landed_cost_allocated' => '0.0000',
                'line_total' => '100.0000',
            ]);
        });

        $response = $this->withToken($this->accessToken)
            ->getJson('/api/v1/mobile/sync/pull/purchase_orders?limit=10')
            ->assertOk()
            ->assertJsonPath('data.stream', 'purchase_orders');

        $orders = collect($response->json('data.data'));
        $order = $orders->firstWhere('number', 'PO-MOBILE-001');
        $this->assertNotNull($order);
        $this->assertSame('100.0000', $order['grand_total']);
        $this->assertCount(1, $order['lines']);
        $this->assertSame('10.0000', $order['lines'][0]['ordered_quantity']);
    }

    public function test_cashier_cannot_capture_goods_receipt_through_mobile_sync(): void
    {
        $event = [
            'idempotency_key' => 'grn:unauthorized-cashier-001',
            'event_type' => 'goods_receipt.create',
            'payload' => [
                'local_id' => 'grn:unauthorized-cashier-001',
                'idempotency_key' => 'grn:unauthorized-cashier-001',
                'purchase_order_id' => '01J00000000000000000000000',
                'received_at' => now()->toISOString(),
                'lines' => [[
                    'purchase_order_line_id' => '01J00000000000000000000001',
                    'received_quantity' => '1',
                    'bonus_quantity' => '0',
                    'unit_cost' => '10',
                ]],
            ],
        ];

        $this->withToken($this->accessToken)
            ->postJson('/api/v1/mobile/sync/push', [
                'events' => [$event],
            ])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.code', 'permission_denied')
            ->assertJsonPath('data.results.0.retryable', false);
    }

    public function test_native_purchase_events_require_explicit_branch_authority(): void
    {
        $this->withToken($this->accessToken);
        foreach (['purchase.return.v1', 'purchase.correction.v1', 'purchase.correction.complete.v1'] as $type) {
            $key = (string) Str::uuid();
            $event = ['idempotency_key' => $key, 'event_type' => $type, 'payload' => ['idempotency_key' => $key]];
            $this->postJson('/api/v1/mobile/sync/push', ['events' => [$event]])->assertOk()
                ->assertJsonPath('data.results.0.code', 'branch_protocol_required')
                ->assertJsonPath('data.results.0.status', 'rejected');
        }
        $revision = $this->getJson('/api/v1/mobile/access/branch-scope')->assertOk()->json('data.revision');
        $this->withHeader('X-Darmaltoon-Branch-Scope', $revision);
        foreach (['purchase.return.v1', 'purchase.correction.v1', 'purchase.correction.complete.v1'] as $type) {
            $key = (string) Str::uuid();
            $event = ['idempotency_key' => $key, 'event_type' => $type, 'payload' => ['scope_revision' => $revision]];
            $this->postJson('/api/v1/mobile/sync/push', ['events' => [$event]])->assertOk()
                ->assertJsonPath('data.results.0.code', 'branch_purchase_authority_required')
                ->assertJsonPath('data.results.0.requires_reconciliation', true);
        }
    }

    public function test_native_csv_and_purchase_preview_routes_are_disabled_by_default(): void
    {
        foreach (['desktop', 'mobile'] as $channel) {
            $prefix = '/api/v1/'.$channel;
            $this->getJson($prefix.'/csv/template?kind=medicines')->assertConflict();
            $this->postJson($prefix.'/csv/import', [])->assertConflict();
            $this->postJson($prefix.'/purchases/return-preview', [])->assertConflict();
        }
    }

    public function test_goods_receipt_capture_is_idempotent_and_does_not_post_inventory(): void
    {
        $this->tenant->run(function (): void {
            $supplier = Supplier::query()->create([
                'code' => 'GRN-SUP',
                'name' => 'Receipt Supplier',
                'is_active' => true,
            ]);
            $user = User::query()->where('email', 'mobile@sync.test')->firstOrFail();
            $medicine = Medicine::query()->where('medicine_code', 'SYNC-001')->firstOrFail();
            $medicine->update(['batch_tracking_required' => true, 'expiry_tracking_required' => true]);
            $order = PurchaseOrder::query()->create([
                'supplier_id' => $supplier->id,
                'number' => 'PO-GRN-001',
                'created_by' => $user->id,
                'status' => 'approved',
                'order_date' => today(),
                'currency' => 'AFN',
                'subtotal' => '100.0000',
                'discount_total' => '0.0000',
                'landed_cost_total' => '0.0000',
                'grand_total' => '100.0000',
            ]);
            $line = $order->lines()->create([
                'medicine_id' => $medicine->id,
                'description' => 'Sync Medicine',
                'ordered_quantity' => '10.0000',
                'received_quantity' => '0.0000',
                'unit_cost' => '10.0000',
                'discount_amount' => '0.0000',
                'landed_cost_allocated' => '0.0000',
                'line_total' => '100.0000',
            ]);
            $payload = [
                'purchase_order_id' => $order->id,
                'received_at' => now()->toISOString(),
                'lines' => [[
                    'purchase_order_line_id' => $line->id,
                    'received_quantity' => '4',
                    'bonus_quantity' => '0',
                    'unit_cost' => '10',
                    'batch_number' => null,
                    'expires_at' => today()->addMonths(6)->toDateString(),
                ]],
            ];
            $service = app(MobileGoodsReceiptService::class);
            $before = ProductBatch::query()->where('medicine_id', $medicine->id)->sum('available_quantity');
            $first = $service->capture($user, $payload, 'grn:integration-001');
            $again = $service->capture($user, $payload, 'grn:integration-001');
            $this->assertSame($first->id, $again->id);
            $this->assertSame('pending_inventory', $first->status);
            $this->assertNull($first->inventory_posted_at);
            $this->assertNull($first->lines()->sole()->batch_number);
            $this->assertNull($first->lines()->sole()->manufactured_at);
            $this->assertSame(1, GoodsReceipt::query()->where('idempotency_key', 'grn:integration-001')->count());
            $this->assertEquals($before, ProductBatch::query()->where('medicine_id', $medicine->id)->sum('available_quantity'));

            $over = $payload;
            $over['lines'][0]['received_quantity'] = '7';
            $this->expectException(ValidationException::class);
            $service->capture($user, $over, 'grn:integration-002');
        });
    }

    public function test_session_refresh_renews_access_without_plaintext_license_key(): void
    {
        $response = $this->withToken($this->accessToken)
            ->postJson('/api/v1/mobile/session/refresh')
            ->assertOk()
            ->assertJsonPath('data.user.email', 'mobile@sync.test')
            ->assertJsonPath('data.device_id', $this->deviceId)
            ->assertJsonPath('data.tenant_id', (string) $this->tenant->id)
            ->assertJsonPath('data.mobile_capabilities.0', 'invoice_payment_requests_v2')
            ->assertJsonPath('data.offline_lease.public_key', config('pharmacy.license.signing_public_key'));

        $this->assertStringStartsWith(
            'v1.',
            $response->json('data.access_token'),
        );
        $this->assertStringStartsWith(
            'v1.',
            $response->json('data.offline_lease.token'),
        );
    }

    public function test_native_customer_payment_is_exact_id_idempotent_and_rejects_changed_day_and_amount(): void
    {
        $references = $this->tenant->run(function (): array {
            $customer = Customer::query()->firstOrFail();
            $user = User::query()->where('email', 'mobile@sync.test')->firstOrFail();
            $date = app(BusinessDateResolver::class)->resolve($this->tenant);
            $sale = Sale::query()->create([
                'sale_number' => 'PAYMENT-TEST', 'stock_location_id' => StockLocation::query()->firstOrFail()->id,
                'customer_id' => $customer->id, 'business_date' => $date, 'status' => 'completed',
                'currency' => 'AFN', 'subtotal' => '100', 'grand_total' => '100',
                'due_total' => '100', 'payment_status' => 'credit', 'created_by' => $user->id,
            ]);

            return ['sale' => $sale->id, 'customer' => $customer->id, 'actor' => (string) $user->id, 'day' => $date];
        });
        $key = (string) Str::uuid();
        $event = [
            'idempotency_key' => $key, 'event_type' => 'mobile.customer.payment',
            'payload' => [
                'idempotency_key' => $key, 'invoice_id' => $references['sale'], 'party_id' => $references['customer'],
                'actor_id' => $references['actor'], 'business_date' => $references['day'],
                'currency' => 'AFN', 'amount' => '30.0000', 'expected_balance' => '100.0000', 'method' => 'cash',
            ],
        ];
        $post = fn ($event) => $this->withToken($this->accessToken)->postJson('/api/v1/mobile/sync/push', ['events' => [$event]])->assertOk();
        $stale = $event;
        $stale['payload']['expected_balance'] = '90';
        $post($stale)->assertJsonPath('data.results.0.status', 'rejected')->assertJsonPath('data.results.0.code', 'validation_failed');
        $id = $post($event)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($event)->assertJsonPath('data.results.0.server_id', $id);
        $changed = $event;
        $changed['payload']['amount'] = '31';
        $post($changed)->assertJsonPath('data.results.0.status', 'rejected');
        $late = $event;
        $late['idempotency_key'] = $late['payload']['idempotency_key'] = (string) Str::uuid();
        $late['payload']['business_date'] = '2000-01-01';
        $post($late)->assertJsonPath('data.results.0.status', 'rejected');
        $this->tenant->run(function () use ($references): void {
            $this->assertSame('70.0000', Sale::findOrFail($references['sale'])->due_total);
            $this->assertSame(1, CustomerSettlement::where('sale_id', $references['sale'])->count());
        });
        $this->withToken($this->accessToken)->getJson('/api/v1/mobile/sync/pull/customer_settlements')
            ->assertOk()->assertJsonPath('data.data.0.id', $id)->assertJsonPath('data.data.0.customer_id', (string) $references['customer']);
        $reverse = ['idempotency_key' => 'mobile-reversal:customer:'.$id, 'event_type' => 'mobile.payment.reverse', 'payload' => [
            'kind' => 'customer', 'payment_id' => $id, 'party_id' => $references['customer'], 'actor_id' => $references['actor'], 'business_date' => $references['day'], 'reason' => 'Test reversal',
        ]];
        $post($reverse)->assertJsonPath('data.results.0.status', 'rejected');
        $this->tenant->run(function (): void {
            $roles = app(RbacProvisioner::class)->ensureForTenant($this->tenant);
            User::where('email', 'mobile@sync.test')->firstOrFail()->roles()->sync([$roles['owner']->id]);
        });
        $wrong = $reverse;
        $wrong['payload']['party_id'] = 'wrong-customer';
        $post($wrong)->assertJsonPath('data.results.0.status', 'rejected');
        $post($reverse)->assertJsonPath('data.results.0.status', 'accepted')->assertJsonPath('data.results.0.server_id', $id);
        $post($reverse)->assertJsonPath('data.results.0.status', 'accepted');
        $this->tenant->run(fn () => $this->assertSame('100.0000', Sale::findOrFail($references['sale'])->due_total));
        $this->withToken($this->accessToken)->getJson('/api/v1/mobile/sync/pull/customer_settlements')
            ->assertOk()->assertJsonPath('data.data.0.is_reversed', true);

    }

    public function test_native_supplier_payment_requires_permission_and_records_once_with_exact_invoice_and_location(): void
    {
        $references = $this->tenant->run(function (): array {
            $supplier = Supplier::query()->create(['code' => 'PAY-SUP', 'name' => 'Payment supplier', 'is_active' => true]);
            $user = User::query()->where('email', 'mobile@sync.test')->firstOrFail();
            $date = app(BusinessDateResolver::class)->resolve($this->tenant);
            $invoice = PurchaseInvoice::query()->create([
                'supplier_id' => $supplier->id, 'invoice_number' => 'PAY-INV', 'invoice_date' => $date,
                'status' => 'open', 'currency' => 'AFN', 'subtotal' => '100', 'grand_total' => '100',
                'paid_total' => '0', 'balance_due' => '100', 'created_by' => $user->id,
            ]);

            return ['invoice' => $invoice->id, 'supplier' => $supplier->id, 'actor' => (string) $user->id,
                'location' => StockLocation::query()->firstOrFail()->id, 'day' => $date];
        });
        $key = (string) Str::uuid();
        $event = [
            'idempotency_key' => $key, 'event_type' => 'mobile.supplier.payment',
            'payload' => [
                'idempotency_key' => $key, 'invoice_id' => $references['invoice'], 'party_id' => $references['supplier'],
                'actor_id' => $references['actor'], 'business_date' => $references['day'], 'stock_location_id' => $references['location'],
                'currency' => 'AFN', 'amount' => '25.0000', 'expected_balance' => '100.0000', 'method' => 'bank',
            ],
        ];
        $post = fn ($event) => $this->withToken($this->accessToken)->postJson('/api/v1/mobile/sync/push', ['events' => [$event]])->assertOk();
        $post($event)->assertJsonPath('data.results.0.code', 'permission_denied');
        $this->withToken($this->accessToken)->getJson('/api/v1/mobile/sync/pull/supplier_payments')->assertForbidden();
        $this->tenant->run(function (): void {
            $roles = app(RbacProvisioner::class)->ensureForTenant($this->tenant);
            User::query()->where('email', 'mobile@sync.test')->firstOrFail()->roles()->sync([$roles['owner']->id]);
        });
        $id = $post($event)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($event)->assertJsonPath('data.results.0.server_id', $id);
        $this->tenant->run(function () use ($references, $id): void {
            $this->assertSame('75.0000', PurchaseInvoice::findOrFail($references['invoice'])->balance_due);
            $this->assertSame($references['location'], SupplierPayment::findOrFail($id)->stock_location_id);
            $this->assertSame(1, SupplierPayment::where('purchase_invoice_id', $references['invoice'])->count());
        });
    }

    public function test_mobile_catalog_create_request_is_permission_checked_and_idempotent(): void
    {
        $actor = $this->tenant->run(fn () => (string) User::where('email', 'mobile@sync.test')->firstOrFail()->id);
        $key = (string) Str::uuid();
        $event = ['idempotency_key' => $key, 'event_type' => 'mobile.medicine.create', 'payload' => [
            'idempotency_key' => $key, 'actor_id' => $actor, 'medicine_code' => 'OFFLINE-001', 'brand_name' => 'Offline medicine',
            'purchase_unit' => 'pack', 'sale_unit' => 'tablet', 'units_per_purchase_unit' => 10, 'reorder_level' => 0,
            'prescription_required' => false, 'batch_tracking_required' => true, 'expiry_tracking_required' => true,
            'pharmacist_approved' => true, 'is_active' => true,
        ]];
        $post = fn ($e) => $this->withToken($this->accessToken)->postJson('/api/v1/mobile/sync/push', ['events' => [$e]])->assertOk();
        $post($event)->assertJsonPath('data.results.0.status', 'rejected');
        $this->tenant->run(function (): void {
            $roles = app(RbacProvisioner::class)->ensureForTenant($this->tenant);
            User::where('email', 'mobile@sync.test')->firstOrFail()->roles()->sync([$roles['owner']->id]);
        });
        $id = $post($event)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($event)->assertJsonPath('data.results.0.server_id', $id);
        $changed = $event;
        $changed['payload']['brand_name'] = 'Changed brand';
        $post($changed)->assertJsonPath('data.results.0.status', 'rejected');
        $this->tenant->run(fn () => $this->assertSame(1, Medicine::where('medicine_code', 'OFFLINE-001')->count()));
    }

    public function test_expired_writeoff_uses_exact_batch_quantity_and_replays_once(): void
    {
        $refs = $this->tenant->run(function (): array {
            $roles = app(RbacProvisioner::class)->ensureForTenant($this->tenant);
            $actor = User::where('email', 'mobile@sync.test')->firstOrFail();
            $actor->roles()->sync([$roles['owner']->id]);
            $batch = ProductBatch::firstOrFail();
            $batch->update(['expires_at' => today()->subDay()]);

            return ['actor' => (string) $actor->id, 'batch' => (string) $batch->id, 'location' => (string) $batch->stock_location_id, 'quantity' => (string) $batch->available_quantity];
        });
        $key = (string) Str::uuid();
        $event = ['idempotency_key' => $key, 'event_type' => 'mobile.inventory.write_off', 'payload' => [
            'idempotency_key' => $key, 'actor_id' => $refs['actor'], 'batch_id' => $refs['batch'], 'stock_location_id' => $refs['location'], 'quantity' => $refs['quantity'], 'reason' => 'Expired stock',
        ]];
        $post = fn ($e) => $this->withToken($this->accessToken)->postJson('/api/v1/mobile/sync/push', ['events' => [$e]])->assertOk();
        $bad = $event;
        $bad['payload']['quantity'] = '999999';
        $post($bad)->assertJsonPath('data.results.0.status', 'rejected');
        $id = $post($event)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($event)->assertJsonPath('data.results.0.server_id', $id);
        $this->tenant->run(function () use ($refs, $key): void {
            $this->assertEquals(0, ProductBatch::findOrFail($refs['batch'])->available_quantity);
            $this->assertSame(1, StockMovement::where('idempotency_key', $key)->count());
        });
        $this->withToken($this->accessToken)->getJson('/api/v1/mobile/sync/pull/stock_movements')->assertOk()->assertJsonFragment(['source_id' => $id]);
    }

    public function test_mobile_cursor_replays_boundary_rows_with_lower_ids(): void
    {
        $refs = $this->tenant->run(function (): array {
            $stamp = now()->startOfSecond();
            $first = Medicine::query()->create(['medicine_code' => 'CURSOR-A', 'brand_name' => 'Boundary A']);
            $last = Medicine::query()->create(['medicine_code' => 'CURSOR-B', 'brand_name' => 'Boundary B']);
            $ids = collect([$first->id, $last->id])->sort()->values();
            Medicine::query()->whereIn('id', $ids)->update(['updated_at' => $stamp]);
            $model = Medicine::findOrFail($ids[1]);
            $cursor = app(MobileSyncCursor::class)->encode($model);

            return ['cursor' => $cursor, 'first' => $ids[0]];
        });
        $this->withToken($this->accessToken)->getJson('/api/v1/mobile/sync/pull/medicines?'.http_build_query(['cursor' => $refs['cursor'], 'replay_boundary' => 1]))
            ->assertOk()->assertJsonFragment(['id' => $refs['first']]);
    }

    public function test_credit_sale_enforces_cumulative_customer_limit_and_is_idempotent(): void
    {
        $refs = $this->tenant->run(function (): array {
            $customer = Customer::query()->firstOrFail();
            $customer->update(['credit_limit' => '15']);
            app(PharmacySettings::class)->record($this->tenant)->update(['sales_policy' => ['allow_credit_sales' => true]]);

            return ['customer' => $customer->id, 'medicine' => Medicine::where('medicine_code', 'SYNC-001')->value('id'), 'location' => StockLocation::where('code', 'MAIN')->value('id')];
        });
        $make = fn ($id) => ['idempotency_key' => "sale:$id:completed", 'event_type' => 'sale.completed', 'payload' => [
            'v' => 1, 'mobile_credit_v1' => true, 'local_id' => $id, 'idempotency_key' => "sale:$id:completed", 'stock_location_id' => $refs['location'], 'customer_id' => $refs['customer'],
            'cashier_user_id' => '1', 'business_date' => today()->toDateString(), 'currency' => 'AFN',
            'lines' => [['medicine_id' => $refs['medicine'], 'quantity' => '1', 'unit_price' => '10', 'discount_amount' => '0']],
            'payments' => [['method' => 'credit', 'amount' => '10']],
        ]];
        $post = fn ($e) => $this->withToken($this->accessToken)->postJson('/api/v1/mobile/sync/push', ['events' => [$e]])->assertOk();
        $first = $make('credit-one');
        $id = $post($first)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($first)->assertJsonPath('data.results.0.server_id', $id);
        $post($make('credit-two'))->assertJsonPath('data.results.0.status', 'rejected');
        $this->tenant->run(function () use ($refs): void {
            $this->assertSame(1, Sale::where('customer_id', $refs['customer'])->where('status', 'completed')->count());
            $this->assertSame('10.0000', Sale::where('customer_id', $refs['customer'])->firstOrFail()->due_total);
        });
    }

    public function test_native_shift_requests_are_exact_and_idempotent(): void
    {
        $refs = $this->tenant->run(fn () => [
            'location' => StockLocation::where('code', 'MAIN')->value('id'),
            'actor' => (string) User::where('email', 'mobile@sync.test')->value('id'),
            'day' => app(BusinessDateResolver::class)->resolve($this->tenant),
        ]);
        $key = (string) Str::uuid();
        $event = ['idempotency_key' => $key, 'event_type' => 'mobile.cashier.shift', 'payload' => [
            'idempotency_key' => $key, 'actor_id' => $refs['actor'], 'operation' => 'open', 'stock_location_id' => $refs['location'],
            'business_date' => $refs['day'], 'cash' => '100.0000',
        ]];
        $post = fn ($e) => $this->withToken($this->accessToken)->postJson('/api/v1/mobile/sync/push', ['events' => [$e]])->assertOk();
        $bad = $event;
        $bad['payload']['actor_id'] = 'other';
        $post($bad)->assertJsonPath('data.results.0.status', 'rejected');
        $id = $post($event)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($event)->assertJsonPath('data.results.0.server_id', $id);
        $this->withToken($this->accessToken)->getJson('/api/v1/mobile/sync/pull/cashier_shifts')
            ->assertOk()->assertJsonPath('data.data.0.id', $id)
            ->assertJsonPath('data.data.0.user_id', $refs['actor']);
        $bad = $event;
        $bad['payload']['cash'] = '200';
        $post($bad)->assertJsonPath('data.results.0.status', 'rejected');
        $finalKey = (string) Str::uuid();
        $final = ['idempotency_key' => $finalKey, 'event_type' => 'mobile.cashier.shift', 'payload' => [
            'idempotency_key' => $finalKey, 'actor_id' => $refs['actor'], 'operation' => 'finalize', 'stock_location_id' => $refs['location'], 'business_date' => $refs['day'], 'cash' => '0', 'notes' => 'Reconciled',
        ]];
        $post($final)->assertJsonPath('data.results.0.status', 'rejected');
        $closeKey = (string) Str::uuid();
        $close = ['idempotency_key' => $closeKey, 'event_type' => 'mobile.cashier.shift', 'payload' => [
            'idempotency_key' => $closeKey, 'actor_id' => $refs['actor'], 'operation' => 'close', 'shift_id' => $id,
            'business_date' => $refs['day'], 'cash' => '95.0000', 'notes' => 'Count verified',
        ]];
        $post($close)->assertJsonPath('data.results.0.server_id', $id);
        $post($close)->assertJsonPath('data.results.0.server_id', $id);
        $closingId = $post($final)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($final)->assertJsonPath('data.results.0.server_id', $closingId);
        $this->tenant->run(fn () => $this->assertSame('finalized', DailyClosing::findOrFail($closingId)->status));

        $this->tenant->run(function () use ($id): void {
            $shift = CashierShift::findOrFail($id);
            $this->assertSame('closed', $shift->status);
            $this->assertSame('95.0000', $shift->counted_cash);
            $this->assertSame('-5.0000', $shift->variance);
            $this->assertSame(1, CashierShift::count());
        });
    }

    public function test_mobile_stock_transfer_posts_paired_movements_and_balanced_journal_once(): void
    {
        $refs = $this->tenant->run(function (): array {
            $source = ProductBatch::firstOrFail();
            $dest = StockLocation::create(['branch_id' => $source->branch_id, 'code' => 'DEST', 'name' => 'Destination', 'is_active' => true]);

            return ['batch' => $source->id, 'source' => $source->stock_location_id, 'destination' => $dest->id, 'actor' => (string) User::where('email', 'mobile@sync.test')->value('id'), 'day' => app(BusinessDateResolver::class)->resolve($this->tenant)];
        });
        $key = (string) Str::uuid();
        $event = ['idempotency_key' => $key, 'event_type' => 'mobile.stock.transfer', 'payload' => [
            'idempotency_key' => $key, 'actor_id' => $refs['actor'], 'batch_id' => $refs['batch'],
            'source_location_id' => $refs['source'], 'destination_location_id' => $refs['destination'],
            'business_date' => $refs['day'], 'quantity' => '5', 'expected_quantity' => '20', 'reason' => 'Transfer to destination',
        ]];
        $post = fn ($e) => $this->withToken($this->accessToken)->postJson('/api/v1/mobile/sync/push', ['events' => [$e]])->assertOk();
        $post($event)->assertJsonPath('data.results.0.status', 'rejected');
        $this->tenant->run(function (): void {
            $roles = app(RbacProvisioner::class)->ensureForTenant($this->tenant);
            User::where('email', 'mobile@sync.test')->firstOrFail()->roles()->sync([$roles['owner']->id]);
        });
        $stale = $event;
        $stale['payload']['expected_quantity'] = '19';
        $post($stale)->assertJsonPath('data.results.0.status', 'rejected');
        $id = $post($event)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($event)->assertJsonPath('data.results.0.server_id', $id);
        $changed = $event;
        $changed['payload']['quantity'] = '6';
        $post($changed)->assertJsonPath('data.results.0.status', 'rejected');
        $this->tenant->run(function () use ($refs, $key, $id): void {
            $source = ProductBatch::findOrFail($refs['batch']);
            $dest = ProductBatch::findOrFail($id);
            $this->assertSame('15.0000', $source->available_quantity);
            $this->assertSame('5.0000', $dest->available_quantity);
            $this->assertSame($source->purchase_cost, $dest->purchase_cost);
            $this->assertSame($source->expires_at->toDateString(), $dest->expires_at->toDateString());
            $this->assertSame(2, StockMovement::where('source_id', $key)->count());
            $journal = JournalEntry::where('idempotency_key', 'accounting:stock-transfer:'.$key)->firstOrFail();
            $this->assertSame('20.0000', $journal->total_debit);
            $this->assertSame($journal->total_debit, $journal->total_credit);
        });
    }

    public function test_supplier_credit_note_posts_stock_and_ledger_once_and_preserves_later_payments(): void
    {
        $refs = $this->tenant->run(function (): array {
            $batch = ProductBatch::firstOrFail();
            $user = User::where('email', 'mobile@sync.test')->firstOrFail();
            $supplier = Supplier::create(['code' => 'CREDIT-SUP', 'name' => 'Credit Supplier', 'is_active' => true]);
            $order = PurchaseOrder::create(['supplier_id' => $supplier->id, 'number' => 'CREDIT-PO', 'created_by' => $user->id, 'status' => 'approved', 'order_date' => today(), 'currency' => 'AFN', 'subtotal' => '80', 'grand_total' => '80']);
            $receipt = GoodsReceipt::create(['purchase_order_id' => $order->id, 'supplier_id' => $supplier->id, 'stock_location_id' => $batch->stock_location_id, 'receipt_number' => 'CREDIT-GRN', 'status' => 'posted', 'received_at' => now(), 'created_by' => $user->id]);
            $batch->update(['supplier_id' => $supplier->id, 'goods_receipt_id' => $receipt->id]);
            $date = app(BusinessDateResolver::class)->resolve($this->tenant);
            $invoice = PurchaseInvoice::create(['supplier_id' => $supplier->id, 'goods_receipt_id' => $receipt->id, 'invoice_number' => 'CREDIT-INV', 'invoice_date' => $date, 'currency' => 'AFN', 'status' => 'open', 'subtotal' => '80', 'grand_total' => '80', 'paid_total' => '0', 'balance_due' => '80', 'created_by' => $user->id]);
            app(OperationalAccountingService::class)->postPurchaseInvoice($invoice);

            return ['batch' => $batch->id, 'location' => $batch->stock_location_id, 'invoice' => $invoice->id, 'supplier' => $supplier->id, 'actor' => (string) $user->id, 'day' => $date];
        });
        $key = (string) Str::uuid();
        $event = ['idempotency_key' => $key, 'event_type' => 'mobile.supplier.credit_note', 'payload' => [
            'idempotency_key' => $key, 'actor_id' => $refs['actor'], 'batch_id' => $refs['batch'], 'location_id' => $refs['location'], 'invoice_id' => $refs['invoice'], 'supplier_id' => $refs['supplier'],
            'business_date' => $refs['day'], 'quantity' => '5', 'expected_quantity' => '20', 'expected_due' => '80', 'expected_credit' => '20', 'reason' => 'Supplier accepted return',
        ]];
        $post = fn ($e) => $this->withToken($this->accessToken)->postJson('/api/v1/mobile/sync/push', ['events' => [$e]])->assertOk();
        $post($event)->assertJsonPath('data.results.0.status', 'rejected');
        $this->tenant->run(function (): void {
            $roles = app(RbacProvisioner::class)->ensureForTenant($this->tenant);
            User::where('email', 'mobile@sync.test')->firstOrFail()->roles()->sync([$roles['owner']->id]);
        });
        $stale = $event;
        $stale['payload']['expected_due'] = '79';
        $post($stale)->assertJsonPath('data.results.0.status', 'rejected');
        $post($event)->assertJsonPath('data.results.0.status', 'accepted')->assertJsonPath('data.results.0.server_id', $key);
        $post($event)->assertJsonPath('data.results.0.server_id', $key);
        $this->tenant->run(function () use ($refs, $key): void {
            $invoice = PurchaseInvoice::findOrFail($refs['invoice']);
            $this->assertSame('80.0000', $invoice->grand_total);
            $this->assertSame('60.0000', $invoice->balance_due);
            $this->assertSame('15.0000', ProductBatch::findOrFail($refs['batch'])->available_quantity);
            $this->assertSame(1, StockMovement::where('source_id', $key)->count());
            $journal = JournalEntry::where('idempotency_key', 'accounting:supplier-credit:'.$key)->firstOrFail();
            $this->assertSame('20.0000', $journal->total_debit);
            $this->assertSame($journal->total_debit, $journal->total_credit);
            app(RecordSupplierPayment::class)->record($invoice, ['amount' => '10', 'currency' => 'AFN', 'method' => 'bank', 'paid_at' => now(), 'idempotency_key' => (string) Str::uuid()], (int) $refs['actor']);
            $this->assertSame('50.0000', $invoice->fresh()->balance_due);
        });
    }

    public function test_lan_delegation_uses_separate_signed_token_and_exact_https_origin(): void
    {
        config(['pharmacy.mobile.lan_origins' => [(string) $this->tenant->id => 'https://lan.example.test:8443']]);
        $token = $this->withToken($this->accessToken)->postJson('/api/v1/mobile/session/refresh')->assertOk()->json('data.lan_access_token');
        $this->assertNotEmpty($token);
        $claims = app(SignedTokenVerifier::class)->verify($token, 'mobile_lan_access');
        $this->assertSame('https://lan.example.test:8443', $claims['origin']);
        $this->assertSame((string) $this->tenant->id, (string) $claims['tenant_id']);
        $this->withToken($token)->getJson('/api/v1/mobile/sync/pull/medicines')->assertUnauthorized();
        config(['pharmacy.mobile.lan_service_origin' => 'https://lan.example.test:8443']);
        $this->withToken($token)->getJson('https://other.example.test:8443/api/v1/mobile/sync/pull/medicines')->assertUnauthorized();
        $this->withToken($this->accessToken)->getJson('https://lan.example.test:8443/api/v1/mobile/sync/pull/medicines')->assertUnauthorized();
        $this->withToken($token)->getJson('https://lan.example.test:8443/api/v1/mobile/sync/pull/medicines')->assertOk();
        $this->withToken($token)->postJson('https://lan.example.test:8443/api/v1/mobile/session/refresh')->assertUnauthorized();
        $this->assertNull(MobileLanAuthority::origin('http://lan.example.test'));
        $this->assertNull(MobileLanAuthority::origin('https://user@lan.example.test'));
    }

    public function test_standalone_license_is_owner_only_device_bound_and_not_an_access_token(): void
    {
        $issuer = app(StandaloneLicenseIssuer::class);
        try {
            $issuer->issue($this->licenseKey, $this->deviceId, 'mobile@sync.test', 'password', 'android');
            $this->fail('Cashier should not enroll a standalone authority.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('user', $e->errors());
        }
        $this->tenant->run(function (): void {
            $roles = app(RbacProvisioner::class)->ensureForTenant($this->tenant);
            User::where('email', 'mobile@sync.test')->firstOrFail()->roles()->sync([$roles['owner']->id]);
        });
        $token = $issuer->issue($this->licenseKey, $this->deviceId, 'mobile@sync.test', 'password', 'android');
        $claims = app(SignedTokenVerifier::class)->verify($token, 'mobile_standalone');
        $this->assertSame($this->deviceId, $claims['device_id']);
        $this->assertSame((string) $this->tenant->id, (string) $claims['tenant_id']);
        $this->assertContains('pos.sell', $claims['permissions']);
        $this->assertArrayNotHasKey('access_token', $claims);
        $this->assertGreaterThan(time(), $claims['expires_at']);
        $this->withToken($token)->getJson('/api/v1/mobile/sync/pull/medicines')->assertUnauthorized();
    }
}
