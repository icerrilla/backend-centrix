<?php

namespace Tests\Feature;

use App\Models\Rol;
use App\Models\User;
use App\Notifications\EstablecerPassword;
use App\Services\Bitacora;
use App\Support\CatalogosNegocio;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EndpointAuditTest extends TestCase
{
    private array $cubiertas = [];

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
    }

    private function comprobar(string $nombre, string $metodo, array $datos, array $parametros, array $headers, int $estado, string $modulo, string $accion)
    {
        $antes = DB::table('bitacora')->count();
        $url = route($nombre, $parametros, false);
        $respuesta = ((isset($datos['archivo']) || isset($datos['imagen'])) ? $this->post($url, $datos, $headers) : $this->json($metodo, $url, $datos, $headers))->assertStatus($estado);
        $this->assertSame($antes + 1, DB::table('bitacora')->count(), 'Debe haber un solo registro para '.$nombre);
        $registro = DB::table('bitacora')->orderByDesc('id')->first();
        $this->assertSame($modulo, $registro->modulo, $nombre);
        $this->assertSame($accion, $registro->accion, $nombre);
        $this->assertSame($estado < 400 ? 'EXITOSO' : 'RECHAZADO', $registro->resultado, $nombre);
        $this->assertNotEmpty($registro->descripcion);
        $this->assertNotEmpty($registro->registro_tipo);
        $this->assertNotNull($registro->ip);
        $this->assertIsArray(json_decode($registro->cambios, true));
        $this->cubiertas[] = $nombre;

        return $respuesta;
    }

    public function test_every_api_endpoint_records_exactly_one_audit_entry(): void
    {
        $admin = User::factory()->create(['usuario' => 'admin-auditoria', 'rol_id' => Rol::where('codigo', 'ADMIN')->value('id')]);
        $login = $this->comprobar('auth.login', 'POST', ['login' => $admin->usuario, 'password' => 'password'], [], [], 200, 'AUTENTICACION', 'LOGIN');
        $token = $login->json('dataResponse.token');
        $headers = ['Authorization' => 'Bearer '.$token];
        $this->comprobar('auth.me', 'GET', [], [], $headers, 200, 'AUTENTICACION', 'CONSULTAR');

        $datos = ['nombre' => 'Usuario auditado', 'usuario' => 'auditado', 'email' => 'auditado@example.com', 'rol_id' => $admin->rol_id];
        $creado = $this->comprobar('usuarios.store', 'POST', $datos, [], $headers, 201, 'USUARIOS', 'CREAR');
        $id = $creado->json('dataResponse.id');
        $usuario = User::findOrFail($id);
        $enlace = Notification::sent($usuario, EstablecerPassword::class)->last()->token;
        $password = 'Password-De-Prueba123!';
        $this->comprobar('auth.reset-password', 'POST', [
            'email' => $usuario->email, 'token' => $enlace, 'password' => $password, 'password_confirmation' => $password,
        ], [], [], 200, 'AUTENTICACION', 'ESTABLECER_PASSWORD');
        $this->comprobar('usuarios.index', 'GET', [], [], $headers, 200, 'USUARIOS', 'CONSULTAR');
        $this->comprobar('usuarios.show', 'GET', [], ['id' => $id], $headers, 200, 'USUARIOS', 'CONSULTAR');
        $this->comprobar('usuarios.update', 'PUT', array_replace($datos, ['nombre' => 'Usuario actualizado']), ['id' => $id], $headers, 200, 'USUARIOS', 'EDITAR');
        $this->comprobar('usuarios.estado', 'PATCH', ['activo' => false], ['id' => $id], $headers, 200, 'USUARIOS', 'INACTIVAR');
        $this->comprobar('usuarios.estado', 'PATCH', ['activo' => true], ['id' => $id], $headers, 200, 'USUARIOS', 'ACTIVAR');
        $this->comprobar('usuarios.desbloquear', 'PATCH', [], ['id' => $id], $headers, 200, 'USUARIOS', 'DESBLOQUEAR');
        $this->comprobar('usuarios.reenviar', 'POST', [], ['id' => $id], $headers, 200, 'USUARIOS', 'REENVIAR_ACCESO');
        $this->comprobar('usuarios.destroy', 'DELETE', ['confirmar' => true], ['id' => $id], $headers, 200, 'USUARIOS', 'ELIMINAR');
        $this->comprobar('auth.forgot-password', 'POST', ['email' => $admin->email], [], [], 200, 'AUTENTICACION', 'RECUPERAR_ACCESO');

        $rol = $this->comprobar('roles.store', 'POST', ['codigo' => 'AUDITADO', 'nombre' => 'Rol auditado'], [], $headers, 201, 'ROLES', 'CREAR');
        $rolId = $rol->json('dataResponse.id');
        $this->comprobar('roles.index', 'GET', [], [], $headers, 200, 'ROLES', 'CONSULTAR');
        $this->comprobar('roles.show', 'GET', [], ['id' => $rolId], $headers, 200, 'ROLES', 'CONSULTAR');
        $this->comprobar('roles.update', 'PUT', ['codigo' => 'AUDITADO', 'nombre' => 'Rol actualizado'], ['id' => $rolId], $headers, 200, 'ROLES', 'EDITAR');
        $this->comprobar('roles.estado', 'PATCH', ['activo' => false], ['id' => $rolId], $headers, 200, 'ROLES', 'INACTIVAR');
        $this->comprobar('roles.estado', 'PATCH', ['activo' => true], ['id' => $rolId], $headers, 200, 'ROLES', 'ACTIVAR');
        $this->comprobar('roles.permisos', 'PUT', ['permisos' => [['modulo' => 'USUARIOS', 'permisos' => ['consultar' => true]]]], ['id' => $rolId], $headers, 200, 'ROLES', 'ASIGNAR_PERMISOS');
        $this->comprobar('roles.destroy', 'DELETE', ['confirmar' => true], ['id' => $rolId], $headers, 200, 'ROLES', 'ELIMINAR');
        $this->comprobar('permisos.index', 'GET', [], [], $headers, 200, 'PERMISOS', 'CONSULTAR');
        $this->comprobar('modulos.index', 'GET', [], [], $headers, 200, 'PERMISOS', 'CONSULTAR');
        $this->comprobar('bitacora.index', 'GET', [], [], $headers, 200, 'BITACORA', 'CONSULTAR');
        $catalogoIds = [];
        foreach (CatalogosNegocio::todos() as $catalogo => $config) {
            $base = 'catalogos.'.$catalogo.'.';
            $datosCatalogo = ['nombre' => 'Registro auditado '.$catalogo];
            if ($catalogo === 'embotelladores') {
                $datosCatalogo['estados'] = ['JAL'];
            }
            $creadoCatalogo = $this->comprobar($base.'store', 'POST', $datosCatalogo, [], $headers, 201, $config['modulo'], 'CREAR');
            $catalogoId = $creadoCatalogo->json('dataResponse.id');
            $catalogoIds[$catalogo] = $catalogoId;
            $this->comprobar($base.'index', 'GET', [], [], $headers, 200, $config['modulo'], 'CONSULTAR');
            $this->comprobar($base.'show', 'GET', [], ['id' => $catalogoId], $headers, 200, $config['modulo'], 'CONSULTAR');
            $this->comprobar($base.'update', 'PUT', $datosCatalogo, ['id' => $catalogoId], $headers, 200, $config['modulo'], 'EDITAR');
            $this->comprobar($base.'estado', 'PATCH', ['activo' => false], ['id' => $catalogoId], $headers, 200, $config['modulo'], 'INACTIVAR');
            $this->comprobar($base.'estado', 'PATCH', ['activo' => true], ['id' => $catalogoId], $headers, 200, $config['modulo'], 'ACTIVAR');
            if (in_array($catalogo, ['pilares', 'marcas'], true)) {
                $this->comprobar($base.'imagen', 'POST', ['archivo' => UploadedFile::fake()->image('imagen.png')], ['id' => $catalogoId], $headers, 200, $config['modulo'], 'EDITAR');
                $this->comprobar($base.'imagen.ver', 'GET', [], ['id' => $catalogoId], [], 200, $config['modulo'], 'CONSULTAR');
            }
        }
        $this->comprobar('catalogos.pilares.orden', 'PATCH', ['ids' => DB::table('pilares')->pluck('id')->all()], [], $headers, 200, 'CATALOGO_PILARES', 'EDITAR');
        $datosPatrocinio = [
            'nombre' => 'Patrocinio auditado', 'pilar_id' => $catalogoIds['pilares'], 'categoria_id' => $catalogoIds['categorias'],
            'marca_ids' => [$catalogoIds['marcas']], 'contraparte' => 'Partner', 'ciudad_territorio' => 'Ciudad de México',
            'vigencia_inicio' => '2026-11-01', 'vigencia_fin' => '2026-12-31', 'inversion' => 1000, 'responsable' => 'Responsable',
            'contactos' => [['nombre' => 'Contacto', 'email' => 'contacto@example.com', 'rol' => 'Contacto principal']],
        ];
        $creadoPatrocinio = $this->comprobar('patrocinios.store', 'POST', $datosPatrocinio, [], $headers, 201, 'PATROCINIOS', 'CREAR');
        $patrocinioId = $creadoPatrocinio->json('dataResponse.id');
        $this->comprobar('patrocinios.index', 'GET', [], [], $headers, 200, 'PATROCINIOS', 'CONSULTAR');
        $this->comprobar('patrocinios.show', 'GET', [], ['id' => $patrocinioId], $headers, 200, 'PATROCINIOS', 'CONSULTAR');
        $this->comprobar('patrocinios.update', 'PUT', $datosPatrocinio, ['id' => $patrocinioId], $headers, 200, 'PATROCINIOS', 'EDITAR');
        $this->comprobar('patrocinios.estado', 'PATCH', ['estado' => 'PUBLICADO'], ['id' => $patrocinioId], $headers, 200, 'PATROCINIOS', 'PUBLICAR');
        $this->comprobar('patrocinios.imagen', 'POST', ['archivo' => UploadedFile::fake()->image('patrocinio.png')], ['id' => $patrocinioId], $headers, 200, 'PATROCINIOS', 'EDITAR');
        $this->comprobar('patrocinios.imagen.ver', 'GET', [], ['id' => $patrocinioId], $headers, 200, 'PATROCINIOS', 'CONSULTAR');
        foreach (CatalogosNegocio::todos() as $catalogo => $config) {
            $creado = $this->comprobar('catalogos.'.$catalogo.'.store', 'POST', ['nombre' => 'Para eliminar '.$catalogo], [], $headers, 201, $config['modulo'], 'CREAR');
            $this->comprobar('catalogos.'.$catalogo.'.destroy', 'DELETE', [], ['id' => $creado->json('dataResponse.id')], $headers, 200, $config['modulo'], 'ELIMINAR');
        }
        $eventoDatos = ['nombre' => 'Evento auditado', 'patrocinio_id' => $patrocinioId, 'fecha_hora' => now()->addDay()->toISOString()];
        $evento = $this->comprobar('eventos.store', 'POST', $eventoDatos, [], $headers, 201, 'EVENTOS', 'CREAR')->json('dataResponse.id');
        $this->comprobar('eventos.index', 'GET', [], [], $headers, 200, 'EVENTOS', 'CONSULTAR');
        $this->comprobar('eventos.show', 'GET', [], ['id' => $evento], $headers, 200, 'EVENTOS', 'CONSULTAR');
        $this->comprobar('eventos.update', 'PUT', $eventoDatos, ['id' => $evento], $headers, 200, 'EVENTOS', 'EDITAR');
        $this->comprobar('eventos.estado', 'PATCH', ['estado' => 'CANCELADO'], ['id' => $evento], $headers, 200, 'EVENTOS', 'CANCELAR');
        $this->comprobar('eventos.imagen', 'POST', ['archivo' => UploadedFile::fake()->image('evento.png')], ['id' => $evento], $headers, 201, 'EVENTOS', 'EDITAR');
        $imagen = DB::table('evento_imagenes')->value('id');
        $this->comprobar('eventos.imagen.ver', 'GET', [], ['id' => $evento, 'imagen_id' => $imagen], $headers, 200, 'EVENTOS', 'CONSULTAR');
        $this->comprobar('eventos.borrarImagen', 'DELETE', [], ['id' => $evento, 'imagen_id' => $imagen], $headers, 200, 'EVENTOS', 'EDITAR');
        $hitoDatos = ['nombre' => 'Hito auditado', 'fecha' => now()->toDateString(), 'tipo' => 'ENTREGA', 'patrocinio_id' => $patrocinioId, 'evento_id' => $evento];
        $hito = $this->comprobar('hitos.store', 'POST', $hitoDatos, [], $headers, 201, 'HITOS', 'CREAR')->json('dataResponse.id');
        $this->comprobar('hitos.index', 'GET', [], [], $headers, 200, 'HITOS', 'CONSULTAR');
        $this->comprobar('hitos.update', 'PUT', $hitoDatos, ['id' => $hito], $headers, 200, 'HITOS', 'EDITAR');
        $this->comprobar('hitos.estado', 'PATCH', ['activo' => false], ['id' => $hito], $headers, 200, 'HITOS', 'RETIRAR');
        $beneficioDatos = ['nombre' => 'Beneficio auditado', 'patrocinio_id' => $patrocinioId, 'tipo_beneficio_id' => DB::table('tipos_beneficio')->value('id'), 'disponibles' => 5, 'vigencia_inicio' => now()->toDateString(), 'vigencia_fin' => now()->addMonth()->toDateString()];
        $beneficio = $this->comprobar('beneficios.store', 'POST', $beneficioDatos, [], $headers, 201, 'BENEFICIOS', 'CREAR')->json('dataResponse.id');
        $this->comprobar('beneficios.index', 'GET', [], [], $headers, 200, 'BENEFICIOS', 'CONSULTAR');
        $this->comprobar('beneficios.update', 'PUT', $beneficioDatos, ['id' => $beneficio], $headers, 200, 'BENEFICIOS', 'EDITAR');
        $this->comprobar('beneficios.estado', 'PATCH', ['activo' => true], ['id' => $beneficio], $headers, 200, 'BENEFICIOS', 'ACTIVAR');
        $aplicadoDatos = ['nombre' => 'Aplicación auditada', 'fecha' => now()->toDateString(), 'cantidad' => 2, 'evento_id' => $evento, 'imagen' => UploadedFile::fake()->image('evidencia.png'), 'documento' => UploadedFile::fake()->image('documento.png')];
        $aplicado = $this->comprobar('beneficios.registrar', 'POST', $aplicadoDatos, ['id' => $beneficio], $headers, 201, 'BENEFICIOS', 'REGISTRAR')->json('dataResponse.id');
        unset($aplicadoDatos['imagen'], $aplicadoDatos['documento']);
        $this->comprobar('beneficios.aplicados', 'GET', [], ['id' => $beneficio], $headers, 200, 'BENEFICIOS', 'CONSULTAR');
        $this->comprobar('aplicados.editar', 'POST', $aplicadoDatos, ['id' => $aplicado], $headers, 200, 'BENEFICIOS', 'REGISTRAR');
        $this->comprobar('aplicados.imagen', 'GET', [], ['id' => $aplicado], $headers, 200, 'BENEFICIOS', 'CONSULTAR');
        $this->comprobar('aplicados.documento', 'GET', [], ['id' => $aplicado], $headers, 200, 'BENEFICIOS', 'CONSULTAR');
        $this->comprobar('aplicados.destroy', 'DELETE', [], ['id' => $aplicado], $headers, 200, 'BENEFICIOS', 'REGISTRAR');
        $docDatos = ['nombre' => 'Documento auditado', 'categoria' => 'OTRO', 'patrocinio_id' => $patrocinioId, 'evento_id' => $evento, 'archivo' => UploadedFile::fake()->image('reporte.png')];
        $doc = $this->comprobar('documentos.store', 'POST', $docDatos, [], $headers, 201, 'DOCUMENTOS', 'SUBIR')->json('dataResponse.id');
        unset($docDatos['archivo']);
        $this->comprobar('documentos.index', 'GET', [], [], $headers, 200, 'DOCUMENTOS', 'CONSULTAR');
        $this->comprobar('documentos.update', 'PUT', $docDatos, ['id' => $doc], $headers, 200, 'DOCUMENTOS', 'EDITAR');
        $this->comprobar('documentos.reemplazar', 'POST', ['archivo' => UploadedFile::fake()->image('nuevo.png')], ['id' => $doc], $headers, 200, 'DOCUMENTOS', 'EDITAR');
        $this->comprobar('documentos.archivo', 'GET', [], ['id' => $doc, 'descargar' => 1], $headers, 200, 'DOCUMENTOS', 'DESCARGAR');
        $this->comprobar('documentos.estado', 'PATCH', ['estado' => 'RETIRADO'], ['id' => $doc], $headers, 200, 'DOCUMENTOS', 'RETIRAR');
        $this->comprobar('configuracion.index', 'GET', [], [], $headers, 200, 'CONFIGURACION', 'CONSULTAR');
        $this->comprobar('configuracion.update', 'PUT', ['visibilidad_por_embotellador' => true], [], $headers, 200, 'CONFIGURACION', 'EDITAR');
        $this->comprobar('patrocinios.estado', 'PATCH', ['estado' => 'ARCHIVADO'], ['id' => $patrocinioId], $headers, 200, 'PATROCINIOS', 'ARCHIVAR');
        $this->comprobar('patrocinios.destroy', 'DELETE', ['confirmar' => true], ['id' => $patrocinioId], $headers, 200, 'PATROCINIOS', 'ELIMINAR');
        $this->comprobar('auth.logout', 'POST', [], [], $headers, 200, 'AUTENTICACION', 'LOGOUT');

        $rutas = collect(Route::getRoutes()->getRoutes())->filter(fn ($ruta) => str_starts_with($ruta->uri(), 'api/'))->map->getName()->sort()->values()->all();
        $cubiertas = array_values(array_unique($this->cubiertas));
        sort($cubiertas);
        $this->assertSame($rutas, $cubiertas, 'Toda ruta API nueva debe incluirse en esta comprobación.');
        $contenido = json_encode(DB::table('bitacora')->get());
        foreach ([$password, $token, $enlace] as $secreto) {
            $this->assertStringNotContainsString($secreto, $contenido);
        }
    }

    public function test_pages_health_and_cors_preflight_are_audited_without_duplicates_or_query_secrets(): void
    {
        foreach (['/', '/establecer-password?token=SECRETO_DEL_ENLACE&email=persona@example.com', '/up'] as $url) {
            $antes = DB::table('bitacora')->count();
            $this->get($url)->assertOk();
            $this->assertSame($antes + 1, DB::table('bitacora')->count());
        }
        $antes = DB::table('bitacora')->count();
        $this->options('/api/login', [], [
            'Origin' => 'http://localhost:4200', 'Access-Control-Request-Method' => 'POST',
        ])->assertNoContent();
        $this->assertSame($antes + 1, DB::table('bitacora')->count());
        $this->assertSame('VERIFICAR_ORIGEN', DB::table('bitacora')->orderByDesc('id')->value('accion'));
        $this->assertSame('EXITOSO', DB::table('bitacora')->orderByDesc('id')->value('resultado'));
        $this->assertStringNotContainsString('SECRETO_DEL_ENLACE', json_encode(DB::table('bitacora')->get()));
        $this->assertSame('AUTENTICACION', DB::table('bitacora')->where('id', 2)->value('modulo'));
        $this->assertSame('SISTEMA', DB::table('bitacora')->where('id', 3)->value('modulo'));
    }

    public function test_rejections_before_controllers_have_the_correct_module_and_action(): void
    {
        $this->comprobar('auth.me', 'GET', [], [], [], 401, 'AUTENTICACION', 'CONSULTAR');
        $this->comprobar('auth.logout', 'POST', [], [], [], 401, 'AUTENTICACION', 'LOGOUT');
        $this->comprobar('roles.show', 'GET', [], ['id' => 999], [], 401, 'ROLES', 'CONSULTAR');
        $admin = User::factory()->create(['rol_id' => Rol::where('codigo', 'ADMIN')->value('id')]);
        $headers = ['Authorization' => 'Bearer '.$admin->createToken('auditoria')->plainTextToken];
        for ($intento = 0; $intento < 5; $intento++) {
            $this->comprobar('usuarios.reenviar', 'POST', [], ['id' => 999], $headers, 404, 'USUARIOS', 'REENVIAR_ACCESO');
        }
        $this->comprobar('usuarios.reenviar', 'POST', [], ['id' => 999], $headers, 429, 'USUARIOS', 'REENVIAR_ACCESO');
        $this->comprobar('auth.login', 'POST', [], [], [], 422, 'AUTENTICACION', 'LOGIN');
        $this->getJson('/api/ruta-inexistente')->assertNotFound();
        $this->assertSame(1, DB::table('bitacora')->where('modulo', 'SISTEMA')->count());
    }

    public function test_an_audit_rolled_back_with_a_transaction_does_not_hide_the_final_error(): void
    {
        Route::get('/api/prueba-rollback-auditoria', function (Request $request) {
            return DB::transaction(function () use ($request) {
                $bitacora = app(Bitacora::class);
                $bitacora->contexto($request, 'ROLES', 'CREAR', 'Se creó un rol de prueba.', 'EXITOSO');
                $bitacora->registrar($request, 200);
                throw new \RuntimeException('Se revirtió la transacción de prueba.');
            });
        });
        $this->getJson('/api/prueba-rollback-auditoria')->assertStatus(500);
        $this->assertSame(1, DB::table('bitacora')->count());
        $registro = DB::table('bitacora')->first();
        $this->assertSame('ERROR', $registro->resultado);
        $this->assertSame('ROLES', $registro->modulo);
        $this->assertStringNotContainsString('Se creó', $registro->descripcion);
    }

    public function test_all_protected_endpoints_audit_missing_authentication_and_missing_permissions(): void
    {
        $rol = Rol::forceCreate(['codigo' => 'SIN_PERMISOS', 'nombre' => 'Sin permisos']);
        $usuario = User::factory()->create(['rol_id' => $rol->id]);
        $headers = ['Authorization' => 'Bearer '.$usuario->createToken('sin-permisos')->plainTextToken];
        foreach (Route::getRoutes()->getRoutes() as $ruta) {
            if (! str_starts_with($ruta->uri(), 'api/')) {
                continue;
            }
            $sesion = collect($ruta->gatherMiddleware())->first(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'centrix.sesion'));
            if (! $sesion) {
                continue;
            }
            $url = route($ruta->getName(), array_fill_keys($ruta->parameterNames(), 999), false);
            $antes = DB::table('bitacora')->count();
            $this->json($ruta->methods()[0], $url)->assertUnauthorized();
            $this->assertSame($antes + 1, DB::table('bitacora')->count(), $ruta->getName());
            if (str_contains($sesion, ':')) {
                $antes = DB::table('bitacora')->count();
                $this->json($ruta->methods()[0], $url, [], $headers)->assertForbidden();
                $this->assertSame($antes + 1, DB::table('bitacora')->count(), $ruta->getName());
                $this->assertSame($usuario->id, DB::table('bitacora')->orderByDesc('id')->value('usuario_id'));
                $this->assertSame('RECHAZADO', DB::table('bitacora')->orderByDesc('id')->value('resultado'));
            }
        }
    }

    public function test_failed_email_keeps_user_pending_and_audits_the_creation(): void
    {
        config(['mail.default' => 'log']);
        $admin = User::factory()->create(['rol_id' => Rol::where('codigo', 'ADMIN')->value('id')]);
        $headers = ['Authorization' => 'Bearer '.$admin->createToken('admin')->plainTextToken];
        $this->postJson('/api/usuarios', [
            'nombre' => 'No guardar', 'usuario' => 'no-guardar', 'email' => 'no-guardar@example.com', 'rol_id' => $admin->rol_id,
        ], $headers)->assertCreated()->assertJsonPath('dataResponse.estado', 'PENDIENTE')->assertJsonPath('dataResponse.acceso_enviado', false);
        $this->assertDatabaseHas('users', ['usuario' => 'no-guardar']);
        $this->assertSame(1, DB::table('bitacora')->count());
        $registro = DB::table('bitacora')->first();
        $this->assertSame('USUARIOS', $registro->modulo);
        $this->assertSame('CREAR', $registro->accion);
        $this->assertSame('EXITOSO', $registro->resultado);
        $this->assertSame($admin->id, $registro->usuario_id);
        $this->assertStringContainsString('pendiente', $registro->descripcion);
    }
}
