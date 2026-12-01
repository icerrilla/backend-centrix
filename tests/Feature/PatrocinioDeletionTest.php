<?php

namespace Tests\Feature;

use App\Models\Rol;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PatrocinioDeletionTest extends TestCase
{
    private array $admin;
    private User $actor;
    private int $pilar;
    private int $ambito;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['centrix.https_obligatorio' => false]);
        Artisan::call('migrate', ['--force' => true]);
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
        $this->actor = User::factory()->create(['rol_id' => Rol::where('codigo', 'ADMIN')->value('id')]);
        $this->admin = ['Authorization' => 'Bearer '.$this->actor->createToken('prueba')->plainTextToken];
        $this->pilar = DB::table('pilares')->insertGetId(['nombre' => 'Pilar conservado']);
        $this->ambito = DB::table('embotelladores')->value('id');
    }

    private function sponsor(string $estado = 'BORRADOR'): int
    {
        return DB::table('patrocinios')->insertGetId(['nombre' => 'Patrocinio para eliminar', 'pilar_id' => $this->pilar, 'ambito_id' => $this->ambito, 'estado' => $estado]);
    }

    private function tree(int $id): array
    {
        $paths = array_map(fn ($p) => 'pruebas/'.$id.'/'.$p, ['portada.png', 'evento.png', 'imagen.png', 'evidencia.pdf', 'documento.pdf']);
        foreach ($paths as $path) Storage::disk('local')->put($path, 'archivo de prueba');
        DB::table('patrocinios')->where('id', $id)->update(['imagen_path' => $paths[0]]);
        $event = DB::table('eventos')->insertGetId(['patrocinio_id' => $id, 'ambito_id' => $this->ambito, 'nombre' => 'Evento', 'fecha_hora' => '2027-01-01 00:00:00']);
        DB::table('evento_imagenes')->insert(['evento_id' => $event, 'archivo_path' => $paths[1]]);
        DB::table('hitos')->insert(['patrocinio_id' => $id, 'evento_id' => $event, 'nombre' => 'Hito', 'fecha' => '2027-01-01', 'tipo' => 'OTRO']);
        $benefit = DB::table('beneficios')->insertGetId(['patrocinio_id' => $id, 'tipo_beneficio_id' => DB::table('tipos_beneficio')->value('id'), 'nombre' => 'Beneficio', 'disponibles' => 10, 'vigencia_inicio' => '2026-01-01', 'vigencia_fin' => '2027-12-31']);
        DB::table('beneficios_aplicados')->insert(['beneficio_id' => $benefit, 'evento_id' => $event, 'nombre' => 'Uso', 'fecha' => '2027-01-01', 'cantidad' => 1, 'imagen_path' => $paths[2], 'documento_path' => $paths[3]]);
        DB::table('documentos')->insert(['patrocinio_id' => $id, 'evento_id' => $event, 'nombre' => 'Documento', 'categoria' => 'OTRO', 'archivo_path' => $paths[4], 'nombre_archivo' => 'documento.pdf', 'tipo_mime' => 'application/pdf', 'tamano' => 10]);
        $brand = DB::table('marcas')->insertGetId(['nombre' => 'Principal '.$id]);
        $companion = DB::table('marcas')->insertGetId(['nombre' => 'Acompañante '.$id]);
        DB::table('patrocinio_marca')->insert(['patrocinio_id' => $id, 'marca_id' => $brand]);
        DB::table('patrocinio_marca_acompanante')->insert(['patrocinio_id' => $id, 'marca_id' => $companion]);
        DB::table('evento_marca')->insert(['evento_id' => $event, 'marca_id' => $brand]);
        DB::table('patrocinio_contactos')->insert(['patrocinio_id' => $id, 'nombre' => 'Contacto']);
        return compact('paths', 'event', 'benefit', 'brand', 'companion');
    }

    public function test_drafts_and_archived_delete_the_entire_tree_and_files_preserving_catalogs_other_sponsors_and_history(): void
    {
        foreach (['BORRADOR', 'ARCHIVADO'] as $estado) {
            $id = $this->sponsor($estado); $tree = $this->tree($id);
            $other = $this->sponsor(); $otherTree = $this->tree($other);
            DB::table('bitacora')->insert(['modulo' => 'PATROCINIOS', 'accion' => 'CREAR', 'resultado' => 'EXITOSO', 'descripcion' => 'Historial anterior', 'registro_tipo' => 'PATROCINIO', 'registro_id' => $id]);
            $before = DB::table('bitacora')->count();
            $this->deleteJson('/api/patrocinios/'.$id, ['confirmar' => true], $this->admin)->assertOk()->assertJsonPath('message', 'Patrocinio eliminado correctamente.')->assertJsonPath('dataResponse', null);
            $this->assertDatabaseMissing('patrocinios', ['id' => $id]);
            foreach (['eventos', 'hitos', 'beneficios', 'documentos', 'patrocinio_marca', 'patrocinio_marca_acompanante', 'patrocinio_contactos'] as $tabla) $this->assertDatabaseMissing($tabla, ['patrocinio_id' => $id]);
            foreach (['evento_imagenes', 'evento_marca'] as $tabla) $this->assertDatabaseMissing($tabla, ['evento_id' => $tree['event']]);
            $this->assertDatabaseMissing('beneficios_aplicados', ['beneficio_id' => $tree['benefit']]);
            foreach ($tree['paths'] as $path) Storage::disk('local')->assertMissing($path);
            foreach ($otherTree['paths'] as $path) Storage::disk('local')->assertExists($path);
            $this->assertDatabaseHas('patrocinios', ['id' => $other]);
            $this->assertDatabaseHas('pilares', ['id' => $this->pilar]);
            $this->assertDatabaseHas('marcas', ['id' => $tree['brand']]);
            $this->assertDatabaseHas('marcas', ['id' => $tree['companion']]);
            $this->assertSame($before + 1, DB::table('bitacora')->count());
            $audit = DB::table('bitacora')->latest('id')->first();
            $this->assertSame($this->actor->id, $audit->usuario_id);
            $this->assertSame('ELIMINAR', $audit->accion);
            $this->assertSame('EXITOSO', $audit->resultado);
            $this->assertSame($id, $audit->registro_id);
            $this->assertStringContainsString('Patrocinio para eliminar', $audit->descripcion);
            $this->assertNotEmpty(json_decode($audit->cambios, true));
        }
    }

    public function test_published_and_unconfirmed_requests_do_not_delete_rows_or_files(): void
    {
        $id = $this->sponsor('PUBLICADO'); $tree = $this->tree($id);
        foreach ([[], ['confirmar' => false], ['confirmar' => null], ['confirmar' => 'incorrecto']] as $body) $this->deleteJson('/api/patrocinios/'.$id, $body, $this->admin)->assertUnprocessable();
        $this->deleteJson('/api/patrocinios/'.$id, ['confirmar' => true], $this->admin)->assertStatus(409)->assertJsonPath('message', 'Archívalo antes de eliminarlo.');
        $this->assertDatabaseHas('patrocinios', ['id' => $id]);
        foreach ($tree['paths'] as $path) Storage::disk('local')->assertExists($path);
        $this->assertSame('RECHAZADO', DB::table('bitacora')->latest('id')->value('resultado'));
    }

    public function test_permission_is_assignable_by_role_but_never_as_an_extra_and_respects_token_abilities(): void
    {
        $id = $this->sponsor();
        $rol = Rol::where('codigo', 'CLIENTE')->firstOrFail();
        $u = User::factory()->create(['usuario' => 'cliente.borrado', 'rol_id' => $rol->id]);
        $headers = ['Authorization' => 'Bearer '.$u->createToken('cliente')->plainTextToken];
        $this->deleteJson('/api/patrocinios/'.$id, ['confirmar' => true], $headers)->assertForbidden();
        $this->putJson('/api/usuarios/'.$u->id, ['nombre' => 'Cliente', 'usuario' => $u->usuario, 'email' => $u->email, 'rol_id' => $rol->id, 'permisos_extra' => ['PATROCINIOS.ELIMINAR']], $this->admin)->assertUnprocessable()->assertJsonStructure(['errorMessageDTO' => ['errors' => ['permisos_extra']]]);
        $this->putJson('/api/roles/'.$rol->id.'/permisos', ['permisos' => [['modulo' => 'PATROCINIOS', 'permisos' => ['consultar' => true, 'eliminar' => true]]]], $this->admin)->assertOk();
        $limited = ['Authorization' => 'Bearer '.$u->createToken('limitado', ['PATROCINIOS.CONSULTAR'])->plainTextToken];
        $this->deleteJson('/api/patrocinios/'.$id, ['confirmar' => true], $limited)->assertForbidden();
        $this->deleteJson('/api/patrocinios/'.$id, ['confirmar' => true], $headers)->assertOk();
        $this->deleteJson('/api/patrocinios/'.$id, ['confirmar' => true], $headers)->assertNotFound();
    }

    public function test_unexpected_foreign_business_reference_rolls_back_deletion_and_keeps_files(): void
    {
        $id = $this->sponsor(); $tree = $this->tree($id);
        $other = $this->sponsor();
        DB::table('hitos')->insert(['patrocinio_id' => $other, 'evento_id' => $tree['event'], 'nombre' => 'Referencia externa inconsistente', 'fecha' => '2027-01-01', 'tipo' => 'OTRO']);
        $this->deleteJson('/api/patrocinios/'.$id, ['confirmar' => true], $this->admin)->assertStatus(409);
        $this->assertDatabaseHas('patrocinios', ['id' => $id]);
        $this->assertDatabaseHas('beneficios_aplicados', ['beneficio_id' => $tree['benefit']]);
        $this->assertDatabaseHas('documentos', ['patrocinio_id' => $id]);
        foreach ($tree['paths'] as $path) Storage::disk('local')->assertExists($path);
        $this->assertSame('RECHAZADO', DB::table('bitacora')->latest('id')->value('resultado'));
    }
}
