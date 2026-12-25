<?php

namespace Tests\Unit;

use App\Support\Database\SchemaReadiness;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SchemaReadinessTest extends TestCase
{
    public function test_checks_columns_once_per_table_and_reuses_result_until_expiry(): void
    {
        Cache::flush();
        Schema::create('schema_probe', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->boolean('active');
        });
        $required = ['schema_probe' => ['id', 'title', 'active']];
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertTrue(SchemaReadiness::hasColumns($required));
        // SQLite also checks sqlite_master; MySQL reads its columns in one query.
        $this->assertLessThanOrEqual(2, count(DB::getQueryLog()));
        $this->assertNotEmpty(DB::getQueryLog());
        DB::flushQueryLog();
        $this->assertTrue(SchemaReadiness::hasColumns($required));
        $this->assertSame([], DB::getQueryLog());
        Schema::drop('schema_probe');
        $this->travel(61)->seconds();
        $this->assertFalse(SchemaReadiness::hasColumns($required));
        $this->travelBack();
        DB::disableQueryLog();
    }

    public function test_missing_schema_is_rechecked_soon_after_migration(): void
    {
        Cache::flush();
        $required = ['schema_probe' => ['id', 'title']];
        $this->assertFalse(SchemaReadiness::hasColumns($required));
        Schema::create('schema_probe', function (Blueprint $table): void {
            $table->id();
        });
        $this->travel(6)->seconds();
        $this->assertFalse(SchemaReadiness::hasColumns($required));
        Schema::table('schema_probe', fn (Blueprint $table) => $table->string('title'));
        $this->travel(6)->seconds();
        $this->assertTrue(SchemaReadiness::hasColumns($required));
        $this->travelBack();
        Schema::drop('schema_probe');
    }

    public function test_cache_outage_still_checks_database(): void
    {
        Schema::create('schema_probe', fn (Blueprint $table) => $table->id());
        Cache::shouldReceive('get')->once()->andThrow(new \RuntimeException('cache unavailable'));
        Cache::shouldReceive('put')->once()->andThrow(new \RuntimeException('cache unavailable'));
        $this->assertTrue(SchemaReadiness::hasColumns(['schema_probe' => ['id']]));
        Schema::drop('schema_probe');
    }
}
