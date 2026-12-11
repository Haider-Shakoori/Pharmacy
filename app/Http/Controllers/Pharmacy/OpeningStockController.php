<?php

declare(strict_types=1);

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\Medicine;
use App\Models\StockLocation;
use App\Services\Branches\WebBranchContext;
use App\Services\Inventory\OpeningStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OpeningStockController extends Controller
{
    private const HEADERS = ['medicine_code', 'branch_code', 'location_code', 'batch_number', 'expires_at', 'quantity', 'purchase_cost', 'sale_price'];

    private const STOCK_RULES = [
        'batch_number' => ['required', 'string', 'max:120'],
        'expires_at' => ['nullable', 'date_format:Y-m-d'],
        'quantity' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,4'],
        'purchase_cost' => ['required', 'numeric', 'min:0', 'max:999999999', 'decimal:0,4'],
        'sale_price' => ['nullable', 'numeric', 'min:0', 'max:999999999', 'decimal:0,4'],
    ];

    public function store(Request $request, OpeningStockService $service, WebBranchContext $branch): RedirectResponse
    {
        $validated = $request->validate([
            'medicine_id' => ['required', 'ulid'],
            'stock_location_id' => ['required', 'ulid'],
            ...self::STOCK_RULES,
        ]);
        $branch->assertLocation($request, $validated['stock_location_id']);
        $batch = $service->create($validated, (int) $request->user()->id);

        return redirect()->route('pharmacy.inventory.show', $batch)
            ->with('success', 'Opening stock recorded with an audited movement and accounting entry when cost is positive.');
    }

    public function template(): StreamedResponse
    {
        return response()->streamDownload(static function (): void {
            $output = fopen('php://output', 'wb');
            fputcsv($output, self::HEADERS, escape: '');
            fputcsv($output, ['# REQUIRED', 'medicine_code, branch_code, location_code, batch_number, quantity, purchase_cost'], escape: '');
            fputcsv($output, ['# OPTIONAL', 'expires_at, sale_price'], escape: '');
            fclose($output);
        }, 'darmaltoon-opening-stock-template.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function import(Request $request, OpeningStockService $service, WebBranchContext $branch): RedirectResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:5120', 'mimes:csv,txt'],
            'stock_location_id' => ['nullable', 'ulid'],
        ]);
        $selectedLocation = $data['stock_location_id'] ?? null;
        if ($selectedLocation !== null) {
            $branch->assertLocation($request, $selectedLocation);
            StockLocation::query()->where('is_active', true)
                ->whereHas('branch', fn ($query) => $query->where('is_active', true))
                ->findOrFail($selectedLocation);
        }
        $handle = fopen($request->file('file')->getRealPath(), 'rb');
        if (! $handle) {
            throw ValidationException::withMessages(['file' => 'Unable to read the uploaded CSV file.']);
        }

        try {
            $header = fgetcsv($handle, escape: '');
            $header = $header === false ? [] : array_map(static fn ($column) => strtolower(trim((string) $column, " \t\n\r\0\x0B\xEF\xBB\xBF")), $header);
            if ($header !== self::HEADERS) {
                throw ValidationException::withMessages(['file' => 'CSV headers must exactly match the downloadable template.']);
            }
            $imported = DB::transaction(function () use ($handle, $service, $request, $branch, $selectedLocation): int {
                $count = 0;
                $rowNumber = 1;
                while (($values = fgetcsv($handle, escape: '')) !== false) {
                    $rowNumber++;
                    if ((count($values) === 1 && trim((string) $values[0]) === '') || str_starts_with(trim((string) ($values[0] ?? '')), '#')) {
                        continue;
                    }
                    if (++$count > 2000 || count($values) !== count(self::HEADERS)) {
                        throw ValidationException::withMessages(['file' => "CSV row {$rowNumber}: too many rows or incorrect number of columns."]);
                    }
                    $row = array_combine(self::HEADERS, array_map(static fn ($value) => trim((string) $value), $values));
                    foreach (['expires_at', 'sale_price'] as $optional) {
                        $row[$optional] = $row[$optional] === '' ? null : $row[$optional];
                    }
                    $validator = Validator::make($row, [
                        'medicine_code' => ['required', 'string', 'max:120'],
                        'branch_code' => ['required', 'string', 'max:80'],
                        'location_code' => ['required', 'string', 'max:80'],
                        ...self::STOCK_RULES,
                    ]);
                    if ($validator->fails()) {
                        throw ValidationException::withMessages(['file' => "CSV row {$rowNumber}: ".implode(' ', $validator->errors()->all())]);
                    }
                    $validated = $validator->validated();
                    $medicine = Medicine::query()->where('medicine_code', $validated['medicine_code'])->first();
                    $location = StockLocation::query()->where('code', $validated['location_code'])->where('is_active', true)
                        ->whereHas('branch', fn ($query) => $query->where('code', $validated['branch_code'])->where('is_active', true))->first();
                    if (! $medicine || ! $location) {
                        throw ValidationException::withMessages(['file' => "CSV row {$rowNumber}: medicine or location not found."]);
                    }
                    $branch->assertLocation($request, (string) $location->id);
                    if ($selectedLocation !== null && $selectedLocation !== (string) $location->id) {
                        throw ValidationException::withMessages(['file' => __('inventory_import.opening_location_mismatch', ['row' => $rowNumber])]);
                    }
                    try {
                        $service->create([
                            'medicine_id' => $medicine->id,
                            'stock_location_id' => $location->id,
                            ...$validated,
                        ], (int) $request->user()->id);
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages(['file' => "CSV row {$rowNumber}: ".implode(' ', $exception->validator->errors()->all())]);
                    }
                }
                if ($count === 0) {
                    throw ValidationException::withMessages(['file' => 'The CSV contains no stock rows.']);
                }

                return $count;
            });

            return redirect()->route('pharmacy.inventory.index')
                ->with('success', "{$imported} opening-stock batches imported with audited movements and cost-based accounting entries.");
        } finally {
            fclose($handle);
        }
    }
}
