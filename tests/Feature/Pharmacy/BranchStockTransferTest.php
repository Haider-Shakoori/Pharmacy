<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Branch;
use App\Models\BranchStockTransfer;
use App\Models\BranchStockTransferEvent;
use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Access\RbacProvisioner;
use App\Services\Branches\BranchTransferService;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Inventory\StockMovementService;
use App\Services\Subscriptions\TrialProvisioner;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BranchStockTransferTest extends TestCase
{
    use RefreshDatabase;

    public function test_web_transfer_and_forged_actions(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@example.test', 'password123');
        [$destination,$batch,$cashier] = $tenant->run(function () use ($main, $tenant): array {
            $branch = Branch::query()->create(['code' => 'B2', 'name' => 'Branch Two', 'is_active' => true]);
            $destination = $branch->locations()->create(['code' => 'MAIN', 'name' => 'Receiving stock', 'kind' => 'store', 'is_active' => true]);
            $medicine = Medicine::query()->create(['medicine_code' => 'T1', 'brand_name' => 'Transfer medicine', 'sale_unit' => 'tablet']);
            $batch = ProductBatch::query()->create(['medicine_id' => $medicine->id, 'branch_id' => $main->branch_id, 'stock_location_id' => $main->id, 'batch_number' => 'LOT-WEB', 'batch_key' => 'LOT-WEB', 'status' => 'active', 'received_quantity' => 5, 'available_quantity' => 5, 'purchase_cost' => 2, 'sale_price' => 3]);
            $roles = app(RbacProvisioner::class)->ensureForTenant($tenant);
            $cashier = User::query()->create(['name' => 'Cashier', 'email' => 'cashier@example.test', 'password' => 'password123', 'is_active' => true]);
            $cashier->roles()->sync([$roles['cashier']->id]);

            return [$destination, $batch, $cashier];
        });
        $url = '/branches/transfers';
        $this->onTenantDomain($tenant)->actingAs($owner)->get($url)->assertOk()->assertSee('Request transfer')->assertSee('LOT-WEB');
        $data = ['action_key' => 'web-req', 'source_location_id' => $main->id, 'destination_location_id' => $destination->id, 'lines' => [['source_batch_id' => $batch->id, 'quantity' => '2']]];
        $this->post($url, $data)->assertRedirect();
        $transfer = $tenant->run(fn () => BranchStockTransfer::query()->with('lines')->sole());
        $this->actingAs($cashier)->get($url)->assertForbidden();
        $this->postJson($url.'/'.$transfer->id.'/approve', ['action_key' => 'bad-approval'])->assertForbidden();
        $this->actingAs($owner)->get($url)->assertOk()->assertSee('Requested');
        $this->post($url.'/'.$transfer->id.'/approve', ['action_key' => 'web-approve'])->assertRedirect();
        $this->post($url.'/'.$transfer->id.'/dispatch', ['action_key' => 'web-dispatch'])->assertRedirect();
        $this->get($url)->assertOk()->assertSee('In transit')->assertSee('Actual received quantity');
        $this->post($url.'/'.$transfer->id.'/receive', ['action_key' => 'web-receive', 'lines' => [['line_id' => $transfer->lines->sole()->id, 'quantity' => '2']]])->assertRedirect();
        $this->get($url)->assertOk()->assertSee('Received');
        $tenant->run(function () use ($batch, $destination): void {
            $this->assertSame('3.0000', $batch->fresh()->available_quantity);
            $this->assertSame('2.0000', ProductBatch::query()->where('stock_location_id', $destination->id)->sole()->available_quantity);
        });
    }

    public function test_partial_receipts_and_retries_preserve_batch_cost_and_stock(): void
    {
        $tenant = $this->createTenant();
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@example.test', 'password123');
        $tenant->run(function () use ($main, $owner): void {
            $other = Branch::query()->create(['code' => 'B2', 'name' => 'Second branch', 'is_active' => true]);
            $destination = $other->locations()->create(['code' => 'MAIN', 'name' => 'Receiving stock', 'kind' => 'store', 'is_active' => true]);
            $medicine = Medicine::query()->create(['medicine_code' => 'T1', 'brand_name' => 'Transfer medicine', 'sale_unit' => 'tablet']);
            $batch = ProductBatch::query()->create(['medicine_id' => $medicine->id, 'branch_id' => $main->branch_id, 'stock_location_id' => $main->id, 'batch_number' => 'LOT-1', 'batch_key' => 'LOT-1', 'manufactured_at' => today()->subMonth(), 'expires_at' => today()->addMonths(3), 'status' => 'active', 'received_quantity' => 10, 'available_quantity' => 0, 'purchase_cost' => '3.1250', 'sale_price' => '5.5000']);
            app(StockMovementService::class)->record($batch, '10', 'receipt', 'test', '1', 'transfer:seed', $owner->id);
            $service = app(BranchTransferService::class);
            $data = ['source_location_id' => $main->id, 'destination_location_id' => $destination->id, 'lines' => [['source_batch_id' => $batch->id, 'quantity' => '6.2500']]];
            $transfer = $service->request($owner->id, $data, 'req-1');
            $this->assertSame($transfer->id, $service->request($owner->id, $data, 'req-1')->id);
            $this->assertSame('10.0000', $batch->fresh()->available_quantity);
            $this->assertSame('requested', $transfer->status);
            $service->transition($owner->id, $transfer->id, 'approve', 'app-1');
            $service->transition($owner->id, $transfer->id, 'dispatch', 'out-1');
            $transfer = $service->transition($owner->id, $transfer->id, 'dispatch', 'out-1');
            $this->assertSame('in_transit', $transfer->status);
            $this->assertSame('3.7500', $batch->fresh()->available_quantity);
            $this->assertSame(0, ProductBatch::query()->where('stock_location_id', $destination->id)->count());
            $line = $transfer->lines->sole();
            $receipts = [['line_id' => $line->id, 'quantity' => '2.5000']];
            $part = $service->transition($owner->id, $transfer->id, 'receive', 'in-1', $receipts);
            $this->assertSame('partially_received', $part->status);
            $received = ProductBatch::query()->where('stock_location_id', $destination->id)->sole();
            $this->assertSame('2.5000', $received->available_quantity);
            $this->assertSame('LOT-1', $received->batch_number);
            $this->assertSame('3.1250', $received->purchase_cost);
            $this->assertSame('5.5000', $received->sale_price);
            $this->assertSame($batch->expires_at->toDateString(), $received->expires_at->toDateString());
            $this->assertSame($batch->manufactured_at->toDateString(), $received->manufactured_at->toDateString());
            $service->transition($owner->id, $transfer->id, 'receive', 'in-1', $receipts);
            $this->assertSame('2.5000', $received->fresh()->available_quantity);
            foreach ([
                ['receive', 'bad-1', [['line_id' => $line->id, 'quantity' => '4']]],
                ['receive', 'in-1', [['line_id' => $line->id, 'quantity' => '1']]],
                ['cancel', 'bad-2', []],
            ] as [$action,$key,$lines]) {
                try {
                    $service->transition($owner->id, $transfer->id, $action, $key, $lines);
                    $this->fail('Invalid transfer transition accepted.');
                } catch (ValidationException) {
                }
            }
            $this->assertSame('2.5000', $received->fresh()->available_quantity);
            $complete = $service->transition($owner->id, $transfer->id, 'receive', 'in-2', [['line_id' => $line->id, 'quantity' => '3.7500']]);
            $this->assertSame('received', $complete->status);
            $this->assertSame('6.2500', $received->fresh()->available_quantity);
            $this->assertSame(1, StockMovement::query()->where('movement_type', 'transfer_out')->count());
            $this->assertSame(2, StockMovement::query()->where('movement_type', 'transfer_in')->count());
            $this->assertSame(5, BranchStockTransferEvent::query()->count());
            $this->assertSame(1, BranchStockTransfer::query()->count());
        });
    }

    public function test_source_and_destination_permissions_and_recall_during_transit(): void
    {
        $tenant = $this->createTenant();
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@example.test', 'password123');
        $tenant->run(function () use ($main, $owner): void {
            $other = Branch::query()->create(['code' => 'B2', 'name' => 'Second branch', 'is_active' => true]);
            $destination = $other->locations()->create(['code' => 'MAIN', 'name' => 'Receiving stock', 'kind' => 'store', 'is_active' => true]);
            $medicine = Medicine::query()->create(['medicine_code' => 'T2', 'brand_name' => 'Transfer medicine', 'sale_unit' => 'tablet']);
            $batch = ProductBatch::query()->create(['medicine_id' => $medicine->id, 'branch_id' => $main->branch_id, 'stock_location_id' => $main->id, 'batch_number' => 'LOT', 'batch_key' => 'LOT', 'status' => 'active', 'received_quantity' => 5, 'available_quantity' => 5, 'purchase_cost' => 2, 'sale_price' => 3]);
            $receiver = User::query()->create(['name' => 'Receiver', 'email' => 'receiver@example.test', 'password' => 'password123', 'is_active' => true]);
            $receiver->roles()->sync($owner->roles()->pluck('roles.id'));
            $receiver->forceFill(['branch_access_mode' => 'assigned'])->save();
            $receiver->branches()->sync([$other->id]);
            $service = app(BranchTransferService::class);
            $data = ['source_location_id' => $main->id, 'destination_location_id' => $destination->id, 'lines' => [['source_batch_id' => $batch->id, 'quantity' => '2']]];
            try {
                $service->request($receiver->id, $data, 'forged');
                $this->fail('Foreign source accepted.');
            } catch (AuthorizationException) {
            }
            $transfer = $service->request($owner->id, $data, 'req');
            try {
                $service->transition($receiver->id, $transfer->id, 'approve', 'forged-approve');
                $this->fail('Receiver approved foreign source.');
            } catch (AuthorizationException) {
            }
            $service->transition($owner->id, $transfer->id, 'approve', 'approve');
            $service->transition($owner->id, $transfer->id, 'dispatch', 'dispatch');
            $batch->update(['status' => 'recalled']);
            $received = $service->transition($receiver->id, $transfer->id, 'receive', 'receive', [['line_id' => $transfer->lines->sole()->id, 'quantity' => '2']]);
            $this->assertSame('received', $received->status);
            $destBatch = ProductBatch::query()->where('stock_location_id', $destination->id)->sole();
            $this->assertSame('quarantined', $destBatch->status);
            $this->assertFalse($destBatch->isSellable());
            $this->assertSame('2.0000', $destBatch->available_quantity);
            $this->assertSame('3.0000', $batch->fresh()->available_quantity);
        });
    }
}
