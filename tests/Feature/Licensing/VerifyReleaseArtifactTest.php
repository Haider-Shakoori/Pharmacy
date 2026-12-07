<?php

namespace Tests\Feature\Licensing;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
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
            config(['release_integrity.public_key' => base64_encode($public)]);
            file_put_contents($artifact, 'demo');
            $json = json_encode([
                'schema_version' => 1, 'product' => 'darmaltoon', 'platform' => 'windows',
                'channel' => 'stable', 'version' => '2.0.5', 'file_name' => $file,
                'byte_size' => 4, 'sha256' => hash('sha256', 'demo'),
                'download_url' => 'https://downloads.darmaltoon.com/releases/windows/stable/'.$file,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $prepare = [
                'artifact' => $artifact, 'output' => $manifest,
                '--platform' => 'windows', '--channel' => 'stable', '--version' => '2.0.5',
                '--minimum-version' => '2.0.4',
            ];
            $this->artisan('release:prepare', $prepare)->assertExitCode(0);
            self::assertSame($json, file_get_contents($manifest));
            $this->artisan('release:prepare', $prepare)->assertExitCode(1);
            file_put_contents($signature, sodium_crypto_sign_detached("darmaltoon:release-manifest:v1\0".$json, $secret));
            $args = [
                'manifest' => $manifest, 'signature' => $signature, 'artifact' => $artifact,
                '--platform' => 'windows', '--channel' => 'stable', '--version' => '2.0.5',
                '--minimum-version' => '2.0.4',
            ];
            $this->artisan('release:verify', $args)->assertExitCode(0);
            $this->artisan('release:verify', array_replace($args, ['--minimum-version' => '2.0.6']))->assertExitCode(1);
            $this->artisan('release:verify', [...$args, '--known-version' => '2.0.5', '--known-digest' => str_repeat('0', 64)])->assertExitCode(1);
            $this->artisan('release:verify', array_replace($args, ['--channel' => 'beta']))->assertExitCode(1);
            file_put_contents($artifact, 'evil');
            $this->artisan('release:verify', $args)->assertExitCode(1);
            file_put_contents($artifact, 'demo');
            file_put_contents($manifest, $json.' ');
            $this->artisan('release:verify', $args)->assertExitCode(1);
            file_put_contents($manifest, $json);
            config(['release_integrity.public_key' => null]);
            $this->artisan('release:verify', $args)->assertExitCode(1);
        } finally {
            sodium_memzero($secret);
            sodium_memzero($keypair);
            File::deleteDirectory($directory);
        }
    }
}
