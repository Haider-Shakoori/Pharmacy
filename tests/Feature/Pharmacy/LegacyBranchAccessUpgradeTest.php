<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Branch;
use App\Models\User;
use App\Services\Branches\BranchAccessPolicy;
use App\Services\Inventory\InventoryProvisioner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LegacyBranchAccessUpgradeTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_branch_permissions_survive_candidate_migration(): void
    {
        $tenant = $this->createTenant();
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);

        $tenant->run(function () use ($main): void {
            $other = Branch::query()->create(['code' => 'B2', 'name' => 'Other', 'is_active' => true]);
            $location = $other->locations()->create(['code' => 'MAIN', 'name' => 'Other stock', 'kind' => 'store', 'is_active' => true]);

            // Recreate the relevant shape of the deployed legacy schema.
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('branch_access_mode');
                $table->boolean('branch_access_restricted')->default(false);
            });
            Schema::table('branch_user', fn (Blueprint $table) => $table->dropTimestamps());

            $assigned = User::query()->create(['name' => 'Assigned', 'email' => 'assigned@example.test', 'password' => 'password123', 'is_active' => true]);
            $empty = User::query()->create(['name' => 'Empty', 'email' => 'empty@example.test', 'password' => 'password123', 'is_active' => true]);
            $wide = User::query()->create(['name' => 'Wide', 'email' => 'wide@example.test', 'password' => 'password123', 'is_active' => true]);
            DB::table('users')->whereIn('id', [$assigned->id, $empty->id])->update(['branch_access_restricted' => true]);
            DB::table('branch_user')->insert(['user_id' => $assigned->id, 'branch_id' => $other->id]);

            $migration = require database_path('migrations/tenant/2026_12_06_180000_create_branch_access_assignments.php');
            $migration->up();
            $migration->up();

            $policy = app(BranchAccessPolicy::class);
            $this->assertSame('assigned', $assigned->fresh()->branch_access_mode);
            $this->assertSame([$location->id], $policy->locations($assigned->fresh())->pluck('id')->all());
            $this->assertSame('assigned', $empty->fresh()->branch_access_mode);
            $this->assertSame([], $policy->locations($empty->fresh())->pluck('id')->all());
            $this->assertSame('all', $wide->fresh()->branch_access_mode);
            $this->assertEqualsCanonicalizing([$main->id, $location->id], $policy->locations($wide->fresh())->pluck('id')->all());
            $this->assertSame(1, DB::table('branch_user')->count());
            $this->assertTrue(Schema::hasColumn('branch_user', 'created_at'));
            $this->assertTrue(Schema::hasColumn('branch_user', 'updated_at'));

            // Current assignment writes must work on the upgraded pivot.
            $assigned->branches()->sync([$main->branch_id]);
            $this->assertSame([$main->id], $policy->locations($assigned->fresh())->pluck('id')->all());

            try {
                $migration->down();
                $this->fail('Legacy assignment rollback must be blocked.');
            } catch (\RuntimeException) {
                $this->assertSame(1, DB::table('branch_user')->count());
            }
        });
    }
}
