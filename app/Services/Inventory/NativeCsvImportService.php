<?php

namespace App\Services\Inventory;

use App\Models\Medicine;
use App\Models\StockLocation;
use App\Services\Branches\BranchScopeService;
use App\Services\Sync\SyncAccessContext;
use App\Support\Exports\SpreadsheetSafeCsv;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final readonly class NativeCsvImportService
{
    public function __construct(
        private BranchScopeService $scopes,
        private ImportMedicineCatalog $medicines,
        private ImportInventoryStock $inventory,
    ) {}

    public function template(SyncAccessContext $context, string $revision, string $kind, ?string $locationId): array
    {
        return $this->inTenant($context, function () use ($context, $revision, $kind, $locationId): array {
            $location = $this->authorize($context, $revision, $kind, $locationId);
            $file = tmpfile();
            if ($file === false) {
                throw ValidationException::withMessages(['csv' => 'Unable to create CSV template.']);
            }
            try {
                fwrite($file, "\xEF\xBB\xBF");
                if ($kind === 'medicines') {
                    fputcsv($file, ['medicine_code', 'brand_name', 'generic_name', 'strength', 'barcode', 'sale_unit'], ',', '"', '');
                } else {
                    $token = $this->inventory->token($location);
                    fputcsv($file, ImportInventoryStock::HEADERS, ',', '"', '');
                    $count = 0;
                    foreach (Medicine::query()->where('is_active', true)->orderBy('id')->cursor() as $medicine) {
                        if (++$count > 20000) {
                            throw ValidationException::withMessages(['csv' => 'Catalog exceeds native template limit. Use the web application.']);
                        }
                        fputcsv($file, SpreadsheetSafeCsv::row([
                            $medicine->id, $medicine->medicine_code, $medicine->brand_name,
                            $medicine->strength, '', '', '', '', '', $token,
                        ]), ',', '"', '');
                        if (ftell($file) > 5 * 1024 * 1024) {
                            throw ValidationException::withMessages(['csv' => 'Template exceeds native size limit. Use the web application.']);
                        }
                    }
                }
                rewind($file);

                return ['kind' => $kind, 'location_id' => $locationId, 'scope_revision' => $revision, 'csv' => stream_get_contents($file)];
            } finally {
                fclose($file);
            }
        });
    }

    public function import(SyncAccessContext $context, string $revision, array $payload): array
    {
        $data = Validator::make($payload, [
            'idempotency_key' => ['required', 'uuid'],
            'kind' => ['required', Rule::in(['medicines', 'inventory'])],
            'location_id' => ['nullable', 'ulid'],
            'csv' => ['required', 'string', 'max:262144'],
        ])->validate();
        if (strlen($data['csv']) > 262144 || ! mb_check_encoding($data['csv'], 'UTF-8')) {
            throw ValidationException::withMessages(['csv' => 'Use UTF-8 CSV no larger than 256 KB per import.']);
        }

        return $this->inTenant($context, function () use ($context, $revision, $data): array {
            $location = $this->authorize($context, $revision, $data['kind'], $data['location_id'] ?? null);
            $key = $data['idempotency_key'];
            $hash = hash('sha256', json_encode([$context->userId, $data['kind'], $location?->id, $data['csv']], JSON_THROW_ON_ERROR));
            $table = DB::connection('tenant')->table('native_csv_import_receipts');
            $receipt = $table->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($receipt !== null) {
                abort_unless((int) $receipt->actor_id === $context->userId && hash_equals($receipt->payload_hash, $hash), 409);

                return json_decode($receipt->result, true, flags: JSON_THROW_ON_ERROR);
            }
            // Reserve inside the same transaction as every imported row.
            $table->insert([
                'idempotency_key' => $key, 'actor_id' => $context->userId,
                'location_id' => $location?->id, 'kind' => $data['kind'], 'payload_hash' => $hash,
                'result' => '{}', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $file = tmpfile();
            if ($file === false) {
                throw ValidationException::withMessages(['csv' => 'Unable to read CSV.']);
            }
            try {
                fwrite($file, $data['csv']);
                fflush($file);
                $path = stream_get_meta_data($file)['uri'];
                $result = $data['kind'] === 'medicines'
                    ? $this->medicines->import($path)
                    : $this->inventory->import($path, $location, $context->userId);
                $result = ['idempotency_key' => $key, ...$result];
                DB::connection('tenant')->table('native_csv_import_receipts')->where('idempotency_key', $key)
                    ->update(['result' => json_encode($result, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

                return $result;
            } finally {
                fclose($file);
            }
        });
    }

    private function authorize(SyncAccessContext $context, string $revision, string $kind, ?string $locationId): ?StockLocation
    {
        abort_unless(config('pharmacy.native_csv_import_v1') === true && Schema::connection('tenant')->hasTable('native_csv_import_receipts'), 409);
        $scope = $this->scopes->forUser($context->userId);
        abort_unless(hash_equals($scope['revision'], $revision), 409);
        $permissions = $kind === 'medicines' ? ['medicines.manage'] : ['inventory.manage', 'inventory.adjust', 'accounting.manage'];
        abort_unless(array_diff($permissions, $scope['permissions']) === [] && array_diff($permissions, $context->permissions) === [], 403);
        if ($kind === 'medicines') {
            abort_unless($locationId === null && $scope['mode'] === 'all', 403);

            return null;
        }
        abort_unless($kind === 'inventory' && is_string($locationId) && in_array($locationId, $scope['location_ids'], true), 403);
        $location = StockLocation::query()->where('is_active', true)->lockForUpdate()->findOrFail($locationId);
        abort_unless(in_array($location->branch_id, $scope['branch_ids'], true), 403);

        return $location;
    }

    private function inTenant(SyncAccessContext $context, callable $operation): mixed
    {
        $run = fn () => DB::connection('tenant')->transaction($operation, 3);
        if (tenancy()->initialized && (string) tenant('id') === (string) $context->tenant->id) {
            return $run();
        }

        return $context->tenant->run($run);
    }
}
