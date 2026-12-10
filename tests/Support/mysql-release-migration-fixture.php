<?php

// Only disposable GitHub Actions services are permitted. No production data.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function ensure(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

$mode = $argv[1] ?? '';
ensure(getenv('GITHUB_ACTIONS') === 'true', 'Disposable CI only.');
ensure(in_array($mode, ['central-fresh', 'central-resume', 'tenant-fresh'], true), 'Unknown fixture mode.');
$connection = $mode === 'tenant-fresh' ? 'tenant' : 'central';
$fixture = [
    'driver' => 'mysql',
    'host' => '127.0.0.1',
    'port' => 33306,
    'database' => 'darmaltoon_migration_test',
    'username' => 'darmaltoon_migration_runner',
    'password' => 'disposable-migration-fixture-only',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => true,
    'engine' => 'InnoDB',
];
config(['database.connections.central' => $fixture, 'database.connections.tenant' => $fixture]);
DB::purge('central');
DB::purge('tenant');
$db = DB::connection($connection);
$identity = $db->selectOne('SELECT DATABASE() AS db_name, CURRENT_USER() AS db_user');
ensure($identity->db_name === $fixture['database'], 'Wrong fixture database.');
ensure(str_starts_with($identity->db_user, $fixture['username'].'@'), 'Wrong fixture user.');
ensure($db->select('SHOW TABLES') === [], 'Fixture must be empty.');

$directory = $connection === 'central' ? 'database/migrations' : 'database/migrations/tenant';
$paths = glob(base_path($directory.'/*.php'));
sort($paths);
$relative = fn (string $path): string => substr($path, strlen(base_path()) + 1);
$paths = array_map($relative, $paths);

$migrate = function (array $paths) use ($connection): void {
    $code = Artisan::call('migrate', ['--database' => $connection, '--path' => $paths, '--force' => true, '--no-interaction' => true]);
    echo Artisan::output();
    ensure($code === 0, 'Migration command failed.');
};

$failed = '2026_12_05_152000_create_hosted_effective_publication_confirmations';
$partial = 'hosted_effective_publication_confirmations';
$before = [];
$sentinel = [
    'subscription_id' => '01J00000000000000000000001',
    'tenant_id' => '01J00000000000000000000002',
    'publication_id' => '01J00000000000000000000003',
    'confirmation_id' => '01J00000000000000000000004',
    'prior_active_revision' => 1,
    'revision' => 2,
    'review_digest' => str_repeat('a', 64),
    'effective_policy' => '{}',
];

if ($mode === 'central-resume') {
    $prior = array_values(array_filter($paths, fn (string $path): bool => strcmp(basename($path, '.php'), $failed) < 0));
    $migrate($prior);
    $before = $db->table('migrations')->orderBy('id')->get()->all();
    foreach ([
        '2026_12_05_120000_add_versioned_entitlements_to_central_plans_and_subscriptions',
        '2026_12_05_130000_create_entitlement_configuration_audits_table',
        '2026_12_05_151000_create_hosted_entitlement_publication_candidates',
    ] as $name) {
        ensure($db->table('migrations')->where('migration', $name)->count() === 1, 'Preceding migration not recorded.');
    }
    ensure(! $db->table('migrations')->where('migration', $failed)->exists(), 'Failed migration must be pending.');

    // Reproduce the state left when MySQL commits CREATE and the first index
    // but refuses the next ALTER due to its generated identifier length.
    Schema::connection('central')->create($partial, function (Blueprint $table): void {
        $table->ulid('subscription_id')->primary();
        $table->ulid('tenant_id');
        $table->ulid('publication_id')->unique();
        $table->ulid('confirmation_id');
        $table->unsignedInteger('prior_active_revision');
        $table->unsignedInteger('revision');
        $table->char('review_digest', 64);
        $table->json('effective_policy');
    });
    $db->table($partial)->insert($sentinel);
}

$migrate($paths);
ensure($db->table('migrations')->count() === count($paths), 'Not all migration records were written exactly once.');
foreach ($paths as $path) {
    ensure($db->table('migrations')->where('migration', basename($path, '.php'))->count() === 1, 'Missing or duplicated migration: '.$path);
}
$after = $db->table('migrations')->orderBy('id')->get()->all();
if ($mode === 'central-resume') {
    ensure(array_slice($after, 0, count($before)) == $before, 'Previously completed migration records changed.');
    $row = $db->table($partial)->where('subscription_id', $sentinel['subscription_id'])->first();
    ensure($row !== null && $row->confirmation_id === $sentinel['confirmation_id'] && $row->review_digest === $sentinel['review_digest'] && (int) $row->revision === 2, 'Existing confirmation row was not preserved.');
}

$schema = Schema::connection($connection);
$indexTable = $connection === 'central' ? $partial : 'tenant_entitlement_successor_receipts';
$indexes = collect($schema->getIndexes($indexTable));
$required = $connection === 'central' ? [['publication_id'], ['confirmation_id']] : [['subscription_id', 'revision']];
foreach ($required as $columns) {
    ensure($indexes->contains(fn (array $index): bool => $index['unique'] && $index['columns'] === $columns), 'Missing required unique index.');
}

$migrate($paths);
ensure($db->table('migrations')->orderBy('id')->get()->all() == $after, 'Repeat migrate modified migration records.');
echo "PASS: {$mode}; ".count($paths)." migrations, uniqueness and repeat-run checks.\n";
