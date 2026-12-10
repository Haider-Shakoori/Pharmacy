<?php

namespace Tests\Feature\Pharmacy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FirstPasswordCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_password_change_required_before_web_operations(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant();
        $user = $tenant->run(function (): User {
            $user = User::query()->create([
                'name' => 'Example Owner',
                'email' => 'owner@example.test',
                'password' => 'TemporaryPassword123!',
                'is_active' => true,
            ]);
            $user->forceFill(['must_change_password' => true])->save();

            return $user;
        });

        $this->onTenantDomain($tenant)->actingAs($user, 'web');
        $this->get('/')->assertRedirect('/password/change');
        $this->get('/password/change')->assertOk();
        $this->put('/password/change', [
            'current_password' => 'incorrect-password',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertRedirect()->assertSessionHasErrors('current_password');
        $this->put('/password/change', [
            'current_password' => 'TemporaryPassword123!',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $tenant->run(function () use ($user): void {
            $updated = User::query()->findOrFail($user->id);
            $this->assertFalse($updated->must_change_password);
            $this->assertTrue(Hash::check('NewPassword123!', $updated->password));
        });
    }
}
