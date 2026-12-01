<?php

namespace Tests\Feature;

use App\Models\Rol;
use App\Models\User;
use App\Support\CatalogoPermisos;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class RolePermissionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['centrix.https_obligatorio' => false]);
        Artisan::call('migrate', ['--force' => true]);
        $this->seed(DatabaseSeeder::class);
    }

    public function test_login_and_me_return_only_effective_permissions_of_the_assigned_role(): void
    {
        $rol = Rol::forceCreate(['codigo' => 'LECTOR', 'nombre' => 'Lector', 'activo' => true]);
        $ids = DB::table('permisos')->whereIn('codigo', ['USUARIOS.CONSULTAR', 'BITACORA.CONSULTAR', 'USUARIOS.CREAR'])->pluck('id')->all();
        $rol->permisos()->attach($ids);
        DB::table('permisos')->where('codigo', 'USUARIOS.CREAR')->update(['activo' => false]);
        DB::table('modulos')->where('codigo', 'BITACORA')->update(['activo' => false]);
        $usuario = User::factory()->create(['usuario' => 'lector', 'rol_id' => $rol->id]);
        $response = $this->postJson('/api/login', ['login' => 'lector', 'password' => 'password'])->assertOk()
            ->assertJsonPath('dataResponse.usuario.rol.codigo', 'LECTOR')
            ->assertJsonPath('dataResponse.usuario.permisos.0.modulo', 'USUARIOS')
            ->assertJsonPath('dataResponse.usuario.permisos.0.permisos.consultar', true)
            ->assertJsonPath('dataResponse.usuario.permisos.0.permisos.crear', false)
            ->assertJsonPath('dataResponse.usuario.permisos.3.modulo', 'BITACORA')
            ->assertJsonPath('dataResponse.usuario.permisos.3.permisos.consultar', false);
        $headers = ['Authorization' => 'Bearer '.$response->json('dataResponse.token')];
        $this->getJson('/api/me', $headers)->assertOk()
            ->assertJsonPath('dataResponse.usuario.permisos.0.permisos.consultar', true);
        $this->getJson('/api/usuarios', $headers)->assertOk();
        $rol->permisos()->detach();
        $this->getJson('/api/me', $headers)->assertOk()->assertJsonPath('dataResponse.usuario.permisos.0.permisos.consultar', false);
        $this->getJson('/api/usuarios', $headers)->assertForbidden();
    }

    private function admin(): array
    {
        $usuario = User::factory()->create(['rol_id' => Rol::where('codigo', 'ADMIN')->value('id')]);

        return ['Authorization' => 'Bearer '.$usuario->createToken('admin')->plainTextToken];
    }

    public function test_admin_login_omits_permissions_and_has_access_without_editable_assignments(): void
    {
        $rol = Rol::where('codigo', 'ADMIN')->firstOrFail();
        $rol->permisos()->detach();
        DB::table('permisos')->where('codigo', 'PERMISOS.CONSULTAR')->update(['activo' => false]);
        $usuario = User::factory()->create(['usuario' => 'administrador', 'rol_id' => $rol->id]);
        $response = $this->postJson('/api/login', ['login' => 'administrador', 'password' => 'password'])->assertOk()
            ->assertJsonPath('dataResponse.usuario.rol.codigo', 'ADMIN')->assertJsonMissingPath('dataResponse.usuario.permisos');
        $headers = ['Authorization' => 'Bearer '.$response->json('dataResponse.token')];
        $this->getJson('/api/me', $headers)->assertOk()->assertJsonMissingPath('dataResponse.usuario.permisos');
        $this->getJson('/api/permisos', $headers)->assertOk();
        $this->assertFalse($usuario->tienePermiso('NO_EXISTE.CREAR'));
    }

    public function test_roles_can_be_created_consulted_and_updated_separately(): void
    {
        $headers = $this->admin();
        $creado = $this->postJson('/api/roles', ['codigo' => 'operador_prueba', 'nombre' => 'Operador'], $headers)
            ->assertCreated()->assertJsonPath('dataResponse.codigo', 'OPERADOR_PRUEBA')->assertJsonPath('dataResponse.activo', true)
            ->assertJsonPath('dataResponse.permisos.0.permisos.consultar', false);
        $id = $creado->json('dataResponse.id');
        $this->getJson('/api/roles/'.$id, $headers)->assertOk()->assertJsonPath('dataResponse.nombre', 'Operador');
        $this->putJson('/api/roles/'.$id, ['codigo' => 'COORDINADOR', 'nombre' => 'Coordinador'], $headers)->assertOk();
        $this->getJson('/api/roles?buscar=coordinador&activo=1&per_page=1', $headers)->assertOk()
            ->assertJsonPath('dataResponse.paginacion.total', 1)->assertJsonPath('dataResponse.roles.0.codigo', 'COORDINADOR');
        $this->postJson('/api/roles', ['codigo' => 'COORDINADOR', 'nombre' => 'Duplicado'], $headers)->assertUnprocessable();
        $this->postJson('/api/roles', ['codigo' => 'OTRO', 'nombre' => 'Otro', 'activo' => false], $headers)->assertUnprocessable();
        $this->assertSame(1, DB::table('bitacora')->where('modulo', 'ROLES')->where('accion', 'CREAR')->where('resultado', 'EXITOSO')->count());
    }

    public function test_grouped_assignment_updates_existing_sessions_without_relogin(): void
    {
        $headers = $this->admin();
        $rol = Rol::forceCreate(['codigo' => 'OPERADOR_PRUEBA', 'nombre' => 'Operador']);
        $usuario = User::factory()->create(['rol_id' => $rol->id]);
        $sesion = ['Authorization' => 'Bearer '.$usuario->createToken('operador')->plainTextToken];
        $this->getJson('/api/usuarios', $sesion)->assertForbidden();
        $this->putJson('/api/roles/'.$rol->id.'/permisos', ['permisos' => [
            ['modulo' => 'USUARIOS', 'permisos' => ['consultar' => true, 'crear' => false]],
            ['modulo' => 'CATALOGO_EMBOTELLADORES', 'permisos' => ['consultar' => true]],
        ]], $headers)->assertOk()->assertJsonPath('dataResponse.permisos.0.permisos.consultar', true);
        $this->getJson('/api/usuarios', $sesion)->assertOk();
        $this->getJson('/api/me', $sesion)->assertOk()
            ->assertJsonPath('dataResponse.usuario.permisos.0.permisos.consultar', true)
            ->assertJsonPath('dataResponse.usuario.permisos.4.permisos.consultar', true);
        $this->putJson('/api/roles/'.$rol->id.'/permisos', ['permisos' => []], $headers)->assertOk();
        $this->getJson('/api/usuarios', $sesion)->assertForbidden();
        $this->getJson('/api/me', $sesion)->assertOk()->assertJsonPath('dataResponse.usuario.permisos.0.permisos.consultar', false);
        $this->assertSame(1, $usuario->tokens()->count());
    }

    public function test_invalid_assignments_are_rejected_atomically(): void
    {
        $headers = $this->admin();
        $rol = Rol::forceCreate(['codigo' => 'OPERADOR_PRUEBA', 'nombre' => 'Operador']);
        $permiso = DB::table('permisos')->where('codigo', 'USUARIOS.CONSULTAR')->value('id');
        $rol->permisos()->attach($permiso);
        foreach ([
            [['modulo' => 'INVENTADO', 'permisos' => ['consultar' => true]]],
            [['modulo' => 'USUARIOS', 'permisos' => ['inventado' => true]]],
            [['modulo' => 'USUARIOS', 'permisos' => ['consultar' => 'false']]],
            [['modulo' => 'USUARIOS', 'permisos' => ['consultar' => true]], ['modulo' => 'USUARIOS', 'permisos' => ['crear' => true]]],
        ] as $grupos) {
            $this->putJson('/api/roles/'.$rol->id.'/permisos', ['permisos' => $grupos], $headers)->assertUnprocessable();
            $this->assertSame([$permiso], $rol->permisos()->pluck('permisos.id')->all());
        }
        DB::table('permisos')->where('codigo', 'USUARIOS.CREAR')->update(['activo' => false]);
        $this->putJson('/api/roles/'.$rol->id.'/permisos', ['permisos' => [
            ['modulo' => 'USUARIOS', 'permisos' => ['crear' => true]],
        ]], $headers)->assertUnprocessable();
        $this->assertSame([$permiso], $rol->permisos()->pluck('permisos.id')->all());
    }

    public function test_admin_role_is_protected_from_all_mutations(): void
    {
        $headers = $this->admin();
        $id = Rol::where('codigo', 'ADMIN')->value('id');
        $this->putJson('/api/roles/'.$id, ['codigo' => 'OTRO', 'nombre' => 'Otro'], $headers)->assertStatus(409);
        $this->patchJson('/api/roles/'.$id.'/estado', ['activo' => false], $headers)->assertStatus(409);
        $this->putJson('/api/roles/'.$id.'/permisos', ['permisos' => []], $headers)->assertStatus(409);
        $this->deleteJson('/api/roles/'.$id, ['confirmar' => true], $headers)->assertStatus(409);
        $this->postJson('/api/roles', ['codigo' => 'admin', 'nombre' => 'Otro'], $headers)->assertUnprocessable();
        $this->assertDatabaseHas('roles', ['id' => $id, 'codigo' => 'ADMIN', 'activo' => true]);
    }

    public function test_roles_with_any_assigned_user_cannot_be_deleted(): void
    {
        $headers = $this->admin();
        $rol = Rol::forceCreate(['codigo' => 'CON_USUARIOS', 'nombre' => 'Con usuarios']);
        $usuario = User::factory()->create(['rol_id' => $rol->id, 'activo' => false]);
        $this->deleteJson('/api/roles/'.$rol->id, ['confirmar' => true], $headers)->assertStatus(409)
            ->assertJsonPath('message', 'El rol tiene usuarios asignados y no se puede eliminar.');
        $this->assertDatabaseHas('roles', ['id' => $rol->id]);
        $sinUsuarios = Rol::forceCreate(['codigo' => 'SIN_USUARIOS', 'nombre' => 'Sin usuarios']);
        $sinUsuarios->permisos()->attach(DB::table('permisos')->where('codigo', 'BITACORA.CONSULTAR')->value('id'));
        $this->deleteJson('/api/roles/'.$sinUsuarios->id, [], $headers)->assertUnprocessable();
        $this->deleteJson('/api/roles/'.$sinUsuarios->id, ['confirmar' => true], $headers)->assertOk();
        $this->assertDatabaseMissing('roles', ['id' => $sinUsuarios->id]);
        $this->assertDatabaseMissing('rol_permiso', ['rol_id' => $sinUsuarios->id]);
    }

    public function test_role_inactivation_revokes_all_user_access_without_changing_account_states(): void
    {
        $headers = $this->admin();
        $rol = Rol::forceCreate(['codigo' => 'OPERADOR_PRUEBA', 'nombre' => 'Operador']);
        $usuario = User::factory()->create(['usuario' => 'operador', 'rol_id' => $rol->id]);
        $otro = User::factory()->create(['rol_id' => $rol->id]);
        $sesion = ['Authorization' => 'Bearer '.$usuario->createToken('prueba')->plainTextToken];
        $otro->createToken('otra');
        Password::createToken($usuario);
        DB::table('sessions')->insert(['id' => 'sesion-operador', 'user_id' => $usuario->id, 'payload' => '', 'last_activity' => time()]);
        $this->patchJson('/api/roles/'.$rol->id.'/estado', ['activo' => 'inactivo'], $headers)->assertOk()
            ->assertJsonPath('dataResponse.activo', false);
        $this->assertSame(0, $usuario->tokens()->count());
        $this->assertSame(0, $otro->tokens()->count());
        $this->assertDatabaseMissing('sessions', ['user_id' => $usuario->id]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $usuario->email]);
        $this->assertTrue($usuario->fresh()->activo);
        $this->assertFalse($usuario->fresh()->bloqueado);
        $this->getJson('/api/me', $sesion)->assertUnauthorized();
        $this->postJson('/api/login', ['login' => 'operador', 'password' => 'password'])->assertForbidden();
        $this->patchJson('/api/roles/'.$rol->id.'/estado', ['activo' => 'activo'], $headers)->assertOk();
        $this->postJson('/api/login', ['login' => 'operador', 'password' => 'password'])->assertOk();
    }

    public function test_state_endpoint_requires_an_explicit_valid_value_and_old_routes_are_removed(): void
    {
        $headers = $this->admin();
        $rol = Rol::forceCreate(['codigo' => 'OPERADOR_PRUEBA', 'nombre' => 'Operador']);
        $usuario = User::factory()->create(['rol_id' => $rol->id]);
        foreach ([[], ['activo' => null], ['activo' => 'cualquier-cosa'], ['activo' => []]] as $input) {
            $this->patchJson('/api/usuarios/'.$usuario->id.'/estado', $input, $headers)->assertUnprocessable();
            $this->patchJson('/api/roles/'.$rol->id.'/estado', $input, $headers)->assertUnprocessable();
        }
        $this->patchJson('/api/usuarios/'.$usuario->id.'/estado', ['activo' => 'inactivo'], $headers)->assertOk()
            ->assertJsonPath('dataResponse.activo', false);
        $this->patchJson('/api/usuarios/'.$usuario->id.'/estado', ['activo' => 'activo'], $headers)->assertOk()
            ->assertJsonPath('dataResponse.activo', true);
        $this->patchJson('/api/usuarios/'.$usuario->id.'/activar', [], $headers)->assertNotFound();
        $this->patchJson('/api/usuarios/'.$usuario->id.'/inactivar', [], $headers)->assertNotFound();
    }

    public function test_permission_catalog_is_fixed_grouped_and_protected(): void
    {
        $rol = Rol::forceCreate(['codigo' => 'LECTOR', 'nombre' => 'Lector']);
        $usuario = User::factory()->create(['rol_id' => $rol->id]);
        $headers = ['Authorization' => 'Bearer '.$usuario->createToken('prueba')->plainTextToken];
        $this->getJson('/api/permisos', $headers)->assertForbidden();
        $rol->permisos()->attach(DB::table('permisos')->where('codigo', 'PERMISOS.CONSULTAR')->value('id'));
        $respuesta = $this->getJson('/api/permisos', $headers)->assertOk()->assertJsonCount(15, 'dataResponse.permisos');
        $this->assertSame(66, collect($respuesta->json('dataResponse.permisos'))->sum(fn ($grupo) => count($grupo['permisos'])));
        $this->getJson('/api/permisos?modulo=USUARIOS', $headers)->assertOk()
            ->assertJsonCount(1, 'dataResponse.permisos')->assertJsonCount(7, 'dataResponse.permisos.0.permisos')
            ->assertJsonPath('dataResponse.permisos.0.permisos.consultar', true);
        $this->postJson('/api/permisos', ['codigo' => 'INVENTADO.CREAR'], $headers)->assertStatus(405);
        $this->getJson('/api/permisos?modulo=INVENTADO', $headers)->assertUnprocessable();
    }

    public function test_each_role_operation_requires_its_permission_and_delegated_deletion_is_allowed(): void
    {
        $rol = Rol::forceCreate(['codigo' => 'GESTOR', 'nombre' => 'Gestor']);
        $usuario = User::factory()->create(['rol_id' => $rol->id]);
        $headers = ['Authorization' => 'Bearer '.$usuario->createToken('gestor')->plainTextToken];
        $this->getJson('/api/roles', $headers)->assertForbidden();
        $this->postJson('/api/roles', ['codigo' => 'OTRO', 'nombre' => 'Otro'], $headers)->assertForbidden();
        $sinUsuarios = Rol::forceCreate(['codigo' => 'SIN_USUARIOS', 'nombre' => 'Sin usuarios']);
        $this->deleteJson('/api/roles/'.$sinUsuarios->id, ['confirmar' => true], $headers)->assertForbidden();
        $rol->permisos()->attach(DB::table('permisos')->where('codigo', 'ROLES.ELIMINAR')->value('id'));
        $this->deleteJson('/api/roles/'.$sinUsuarios->id, ['confirmar' => true], $headers)->assertOk();
        $this->postJson('/api/roles', ['codigo' => 'OTRO', 'nombre' => 'Otro'], $headers)->assertForbidden();
        $this->getJson('/api/roles', $headers)->assertForbidden();
        $this->deleteJson('/api/roles/'.$rol->id, ['confirmar' => true], $headers)->assertStatus(409);
    }

    public function test_seed_upgrade_preserves_assignments_and_disables_legacy_codes_without_deleting(): void
    {
        $admin = Rol::where('codigo', 'ADMIN')->firstOrFail();
        $rol = Rol::forceCreate(['codigo' => 'EXISTENTE', 'nombre' => 'Rol existente', 'activo' => false]);
        $usuario = User::factory()->create(['rol_id' => $rol->id]);
        $modulo = DB::table('modulos')->where('codigo', 'USUARIOS')->value('id');
        $legacy = DB::table('permisos')->insertGetId([
            'modulo_id' => $modulo, 'codigo' => 'USUARIOS.INACTIVAR', 'accion' => 'INACTIVAR', 'nombre' => 'Inactivar', 'activo' => true,
        ]);
        $rol->permisos()->attach($legacy);
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseHas('users', ['id' => $usuario->id, 'rol_id' => $rol->id]);
        $this->assertDatabaseHas('roles', ['id' => $rol->id, 'nombre' => 'Rol existente', 'activo' => false]);
        $this->assertDatabaseHas('permisos', ['id' => $legacy, 'activo' => false]);
        $this->assertDatabaseHas('rol_permiso', ['rol_id' => $rol->id, 'permiso_id' => $legacy]);
        $this->assertSame(66, DB::table('permisos')->where('activo', true)->count());
        $this->assertSame(66, $admin->permisos()->whereIn('codigo', CatalogoPermisos::codigos())->count());
        $this->assertSame([], $rol->codigosPermisosEfectivos());
    }
}
