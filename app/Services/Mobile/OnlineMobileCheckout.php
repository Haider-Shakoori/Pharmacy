<?php

namespace App\Services\Mobile;

use App\Models\Sale;
use App\Models\User;
use App\Services\Branches\BranchScopeService;
use App\Services\Branches\ConnectedWindowsPosCatalog;
use App\Services\Sales\PosSaleService;
use Brick\Math\BigDecimal;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;

/** Server-confirmed checkout; no offline posting, replay queue or sync fallback. */
final readonly class OnlineMobileCheckout
{
    private const PREFIX = 'online_mobile_checkout_v1:';

    public function __construct(
        private BranchScopeService $scopes,
        private PosSaleService $sales,
        private ConnectedWindowsPosCatalog $catalog,
    ) {}

    public static function validated(array $input): array
    {
        return Validator::make(['checkout' => $input], [
            'checkout' => ['required', 'array:branch_id,stock_location_id,idempotency_key,customer_id,expected_checkout_total,lines,payments,prescription_reference,prescriber_name,prescription_date,prescription_reviewed'],
            'checkout.branch_id' => ['required', 'ulid'],
            'checkout.stock_location_id' => ['required', 'ulid'],
            'checkout.idempotency_key' => ['required', 'uuid'],
            'checkout.customer_id' => ['nullable', 'ulid'],
            'checkout.expected_checkout_total' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
            'checkout.lines' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'checkout.lines.*' => ['required', 'array:medicine_id,quantity'],
            'checkout.lines.*.medicine_id' => ['required', 'ulid', 'distinct:strict'],
            'checkout.lines.*.quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:99999999'],
            'checkout.payments' => ['required', 'array', 'list', 'min:1', 'max:2'],
            'checkout.payments.*' => ['required', 'array:method,amount'],
            'checkout.payments.*.method' => ['required', 'distinct:strict', Rule::in(['cash', 'credit'])],
            'checkout.payments.*.amount' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999999999'],
            'checkout.prescription_reference' => ['nullable', 'string', 'max:160'],
            'checkout.prescriber_name' => ['nullable', 'string', 'max:160'],
            'checkout.prescription_date' => ['nullable', 'date_format:Y-m-d'],
            'checkout.prescription_reviewed' => ['sometimes', 'boolean'],
        ])->validate()['checkout'];
    }

    private function checkScope(MobileAccessContext $context, string $branch, string $location, string $revision): void
    {
        if (DB::connection('tenant')->transactionLevel() !== 1) {
            throw new LogicException('Online checkout requires the current authorized tenant transaction.');
        }
        $scope = $this->scopes->forUser($context->userId);
        if (! hash_equals($scope['revision'], $revision)) {
            throw new HttpResponseException(response()->json(['code' => 'branch_scope_changed'], 409));
        }
        abort_unless(in_array('pos.sell', $scope['permissions'], true)
            && in_array($branch, $scope['branch_ids'], true)
            && collect($scope['locations'])->contains(fn ($item) => $item['id'] === $location && $item['branch_id'] === $branch), 403);
    }

    public static function fingerprint(array $input, string $tenantId, int $userId, string $activationId): string
    {
        // Normalize object key ordering, but preserve the exact line/payment
        // sequence and values. A changed intent must use a new transaction.
        $canonical = static function (array $value) use (&$canonical): array {
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            return array_map(static fn ($item) => is_array($item) ? $canonical($item) : $item, $value);
        };

        return hash('sha256', json_encode($canonical([
            'domain' => self::PREFIX,
            'tenant' => $tenantId,
            'user' => $userId,
            'activation' => $activationId,
            'checkout' => $input,
        ]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function submit(MobileAccessContext $context, string $revision, array $input): array
    {
        $input = self::validated($input);
        $branch = $input['branch_id'];
        $location = $input['stock_location_id'];
        $key = self::PREFIX.strtolower($input['idempotency_key']);
        $this->checkScope($context, $branch, $location, $revision);
        $audit = self::PREFIX.self::fingerprint($input, (string) $context->tenant->id, $context->userId, (string) $context->activation->id);
        $total = BigDecimal::of((string) $input['expected_checkout_total']);
        $paid = BigDecimal::zero();
        $credit = BigDecimal::zero();
        foreach ($input['payments'] as $payment) {
            $amount = BigDecimal::of((string) $payment['amount']);
            $paid = $paid->plus($amount);
            if ($payment['method'] === 'credit') {
                $credit = $credit->plus($amount);
            }
        }
        if (! $paid->isEqualTo($total) || (! $credit->isZero() && empty($input['customer_id']))) {
            throw ValidationException::withMessages(['payments' => 'Exact cash and credit amounts and a customer for credit are required.']);
        }

        $user = User::query()->where('is_active', true)->lockForUpdate()->findOrFail($context->userId);
        $intent = $this->lockIntent($context, $branch, $location, $input['idempotency_key'], substr($audit, strlen(self::PREFIX)));
        if ($intent->state === 'cancelled') {
            throw new HttpResponseException(response()->json(['code' => 'checkout_cancelled'], 409));
        }
        $existing = Sale::query()->where('idempotency_key', $key)->lockForUpdate()->first();
        if (($intent->state === 'accepted' && $existing === null)
            || ($existing !== null && ! hash_equals($audit, (string) $existing->notes))) {
            $this->conflict();
        }
        $sale = $this->sales->checkout($user, [
            'stock_location_id' => $location,
            'customer_id' => $input['customer_id'] ?? null,
            'idempotency_key' => $key,
            'notes' => $audit,
            '_strict_branch_scope' => true,
            '_connected_checkout' => true,
            '_expected_credit' => (string) $credit,
            'expected_checkout_total' => (string) $total,
            'lines' => $input['lines'],
            'payments' => $input['payments'],
            'prescription_reference' => $input['prescription_reference'] ?? null,
            'prescriber_name' => $input['prescriber_name'] ?? null,
            'prescription_date' => $input['prescription_date'] ?? null,
            'prescription_reviewed' => (bool) ($input['prescription_reviewed'] ?? false),
        ], requireWebPrescriptionReview: true);
        // Also verify the result after the locked core checkout, including a
        // concurrent replay. A mismatch aborts the outer transaction.
        if (! hash_equals($audit, (string) $sale->notes)) {
            $this->conflict();
        }

        DB::connection('tenant')->table('online_mobile_checkout_intents')->where('idempotency_key', strtolower($input['idempotency_key']))
            ->update(['state' => 'accepted', 'updated_at' => now()]);

        return [
            'status' => 'accepted',
            'idempotency_key' => $input['idempotency_key'],
            'receipt' => $this->catalog->receipt($context, $branch, $location, $revision, (string) $sale->id, $key),
        ];
    }

    /** Look up a previously accepted checkout, never infer a missing sale failed. */
    public function recover(MobileAccessContext $context, string $revision, string $branch, string $location, string $clientKey): array
    {
        $this->checkScope($context, $branch, $location, $revision);
        $key = self::PREFIX.strtolower($clientKey);
        $intent = DB::connection('tenant')->table('online_mobile_checkout_intents')->where('idempotency_key', strtolower($clientKey))->first();
        if ($intent !== null) {
            $this->assertIntentOwner($intent, $context, $branch, $location);
            if ($intent->state === 'cancelled') {
                return $this->cancelled($context, $branch, $location, $revision, $clientKey);
            }
        }
        $sale = Sale::query()->where('idempotency_key', $key)
            ->where('stock_location_id', $location)->where('created_by', $context->userId)
            ->where('status', 'completed')->where('currency', 'AFN')->first();
        if ($sale === null || $intent === null || $intent->state !== 'accepted'
            || ! hash_equals(self::PREFIX.$intent->fingerprint, (string) $sale->notes)) {
            return ['status' => 'unconfirmed', 'idempotency_key' => $clientKey];
        }

        return [
            'status' => 'accepted',
            'idempotency_key' => $clientKey,
            'receipt' => $this->catalog->receipt($context, $branch, $location, $revision, (string) $sale->id, $key),
        ];
    }

    /**
     * Cancel only after obtaining the same durable lock as submit. A delayed
     * original request can never post after this transaction commits.
     */
    public function cancel(MobileAccessContext $context, string $revision, string $branch, string $location, string $clientKey): array
    {
        $this->checkScope($context, $branch, $location, $revision);
        User::query()->where('is_active', true)->lockForUpdate()->findOrFail($context->userId);
        $intent = $this->lockIntent($context, $branch, $location, $clientKey, null);
        $sale = Sale::query()->where('idempotency_key', self::PREFIX.strtolower($clientKey))->lockForUpdate()->first();
        if ($sale !== null || $intent->state === 'accepted') {
            if ($sale === null || $intent->state !== 'accepted' || ! hash_equals(self::PREFIX.$intent->fingerprint, (string) $sale->notes)) {
                $this->conflict();
            }

            return $this->recover($context, $revision, $branch, $location, $clientKey);
        }
        DB::connection('tenant')->table('online_mobile_checkout_intents')->where('idempotency_key', strtolower($clientKey))
            ->update(['state' => 'cancelled', 'updated_at' => now()]);

        return $this->cancelled($context, $branch, $location, $revision, $clientKey);
    }

    private function lockIntent(MobileAccessContext $context, string $branch, string $location, string $key, ?string $fingerprint): object
    {
        $key = strtolower($key);
        $table = DB::connection('tenant')->table('online_mobile_checkout_intents');
        $table->insertOrIgnore([
            'idempotency_key' => $key,
            'user_id' => $context->userId,
            'activation_id' => (string) $context->activation->id,
            'branch_id' => $branch,
            'stock_location_id' => $location,
            'fingerprint' => $fingerprint,
            'state' => $fingerprint === null ? 'cancelled' : 'submitting',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $intent = $table->where('idempotency_key', $key)->lockForUpdate()->first();
        if ($intent === null) {
            $this->conflict();
        }
        $this->assertIntentOwner($intent, $context, $branch, $location);
        if ($intent->state !== 'cancelled' && $fingerprint !== null
            && ! hash_equals((string) $intent->fingerprint, $fingerprint)) {
            $this->conflict();
        }

        return $intent;
    }

    private function assertIntentOwner(object $intent, MobileAccessContext $context, string $branch, string $location): void
    {
        if ((int) $intent->user_id !== $context->userId
            || $intent->activation_id !== (string) $context->activation->id
            || $intent->branch_id !== $branch || $intent->stock_location_id !== $location
            || ! in_array($intent->state, ['submitting', 'accepted', 'cancelled'], true)) {
            $this->conflict();
        }
    }

    private function cancelled(MobileAccessContext $context, string $branch, string $location, string $revision, string $key): array
    {
        return [
            'status' => 'cancelled',
            'idempotency_key' => $key,
            'tenant_id' => (string) $context->tenant->id,
            'user_id' => (string) $context->userId,
            'activation_id' => (string) $context->activation->id,
            'branch_id' => $branch,
            'stock_location_id' => $location,
            'scope_revision' => $revision,
        ];
    }

    private function conflict(): never
    {
        throw new HttpResponseException(response()->json([
            'code' => 'checkout_intent_conflict',
            'message' => 'This checkout key belongs to a different original transaction. Review the receipt before proceeding.',
        ], 409));
    }
}
