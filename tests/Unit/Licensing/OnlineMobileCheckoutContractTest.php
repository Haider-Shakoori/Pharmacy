<?php

namespace Tests\Unit\Licensing;

use App\Services\Mobile\OnlineMobileCheckout;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class OnlineMobileCheckoutContractTest extends TestCase
{
    private function intent(): array
    {
        return [
            'branch_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
            'stock_location_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAW',
            'idempotency_key' => 'f8cd9217-04b7-456b-a5f4-999ceee169c0',
            'expected_checkout_total' => '100.0000',
            'lines' => [['medicine_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAX', 'quantity' => '2']],
            'payments' => [['method' => 'cash', 'amount' => '100.0000']],
        ];
    }

    public function test_online_checkout_intent_is_bound_to_actor_and_exact_payload(): void
    {
        $input = OnlineMobileCheckout::validated($this->intent());
        $fingerprint = OnlineMobileCheckout::fingerprint($input, 'tenant', 1, 'activation');
        self::assertSame($fingerprint, OnlineMobileCheckout::fingerprint(array_reverse($input, true), 'tenant', 1, 'activation'));
        self::assertNotSame($fingerprint, OnlineMobileCheckout::fingerprint($input, 'other-tenant', 1, 'activation'));
        self::assertNotSame($fingerprint, OnlineMobileCheckout::fingerprint($input, 'tenant', 2, 'activation'));
        self::assertNotSame($fingerprint, OnlineMobileCheckout::fingerprint($input, 'tenant', 1, 'other-activation'));
        $input['lines'][0]['quantity'] = '3';
        self::assertNotSame($fingerprint, OnlineMobileCheckout::fingerprint($input, 'tenant', 1, 'activation'));
    }

    public function test_offline_business_date_and_price_override_are_not_accepted(): void
    {
        foreach ([
            [...$this->intent(), 'business_date' => '2026-01-01'],
            [...$this->intent(), '_authenticated_sync' => true],
            [...$this->intent(), 'lines' => [['medicine_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAX', 'quantity' => '2', 'unit_price' => '1']]],
        ] as $input) {
            try {
                OnlineMobileCheckout::validated($input);
                self::fail('Unsafe online checkout input was accepted.');
            } catch (ValidationException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_online_routes_are_disabled_without_rollout_approval(): void
    {
        config(['license_released_mobile.online_only_enabled' => false]);
        $this->getJson('/api/v2/mobile/online/access/branch-scope')->assertNotFound();
        $query = '?branch_id=01ARZ3NDEKTSV4RRFFQ69G5FAV&stock_location_id=01ARZ3NDEKTSV4RRFFQ69G5FAW';
        foreach (['stock', 'finance', 'transfers'] as $kind) {
            $this->getJson('/api/v2/mobile/online/workspace/'.$kind.$query)->assertNotFound();
        }
        $this->postJson('/api/v2/mobile/online/pos/cancel', array_intersect_key($this->intent(), array_flip(['branch_id', 'stock_location_id', 'idempotency_key'])))->assertNotFound();
        config(['license_released_mobile.online_checkout_enabled' => false]);
        $this->postJson('/api/v2/mobile/online/pos/checkout', $this->intent())->assertNotFound();
    }
}
