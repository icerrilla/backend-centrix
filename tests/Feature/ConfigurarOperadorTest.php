<?php

namespace Tests\Feature;

use App\Models\Rol;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConfigurarOperadorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Artisan::call('migrate', ['--force' => true]);
        $this->seed(DatabaseSeeder::class);
        Rol::forceCreate(['id' => 5, 'codigo' => 'OP_5', 'nombre' => 'Operador']);
    }

    public function test_assignment_changes_only_target_role_and_is_audited(): void
    {
        $rol = Rol::findOrFail(5);
        $rol->permisos()->sync(DB::table('permisos')->pluck('id'));
        $before = DB::table('rol_permiso')->where('rol_id', '!=', 5)->orderBy('rol_id')->orderBy('permiso_id')->get()->toJson();
        $this->artisan('centrix:configurar-operador')->assertSuccessful();
        $this->assertSame(50, $rol->permisos()->count());
        $this->assertSame(0, $rol->permisos()->whereIn('modulo_id', DB::table('modulos')->whereIn('codigo', ['USUARIOS', 'ROLES', 'PERMISOS', 'BITACORA', 'CONFIGURACION'])->select('id'))->count());
        $this->assertSame($before, DB::table('rol_permiso')->where('rol_id', '!=', 5)->orderBy('rol_id')->orderBy('permiso_id')->get()->toJson());
        $this->assertSame(5, DB::table('bitacora')->value('registro_id'));
        $this->assertSame('ASIGNAR_PERMISOS', DB::table('bitacora')->value('accion'));
        $this->artisan('centrix:configurar-operador')->assertSuccessful();
        $this->assertSame(50, $rol->permisos()->count());
    }

    public function test_preview_protected_roles_and_missing_permissions_do_not_write(): void
    {
        $this->artisan('centrix:configurar-operador', ['--ver' => true])->assertSuccessful();
        $this->artisan('centrix:configurar-operador', ['rol_id' => 1])->assertFailed();
        $this->assertSame(0, DB::table('rol_permiso')->where('rol_id', 5)->count());
        $this->assertSame(0, DB::table('bitacora')->count());
        DB::table('permisos')->where('codigo', 'PATROCINIOS.ELIMINAR')->update(['activo' => false]);
        $this->artisan('centrix:configurar-operador')->assertFailed();
        $this->assertSame(0, DB::table('rol_permiso')->where('rol_id', 5)->count());
        $this->assertSame(0, DB::table('bitacora')->count());
    }
}
