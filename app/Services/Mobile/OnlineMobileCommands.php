<?php

namespace App\Services\Mobile;

use App\Services\Branches\BranchScopeService;
use App\Services\Branches\MobileBranchCommandService;
use App\Services\Sync\SyncAccessContext;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use LogicException;

/**
 * Live-only command adapter. The existing command receipt is committed in
 * the same tenant transaction as its stock/accounting effects. No replay
 * queue, offline grant or desktop rollout flag is used.
 */
final readonly class OnlineMobileCommands
{
    public function __construct(
        private BranchScopeService $scopes,
        private MobileBranchCommandService $commands,
    ) {}

    public static function validated(array $input): array
    {
        $data = Validator::make(['command' => $input], [
            'command' => ['required', 'array:idempotency_key,branch_id,stock_location_id,event_type,details'],
            'command.idempotency_key' => ['required', 'uuid'],
            'command.branch_id' => ['required', 'ulid'],
            'command.stock_location_id' => ['required', 'ulid'],
            'command.event_type' => ['required', Rule::in(array_keys(OnlineMobileCommandPolicy::TYPES))],
            'command.details' => ['required', 'array'],
        ])->validate()['command'];

        // Do not allow offline identity, internal flags or arbitrary payloads.
        // The existing branch command validates the detailed business values.
        $fields = match ($data['event_type']) {
            'connected.purchase.receive.v1' => 'supplier_id,business_date,due_date,expected_total,expected_date,notes,supplier_invoice_number,lines',
            'mobile.branch.inventory.adjust' => 'batch_id,expected_quantity,quantity_delta,reason_code,reason,business_date',
            'mobile.branch.sale.return' => 'sale_id,business_date,reason,lines,expected_due,expected_return_total,refunds',
            'connected.branch.transfer.request.v1' => 'destination_location_id,notes,lines',
            'connected.branch.transfer.transition.v1' => 'transfer_id,operation,lines',
            'connected.expense.post.v1' => 'expense_account_id,payment_account_id,business_date,currency,amount,payee,reference,notes',
            'connected.expense.reverse.v1' => 'expense_id,business_date,expected_amount,reason',
            'mobile.branch.closing.transition' => 'closing_id,operation,reason,business_date,expected_status',
        };
        $rules = ['details' => ['required', 'array:'.$fields]];
        $lineFields = match ($data['event_type']) {
            'connected.purchase.receive.v1' => 'medicine_id,ordered_quantity,unit_cost,discount_amount,landed_cost_allocated,batch_number,manufactured_at,expires_at,sale_price',
            'mobile.branch.sale.return' => 'sale_line_id,quantity',
            'connected.branch.transfer.request.v1' => 'source_batch_id,quantity',
            'connected.branch.transfer.transition.v1' => 'line_id,quantity',
            default => null,
        };
        if ($lineFields !== null) {
            $rules['details.lines'] = ['sometimes', 'array', 'list', 'max:100'];
            $rules['details.lines.*'] = ['required', 'array:'.$lineFields];
        }
        if ($data['event_type'] === 'mobile.branch.sale.return') {
            $rules['details.refunds'] = ['required', 'array', 'list', 'max:4'];
            $rules['details.refunds.*'] = ['required', 'array:method,amount,reference'];
        }
        Validator::make(['details' => $data['details']], $rules)->validate();

        return $data;
    }

    public function submit(MobileAccessContext $context, string $revision, array $input): array
    {
        [$scope, $event] = $this->authorizedEvent($context, $revision, $input);
        abort_unless(OnlineMobileCommandPolicy::enabled($event['event_type']), 404);
        $fresh = new SyncAccessContext($context->tenant, $context->activation, $context->userId, $context->user, $scope['permissions']);
        $result = $this->commands->execute($fresh, $scope, $event, onlineMobile: true);
        if (($result['status'] ?? null) !== 'accepted') {
            throw new HttpResponseException(response()->json([
                'code' => $result['code'] ?? 'online_command_unconfirmed',
                'message' => 'The operation was not confirmed. Retain the original request.',
            ], 409));
        }

        return $this->recover($context, $revision, $input);
    }

    public function recover(MobileAccessContext $context, string $revision, array $input): array
    {
        [$scope, $event] = $this->authorizedEvent($context, $revision, $input);
        $receipt = DB::connection('tenant')->table('mobile_branch_command_receipts')
            ->where('idempotency_key', $event['idempotency_key'])->first();
        if ($receipt !== null) {
            $expected = hash('sha256', json_encode(self::canonical($event['payload']), JSON_THROW_ON_ERROR));
            abort_unless((int) $receipt->actor_id === $context->userId
                && $receipt->stock_location_id === $event['payload']['stock_location_id']
                && $receipt->event_type === $event['event_type']
                && hash_equals($receipt->payload_hash, $expected), 409);
        }

        return [
            'status' => $receipt?->server_id !== null ? 'accepted' : 'unconfirmed',
            'server_id' => $receipt?->server_id,
            'idempotency_key' => $event['idempotency_key'],
            'event_type' => $event['event_type'],
            'tenant_id' => (string) $context->tenant->id,
            'user_id' => (string) $context->userId,
            'activation_id' => (string) $context->activation->id,
            'branch_id' => $event['payload']['branch_id'],
            'stock_location_id' => $event['payload']['stock_location_id'],
            'scope_revision' => $scope['revision'],
        ];
    }

    private function authorizedEvent(MobileAccessContext $context, string $revision, array $input): array
    {
        if (DB::connection('tenant')->transactionLevel() !== 1) {
            throw new LogicException('A current authorized tenant transaction is required.');
        }
        $data = self::validated($input);
        $scope = $this->scopes->forUser($context->userId);
        abort_unless(hash_equals($scope['revision'], $revision)
            && collect($scope['locations'])->contains(fn ($location) => $location['id'] === $data['stock_location_id'] && $location['branch_id'] === $data['branch_id']), 409);
        $required = match ($data['event_type']) {
            'connected.purchase.receive.v1' => ['purchases.manage', 'purchases.approve', 'inventory.manage', 'accounting.manage'],
            'mobile.branch.inventory.adjust' => ['inventory.adjust'],
            'mobile.branch.sale.return' => ['returns.manage'],
            'connected.branch.transfer.request.v1' => ['transfers.request'],
            'connected.branch.transfer.transition.v1' => match ($data['details']['operation'] ?? null) {
                'approve', 'cancel' => ['transfers.approve'],
                'dispatch' => ['transfers.dispatch'],
                'receive' => ['transfers.receive'],
                default => null,
            },
            'connected.expense.post.v1', 'connected.expense.reverse.v1' => ['accounting.manage'],
            'mobile.branch.closing.transition' => ['daily_closing.approve'],
        };
        abort_unless($required !== null && array_diff($required, $scope['permissions']) === [], 403);

        return [$scope, [
            'idempotency_key' => $data['idempotency_key'],
            'event_type' => $data['event_type'],
            'payload' => [
                ...$data['details'],
                'idempotency_key' => $data['idempotency_key'],
                'actor_id' => (string) $context->userId,
                'branch_id' => $data['branch_id'],
                'stock_location_id' => $data['stock_location_id'],
                'scope_revision' => $revision,
                'online_mobile_activation' => (string) $context->activation->id,
            ],
        ]];
    }

    private static function canonical(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data, SORT_STRING);
        }
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::canonical($value);
            }
        }

        return $data;
    }
}
