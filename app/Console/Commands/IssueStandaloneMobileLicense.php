<?php

namespace App\Console\Commands;

use App\Services\Mobile\StandaloneLicenseIssuer;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IssueStandaloneMobileLicense extends Command
{
    protected $signature = 'pharmacy:issue-mobile-standalone {device : Installation UUID displayed on mobile} {--platform=android : android or ios}';

    protected $description = 'Issue a device-bound signed offline mobile license after authenticating the pharmacy owner';

    public function handle(StandaloneLicenseIssuer $issuer): int
    {
        $device = (string) $this->argument('device');
        $platform = (string) $this->option('platform');
        if (! Str::isUuid($device) || ! in_array($platform, ['android', 'ios'], true)) {
            $this->error('A valid installation UUID and Android/iOS platform are required.');

            return self::FAILURE;
        }
        $license = (string) $this->secret('Pharmacy license key');
        $email = (string) $this->ask('Pharmacy owner email');
        $password = (string) $this->secret('Pharmacy owner password');
        try {
            $token = $issuer->issue($license, $device, $email, $password, $platform);
            $this->line($token);

            return self::SUCCESS;
        } catch (ValidationException $e) {
            $this->error((string) collect($e->errors())->flatten()->first());

            return self::FAILURE;
        }
    }
}
