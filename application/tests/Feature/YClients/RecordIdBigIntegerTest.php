<?php

namespace Tests\Feature\YClients;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class RecordIdBigIntegerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        Schema::create('yclients_records', function (Blueprint $table): void {
            $table->id();
            $table->integer('record_id')->nullable()->index();
        });
    }

    public function test_migration_preserves_old_ids_nulls_and_accepts_large_external_ids(): void
    {
        DB::table('yclients_records')->insert([['record_id' => 2147483647], ['record_id' => null]]);
        $this->migration()->up();
        DB::table('yclients_records')->insert(['record_id' => 2153659870]);

        $this->assertSame([2147483647, null, 2153659870],
            DB::table('yclients_records')->orderBy('id')->pluck('record_id')->all());
        $this->assertTrue(Schema::hasIndex('yclients_records', ['record_id']));
    }

    public function test_rollback_refuses_to_truncate_large_record_ids(): void
    {
        $migration = $this->migration();
        $migration->up();
        DB::table('yclients_records')->insert(['record_id' => 2153659870]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot narrow YClients record IDs');
        $migration->down();
    }

    public function test_rollback_is_allowed_while_all_record_ids_fit(): void
    {
        $migration = $this->migration();
        $migration->up();
        DB::table('yclients_records')->insert(['record_id' => 2147483647]);
        $migration->down();

        $this->assertSame(2147483647, DB::table('yclients_records')->value('record_id'));
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_11_16_113000_expand_yclients_record_id_to_bigint.php');
    }
}
