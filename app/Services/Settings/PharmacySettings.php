<?php

namespace App\Services\Settings;

use App\Models\PharmacySetting;
use App\Models\Tenant;
use Closure;

class PharmacySettings
{
    /** @var array<string, PharmacySetting> */
    private array $records = [];

    public const DAILY_CLOSING_DEFAULTS = [
        'business_day_rollover_time' => '00:00',
        'opening_cash_mode' => 'carry_forward',
        'require_counted_cash' => true,
        'variance_note_threshold' => 0,
        'allow_reopen' => true,
        'require_close_before_next_day' => true,
        'block_online_sales_after_close' => true,
        'warn_unsynced_devices_before_close' => true,
    ];

    public const INVENTORY_DEFAULTS = [
        'low_stock_threshold' => 10,
        'near_expiry_days' => 90,
        'block_expired_sales' => true,
        'fefo_enabled' => true,
    ];

    public function record(Tenant $tenant): PharmacySetting
    {
        $tenantId = (string) $tenant->getTenantKey();

        if (isset($this->records[$tenantId])) {
            return $this->records[$tenantId];
        }

        return $this->records[$tenantId] = $this->inside(
            $tenant,
            function () use ($tenant): PharmacySetting {
                $business = $tenant->business;

                return PharmacySetting::query()->firstOrCreate(
                    ['id' => 1],
                    [
                        'display_name' => $business?->pharmacy_name,
                        'timezone' => $business?->default_timezone ?? 'Asia/Kabul',
                        'locale' => $business?->default_locale ?? 'en',
                        'currency' => $business?->billing_currency ?? 'AFN',
                        'daily_closing' => self::DAILY_CLOSING_DEFAULTS,
                        'inventory_policy' => self::INVENTORY_DEFAULTS,
                        'sales_policy' => self::SALES_DEFAULTS,
                    ],
                );
            },
        );
    }

    public function profile(Tenant $tenant): array
    {
        $record = $this->record($tenant);

        return [
            'name' => $record->display_name ?? $tenant->name,
            'phone' => $record->phone,
            'address' => $record->address,
            'receipt_footer' => $record->receipt_footer,
            'timezone' => $record->timezone,
            'locale' => $record->locale,
            'currency' => $record->currency,
        ];
    }

    public function dailyClosing(Tenant $tenant): array
    {
        $settings = array_replace(
            self::DAILY_CLOSING_DEFAULTS,
            $this->record($tenant)->daily_closing ?? [],
        );
        $settings['variance_note_threshold'] = (float) $settings['variance_note_threshold'];

        return $settings;
    }

    public function inventory(Tenant $tenant): array
    {
        $settings = array_replace(
            self::INVENTORY_DEFAULTS,
            $this->record($tenant)->inventory_policy ?? [],
        );

        $settings['low_stock_threshold'] = (int) $settings['low_stock_threshold'];
        $settings['near_expiry_days'] = (int) $settings['near_expiry_days'];
        $settings['block_expired_sales'] = (bool) $settings['block_expired_sales'];
        $settings['fefo_enabled'] = (bool) $settings['fefo_enabled'];

        return $settings;
    }

    public const SALES_DEFAULTS = [
        'allow_credit_sales' => true,
    ];

    public function sales(Tenant $tenant): array
    {
        $settings = array_replace(self::SALES_DEFAULTS, $this->record($tenant)->sales_policy ?? []);
        $settings['allow_credit_sales'] = (bool) $settings['allow_credit_sales'];

        return $settings;
    }

    public function timezone(Tenant $tenant): string
    {
        return $this->record($tenant)->timezone;
    }

    public function locale(Tenant $tenant): string
    {
        return $this->record($tenant)->locale;
    }

    public function persist(
        Tenant $tenant,
        array $profile,
        array $dailyClosing,
        ?array $inventory = null,
        ?array $sales = null,
    ): void {
        $this->inside($tenant, function () use ($tenant, $profile, $dailyClosing, $inventory, $sales): void {
            $record = $this->record($tenant);
            $business = $tenant->business;
            if ($business === null) {
                throw new \RuntimeException('The pharmacy business profile is missing.');
            }

            // Central business profile is canonical for licensing and desktop clients.
            $business->forceFill([
                'pharmacy_name' => $profile['name'],
                'default_timezone' => $profile['timezone'],
                'default_locale' => $profile['locale'],
            ])->save();

            $record->fill([
                'display_name' => $profile['name'],
                'phone' => $profile['phone'],
                'address' => $profile['address'],
                'receipt_footer' => $profile['receipt_footer'],
                'timezone' => $profile['timezone'],
                'locale' => $profile['locale'],
                'daily_closing' => array_replace(self::DAILY_CLOSING_DEFAULTS, $dailyClosing),
                'inventory_policy' => array_replace(
                    self::INVENTORY_DEFAULTS,
                    $inventory ?? $record->inventory_policy ?? [],
                ),
                'sales_policy' => array_replace(
                    self::SALES_DEFAULTS,
                    $sales ?? $record->sales_policy ?? [],
                ),
            ])->save();
        });
    }

    private function inside(Tenant $tenant, Closure $callback): mixed
    {
        if (tenancy()->initialized && (string) tenant('id') === (string) $tenant->getTenantKey()) {
            return $callback();
        }

        return $tenant->run($callback);
    }
}
