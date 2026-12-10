<?php

namespace Tests\Feature\Pharmacy;

use Tests\TestCase;

class ReleaseRolloutDefaultsTest extends TestCase
{
    public function test_unaccepted_release_channels_and_native_mutations_are_disabled_by_default(): void
    {
        foreach (['license_channel_access', 'license_released_mobile', 'license_standalone_activation'] as $file) {
            $defaults = require config_path($file.'.php');

            foreach ($defaults as $gate => $value) {
                $this->assertFalse($value, $file.'.'.$gate.' must require explicit rollout approval.');
            }
        }

        $defaults = require config_path('pharmacy.php');

        foreach ([
            'native_walk_in_adjustment_v1',
            'native_purchase_return_v1',
            'native_purchase_correction_v1',
            'native_desktop_purchase_commands',
            'native_csv_import_v1',
        ] as $gate) {
            $this->assertFalse($defaults[$gate], 'pharmacy.'.$gate.' must require explicit rollout approval.');
        }

        foreach ($defaults['branch_management'] as $gate => $value) {
            $this->assertFalse($value, 'pharmacy.branch_management.'.$gate.' must require explicit rollout approval.');
        }
    }
}
