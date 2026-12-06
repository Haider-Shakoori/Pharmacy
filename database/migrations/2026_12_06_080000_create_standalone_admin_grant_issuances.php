<?php

use App\Services\Licensing\StandaloneAdminGrantLedger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create(StandaloneAdminGrantLedger::TABLE, function (Blueprint $table): void {
            $table->string('activation_id', 128)->primary();
            $table->ulid('grant_id')->unique();
            $table->char('scope_sha256', 64);
            $table->unsignedBigInteger('issued_at_epoch');
            $table->unsignedBigInteger('expires_at_epoch');
            $table->text('encrypted_proof');
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        if (! $schema->hasTable(StandaloneAdminGrantLedger::TABLE)) {
            return;
        }

        if ($schema->getConnection()->table(StandaloneAdminGrantLedger::TABLE)->exists()) {
            throw new LogicException('Recorded administrator enrollment evidence must be preserved.');
        }

        $schema->drop(StandaloneAdminGrantLedger::TABLE);
    }
};
