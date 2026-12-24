<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\StoreMedicineRequest;
use App\Http\Requests\Pharmacy\UpdateMedicineRequest;
use App\Models\Manufacturer;
use App\Models\Medicine;
use App\Models\MedicineCategory;
use App\Models\StockLocation;
use App\Services\Branches\WebBranchContext;
use App\Services\Inventory\ImportMedicineCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MedicineController extends Controller
{
    public function index(Request $request, WebBranchContext $branch): View
    {
        $search = trim((string) $request->query('search'));
        $category = (string) $request->query('category');
        $status = (string) $request->query('status');

        $medicines = Medicine::query()
            ->with(['category:id,name', 'manufacturer:id,name'])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('brand_name', 'like', "%{$search}%")
                        ->orWhere('generic_name', 'like', "%{$search}%")
                        ->orWhere('medicine_code', 'like', "%{$search}%")
                        ->orWhere('barcode', 'like', "%{$search}%")
                        ->orWhere('strength', 'like', "%{$search}%");
                });
            })
            ->when($category !== '', fn ($query) => $query->where('medicine_category_id', $category))
            ->when($status === 'active', fn ($query) => $query->where('is_active', true))
            ->when($status === 'inactive', fn ($query) => $query->where('is_active', false))
            ->orderBy('brand_name')
            ->paginate(config('pharmacy.performance.default_page_size'))
            ->withQueryString();

        $canImportStock = $this->canImportStock($request);

        return view('pharmacy.medicines.index', [
            'canImportStock' => $canImportStock,
            'importLocations' => $canImportStock ? $branch->locations($request)->with('branch')->orderByDesc('is_default')->orderBy('name')->get() : collect(),
            'medicines' => $medicines,
            'categories' => MedicineCategory::query()->orderBy('name')->get(['id', 'name']),
            'search' => $search,
            'category' => $category,
            'status' => $status,
        ]);
    }

    public function template(): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ImportMedicineCatalog::TEMPLATE_HEADERS, ',', '"', '');
            fclose($output);
        }, 'medicine-import-template.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function import(Request $request, ImportMedicineCatalog $importer, WebBranchContext $branch): RedirectResponse
    {
        $data = $request->validate([
            'csv' => ['required', 'file', 'max:5120', 'extensions:csv'],
            'stock_location_id' => ['nullable', 'ulid'],
            'confirm_add_stock' => ['sometimes', 'accepted'],
        ]);
        $location = null;
        if ($request->boolean('confirm_add_stock')) {
            abort_unless($this->canImportStock($request), 403);
            $request->validate(['stock_location_id' => ['required', 'ulid']]);
            $branch->assertLocation($request, $data['stock_location_id']);
            abort_unless($branch->locations($request)->whereKey($data['stock_location_id'])->exists(), 403);
            $location = StockLocation::query()->where('is_active', true)->findOrFail($data['stock_location_id']);
        }
        $result = $importer->import($request->file('csv')->getRealPath(), $location, $location ? (int) $request->user()->id : null);

        return back()->with('success', __(isset($result['stock_created']) ? 'catalog_import.stock_success' : 'catalog_import.success', $result));
    }

    private function canImportStock(Request $request): bool
    {
        return $request->user()->hasPermission('inventory.adjust') && $request->user()->hasPermission('accounting.manage');
    }

    public function create(): View
    {
        return view('pharmacy.medicines.create', $this->referenceData());
    }

    public function store(StoreMedicineRequest $request): RedirectResponse
    {
        $medicine = Medicine::query()->create($request->validated());

        return redirect()
            ->route('pharmacy.medicines.edit', $medicine)
            ->with('success', 'Medicine created.');
    }

    public function edit(Medicine $medicine): View
    {
        return view('pharmacy.medicines.edit', [
            'medicine' => $medicine,
            ...$this->referenceData(),
        ]);
    }

    public function update(UpdateMedicineRequest $request, Medicine $medicine): RedirectResponse
    {
        $medicine->update($request->validated());

        return back()->with('success', 'Medicine updated.');
    }

    private function referenceData(): array
    {
        return [
            'categories' => MedicineCategory::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']),
            'manufacturers' => Manufacturer::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']),
        ];
    }
}
