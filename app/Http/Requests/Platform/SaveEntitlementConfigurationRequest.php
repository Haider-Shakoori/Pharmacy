<?php

namespace App\Http\Requests\Platform;

use App\Enums\SubscriptionEdition;
use App\Support\EntitlementAdminAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveEntitlementConfigurationRequest extends FormRequest
{
    public const LIMITS = [
        'max_active_users', 'max_branches', 'max_windows_devices', 'max_lan_terminals',
        'max_android_devices', 'max_ios_devices', 'offline_verification_seconds',
    ];

    public const CHANNELS = ['web', 'desktop', 'mobile', 'desktop_cloud_sync'];

    public const REASONS = ['initial_configuration', 'contract_change', 'correction'];

    public function authorize(): bool
    {
        $scope = $this->route('plan') !== null ? 'plans' : 'customers';

        abort_unless(config('entitlement_admin.enabled') === true, 404);

        return EntitlementAdminAccess::allows($this->user('platform'), $scope);
    }

    public function rules(): array
    {
        $rules = [
            'edition' => ['required', Rule::enum(SubscriptionEdition::class)],
            'revision' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'reason' => ['required', Rule::in(self::REASONS)],
            'confirmed' => ['required', 'accepted'],
            'features' => ['nullable', 'string', 'max:2048'],
        ];
        foreach (self::CHANNELS as $channel) {
            $rules[$channel] = ['required', 'boolean'];
        }
        foreach (self::LIMITS as $limit) {
            $min = $limit === 'max_active_users' ? 1 : 0;
            $max = $limit === 'offline_verification_seconds' ? 604800 : 2147483647;
            $rules[$limit] = ['required', 'integer', "min:{$min}", "max:{$max}"];
        }

        return $rules;
    }

    public function contract(): array
    {
        $data = $this->validated();
        $contract = ['edition' => $data['edition']];
        foreach (self::CHANNELS as $channel) {
            $contract[$channel] = $this->boolean($channel);
        }
        foreach (self::LIMITS as $limit) {
            $contract[$limit] = (int) $data[$limit];
        }
        $contract['features'] = preg_split('/[\s,]+/', $data['features'] ?? '', -1, PREG_SPLIT_NO_EMPTY);

        return $contract;
    }
}
