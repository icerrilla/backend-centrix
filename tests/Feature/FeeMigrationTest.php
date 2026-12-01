<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FeeMigrationTest extends TestCase
{
    public function test_numeric_fees_are_backed_up_before_conversion_and_investments_are_preserved(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $paths = array_map(fn ($p) => 'database/migrations/'.basename($p), array_filter(glob(database_path('migrations/*.php')), fn ($p) => ! str_contains($p, '2026_12_01_')));
        Artisan::call('migrate', ['--path' => $paths, '--force' => true]);
        $pilar = DB::table('pilares')->insertGetId(['nombre' => 'Pilar']);
        $ambito = DB::table('embotelladores')->insertGetId(['nombre' => 'Nacional', 'estados' => '[]']);
        DB::table('patrocinios')->insert(['id' => 5, 'nombre' => 'Coca-Cola Flow Fest', 'pilar_id' => $pilar, 'ambito_id' => $ambito, 'inversion' => 900000, 'fee' => 250000]);
        $vacio = DB::table('patrocinios')->insertGetId(['nombre' => 'Sin fee', 'pilar_id' => $pilar, 'ambito_id' => $ambito, 'fee' => null]);
        Artisan::call('migrate', ['--force' => true]);
        $this->assertEquals(250000, DB::table('patrocinio_fee_respaldos')->where('patrocinio_id', 5)->value('fee_anterior'));
        $this->assertEquals(900000, DB::table('patrocinios')->where('id', 5)->value('inversion'));
        foreach ([5, $vacio] as $id) $this->assertSame('[]', DB::table('patrocinios')->where('id', $id)->value('fee'));
        $this->assertSame(2, DB::table('patrocinio_fee_respaldos')->count());
        $this->assertDatabaseHas('bitacora', ['accion' => 'MIGRAR', 'modulo' => 'SISTEMA']);
        Artisan::call('migrate:rollback', ['--step' => 1, '--force' => true]);
        $this->assertTrue(Schema::hasTable('patrocinio_fee_respaldos'));
        $this->assertEquals(250000, DB::table('patrocinios')->where('id', 5)->value('fee'));
        Artisan::call('migrate', ['--force' => true]);
        DB::table('patrocinios')->where('id', 5)->delete();
        $this->assertEquals(250000, DB::table('patrocinio_fee_respaldos')->where('patrocinio_id', 5)->value('fee_anterior'));
    }
}
