<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Branch;
use App\Models\LicenseActivation;
use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Services\Access\RbacProvisioner;
use App\Services\Branches\BranchScopeService;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Mobile\MobileAccessContext;
use App\Services\Mobile\MobileAccessService;
use App\Services\Subscriptions\TrialProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MobileBranchWorkspaceApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_workspace_is_gated_and_report_uses_only_current_branch_scope(): void
    {
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@example.test', 'password123');
        [$scope, $other] = $tenant->run(function () use ($owner, $main): array {
            $other = Branch::query()->create(['code'=>'B2','name'=>'Other','is_active'=>true]);
            $owner->forceFill(['branch_access_mode'=>'assigned'])->save();
            $owner->branches()->sync([$main->branch_id]);

            return [app(BranchScopeService::class)->forUser($owner->id), $other->id];
        });
        $date = today()->toDateString();
        $url = '/api/v1/mobile/branches/'.$main->branch_id.'/financial-report?from='.$date.'&to='.$date;
        // Isolate the controller's scope and feature gates from the separate
        // released authority proof tests. This does not simulate native proof.
        $this->mock(MobileAccessService::class, function ($mock) use ($tenant, $owner, $scope): void {
            $mock->shouldReceive('usesReleasedProtocol')->andReturn(true);
            $mock->shouldReceive('mutate')->andReturnUsing(fn ($request, $callback) => $tenant->run(fn () =>
                $callback(new MobileAccessContext($tenant,new LicenseActivation(),$owner->id,['id'=>$owner->id],$scope['permissions']))));
        });
        $this->getJson($url)->assertNotFound();
        config(['pharmacy.branch_management.mobile_offline_grants'=>true,'pharmacy.branch_management.mobile_workspace'=>true]);
        $this->withHeader('X-Darmaltoon-Branch-Scope', $scope['revision'])->getJson($url)
            ->assertOk()->assertJsonPath('data.branch_id', $main->branch_id)
            ->assertJsonPath('data.scope_revision',$scope['revision'])
            ->assertJsonCount(1,'data.rows')->assertHeader('Cache-Control','no-store, private');
        $this->getJson('/api/v1/mobile/branches/'.$other.'/financial-report?from='.$date.'&to='.$date)->assertForbidden();
        $this->withHeader('X-Darmaltoon-Branch-Scope',str_repeat('0',64))->getJson($url)->assertForbidden();
        $this->postJson('/api/v1/mobile/branches/'.$main->branch_id.'/transfers',[
            'action_key'=>'test','source_location_id'=>$main->id,'destination_location_id'=>$main->id,
            'lines'=>[['source_batch_id'=>'batch','quantity'=>'1']],
        ])->assertNotFound();

        [$destination, $batch, $next] = $tenant->run(function () use ($owner, $main, $other): array {
            $destination = Branch::query()->findOrFail($other)->locations()->create(['code'=>'MAIN','name'=>'Other stock','kind'=>'store','is_active'=>true]);
            $owner->branches()->sync([$main->branch_id, $other]);
            $medicine = Medicine::query()->create(['medicine_code'=>'M1','brand_name'=>'Medicine','sale_unit'=>'tablet']);
            $batch = ProductBatch::query()->create(['medicine_id'=>$medicine->id,'branch_id'=>$main->branch_id,'stock_location_id'=>$main->id,
                'batch_number'=>'LOT','batch_key'=>'LOT','status'=>'active','received_quantity'=>10,'available_quantity'=>10,'purchase_cost'=>2,'sale_price'=>5]);

            return [$destination->id,$batch->id,app(BranchScopeService::class)->forUser($owner->id)];
        });
        config(['pharmacy.branch_management.mobile_transfer_commands'=>true]);
        $this->withHeader('X-Darmaltoon-Branch-Scope',$next['revision']);
        $base='/api/v1/mobile/branches/'.$main->branch_id.'/transfers';
        $body=['action_key'=>'mobile-request','source_location_id'=>$main->id,'destination_location_id'=>$destination,
            'lines'=>[['source_batch_id'=>$batch,'quantity'=>'2']]];
        $transfer=$this->postJson($base,$body)->assertOk()->assertJsonPath('data.status','requested')->json('data.id');
        $this->postJson($base,$body)->assertOk()->assertJsonPath('data.id',$transfer);
        $this->postJson($base.'/'.$transfer.'/approve',['action_key'=>'mobile-approve'])->assertOk()->assertJsonPath('data.status','approved');
        $this->postJson($base.'/'.$transfer.'/dispatch',['action_key'=>'mobile-dispatch'])->assertOk()->assertJsonPath('data.status','in_transit');
        $this->postJson($base.'/'.$transfer.'/dispatch',['action_key'=>'mobile-dispatch'])->assertOk()->assertJsonPath('data.status','in_transit');
        $line=$tenant->run(fn()=>\App\Models\BranchStockTransfer::query()->findOrFail($transfer)->lines()->sole()->id);
        $receive=['action_key'=>'mobile-receive','lines'=>[['line_id'=>$line,'quantity'=>'2']]];
        $this->postJson($base.'/'.$transfer.'/receive',$receive)->assertNotFound();
        $target='/api/v1/mobile/branches/'.$other.'/transfers/'.$transfer.'/receive';
        $this->postJson($target,$receive)->assertOk()->assertJsonPath('data.status','received');
        $this->postJson($target,$receive)->assertOk()->assertJsonPath('data.status','received');
        $tenant->run(function () use ($batch, $destination): void {
            $this->assertEquals(8, ProductBatch::query()->findOrFail($batch)->available_quantity);
            $this->assertEquals(2, ProductBatch::query()->where('stock_location_id',$destination)->sum('available_quantity'));
        });
    }
}
