<?php

namespace Tests\Unit\Licensing;

use App\Services\Mobile\OnlineMobileCommandPolicy;
use App\Services\Mobile\OnlineMobileCommands;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class OnlineMobileCommandContractTest extends TestCase
{
    private function intent(): array
    {
        return [
            'idempotency_key' => 'f8cd9217-04b7-456b-a5f4-999ceee169c0',
            'branch_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
            'stock_location_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAW',
            'event_type' => 'mobile.branch.inventory.adjust',
            'details' => [
                'batch_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAX',
                'expected_quantity' => '10',
                'quantity_delta' => '-1',
                'reason_code' => 'count_correction',
                'reason' => 'Count review',
                'business_date' => '2026-12-10',
            ],
        ];
    }

    public function test_online_commands_are_independently_gated_and_reject_legacy_sync(): void
    {
        config(['license_standalone_activation.connected_windows_adjustment_write_enabled' => true]);
        foreach (array_keys(OnlineMobileCommandPolicy::TYPES) as $type) {
            self::assertFalse(OnlineMobileCommandPolicy::enabled($type));
        }
        config([
            'license_released_mobile.online_only_enabled' => true,
            'license_released_mobile.online_commands_enabled' => true,
            'license_released_mobile.online_command_groups.inventory' => true,
        ]);
        self::assertTrue(OnlineMobileCommandPolicy::enabled('mobile.branch.inventory.adjust'));
        self::assertFalse(OnlineMobileCommandPolicy::enabled('connected.purchase.receive.v1'));
        self::assertFalse(OnlineMobileCommandPolicy::enabled('inventory.adjusted'));
        self::assertFalse(OnlineMobileCommandPolicy::enabled('sale.completed'));
    }

    public function test_command_envelope_does_not_allow_caller_owned_identity_or_offline_fields(): void
    {
        self::assertSame($this->intent(), OnlineMobileCommands::validated($this->intent()));
        foreach ([
            [...$this->intent(), 'event_type' => 'sale.completed'],
            [...$this->intent(), 'actor_id' => '1'],
            [...$this->intent(), 'details' => [...$this->intent()['details'], 'online_mobile_activation' => 'other']],
            [...$this->intent(), 'details' => [...$this->intent()['details'], '_authenticated_sync' => true]],
            [...$this->intent(), 'details' => [...$this->intent()['details'], 'stock_location_id' => 'other']],
        ] as $invalid) {
            try {
                OnlineMobileCommands::validated($invalid);
                self::fail('Unsafe online command was accepted.');
            } catch (ValidationException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_write_and_receipt_routes_are_disabled_without_authorization(): void
    {
        config([
            'license_released_mobile.online_only_enabled' => false,
            'license_released_mobile.online_commands_enabled' => false,
        ]);
        $this->postJson('/api/v2/mobile/online/commands/submit', $this->intent())->assertNotFound();
        $this->postJson('/api/v2/mobile/online/commands/receipt', $this->intent())->assertNotFound();
    }
}
