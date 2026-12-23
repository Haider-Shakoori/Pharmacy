<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\StockLocation;
use App\Services\Inventory\ImportInventoryStock;
use Illuminate\Http\UploadedFile;
use App\Services\Access\RbacProvisioner;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Subscriptions\TrialProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

class HsPharmaAcceptanceRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_user_can_render_create_form_save_medicine_and_render_edit_form(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@medicine-render.test', 'password123');
        $this->onTenantDomain($tenant)->actingAs($owner, 'web');

        $this->get('/medicines/create')->assertOk()
            ->assertSee('name="brand_name"', false)
            ->assertDontSee('name="medicine_code"', false)
            ->assertSee(__('catalog_import.auto_code'))
            ->assertSee('Create medicine');

        $this->post('/medicines', [
            'brand_name' => 'QA medicine fixture',
            'purchase_unit' => 'pack',
            'sale_unit' => 'unit',
            'units_per_purchase_unit' => 1,
            'reorder_level' => 0,
            'prescription_required' => false,
            'batch_tracking_required' => true,
            'expiry_tracking_required' => true,
            'is_active' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $medicine = app(TenantContext::class)->run($tenant, fn () => Medicine::query()->where('brand_name', 'QA medicine fixture')->sole());
        $this->assertStringStartsWith('MED-', $medicine->medicine_code);
        $this->get('/medicines/'.$medicine->id.'/edit')->assertOk()
            ->assertSee('QA medicine fixture')
            ->assertSee($medicine->medicine_code)
            ->assertDontSee('name="medicine_code"', false)
            ->assertSee('Save medicine')
            ->assertSee('name="_method" value="PUT"', false);
    }

    public function test_authorized_user_can_persist_medicine_edit_and_cannot_duplicate_another_medicine(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@medicine-update.test', 'password123');

        [$medicine, $other] = app(TenantContext::class)->run($tenant, fn () => [
            Medicine::query()->create(['medicine_code' => 'QA-EDIT-01', 'barcode' => 'QA-BAR-01', 'brand_name' => 'Before edit']),
            Medicine::query()->create(['medicine_code' => 'QA-EDIT-02', 'barcode' => 'QA-BAR-02', 'brand_name' => 'Other medicine']),
        ]);

        $this->onTenantDomain($tenant)->actingAs($owner, 'web');
        $url = '/medicines/'.$medicine->id;
        $payload = [
            'medicine_code' => $medicine->medicine_code,
            'barcode' => $medicine->barcode,
            'brand_name' => 'After edit',
            'purchase_unit' => 'pack',
            'sale_unit' => 'unit',
            'units_per_purchase_unit' => 2,
            'reorder_level' => 3,
            'prescription_required' => false,
            'batch_tracking_required' => true,
            'expiry_tracking_required' => true,
            'is_active' => true,
            'notes' => 'QA updated notes',
        ];

        $this->from($url.'/edit')->put($url, $payload)
            ->assertRedirect()->assertSessionHasNoErrors();
        app(TenantContext::class)->run($tenant, function () use ($medicine): void {
            $updated = Medicine::query()->findOrFail($medicine->id);
            $this->assertSame('After edit', $updated->brand_name);
            $this->assertSame('QA updated notes', $updated->notes);
            $this->assertSame('2.0000', $updated->units_per_purchase_unit);
            $this->assertSame('3.0000', $updated->reorder_level);
            $this->assertSame('QA-EDIT-01', $updated->medicine_code);
            $this->assertSame('QA-BAR-01', $updated->barcode);
        });

        $this->from($url.'/edit')->put($url, array_replace($payload, [
            'medicine_code' => 'UNAUTHORIZED-NEW-CODE',
        ]))->assertRedirect()->assertSessionHasErrors('medicine_code');

        $this->from($url.'/edit')->put($url, array_replace($payload, [
            'medicine_code' => $other->medicine_code,
            'barcode' => $other->barcode,
            'brand_name' => 'Must not persist',
        ]))->assertRedirect()->assertSessionHasErrors(['medicine_code', 'barcode']);

        app(TenantContext::class)->run($tenant, function () use ($medicine, $other): void {
            $this->assertSame('After edit', Medicine::query()->findOrFail($medicine->id)->brand_name);
            $this->assertSame('Other medicine', Medicine::query()->findOrFail($other->id)->brand_name);
            $this->assertSame(2, Medicine::query()->count());
        });
    }

    public function test_combined_import_accepts_minimal_template_and_rejects_duplicate_through_web(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@combined-csv.test', 'password123');
        $this->onTenantDomain($tenant)->actingAs($owner, 'web');
        $download = $this->get('/medicines/import-template')->assertOk()->assertDownload('medicine-import-template.csv');
        $header = trim(preg_replace('/^\xEF\xBB\xBF/', '', $download->streamedContent()));
        $this->assertSame('brand_name,strength,quantity,purchase_cost,sale_price,expires_at,batch_number', $header);
        $csv = $header."\nQA Combined Web,10 mg,4,2,3,2035-12-31,QA-WEB-LOT\n";
        $upload = fn () => UploadedFile::fake()->createWithContent('combined.csv', $csv);
        $this->from('/medicines')->post('/medicines/import', ['csv' => $upload()])
            ->assertRedirect()->assertSessionHasErrors('csv');
        app(TenantContext::class)->run($tenant, fn () => $this->assertSame(0, Medicine::query()->count()));
        $payload = fn () => [
            'csv' => $upload(),
            'stock_location_id' => $location->id,
            'confirm_add_stock' => '1',
        ];
        $this->from('/medicines')->post('/medicines/import', $payload())->assertRedirect()->assertSessionHasNoErrors();
        $this->from('/medicines')->post('/medicines/import', $payload())->assertRedirect()->assertSessionHasErrors('csv');
        app(TenantContext::class)->run($tenant, function () use ($location): void {
            $batch = ProductBatch::query()->sole();
            $this->assertSame($location->id, $batch->stock_location_id);
            $this->assertSame('4.0000', $batch->available_quantity);
            $this->assertSame(1, Medicine::query()->count());
            $this->assertSame(1, \App\Models\StockMovement::query()->count());
            $this->assertSame(1, \App\Models\JournalEntry::query()->where('source_event', 'opening_stock')->count());
        });
    }

    public function test_pharmacy_theme_and_module_styles_are_loaded_without_reference_dashboard(): void
    {
        $this->withoutVite();
        config(['pharmacy.reference_dashboard_enabled' => false]);
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@theme-render.test', 'password123');

        $this->onTenantDomain($tenant)->get('/login')->assertOk()
            ->assertDontSee('pharmacy-shell-theme.css');
        $this->onTenantDomain($tenant)->actingAs($owner, 'web');

        foreach (['/', '/medicines', '/medicines/create', '/purchase-orders', '/inventory', '/accounting', '/settings'] as $route) {
            $this->get($route)->assertOk()
                ->assertSee('pharmacy-shell-theme.css?v=20261211-reconcile', false)
                ->assertSee('dt-tenant-workspace')
                ->assertSee('darmaltoon.layout')
                ->assertSee('value="classic"', false)
                ->assertSee('value="glassy"', false);
        }

        $this->get('/inventory')->assertOk()
            ->assertSee('ref-inventory-page')
            ->assertSee('pharmacy-inventory-desktop.css?v=20261211-reconcile', false)
            ->assertDontSee('pharmacy-pos-desktop.css');
        $this->get('/pos')->assertOk()
            ->assertSee('pharmacy-pos-desktop.css?v=20261211-reconcile', false)
            ->assertSee('pharmacy-shell-theme.css?v=20261211-reconcile', false)
            ->assertDontSee('pharmacy-inventory-desktop.css');

        $css = file_get_contents(public_path('css/pharmacy-shell-theme.css'));
        $this->assertStringContainsString('html[data-layout-theme="glassy"] body.dt-tenant-workspace', $css);
        $this->assertStringContainsString('html[data-layout-theme="classic"] body.dt-tenant-workspace', $css);
        $this->assertStringContainsString('dashboard-desktop-wallpaper.webp', $css);
        $this->assertStringContainsString('dashboard-sidebar-glass.webp', $css);
        $this->assertStringContainsString('.phx-side-icon svg', $css);
    }

    public function test_original_dashboard_artwork_and_license_progress_render_with_default_configuration(): void
    {
        $this->withoutVite();
        config(['pharmacy.reference_dashboard_enabled' => false]);
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@dashboard-art.test', 'password123');
        $response = $this->onTenantDomain($tenant)->actingAs($owner, 'web')->get('/')->assertOk();
        $response->assertSee('data-dashboard-version="restored-production-design"', false)
            ->assertDontSee('data-dashboard-version="screenshot-20261023-v2"', false)
            ->assertDontSee('function phxDashboard(series)', false)
            ->assertSee('pharmacy-kpi-vivid.css', false)
            ->assertSee('ref-dashboard-page')
            ->assertSee('phx-progress')
            ->assertSee('phx-topbar-inner')
            ->assertSee('phx-theme-controls');
        $this->assertSame(5, substr_count($response->getContent(), 'class="phx-kpi-art"'));
        $this->assertFalse(config('pharmacy.reference_dashboard_enabled'));
    }

    public function test_stock_import_uses_explicit_selected_location_and_rejects_wrong_location_replay(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@csv-destination.test', 'password123');
        [$second, $medicine] = app(TenantContext::class)->run($tenant, function () use ($main): array {
            $second = StockLocation::query()->create([
                'branch_id' => $main->branch_id,
                'code' => 'QA-CSV',
                'name' => 'QA CSV destination',
                'kind' => 'store',
                'is_active' => true,
            ]);
            $medicine = Medicine::query()->create([
                'medicine_code' => 'QA-CSV-MED',
                'brand_name' => 'QA CSV medicine',
                'expiry_tracking_required' => false,
            ]);

            return [$second, $medicine];
        });
        $this->onTenantDomain($tenant)->actingAs($owner, 'web');
        $html = $this->get('/inventory?location='.$second->id)->assertOk()->getContent();
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new \DOMXPath($document);
        $field = $xpath->query('//form[@id="stock-csv-upload"]//select[@name="stock_location_id"][@required]/option[@selected]');
        $this->assertSame(1, $field->length);
        $this->assertSame($second->id, $field->item(0)->getAttribute('value'));
        $this->assertSame(0, $xpath->query('//form[@id="stock-csv-upload"]//input[@name="stock_location_id"]')->length);
        // Exercise the real rendered native download form, independently of upload validation.
        $downloadForm = $xpath->query('//form[@id="stock-csv-template"][@method="GET"]');
        $this->assertSame(1, $downloadForm->length);
        $downloadAction = $downloadForm->item(0)->getAttribute('action');
        $this->assertSame('/inventory/import-template', parse_url($downloadAction, PHP_URL_PATH));
        $this->assertSame(1, $xpath->query('//form[@id="stock-csv-template"]//select[@name="stock_location_id"][@required]')->length);
        $this->assertSame($second->id, $xpath->query('//form[@id="stock-csv-template"]//option[@selected]')->item(0)->getAttribute('value'));
        $this->assertSame(1, $xpath->query('//form[@id="stock-csv-template"]//button[@type="submit"]')->length);
        $this->assertSame(0, $xpath->query('//form[@id="stock-csv-template"]//input | //form[@id="stock-csv-template"]//*[@onclick] | //form[@id="stock-csv-upload"]//*[@onclick]')->length);
        $this->assertSame(1, $xpath->query('//form[@id="stock-csv-upload"]//input[@type="file"][@required]')->length);

        $downloadedTokens = [];
        foreach ([$main, $second] as $destination) {
            $response = $this->get($downloadAction.'?'.http_build_query(['stock_location_id' => $destination->id]))
                ->assertOk()->assertDownload('inventory-stock-template.csv');
            $csvLines = preg_split('/\r?\n/', trim($response->streamedContent()));
            $header = str_getcsv(preg_replace('/^\xEF\xBB\xBF/', '', $csvLines[0]), ',', '"', '');
            $this->assertSame(ImportInventoryStock::HEADERS, $header);
            $medicineRow = collect(array_slice($csvLines, 1))->map(fn (string $line) => str_getcsv($line, ',', '"', ''))->first(fn (array $row) => $row[0] === $medicine->id);
            $this->assertNotNull($medicineRow);
            $this->assertSame($medicine->id, $medicineRow[0]);
            $downloadToken = $medicineRow[count($header) - 1];
            $claims = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($downloadToken), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame((string) $tenant->id, $claims['tenant']);
            $this->assertSame($destination->id, $claims['location']);
            $downloadedTokens[$destination->id] = $downloadToken;
        }
        // Use the downloaded token, not a synthetic service token, for import/replay tests.
        $token = $downloadedTokens[$second->id];
        $opening = $xpath->query('//form[@id="opening-stock-csv-upload"]//select[@name="stock_location_id"][@required]/option[@selected]');
        $this->assertSame(1, $opening->length);
        $this->assertSame($second->id, $opening->item(0)->getAttribute('value'));
        $branchCode = app(TenantContext::class)->run($tenant, fn () => $main->branch->code);
        $legacyCsv = "medicine_code,branch_code,location_code,batch_number,expires_at,quantity,purchase_cost,sale_price\n"
            .implode(',', [$medicine->medicine_code, $branchCode, $main->code, 'QA-OPENING-LOT', '', '1', '0', '2'])."\n";
        $this->from('/inventory')->post('/inventory/opening-stock/import', [
            'stock_location_id' => $second->id,
            'file' => UploadedFile::fake()->createWithContent('opening.csv', $legacyCsv),
        ])->assertRedirect()->assertSessionHasErrors('file');
        app(TenantContext::class)->run($tenant, fn () => $this->assertSame(0, ProductBatch::query()->where('medicine_id', $medicine->id)->count()));

        $csv = implode(',', ImportInventoryStock::HEADERS)."\n".implode(',', [
            $medicine->id, $medicine->medicine_code, $medicine->brand_name, '',
            'QA-CSV-LOT', '0', '2', '', '3', $token,
        ])."\n";
        $payload = fn ($location) => [
            'stock_location_id' => $location,
            'confirm_add_stock' => '1',
            'csv' => UploadedFile::fake()->createWithContent('stock.csv', $csv),
        ];
        $this->from('/inventory')->post('/inventory/import', $payload($main->id))
            ->assertRedirect()->assertSessionHasErrors('csv');
        app(TenantContext::class)->run($tenant, fn () => $this->assertSame(0, ProductBatch::query()->where('medicine_id', $medicine->id)->count()));
        $this->from('/inventory')->post('/inventory/import', $payload($second->id))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->from('/inventory')->post('/inventory/import', $payload($second->id))
            ->assertRedirect()->assertSessionHasNoErrors();
        app(TenantContext::class)->run($tenant, function () use ($second, $medicine): void {
            $batch = ProductBatch::query()->where('medicine_id', $medicine->id)->sole();
            $this->assertSame($second->id, $batch->stock_location_id);
            $this->assertSame('3.0000', $batch->available_quantity);
        });
    }

    public function test_sidebar_navigation_labels_render_in_each_supported_locale(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant();
        app(TrialProvisioner::class)->provision($tenant);
        app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@nav-render.test', 'password123');
        $this->onTenantDomain($tenant)->actingAs($owner, 'web');

        $keys = ['pos_invoices', 'purchasing', 'supplier_list', 'daily_closing', 'roles_permissions'];
        foreach (['en', 'fa', 'ps'] as $locale) {
            $response = $this->withSession(['locale' => $locale])->get('/')->assertOk();
            foreach ($keys as $key) {
                $fullKey = 'pharmacy.nav.'.$key;
                $this->assertTrue(Lang::hasForLocale($fullKey, $locale), $locale.': '.$fullKey);
                $response->assertSee(Lang::get($fullKey, [], $locale))
                    ->assertDontSee($fullKey);
            }
        }
    }
}
