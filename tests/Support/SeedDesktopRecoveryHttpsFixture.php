<?php

namespace Tests\Support;

use App\Support\Licensing\DesktopRecoveryStaging;
use Illuminate\Contracts\Console\Kernel;
use RuntimeException;

require __DIR__.'/../../vendor/autoload.php';

final class SeedDesktopRecoveryHttpsFixture
{
    use DesktopRecoveryFixture;

    public function run(): void
    {
        $root = dirname(__DIR__, 2);
        $expected = $root.'/storage/app/private/desktop-recovery-staging.sqlite';
        if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('RUNNER_ENVIRONMENT') !== 'github-hosted'
            || getenv('DARMALTOON_DISPOSABLE_REHEARSAL') !== '1' || getenv('APP_ENV') !== 'staging'
            || getenv('CENTRAL_DB_CONNECTION') !== 'sqlite' || getenv('CENTRAL_DB_DATABASE') !== $expected
            || file_exists($expected) || is_link($expected)) {
            throw new RuntimeException('Refusing to write outside a new GitHub-hosted fixture.');
        }
        $file = fopen($expected, 'x');
        if ($file === false) {
            throw new RuntimeException('Could not create the disposable fixture.');
        }
        fclose($file);
        chmod($expected, 0600);

        $app = require $root.'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        if (! $app->environment('staging') || $app['config']->get('database.connections.central.driver') !== 'sqlite'
            || $app['config']->get('database.connections.central.database') !== $expected
            || ! empty($app['config']->get('database.connections.central.url'))) {
            throw new RuntimeException('The booted app does not use the isolated fixture.');
        }

        $keys = sodium_crypto_sign_keypair();
        $secret = base64_encode(sodium_crypto_sign_secretkey($keys));
        $public = base64_encode(sodium_crypto_sign_publickey($keys));
        config([
            'pharmacy.license.signing_private_key' => $secret,
            'pharmacy.license.signing_public_key' => $public,
        ]);
        $this->initialize($app['db']);
        $now = now()->toImmutable();
        [$old, $denial, $replacement, $device, $digest] = $this->candidate($app['db'], $now);

        // Private process pipe to the runner harness. Do not print in Actions or upload.
        echo json_encode([
            'admin_id' => self::ADMIN,
            'tenant_id' => self::TENANT,
            'activation_id' => self::ACTIVATION,
            'host' => DesktopRecoveryStaging::HOST,
            'email' => 'recovery-admin@example.test',
            'password' => self::PASSWORD,
            'private_key' => $secret,
            'public_key' => $public,
            'first_verified_at' => $now->getTimestamp() - 60,
            'command' => [
                'old_lease' => $old, 'denial' => $denial, 'replacement' => $replacement,
                'device' => $device, 'review_digest' => $digest,
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private static function assertNotNull(mixed $claims): void
    {
        if ($claims === null) {
            throw new RuntimeException('The disposable denial was not recorded.');
        }
    }
}

(new SeedDesktopRecoveryHttpsFixture)->run();
