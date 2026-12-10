<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\Medicine;
use App\Services\Branches\WebBranchContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use Illuminate\Validation\ValidationException;

class LabelPrintingController extends Controller
{
    private const FIELDS = ['pharmacy_name', 'brand_name', 'generic_name', 'strength', 'medicine_code', 'sale_price', 'barcode'];

    private function designsDirectory(): string
    {
        return base_path('storage/app/private/label-designs/'.hash('sha256', (string) tenant()->getTenantKey()));
    }

    private function designs(): array
    {
        $result = [];
        $presets = [
            'standard_compact' => ['Thermal standard (60 x 40 mm)', 60, 40, 10, 43, 64],
            'barcode_price' => ['Thermal compact receipt (70 x 35 mm)', 70, 35, 12, 40, 62],
            'detailed_medicine' => ['Thermal strong boxed (80 x 50 mm)', 80, 50, 16, 43, 65],
            'text_only' => ['Thermal ultra-minimal (60 x 30 mm)', 60, 30, 14, 52, 68],
        ];
        foreach ($presets as $id => [$name, $w, $h, $brand, $details, $barcode]) {
            $fields = [
                ['key' => 'pharmacy_name', 'label' => 'Pharmacy name', 'x' => 6, 'y' => 3, 'w' => 88, 'font' => 10],
                ['key' => 'brand_name', 'label' => 'Medicine name', 'x' => 6, 'y' => $brand, 'w' => 88, 'font' => 15],
                ['key' => 'strength', 'label' => 'Strength', 'x' => 6, 'y' => $details, 'w' => 50, 'font' => 10],
                ['key' => 'sale_price', 'label' => 'Sale price', 'x' => 58, 'y' => $details, 'w' => 36, 'font' => 10],
                ['key' => 'barcode', 'label' => 'Barcode', 'x' => 6, 'y' => $barcode, 'w' => 88, 'font' => 9],
            ];
            $result[$id] = ['name' => $name, 'layout' => [
                'size' => compact('w', 'h'),
                'visible' => array_fill_keys(array_column($fields, 'key'), true),
                'fields' => $fields,
            ]];
        }

        foreach (glob($this->designsDirectory().'/*.json') ?: [] as $file) {
            $id = basename($file, '.json');
            if (! preg_match('/^[a-f0-9]{24}$/', $id) || is_link($file) || filesize($file) > 32000) {
                continue;
            }
            $design = json_decode(file_get_contents($file), true);
            if (! is_array($design) || ! is_string($design['name'] ?? null) || ! is_array($design['layout'] ?? null)) {
                continue;
            }
            try {
                $result[$id] = ['name' => $design['name'], 'layout' => $this->validateLayout($design['layout'])];
            } catch (ValidationException) {
                // Leave invalid historical files untouched.
            }
        }

        return $result;
    }

    private function validateLayout(array $layout): array
    {
        $validated = Validator::make($layout, [
            'size' => ['required', 'array:w,h'],
            'size.w' => ['required', 'numeric', 'between:20,500'],
            'size.h' => ['required', 'numeric', 'between:15,500'],
            'visible' => ['required', 'array:'.implode(',', self::FIELDS)],
            'visible.*' => ['boolean'],
            'fields' => ['required', 'array', 'min:1', 'max:7'],
            'fields.*' => ['required', 'array:key,label,x,y,w,font'],
            'fields.*.key' => ['required', 'distinct', 'in:'.implode(',', self::FIELDS)],
            'fields.*.label' => ['required', 'string', 'max:100'],
            'fields.*.x' => ['required', 'numeric', 'between:0,100'],
            'fields.*.y' => ['required', 'numeric', 'between:0,100'],
            'fields.*.w' => ['required', 'numeric', 'between:5,100'],
            'fields.*.font' => ['required', 'numeric', 'between:6,48'],
        ])->validate();

        return $validated;
    }

    public function save(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'layout' => ['required', 'json', 'max:16000'],
            'design_id' => ['nullable', 'string', 'regex:/^[a-f0-9]{24}$/'],
        ]);
        $layout = json_decode($data['layout'], true);
        if (! is_array($layout)) {
            throw ValidationException::withMessages(['layout' => 'Invalid label layout.']);
        }
        $layout = $this->validateLayout($layout);
        $dir = $this->designsDirectory();
        File::ensureDirectoryExists($dir, 0700);
        $id = $data['design_id'] ?? bin2hex(random_bytes(12));
        if (! empty($data['design_id'])) {
            abort_unless(is_file($dir.'/'.$id.'.json') && ! is_link($dir.'/'.$id.'.json'), 404);
        }
        $tmp = tempnam($dir, 'draft');
        if ($tmp === false) {
            throw new \RuntimeException('Unable to create a label design.');
        }
        try {
            $encoded = json_encode(['name' => $data['name'], 'layout' => $layout], JSON_THROW_ON_ERROR);
            if (file_put_contents($tmp, $encoded, LOCK_EX) === false || ! rename($tmp, $dir.'/'.$id.'.json')) {
                throw new \RuntimeException('Unable to save the label design.');
            }
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }

        return redirect()->route('pharmacy.labels.index', ['design' => $id]);
    }

    private function listing(Request $request, string $view): View
    {
        $search = trim((string) $request->query('search', ''));
        $medicines = Medicine::query()->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('brand_name', 'like', "%{$search}%")->orWhere('medicine_code', 'like', "%{$search}%")))
            ->orderBy('brand_name')->limit(500)->get();

        return view($view, ['medicines' => $medicines, 'search' => $search, 'designs' => $this->designs()]);
    }

    public function index(Request $request): View
    {
        return $this->listing($request, 'pharmacy.labels.index');
    }

    public function designer(Request $request): View
    {
        return $this->listing($request, 'pharmacy.labels.designer');
    }

    public function print(Request $request, WebBranchContext $branch): View
    {
        $data = $request->validate(['ids' => ['required', 'string', 'max:14000'], 'design' => ['required', 'string', 'max:80']]);
        $ids = collect(explode(',', $data['ids']))->filter()->unique()->values();
        Validator::make(['ids' => $ids->all()], ['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['ulid']])->validate();
        $medicines = Medicine::query()->with(['batches' => fn ($q) => $q
            ->when($branch->scoped($request), fn ($q) => $q->whereIn('stock_location_id', $branch->locations($request)->select('id')))
            ->where('available_quantity', '>', 0)->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhereDate('expires_at', '>=', today()))
            ->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END')->orderBy('expires_at')->orderBy('id')])
            ->whereIn('id', $ids)->orderBy('brand_name')->get();
        abort_unless($medicines->count() === $ids->count(), 404);
        $variant = $data['design'];
        $layout = $this->designs()[$variant]['layout'] ?? null;
        abort_unless($layout, 422, 'Select a design.');

        return view('pharmacy.labels.print', compact('medicines', 'layout', 'variant'));
    }
}
