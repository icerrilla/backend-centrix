<?php

namespace Tests\Feature;

use App\Models\Embotellador;
use App\Models\Patrocinio;
use App\Models\Rol;
use App\Models\User;
use App\Support\CatalogosNegocio;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BusinessApiTest extends TestCase
{
    private User $admin;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['centrix.https_obligatorio' => false, 'centrix.password_url' => 'https://centrix.test/establecer-password']);
        Artisan::call('migrate', ['--force' => true]);
        $this->seed(DatabaseSeeder::class);
        Notification::fake();
        Storage::fake('local');
        $this->admin = User::factory()->create(['rol_id' => Rol::where('codigo', 'ADMIN')->value('id')]);
        $this->headers = $this->sesion($this->admin);
    }

    private function sesion(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('prueba')->plainTextToken];
    }

    private function cliente(): User
    {
        return User::factory()->create(['rol_id' => Rol::where('codigo', 'CLIENTE')->value('id')]);
    }

    private function catalogo(string $tabla, array $extra = []): int
    {
        if ($tabla === 'embotelladores') {
            $extra += ['estados' => json_encode(['JAL'])];
        }

        return DB::table($tabla)->insertGetId($extra + ['nombre' => fake()->unique()->company(), 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_used_catalogs_and_national_cannot_be_deleted(): void
    {
        $nacional = Embotellador::where('clave_sistema', 'NACIONAL')->firstOrFail();
        $this->deleteJson('/api/embotelladores/'.$nacional->id, [], $this->headers)->assertStatus(409);
        $ambito = $this->catalogo('embotelladores');
        $patrocinio = $this->patrocinio($ambito, 'ARCHIVADO');
        $marca = $this->catalogo('marcas');
        DB::table('patrocinio_marca')->insert(['patrocinio_id' => $patrocinio->id, 'marca_id' => $marca]);
        foreach (['pilares' => $patrocinio->pilar_id, 'categorias' => $patrocinio->categoria_id, 'marcas' => $marca, 'embotelladores' => $ambito] as $ruta => $id) {
            $this->deleteJson('/api/'.$ruta.'/'.$id, [], $this->headers)->assertStatus(409);
            $this->assertDatabaseHas($ruta, ['id' => $id]);
            $this->assertSame('RECHAZADO', DB::table('bitacora')->latest('id')->value('resultado'));
        }
        $asignado = $this->catalogo('embotelladores');
        $this->cliente()->ambitosAsignados()->attach($asignado);
        $this->deleteJson('/api/embotelladores/'.$asignado, [], $this->headers)->assertStatus(409);
    }

    private function datosPatrocinio(): array
    {
        return [
            'nombre' => 'Patrocinio de prueba', 'pilar_id' => $this->catalogo('pilares'),
            'categoria_id' => $this->catalogo('categorias'), 'marca_ids' => [$this->catalogo('marcas')],
            'contraparte' => 'Partner', 'ciudad_territorio' => 'Ciudad de México',
            'vigencia_inicio' => '2026-11-01', 'vigencia_fin' => '2026-12-31',
            'inversion' => 1000.25, 'audiencia_promedio' => 500, 'responsable' => 'Responsable libre',
            'contactos' => [['nombre' => 'Contacto', 'email' => 'contacto@example.com', 'rol' => 'Director']],
        ];
    }

    private function patrocinio(int $ambito, string $estado = 'PUBLICADO'): Patrocinio
    {
        $datos = $this->datosPatrocinio();
        unset($datos['marca_ids'], $datos['contactos']);

        return Patrocinio::forceCreate($datos + ['ambito_id' => $ambito, 'estado' => $estado]);
    }

    public function test_user_states_dates_and_filters_follow_the_approved_priority(): void
    {
        foreach ([
            'INACTIVO' => ['activo' => false, 'bloqueado' => true, 'requiere_establecer_password' => true],
            'BLOQUEADO' => ['activo' => true, 'bloqueado' => true, 'requiere_establecer_password' => true],
            'PENDIENTE' => ['activo' => true, 'bloqueado' => false, 'requiere_establecer_password' => true],
            'ACTIVO' => ['activo' => true, 'bloqueado' => false, 'requiere_establecer_password' => false],
        ] as $estado => $flags) {
            $usuario = User::factory()->create($flags + ['name' => 'Estado '.$estado, 'rol_id' => $this->admin->rol_id]);
            $this->getJson('/api/usuarios/'.$usuario->id, $this->headers)->assertOk()
                ->assertJsonPath('dataResponse.estado', $estado)->assertJsonStructure(['dataResponse' => ['created_at', 'ultimo_acceso_at', 'ambitos']]);
            $this->getJson('/api/usuarios?buscar=Estado&estado='.$estado, $this->headers)->assertOk()
                ->assertJsonPath('dataResponse.paginacion.total', 1)->assertJsonPath('dataResponse.usuarios.0.id', $usuario->id);
        }
    }

    public function test_user_scopes_always_include_national_and_reject_new_inactive_assignments(): void
    {
        $ambito = $this->catalogo('embotelladores');
        $datos = ['nombre' => 'Con ámbitos', 'usuario' => 'conambitos', 'email' => 'conambitos@example.com', 'rol_id' => Rol::where('codigo', 'CLIENTE')->value('id'), 'ambito_ids' => [$ambito]];
        $respuesta = $this->postJson('/api/usuarios', $datos, $this->headers)->assertCreated()->assertJsonCount(2, 'dataResponse.ambitos');
        $id = $respuesta->json('dataResponse.id');
        $this->assertContains(Embotellador::nacional()->id, array_column($respuesta->json('dataResponse.ambitos'), 'id'));
        $this->putJson('/api/usuarios/'.$id, array_replace($datos, ['ambito_ids' => []]), $this->headers)->assertOk()->assertJsonCount(1, 'dataResponse.ambitos');
        DB::table('embotelladores')->where('id', $ambito)->update(['activo' => false]);
        $this->putJson('/api/usuarios/'.$id, $datos, $this->headers)->assertUnprocessable()->assertJsonValidationErrors('ambito_ids.0', 'errorMessageDTO.errors');
    }

    public function test_no_user_can_deactivate_or_delete_their_own_account_even_with_another_admin(): void
    {
        User::factory()->create(['rol_id' => $this->admin->rol_id]);
        $this->patchJson('/api/usuarios/'.$this->admin->id.'/estado', ['activo' => false], $this->headers)->assertStatus(409)
            ->assertJsonPath('message', 'No puedes inactivar tu propia cuenta.');
        $this->deleteJson('/api/usuarios/'.$this->admin->id, ['confirmar' => true], $this->headers)->assertStatus(409)
            ->assertJsonPath('message', 'No puedes eliminar tu propia cuenta.');
        $this->assertTrue($this->admin->fresh()->activo);
    }

    public function test_all_five_catalogs_support_deletion_and_client_reads_only_active_rows(): void
    {
        $cliente = $this->sesion($this->cliente());
        foreach (CatalogosNegocio::todos() as $ruta => $config) {
            $nombre = 'Catálogo '.$ruta;
            $datos = ['nombre' => $nombre];
            if ($ruta === 'embotelladores') {
                $datos += ['estados' => ['JAL', 'NLE'], 'color' => '#aabbcc'];
            }
            $response = $this->postJson('/api/'.$ruta, $datos, $this->headers)->assertCreated();
            $id = $response->json('dataResponse.id');
            $this->getJson('/api/'.$ruta.'/'.$id, $cliente)->assertOk();
            $this->putJson('/api/'.$ruta.'/'.$id, $datos, $this->headers)->assertOk();
            $this->patchJson('/api/'.$ruta.'/'.$id.'/estado', ['activo' => false], $this->headers)->assertOk();
            $this->getJson('/api/'.$ruta.'/'.$id, $cliente)->assertNotFound();
            $this->getJson('/api/'.$ruta.'?buscar='.urlencode($nombre), $cliente)->assertOk()->assertJsonPath('dataResponse.paginacion.total', 0);
            $this->getJson('/api/'.$ruta.'?activo=0', $cliente)->assertForbidden();
            $this->getJson('/api/'.$ruta.'/'.$id, $this->headers)->assertOk()->assertJsonPath('dataResponse.activo', false);
            $this->deleteJson('/api/'.$ruta.'/'.$id, [], $cliente)->assertForbidden();
            $this->deleteJson('/api/'.$ruta.'/'.$id, [], $this->headers)->assertOk();
            $this->deleteJson('/api/'.$ruta.'/'.$id, [], $this->headers)->assertNotFound();
            $this->assertDatabaseMissing($config['tabla'], ['id' => $id]);
            $this->postJson('/api/'.$ruta, $datos, $cliente)->assertForbidden();
        }
    }

    public function test_catalog_write_permissions_are_granular(): void
    {
        $rol = Rol::where('codigo', 'OPERADOR')->firstOrFail();
        $rol->permisos()->attach(DB::table('permisos')->where('codigo', 'CATALOGO_MARCAS.CREAR')->value('id'));
        $operador = User::factory()->create(['rol_id' => $rol->id]);
        $headers = $this->sesion($operador);
        $id = $this->postJson('/api/marcas', ['nombre' => 'Permitida'], $headers)->assertCreated()->json('dataResponse.id');
        $this->putJson('/api/marcas/'.$id, ['nombre' => 'No permitida'], $headers)->assertForbidden();
        $this->patchJson('/api/marcas/'.$id.'/estado', ['activo' => false], $headers)->assertForbidden();
        $this->postJson('/api/categorias', ['nombre' => 'Otra'], $headers)->assertForbidden();
    }

    public function test_national_and_initial_catalogs_are_protected_and_repeatable(): void
    {
        $nacional = Embotellador::nacional();
        $this->assertCount(32, $nacional->estados);
        $this->assertSame(['Físico', 'Media', 'Digital', 'Otro'], DB::table('tipos_beneficio')->orderBy('id')->pluck('nombre')->all());
        $this->patchJson('/api/embotelladores/'.$nacional->id.'/estado', ['activo' => false], $this->headers)->assertStatus(409);
        $this->putJson('/api/embotelladores/'.$nacional->id, ['nombre' => 'Otro'], $this->headers)->assertStatus(409);
        $this->postJson('/api/embotelladores', ['nombre' => 'Nacional falso', 'es_nacional' => true], $this->headers)->assertUnprocessable();
        $this->postJson('/api/embotelladores', ['nombre' => 'Mal', 'estados' => ['MX-JAL']], $this->headers)->assertUnprocessable();
        $this->postJson('/api/embotelladores', ['nombre' => 'Mal', 'estados' => ['JAL', 'JAL']], $this->headers)->assertUnprocessable();
        $this->seed(DatabaseSeeder::class);
        $this->assertSame(1, DB::table('embotelladores')->where('es_nacional', true)->count());
        $this->assertSame(4, DB::table('tipos_beneficio')->count());
        $this->assertSame(1, DB::table('rol_permiso')->whereIn('rol_id', Rol::where('codigo', 'OPERADOR')->pluck('id'))->count());
        $this->assertSame(0, DB::table('rol_permiso')->whereIn('rol_id', Rol::where('codigo', 'CLIENTE')->pluck('id'))->count());
    }

    public function test_pillar_order_requires_all_ids_once_and_records_structured_changes(): void
    {
        $uno = $this->catalogo('pilares');
        $dos = $this->catalogo('pilares');
        $this->patchJson('/api/pilares/orden', ['ids' => [$uno]], $this->headers)->assertUnprocessable();
        $this->patchJson('/api/pilares/orden', ['ids' => [$uno, $uno]], $this->headers)->assertUnprocessable();
        $this->patchJson('/api/pilares/orden', ['ids' => [$dos, $uno]], $this->headers)->assertOk()
            ->assertJsonPath('dataResponse.pilares.0.id', $dos);
        $registro = DB::table('bitacora')->orderByDesc('id')->first();
        $this->assertSame('PILAR', $registro->registro_tipo);
        $this->assertSame([$dos, $uno], json_decode($registro->cambios, true)[0]['nuevo']);
    }

    public function test_catalog_images_are_validated_and_replaced_without_leaving_old_files(): void
    {
        $id = $this->catalogo('marcas');
        $response = $this->post('/api/marcas/'.$id.'/imagen', ['archivo' => UploadedFile::fake()->image('logo.png')], $this->headers)->assertOk();
        $this->assertStringContainsString('/api/marcas/'.$id.'/imagen', $response->json('dataResponse.logotipo_url'));
        $viejo = DB::table('marcas')->where('id', $id)->value('imagen_path');
        $this->get('/api/marcas/'.$id.'/imagen')->assertOk();
        $this->post('/api/marcas/'.$id.'/imagen', ['archivo' => UploadedFile::fake()->image('logo.jpg')], $this->headers)->assertOk();
        Storage::disk('local')->assertMissing($viejo);
        $nuevo = DB::table('marcas')->where('id', $id)->value('imagen_path');
        Storage::disk('local')->assertExists($nuevo);
        $this->post('/api/marcas/'.$id.'/imagen', ['archivo' => UploadedFile::fake()->image('grande.png')->size(20481)], $this->headers)->assertStatus(422);
        $this->post('/api/marcas/'.$id.'/imagen', ['archivo' => UploadedFile::fake()->create('documento.pdf', 20, 'application/pdf')], $this->headers)->assertStatus(422);
        $this->assertSame($nuevo, DB::table('marcas')->where('id', $id)->value('imagen_path'));
    }

    public function test_sponsorships_start_as_draft_with_national_and_validate_nested_fields(): void
    {
        $pilar = $this->catalogo('pilares');
        $response = $this->postJson('/api/patrocinios', ['nombre' => 'Mínimo', 'pilar_id' => $pilar], $this->headers)->assertCreated()
            ->assertJsonPath('dataResponse.estado', 'BORRADOR')->assertJsonPath('dataResponse.ambito.id', Embotellador::nacional()->id)
            ->assertJsonPath('dataResponse.categoria', null)->assertJsonCount(0, 'dataResponse.contactos');
        $this->postJson('/api/patrocinios', ['nombre' => 'No saltar', 'pilar_id' => $pilar, 'estado' => 'PUBLICADO'], $this->headers)->assertUnprocessable();
        $this->postJson('/api/patrocinios', ['nombre' => 'Mal', 'pilar_id' => $pilar, 'inversion' => -1], $this->headers)->assertUnprocessable();
        $this->postJson('/api/patrocinios', ['nombre' => 'Mal', 'pilar_id' => $pilar, 'vigencia_inicio' => '2026-12-01', 'vigencia_fin' => '2026-11-01'], $this->headers)->assertUnprocessable();
        $this->postJson('/api/patrocinios', ['nombre' => 'Mal', 'pilar_id' => $pilar, 'contactos' => [['nombre' => 'Contacto', 'email' => 'incorrecto']]], $this->headers)
            ->assertUnprocessable()->assertJsonValidationErrors('contactos.0.email', 'errorMessageDTO.errors');
    }

    public function test_publication_lists_missing_fields_and_respects_state_transitions(): void
    {
        $pilar = $this->catalogo('pilares');
        $id = $this->postJson('/api/patrocinios', ['nombre' => 'Borrador', 'pilar_id' => $pilar], $this->headers)->assertCreated()->json('dataResponse.id');
        $this->patchJson('/api/patrocinios/'.$id.'/estado', ['estado' => 'PUBLICADO'], $this->headers)->assertUnprocessable()
            ->assertJsonValidationErrors(['categoria_id', 'contraparte', 'ciudad_territorio', 'vigencia_inicio', 'vigencia_fin', 'inversion', 'responsable'], 'errorMessageDTO.errors');
        $this->assertStringStartsWith('Para publicar falta:', $this->patchJson('/api/patrocinios/'.$id.'/estado', ['estado' => 'PUBLICADO'], $this->headers)->json('message'));
        $this->patchJson('/api/patrocinios/'.$id.'/estado', ['estado' => 'ARCHIVADO'], $this->headers)->assertStatus(409);
        $datos = $this->datosPatrocinio();
        $this->putJson('/api/patrocinios/'.$id, $datos, $this->headers)->assertOk();
        $this->patchJson('/api/patrocinios/'.$id.'/estado', ['estado' => 'PUBLICADO'], $this->headers)->assertOk()->assertJsonPath('message', 'Patrocinio publicado correctamente.');
        $this->putJson('/api/patrocinios/'.$id, ['nombre' => 'Incompleto', 'pilar_id' => $pilar], $this->headers)->assertUnprocessable();
        $this->assertDatabaseHas('patrocinios', ['id' => $id, 'nombre' => $datos['nombre'], 'estado' => 'PUBLICADO']);
        $this->patchJson('/api/patrocinios/'.$id.'/estado', ['estado' => 'ARCHIVADO'], $this->headers)->assertOk();
        $this->patchJson('/api/patrocinios/'.$id.'/estado', ['estado' => 'PUBLICADO'], $this->headers)->assertStatus(409);
        $this->patchJson('/api/patrocinios/'.$id.'/estado', ['estado' => 'BORRADOR'], $this->headers)->assertOk();
    }

    public function test_client_visibility_is_enforced_on_list_detail_and_private_image(): void
    {
        $cliente = $this->cliente();
        $asignado = $this->catalogo('embotelladores');
        $ajeno = $this->catalogo('embotelladores');
        $cliente->ambitosAsignados()->attach($asignado);
        $headers = $this->sesion($cliente);
        $nacional = $this->patrocinio(Embotellador::nacional()->id);
        $visible = $this->patrocinio($asignado);
        $invisible = $this->patrocinio($ajeno);
        $borrador = $this->patrocinio(Embotellador::nacional()->id, 'BORRADOR');
        $archivado = $this->patrocinio($asignado, 'ARCHIVADO');
        $this->getJson('/api/patrocinios', $headers)->assertOk()->assertJsonPath('dataResponse.paginacion.total', 2);
        foreach ([$nacional, $visible] as $patrocinio) {
            $this->getJson('/api/patrocinios/'.$patrocinio->id, $headers)->assertOk();
        }
        foreach ([$invisible, $borrador, $archivado] as $patrocinio) {
            $this->getJson('/api/patrocinios/'.$patrocinio->id, $headers)->assertNotFound();
            $this->getJson('/api/patrocinios/'.$patrocinio->id.'/imagen', $headers)->assertNotFound();
        }
        $this->getJson('/api/patrocinios?ambito_id='.$ajeno, $headers)->assertOk()->assertJsonPath('dataResponse.paginacion.total', 0);
        $archivo = UploadedFile::fake()->image('privada.png');
        Storage::disk('local')->put('patrocinios/privada.png', file_get_contents($archivo->getRealPath()));
        $visible->forceFill(['imagen_path' => 'patrocinios/privada.png'])->save();
        $this->get('/api/patrocinios/'.$visible->id.'/imagen', $headers)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/api/patrocinios/'.$visible->id.'/imagen')->assertUnauthorized();
        $this->get('/storage/patrocinios/privada.png')->assertNotFound();
        $this->getJson('/api/patrocinios', $this->headers)->assertOk()->assertJsonPath('dataResponse.paginacion.total', 5);
    }

    public function test_sponsorship_permissions_are_granular_and_contacts_replace_the_list(): void
    {
        $rol = Rol::where('codigo', 'OPERADOR')->firstOrFail();
        $rol->permisos()->syncWithoutDetaching(DB::table('permisos')->whereIn('codigo', ['PATROCINIOS.CONSULTAR', 'PATROCINIOS.EDITAR', 'PATROCINIOS.VER_INVERSION'])->pluck('id'));
        $operador = User::factory()->create(['rol_id' => $rol->id]);
        $headers = $this->sesion($operador);
        $datos = $this->datosPatrocinio();
        $id = $this->postJson('/api/patrocinios', $datos, $this->headers)->assertCreated()->json('dataResponse.id');
        $this->postJson('/api/patrocinios', $datos, $headers)->assertForbidden();
        $this->patchJson('/api/patrocinios/'.$id.'/estado', ['estado' => 'PUBLICADO'], $headers)->assertForbidden();
        $nuevo = array_replace($datos, ['inversion' => 2000.50, 'contactos' => [['nombre' => 'Nuevo', 'rol' => 'Texto libre']]]);
        $this->putJson('/api/patrocinios/'.$id, $nuevo, $headers)->assertOk()->assertJsonCount(1, 'dataResponse.contactos')->assertJsonPath('dataResponse.contactos.0.nombre', 'Nuevo');
        $registro = DB::table('bitacora')->orderByDesc('id')->first();
        $cambios = collect(json_decode($registro->cambios, true))->keyBy('campo');
        $this->assertSame('PATROCINIO', $registro->registro_tipo);
        $this->assertSame($id, $registro->registro_id);
        $this->assertEquals(1000.25, $cambios['inversion']['anterior']);
        $this->assertEquals(2000.50, $cambios['inversion']['nuevo']);
        $this->assertSame(1, DB::table('patrocinio_contactos')->where('patrocinio_id', $id)->count());
    }

    public function test_audit_filters_and_reset_only_affect_history(): void
    {
        $id = $this->catalogo('marcas');
        $this->putJson('/api/marcas/'.$id, ['nombre' => 'Marca cambiada'], $this->headers)->assertOk();
        $response = $this->getJson('/api/bitacora?usuario_id='.$this->admin->id.'&registro_tipo=MARCA&registro_id='.$id.'&fecha_desde='.now()->format('Y-m-d').'&fecha_hasta='.now()->format('Y-m-d'), $this->headers)->assertOk()
            ->assertJsonPath('dataResponse.paginacion.total', 1);
        $this->assertIsArray($response->json('dataResponse.registros.0.cambios'));
        $this->assertNotEmpty($response->json('dataResponse.registros.0.ip'));
        $antes = DB::table('bitacora')->count();
        $this->artisan('centrix:reiniciar-bitacora')->assertExitCode(1);
        $this->assertSame($antes, DB::table('bitacora')->count());
        $this->artisan('centrix:reiniciar-bitacora', ['--force' => true])->assertExitCode(0);
        $this->assertSame(1, DB::table('bitacora')->count());
        $this->assertSame('REINICIAR', DB::table('bitacora')->value('accion'));
        $this->assertDatabaseHas('users', ['id' => $this->admin->id]);
        $this->assertDatabaseHas('marcas', ['id' => $id, 'nombre' => 'Marca cambiada']);
    }

    public function test_login_lock_records_committed_security_changes_even_when_response_is_423(): void
    {
        $usuario = User::factory()->create(['usuario' => 'bloquear', 'rol_id' => $this->admin->rol_id]);
        foreach ([401, 401, 423] as $status) {
            $this->postJson('/api/login', ['login' => 'bloquear', 'password' => 'incorrecta'])->assertStatus($status);
        }
        $registro = DB::table('bitacora')->where('resultado', 'BLOQUEADO')->first();
        $cambios = collect(json_decode($registro->cambios, true))->keyBy('campo');
        $this->assertSame($usuario->id, $registro->registro_id);
        $this->assertFalse($cambios['bloqueado']['anterior']);
        $this->assertTrue($cambios['bloqueado']['nuevo']);
        $this->assertSame('BLOQUEADO', $cambios['estado']['nuevo']);
        $this->assertArrayNotHasKey('password', $cambios->all());
    }

    public function test_restricted_token_cannot_obtain_team_visibility_or_inactive_catalogs(): void
    {
        $ambito = $this->catalogo('embotelladores');
        $ajeno = $this->patrocinio($ambito);
        $headers = ['Authorization' => 'Bearer '.$this->admin->createToken('limitado', ['USUARIOS.CONSULTAR'])->plainTextToken];
        $this->getJson('/api/patrocinios/'.$ajeno->id, $headers)->assertNotFound();
        $this->getJson('/api/marcas?activo=0', $headers)->assertForbidden();
    }

    public function test_renaming_companies_permissions_preserves_grants_without_granting_other_codes(): void
    {
        $rol = Rol::where('codigo', 'OPERADOR')->firstOrFail();
        $modulo = DB::table('modulos')->insertGetId(['codigo' => 'CATALOGO_EMPRESAS', 'nombre' => 'Empresas', 'activo' => true]);
        $permiso = DB::table('permisos')->insertGetId(['modulo_id' => $modulo, 'codigo' => 'CATALOGO_EMPRESAS.EDITAR', 'nombre' => 'Editar', 'accion' => 'EDITAR', 'activo' => true]);
        $rol->permisos()->attach($permiso);
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);
        $this->assertSame(['CATALOGO_EMBOTELLADORES.EDITAR', 'PATROCINIOS.VER_INVERSION'], $rol->codigosPermisosEfectivos());
        $this->assertDatabaseHas('permisos', ['id' => $permiso, 'activo' => false]);
        $this->assertDatabaseMissing('rol_permiso', ['rol_id' => $rol->id, 'permiso_id' => $permiso]);
    }

    public function test_api_is_unavailable_until_audit_schema_upgrade_is_complete(): void
    {
        $migracion = require database_path('migrations/2026_11_17_000001_extend_bitacora_details.php');
        $migracion->down();
        $this->getJson('/api/me', $this->headers)->assertStatus(503);
        $this->assertSame(0, DB::table('bitacora')->count());
        $migracion->up();
        $this->getJson('/api/me', $this->headers)->assertOk();
        $this->assertSame(1, DB::table('bitacora')->count());
    }
}
