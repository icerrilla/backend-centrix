<?php

namespace Tests\Feature;

use App\Models\Rol;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WeekThreeOneTest extends TestCase
{
    private array $admin;
    private User $user;
    private array $headers;
    private int $pilar;
    private int $otroPilar;
    private int $nacional;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['centrix.https_obligatorio' => false]);
        Artisan::call('migrate', ['--force' => true]);
        $this->seed(DatabaseSeeder::class);
        Notification::fake(); Storage::fake('local');
        $admin = User::factory()->create(['rol_id' => Rol::where('codigo', 'ADMIN')->value('id')]);
        $this->admin = ['Authorization' => 'Bearer '.$admin->createToken('admin')->plainTextToken];
        $this->user = User::factory()->create(['usuario' => 'cliente.alcance', 'rol_id' => Rol::where('codigo', 'CLIENTE')->value('id')]);
        $this->headers = ['Authorization' => 'Bearer '.$this->user->createToken('cliente')->plainTextToken];
        $this->pilar = DB::table('pilares')->insertGetId(['nombre' => 'Pilar uno']);
        $this->otroPilar = DB::table('pilares')->insertGetId(['nombre' => 'Pilar dos']);
        $this->nacional = DB::table('embotelladores')->value('id');
    }

    private function sponsor(array $extras = []): int
    {
        return $this->postJson('/api/patrocinios', $extras + ['nombre' => 'Ficha', 'pilar_id' => $this->pilar], $this->admin)->assertCreated()->json('dataResponse.id');
    }

    private function userBody(): array
    {
        return ['nombre' => 'Cliente', 'usuario' => $this->user->usuario, 'email' => $this->user->email, 'rol_id' => $this->user->rol_id];
    }

    private function scope(array $extras = ['PATROCINIOS.EDITAR'], ?array $scope = null): void
    {
        $this->putJson('/api/usuarios/'.$this->user->id, $this->userBody() + ['permisos_extra' => $extras, 'alcance_operacion' => $scope ?? ['tipo' => 'PILARES', 'pilar_ids' => [$this->pilar]]], $this->admin)->assertOk();
    }

    public function test_all_scope_respects_user_territories_and_revocation_is_immediate(): void
    {
        $id = $this->sponsor(['pilar_id' => $this->otroPilar]);
        $foreign = DB::table('embotelladores')->insertGetId(['nombre' => 'Ajeno', 'estados' => '[]']);
        $hidden = $this->sponsor(['ambito_id' => $foreign]);
        $this->scope(['PATROCINIOS.EDITAR'], ['tipo' => 'TODOS']);
        $this->getJson('/api/patrocinios/'.$id, $this->headers)->assertOk();
        $this->getJson('/api/patrocinios/'.$hidden, $this->headers)->assertNotFound();
        $this->putJson('/api/patrocinios/'.$hidden, ['nombre' => 'No permitido', 'pilar_id' => $this->pilar], $this->headers)->assertNotFound();
        $this->scope(['PATROCINIOS.EDITAR'], ['tipo' => 'PILARES', 'pilar_ids' => [$this->pilar]]);
        $this->getJson('/api/patrocinios/'.$id, $this->headers)->assertNotFound();
        $this->putJson('/api/usuarios/'.$this->user->id, $this->userBody() + ['permisos_extra' => []], $this->admin)->assertOk();
        $this->putJson('/api/patrocinios/'.$id, ['nombre' => 'No permitido', 'pilar_id' => $this->otroPilar], $this->headers)->assertForbidden();
    }

    public function test_existing_child_edits_cannot_move_or_write_outside_scope(): void
    {
        $in = $this->sponsor(); $out = $this->sponsor(['pilar_id' => $this->otroPilar]);
        DB::table('patrocinios')->where('id', $out)->update(['estado' => 'PUBLICADO']);
        $data = ['nombre' => 'Evento', 'patrocinio_id' => $in, 'fecha_hora' => '2027-01-01T00:00:00Z'];
        $a = $this->postJson('/api/eventos', $data, $this->admin)->assertCreated()->json('dataResponse.id');
        $b = $this->postJson('/api/eventos', array_replace($data, ['patrocinio_id' => $out]), $this->admin)->assertCreated()->json('dataResponse.id');
        $this->scope(['EVENTOS.EDITAR', 'EVENTOS.CANCELAR']);
        $this->putJson('/api/eventos/'.$a, array_replace($data, ['patrocinio_id' => $out]), $this->headers)->assertForbidden();
        $this->putJson('/api/eventos/'.$b, $data, $this->headers)->assertForbidden();
        $this->patchJson('/api/eventos/'.$b.'/estado', ['estado' => 'CANCELADO'], $this->headers)->assertForbidden();
        $before = DB::table('bitacora')->count();
        $this->patchJson('/api/eventos/'.$a.'/estado', ['estado' => 'CANCELADO'], $this->headers)->assertOk();
        $this->assertSame($before + 1, DB::table('bitacora')->count());
        $audit = DB::table('bitacora')->latest('id')->first();
        $this->assertSame('EVENTOS', $audit->modulo);
        $this->assertNotEmpty(json_decode($audit->cambios, true));
    }

    public function test_brand_creation_extra_is_global_and_does_not_unlock_drafts(): void
    {
        $draft = $this->sponsor();
        $this->putJson('/api/usuarios/'.$this->user->id, $this->userBody() + ['permisos_extra' => ['CATALOGO_MARCAS.CREAR']], $this->admin)->assertOk()->assertJsonPath('dataResponse.alcance_operacion', null);
        $this->postJson('/api/marcas', ['nombre' => 'Nueva marca'], $this->headers)->assertCreated();
        $this->getJson('/api/patrocinios/'.$draft, $this->headers)->assertNotFound();
    }

    public function test_technical_fields_preserve_clear_filter_total_order_and_audit(): void
    {
        $brand = DB::table('marcas')->insertGetId(['nombre' => 'Acompañante']);
        $one = $this->sponsor(['inversion' => 10, 'fee' => ['Servicio'], 'passion_points' => [' Deporte '], 'marca_acompanante_ids' => [$brand]]);
        $two = $this->sponsor(['inversion' => 20]);
        $empty = $this->sponsor();
        $this->getJson('/api/patrocinios?orden=inversion', $this->admin)->assertJsonPath('dataResponse.patrocinios.0.id', $one)->assertJsonPath('dataResponse.patrocinios.2.id', $empty);
        $this->getJson('/api/patrocinios?orden=-inversion', $this->admin)->assertJsonPath('dataResponse.patrocinios.0.id', $two)->assertJsonPath('dataResponse.patrocinios.2.id', $empty);
        $this->getJson('/api/patrocinios?marca_id='.$brand, $this->admin)->assertJsonPath('dataResponse.paginacion.total', 1);
        $body = ['nombre' => 'Actualizado', 'pilar_id' => $this->pilar];
        $this->putJson('/api/patrocinios/'.$one, $body, $this->admin)->assertOk()->assertJsonPath('dataResponse.fee', ['Servicio'])->assertJsonPath('dataResponse.passion_points', ['Deporte'])->assertJsonPath('dataResponse.marca_acompanante_ids', [$brand]);
        $this->putJson('/api/patrocinios/'.$one, $body + ['fee' => [], 'passion_points' => [], 'marca_acompanante_ids' => []], $this->admin)->assertOk()->assertJsonPath('dataResponse.fee', [])->assertJsonCount(0, 'dataResponse.marcas_acompanantes');
        $changes = json_decode(DB::table('bitacora')->latest('id')->value('cambios'), true);
        $this->assertContains('fee', array_column($changes, 'campo'));
    }

    public function test_technical_validation_and_inactive_brands_can_switch_lists_only_if_previously_owned(): void
    {
        $brand = DB::table('marcas')->insertGetId(['nombre' => 'Marca']);
        $id = $this->sponsor(['marca_ids' => [$brand]]);
        $body = ['nombre' => 'Ficha', 'pilar_id' => $this->pilar];
        $this->putJson('/api/patrocinios/'.$id, $body + ['marca_ids' => [$brand], 'marca_acompanante_ids' => [$brand]], $this->admin)->assertUnprocessable()->assertJsonStructure(['errorMessageDTO' => ['errors' => ['marca_acompanante_ids']]]);
        $this->postJson('/api/patrocinios', $body + ['fee' => -1], $this->admin)->assertUnprocessable();
        $this->postJson('/api/patrocinios', $body + ['passion_points' => ['Fútbol', ' fútbol ']], $this->admin)->assertUnprocessable();
        DB::table('marcas')->where('id', $brand)->update(['activo' => false]);
        $this->putJson('/api/patrocinios/'.$id, $body + ['marca_ids' => [], 'marca_acompanante_ids' => [$brand]], $this->admin)->assertOk();
        $this->postJson('/api/patrocinios', $body + ['marca_acompanante_ids' => [$brand]], $this->admin)->assertUnprocessable();
        $this->deleteJson('/api/marcas/'.$brand, [], $this->admin)->assertStatus(409);
    }

    public function test_user_scope_validation_preservation_cleanup_and_audit(): void
    {
        $url = '/api/usuarios/'.$this->user->id;
        $base = $this->userBody();
        $this->putJson($url, $base + ['permisos_extra' => ['PATROCINIOS.EDITAR']], $this->admin)->assertUnprocessable()->assertJsonStructure(['errorMessageDTO' => ['errors' => ['alcance_operacion']]]);
        foreach (['PATROCINIOS.CONSULTAR', 'USUARIOS.EDITAR', 'CATALOGO_MARCAS.EDITAR'] as $extra) $this->putJson($url, $base + ['permisos_extra' => [$extra]], $this->admin)->assertUnprocessable()->assertJsonStructure(['errorMessageDTO' => ['errors' => ['permisos_extra']]]);
        foreach ([['tipo' => 'PILARES', 'pilar_ids' => []], ['tipo' => 'PILARES', 'pilar_ids' => [99999]], ['tipo' => 'PILARES', 'pilar_ids' => [$this->pilar, $this->pilar]]] as $scope) $this->putJson($url, $base + ['permisos_extra' => ['PATROCINIOS.EDITAR'], 'alcance_operacion' => $scope], $this->admin)->assertUnprocessable();
        $this->scope();
        $changes = json_decode(DB::table('bitacora')->latest('id')->value('cambios'), true);
        $this->assertContains('alcance_operacion', array_column($changes, 'campo'));
        $this->deleteJson('/api/pilares/'.$this->pilar, [], $this->admin)->assertStatus(409);
        $this->putJson($url, $base, $this->admin)->assertOk()->assertJsonPath('dataResponse.alcance_operacion.pilar_ids', [$this->pilar]);
        $this->getJson('/api/me', $this->headers)->assertJsonPath('dataResponse.usuario.alcance_operacion.tipo', 'PILARES');
        $this->putJson($url, $base + ['permisos_extra' => []], $this->admin)->assertJsonPath('dataResponse.alcance_operacion', null);
    }

    public function test_scoped_client_sees_drafts_and_all_retired_children_even_events_in_another_scope(): void
    {
        $id = $this->sponsor();
        $outside = DB::table('embotelladores')->insertGetId(['nombre' => 'Ajeno', 'estados' => '[]']);
        $event = DB::table('eventos')->insertGetId(['nombre' => 'Evento', 'patrocinio_id' => $id, 'ambito_id' => $outside, 'fecha_hora' => '2027-01-01 00:00:00', 'estado' => 'CANCELADO']);
        DB::table('hitos')->insert(['nombre' => 'Retirado', 'patrocinio_id' => $id, 'evento_id' => $event, 'fecha' => '2027-01-01', 'tipo' => 'OTRO', 'activo' => false]);
        $benefit = DB::table('beneficios')->insertGetId(['nombre' => 'Inactivo', 'patrocinio_id' => $id, 'tipo_beneficio_id' => DB::table('tipos_beneficio')->value('id'), 'disponibles' => 10, 'vigencia_inicio' => '2026-01-01', 'vigencia_fin' => '2027-12-31', 'activo' => false]);
        Storage::disk('local')->put('evidencia.png', 'ejemplo');
        $doc = DB::table('documentos')->insertGetId(['nombre' => 'Retirado', 'patrocinio_id' => $id, 'evento_id' => $event, 'categoria' => 'OTRO', 'estado' => 'RETIRADO', 'archivo_path' => 'evidencia.png', 'nombre_archivo' => 'evidencia.png', 'tipo_mime' => 'image/png', 'tamano' => 7]);
        $this->getJson('/api/patrocinios/'.$id, $this->headers)->assertNotFound();
        $this->scope();
        foreach (['patrocinios/'.$id, 'eventos/'.$event, 'hitos?activo=0', 'beneficios?activo=0', 'documentos?estado=RETIRADO'] as $path) $this->getJson('/api/'.$path, $this->headers)->assertOk();
        $this->get('/api/documentos/'.$doc.'/archivo', $this->headers)->assertOk();
        $this->getJson('/api/beneficios/'.$benefit.'/aplicados', $this->headers)->assertOk();
        $limited = ['Authorization' => 'Bearer '.$this->user->createToken('sin-operacion', ['DOCUMENTOS.DESCARGAR'])->plainTextToken];
        $this->getJson('/api/patrocinios/'.$id, $limited)->assertNotFound();
    }

    public function test_extra_mutations_require_source_and_destination_scope_but_role_grants_are_not_limited(): void
    {
        $in = $this->sponsor(); $out = $this->sponsor(['pilar_id' => $this->otroPilar]);
        DB::table('patrocinios')->where('id', $out)->update(['estado' => 'PUBLICADO']);
        $this->scope();
        $body = ['nombre' => 'Cambió', 'pilar_id' => $this->pilar];
        $this->putJson('/api/patrocinios/'.$in, $body, $this->headers)->assertOk();
        $this->putJson('/api/patrocinios/'.$out, $body, $this->headers)->assertForbidden();
        $rejected = DB::table('bitacora')->latest('id')->first();
        $this->assertSame('PATROCINIOS', $rejected->modulo);
        $this->assertSame('RECHAZADO', $rejected->resultado);
        $this->assertSame([], json_decode($rejected->cambios, true));
        $this->putJson('/api/patrocinios/'.$in, array_replace($body, ['pilar_id' => $this->otroPilar]), $this->headers)->assertUnprocessable()->assertJsonStructure(['errorMessageDTO' => ['errors' => ['pilar_id']]]);
        $this->user->rol->permisos()->attach(DB::table('permisos')->where('codigo', 'PATROCINIOS.EDITAR')->value('id'));
        // Cambiar un PUBLICADO sigue exigiendo completar su ficha; usar BORRADOR visible por CONSULTAR.
        $this->user->rol->permisos()->attach(DB::table('permisos')->where('codigo', 'PATROCINIOS.CONSULTAR')->value('id'));
        DB::table('patrocinios')->where('id', $out)->update(['estado' => 'BORRADOR']);
        $this->putJson('/api/patrocinios/'.$out, array_replace($body, ['pilar_id' => $this->otroPilar]), $this->headers)->assertOk();
    }

    public function test_create_scope_and_single_sponsor_scope_validation(): void
    {
        $id = $this->sponsor();
        $base = $this->userBody();
        $this->putJson('/api/usuarios/'.$this->user->id, $base + ['permisos_extra' => ['PATROCINIOS.CREAR'], 'alcance_operacion' => ['tipo' => 'PATROCINIOS', 'patrocinio_ids' => [$id]]], $this->admin)->assertUnprocessable();
        $this->scope(['PATROCINIOS.CREAR']);
        $body = ['nombre' => 'Nuevo', 'pilar_id' => $this->pilar];
        $this->postJson('/api/patrocinios', $body, $this->headers)->assertCreated();
        $this->postJson('/api/patrocinios', array_replace($body, ['pilar_id' => $this->otroPilar]), $this->headers)->assertUnprocessable();
        $outside = DB::table('embotelladores')->insertGetId(['nombre' => 'Ajeno', 'estados' => '[]']);
        $this->postJson('/api/patrocinios', $body + ['ambito_id' => $outside], $this->headers)->assertUnprocessable();
        $this->scope(['PATROCINIOS.EDITAR'], ['tipo' => 'PATROCINIOS', 'patrocinio_ids' => [$id]]);
        $this->getJson('/api/patrocinios/'.$id, $this->headers)->assertOk();
    }

    public function test_child_mutations_and_dynamic_publication_are_scoped(): void
    {
        $id = $this->sponsor(); $out = $this->sponsor(['pilar_id' => $this->otroPilar]);
        DB::table('patrocinios')->where('id', $out)->update(['estado' => 'PUBLICADO']);
        $this->scope(['EVENTOS.CREAR', 'HITOS.CREAR', 'BENEFICIOS.CREAR', 'DOCUMENTOS.SUBIR', 'PATROCINIOS.PUBLICAR']);
        $event = ['nombre' => 'Evento', 'patrocinio_id' => $id, 'fecha_hora' => '2027-01-01T00:00:00Z'];
        $this->postJson('/api/eventos', $event, $this->headers)->assertCreated();
        $this->postJson('/api/eventos', array_replace($event, ['patrocinio_id' => $out]), $this->headers)->assertForbidden();
        $hito = ['nombre' => 'Hito', 'patrocinio_id' => $id, 'fecha' => '2027-01-01', 'tipo' => 'OTRO'];
        $this->postJson('/api/hitos', $hito, $this->headers)->assertCreated();
        $this->postJson('/api/hitos', array_replace($hito, ['patrocinio_id' => $out]), $this->headers)->assertForbidden();
        $this->postJson('/api/beneficios', ['nombre' => 'Beneficio', 'patrocinio_id' => $out], $this->headers)->assertForbidden();
        $this->post('/api/documentos', ['nombre' => 'Archivo', 'patrocinio_id' => $out, 'archivo' => UploadedFile::fake()->image('foto.png')], $this->headers)->assertForbidden();
        $this->patchJson('/api/patrocinios/'.$out.'/estado', ['estado' => 'PUBLICADO'], $this->headers)->assertForbidden();
    }

    public function test_download_extra_stays_global_to_normal_visibility_and_grants_no_draft_access_by_itself(): void
    {
        $in = $this->sponsor(); $out = $this->sponsor(['pilar_id' => $this->otroPilar]);
        DB::table('patrocinios')->where('id', $out)->update(['estado' => 'PUBLICADO']);
        $doc = $this->post('/api/documentos', ['nombre' => 'Doc', 'patrocinio_id' => $out, 'categoria' => 'OTRO', 'archivo' => UploadedFile::fake()->image('foto.png')], $this->admin)->assertCreated()->json('dataResponse.id');
        $this->scope(['PATROCINIOS.EDITAR', 'DOCUMENTOS.DESCARGAR']);
        $this->get('/api/documentos/'.$doc.'/archivo?descargar=1', $this->headers)->assertOk();
        $this->putJson('/api/usuarios/'.$this->user->id, $this->userBody() + ['permisos_extra' => ['DOCUMENTOS.DESCARGAR']], $this->admin)->assertOk()->assertJsonPath('dataResponse.alcance_operacion', null);
        $this->getJson('/api/patrocinios/'.$in, $this->headers)->assertNotFound();
        $this->get('/api/documentos/'.$doc.'/archivo?descargar=1', $this->headers)->assertOk();
    }
}
