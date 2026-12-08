<?php

namespace Tests\Feature\Licensing;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

final class VerifyReleaseArtifactTest extends TestCase
{
    public function test_offline_release_gate_verifies_exact_signed_artifact_and_rejects_rollback_and_tampering(): void
    {
        if (! function_exists('sodium_crypto_sign_keypair')) {
            self::markTestSkipped('Sodium is required.');
        }
        $directory = sys_get_temp_dir().'/release-fixture-'.Str::uuid();
        mkdir($directory, 0700);
        $file = 'darmaltoon-2.0.5.exe';
        $artifact = $directory.'/'.$file;
        $manifest = $directory.'/manifest.json';
        $signature = $directory.'/manifest.sig';
        $keypair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($keypair);
        $secret = sodium_crypto_sign_secretkey($keypair);
        try {
            $licenseKey = random_bytes(32);
            config([
                'release_integrity.public_key' => base64_encode($public),
                'pharmacy.license.signing_public_key' => base64_encode($licenseKey),
                'release_integrity.revoked_key_fingerprints' => '',
            ]);
            file_put_contents($artifact, 'demo');
            $json = json_encode([
                'schema_version' => 1, 'product' => 'darmaltoon', 'platform' => 'windows',
                'channel' => 'stable', 'version' => '2.0.5', 'file_name' => $file,
                'byte_size' => 4, 'sha256' => hash('sha256', 'demo'),
                'download_url' => 'https://downloads.darmaltoon.com/releases/windows/stable/'.$file,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $prepare = [
                'artifact' => $artifact, 'output' => $manifest,
                '--platform' => 'windows', '--channel' => 'stable', '--release-version' => '2.0.5',
                '--minimum-version' => '2.0.4',
            ];
            $output = new BufferedOutput;
            self::assertSame(0, Artisan::call('release:prepare', $prepare, $output));
            self::assertFileExists($manifest);
            self::assertStringContainsString('Unsigned canonical manifest prepared.', $output->fetch());
            self::assertSame($json, file_get_contents($manifest));
            self::assertSame(1, Artisan::call('release:prepare', $prepare), Artisan::output());
            file_put_contents($signature, sodium_crypto_sign_detached("darmaltoon:release-manifest:v1\0".$json, $secret));
            $args = [
                'manifest' => $manifest, 'signature' => $signature, 'artifact' => $artifact,
                '--platform' => 'windows', '--channel' => 'stable', '--release-version' => '2.0.5',
                '--minimum-version' => '2.0.4',
            ];
            $output = new BufferedOutput;
            self::assertSame(0, Artisan::call('release:verify', $args, $output));
            self::assertStringContainsString('Release manifest and local artifact verified:', $output->fetch());
            $output = new BufferedOutput;
            self::assertSame(1, Artisan::call('release:verify', array_replace($args, ['--minimum-version' => '2.0.6']), $output));
            self::assertStringContainsString('Release rollback is not permitted.', $output->fetch());
            self::assertSame(1, Artisan::call('release:verify', [...$args, '--known-version' => '2.0.5', '--known-digest' => str_repeat('0', 64)]), Artisan::output());
            self::assertSame(1, Artisan::call('release:verify', array_replace($args, ['--channel' => 'beta'])), Artisan::output());
            file_put_contents($artifact, 'evil');
            self::assertSame(1, Artisan::call('release:verify', $args), Artisan::output());
            file_put_contents($artifact, 'demo');
            file_put_contents($manifest, $json.' ');
            self::assertSame(1, Artisan::call('release:verify', $args), Artisan::output());
            file_put_contents($manifest, $json);
            // A revoked key remains rejected even if its old signature is valid.
            config(['release_integrity.revoked_key_fingerprints' => hash('sha256', $public)]);
            self::assertSame(1, Artisan::call('release:verify', $args), Artisan::output());
            config(['release_integrity.revoked_key_fingerprints' => 'malformed']);
            self::assertSame(1, Artisan::call('release:verify', $args), Artisan::output());
            config(['release_integrity.revoked_key_fingerprints' => hash('sha256', $public)]);
            $next = sodium_crypto_sign_keypair();
            $nextSecret = sodium_crypto_sign_secretkey($next);
            try {
                config(['release_integrity.public_key' => base64_encode(sodium_crypto_sign_publickey($next))]);
                self::assertSame(1, Artisan::call('release:verify', $args), Artisan::output());
                file_put_contents($signature, sodium_crypto_sign_detached("darmaltoon:release-manifest:v1\0".$json, $nextSecret));
                self::assertSame(0, Artisan::call('release:verify', $args), Artisan::output());
                config(['pharmacy.license.signing_public_key' => config('release_integrity.public_key')]);
                self::assertSame(1, Artisan::call('release:verify', $args), Artisan::output());
            } finally {
                sodium_memzero($nextSecret);
                sodium_memzero($next);
            }
            config(['release_integrity.public_key' => null]);
            self::assertSame(1, Artisan::call('release:verify', $args), Artisan::output());
        } finally {
            sodium_memzero($secret);
            sodium_memzero($keypair);
            File::deleteDirectory($directory);
        }
    }
}
