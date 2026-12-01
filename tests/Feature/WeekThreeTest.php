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

class WeekThreeTest extends TestCase
{
    private array $admin;
    private User $client;
    private array $headers;
    private int $patrocinio;
    private int $pilar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['centrix.https_obligatorio' => false]);
        Artisan::call('migrate', ['--force' => true]);
        $this->seed(DatabaseSeeder::class);
        Notification::fake();
        Storage::fake('local');
        $u = User::factory()->create(['rol_id' => Rol::where('codigo', 'ADMIN')->value('id')]);
        $this->admin = ['Authorization' => 'Bearer '.$u->createToken('admin')->plainTextToken];
        $this->client = User::factory()->create(['usuario' => 'cliente.prueba', 'rol_id' => Rol::where('codigo', 'CLIENTE')->value('id')]);
        $this->headers = ['Authorization' => 'Bearer '.$this->client->createToken('cliente')->plainTextToken];
        $this->pilar = DB::table('pilares')->insertGetId(['nombre' => 'Pilar', 'created_at' => now(), 'updated_at' => now()]);
        $this->patrocinio = DB::table('patrocinios')->insertGetId(['nombre' => 'Patrocinio', 'pilar_id' => $this->pilar, 'ambito_id' => DB::table('embotelladores')->value('id'), 'estado' => 'PUBLICADO', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function grant(string ...$codes): void
    {
        $this->client->rol->permisos()->syncWithoutDetaching(DB::table('permisos')->whereIn('codigo', $codes)->pluck('id'));
    }

    public function test_failed_evidence_upload_rolls_back_data_and_cleans_new_files(): void
    {
        $id = $this->benefit();
        $this->post('/api/beneficios/'.$id.'/aplicados', ['nombre' => 'Uso rechazado', 'cantidad' => 1, 'fecha' => '2026-11-23', 'imagen' => UploadedFile::fake()->image('valida.png'), 'documento' => UploadedFile::fake()->createWithContent('falso.pdf', 'texto que no es PDF')], $this->admin)->assertUnprocessable();
        $this->assertDatabaseCount('beneficios_aplicados', 0);
        $this->assertCount(0, Storage::disk('local')->allFiles());
        $this->assertSame('RECHAZADO', DB::table('bitacora')->latest('id')->value('resultado'));
    }

    public function test_pptx_is_checked_as_a_real_presentation_and_unicode_download_is_audited(): void
    {
        $temp = tempnam(sys_get_temp_dir(), 'centrix-pptx-');
        try {
            $zip = new \ZipArchive;
            $zip->open($temp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types/>');
            $zip->addFromString('ppt/presentation.xml', '<?xml version="1.0"?><p:presentation xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"/>');
            $zip->close();
            $id = $this->doc(null, UploadedFile::fake()->createWithContent('presentación.pptx', file_get_contents($temp)));
            $r = $this->get('/api/documentos/'.$id.'/archivo?descargar=1', $this->admin)->assertOk();
            $this->assertStringContainsString('attachment;', $r->headers->get('Content-Disposition'));
            $this->assertStringContainsString("filename*=utf-8''", strtolower($r->headers->get('Content-Disposition')));
            $r->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.presentationml.presentation');
            $this->assertSame('DESCARGAR', DB::table('bitacora')->latest('id')->value('accion'));
        } finally {
            unlink($temp);
        }
    }

    public function test_application_registration_permission_can_be_granted_and_revoked_without_edit_permission(): void
    {
        $id = $this->benefit();
        $body = ['nombre' => 'Uso', 'fecha' => '2026-11-23', 'cantidad' => 1];
        $this->postJson('/api/beneficios/'.$id.'/aplicados', $body, $this->headers)->assertForbidden();
        $this->grant('BENEFICIOS.REGISTRAR');
        $app = $this->postJson('/api/beneficios/'.$id.'/aplicados', $body, $this->headers)->assertCreated()->json('dataResponse.id');
        $this->postJson('/api/beneficios-aplicados/'.$app, $body, $this->headers)->assertOk();
        $this->client->rol->permisos()->detach();
        $this->deleteJson('/api/beneficios-aplicados/'.$app, [], $this->headers)->assertForbidden();
        $this->grant('BENEFICIOS.REGISTRAR');
        $this->deleteJson('/api/beneficios-aplicados/'.$app, [], $this->headers)->assertOk();
    }

    public function test_new_catalog_references_prevent_physical_deletion(): void
    {
        $benefit = $this->benefit();
        $type = DB::table('beneficios')->where('id', $benefit)->value('tipo_beneficio_id');
        $this->deleteJson('/api/tipos-beneficio/'.$type, [], $this->admin)->assertStatus(409);
        $brand = DB::table('marcas')->insertGetId(['nombre' => 'Marca de evento']);
        $event = $this->event(['marca_ids' => [$brand]]);
        $this->deleteJson('/api/marcas/'.$brand, [], $this->admin)->assertStatus(409);
        $foreign = DB::table('embotelladores')->insertGetId(['nombre' => 'Ámbito de evento', 'estados' => '[]']);
        DB::table('eventos')->where('id', $event)->update(['ambito_id' => $foreign]);
        $this->deleteJson('/api/embotelladores/'.$foreign, [], $this->admin)->assertStatus(409);
    }

    private function event(array $extra = []): int
    {
        return $this->postJson('/api/eventos', $extra + ['nombre' => 'Partido', 'patrocinio_id' => $this->patrocinio, 'fecha_hora' => '2027-01-01T18:00:00-06:00'], $this->admin)->assertCreated()->json('dataResponse.id');
    }

    private function benefit(array $extra = []): int
    {
        return $this->postJson('/api/beneficios', $extra + ['nombre' => 'Boletos', 'patrocinio_id' => $this->patrocinio, 'tipo_beneficio_id' => DB::table('tipos_beneficio')->value('id'), 'disponibles' => 5, 'vigencia_inicio' => '2026-01-01', 'vigencia_fin' => '2027-12-31'], $this->admin)->assertCreated()->json('dataResponse.id');
    }

    private function doc(?int $event = null, ?UploadedFile $file = null): int
    {
        return $this->post('/api/documentos', ['nombre' => 'Archivo español', 'patrocinio_id' => $this->patrocinio, 'evento_id' => $event, 'categoria' => 'OTRO', 'archivo' => $file ?? UploadedFile::fake()->image('evidencia.png')], $this->admin)->assertCreated()->json('dataResponse.id');
    }

    public function test_event_dates_pairs_computed_states_reprogramming_and_filters(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 23));
        $body = ['nombre' => 'Partido', 'patrocinio_id' => $this->patrocinio, 'fecha_hora' => '2027-01-01T18:00:00-06:00'];
        $this->postJson('/api/eventos', $body + ['equipo_local' => 'A'], $this->admin)->assertUnprocessable()->assertJsonStructure(['errorMessageDTO' => ['errors' => ['equipo_visitante']]]);
        $this->postJson('/api/eventos', array_replace($body, ['fecha_hora' => '2027-01-01 18:00:00']), $this->admin)->assertUnprocessable();
        $id = $this->event();
        $this->getJson('/api/eventos/'.$id, $this->headers)->assertOk()->assertJsonPath('dataResponse.fecha_hora', '2027-01-02T00:00:00.000000Z')->assertJsonPath('dataResponse.estado', 'PROGRAMADO');
        $this->getJson('/api/eventos?desde=2027-01-02T00:00:00Z&estado=PROGRAMADO&per_page=1', $this->headers)->assertOk()->assertJsonPath('dataResponse.paginacion.total', 1);
        $this->getJson('/api/eventos?hasta=2026-12-01T00:00:00Z', $this->headers)->assertOk()->assertJsonPath('dataResponse.paginacion.total', 0);
        $this->travelTo(now()->setDate(2027, 1, 3));
        DB::table('personal_access_tokens')->update(['last_used_at' => now()]);
        $this->getJson('/api/eventos/'.$id, $this->headers)->assertJsonPath('dataResponse.estado', 'REALIZADO');
        $this->patchJson('/api/eventos/'.$id.'/estado', ['estado' => 'CANCELADO'], $this->admin)->assertJsonPath('dataResponse.estado', 'CANCELADO');
        $this->patchJson('/api/eventos/'.$id.'/estado', ['estado' => 'PROGRAMADO'], $this->admin)->assertJsonPath('dataResponse.estado', 'REALIZADO');
        $this->putJson('/api/eventos/'.$id, array_replace($body, ['fecha_hora' => '2028-01-01T00:00:00Z']), $this->admin)->assertOk()->assertJsonPath('dataResponse.estado', 'PROGRAMADO');
    }

    public function test_event_own_scope_and_module_consult_are_independent_of_sponsor_consult(): void
    {
        $foreign = DB::table('embotelladores')->insertGetId(['nombre' => 'Otro', 'estados' => '[]']);
        $event = $this->event(['ambito_id' => $foreign]);
        $this->getJson('/api/patrocinios/'.$this->patrocinio, $this->headers)->assertOk();
        $this->getJson('/api/eventos/'.$event, $this->headers)->assertNotFound();
        $this->getJson('/api/eventos?ambito_id='.$foreign, $this->headers)->assertJsonPath('dataResponse.paginacion.total', 0);
        $this->grant('PATROCINIOS.CONSULTAR');
        $this->getJson('/api/eventos/'.$event, $this->headers)->assertNotFound();
        $this->grant('EVENTOS.CONSULTAR');
        DB::table('patrocinios')->where('id', $this->patrocinio)->update(['estado' => 'BORRADOR']);
        $this->getJson('/api/eventos/'.$event, $this->headers)->assertOk();
        $restricted = ['Authorization' => 'Bearer '.$this->client->createToken('limitado', ['PATROCINIOS.CONSULTAR'])->plainTextToken];
        $this->getJson('/api/eventos/'.$event, $restricted)->assertNotFound();
    }

    public function test_event_images_are_private_scoped_limited_and_removed_without_orphans(): void
    {
        $event = $this->event();
        for ($i = 0; $i < 20; $i++) $this->post('/api/eventos/'.$event.'/imagenes', ['archivo' => UploadedFile::fake()->image('imagen.png')], $this->admin)->assertCreated();
        $this->post('/api/eventos/'.$event.'/imagenes', ['archivo' => UploadedFile::fake()->image('extra.png')], $this->admin)->assertStatus(409);
        $image = DB::table('evento_imagenes')->first();
        $url = '/api/eventos/'.$event.'/imagenes/'.$image->id;
        $this->get($url)->assertUnauthorized();
        $this->get($url, $this->headers)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $other = $this->event();
        $this->get('/api/eventos/'.$other.'/imagenes/'.$image->id, $this->admin)->assertNotFound();
        $this->deleteJson($url, [], $this->admin)->assertOk();
        Storage::disk('local')->assertMissing($image->archivo_path);
        $this->assertCount(19, Storage::disk('local')->allFiles());
    }

    public function test_hitos_can_be_retired_and_restored_by_granular_permission(): void
    {
        $body = ['nombre' => 'Entrega', 'fecha' => '2026-12-01', 'tipo' => 'ENTREGA', 'patrocinio_id' => $this->patrocinio];
        $id = $this->postJson('/api/hitos', $body, $this->admin)->assertCreated()->json('dataResponse.id');
        $this->grant('HITOS.RETIRAR');
        $this->patchJson('/api/hitos/'.$id.'/estado', ['activo' => false], $this->headers)->assertOk();
        $this->getJson('/api/hitos', $this->headers)->assertJsonPath('dataResponse.paginacion.total', 0);
        $this->getJson('/api/hitos?activo=0', $this->headers)->assertForbidden();
        $this->patchJson('/api/hitos/'.$id.'/estado', ['activo' => true], $this->headers)->assertOk();
        $this->getJson('/api/hitos?desde=2026-12-01&hasta=2026-12-01', $this->headers)->assertJsonPath('dataResponse.paginacion.total', 1);
        $this->deleteJson('/api/hitos/'.$id, [], $this->admin)->assertStatus(405);
    }

    public function test_benefit_limits_update_delete_expiry_and_summary(): void
    {
        $id = $this->benefit();
        $body = ['nombre' => 'Aplicación', 'fecha' => '2026-11-23', 'cantidad' => 3];
        $applied = $this->postJson('/api/beneficios/'.$id.'/aplicados', $body, $this->admin)->assertCreated()->json('dataResponse.id');
        $this->postJson('/api/beneficios/'.$id.'/aplicados', $body, $this->admin)->assertUnprocessable()->assertJsonStructure(['errorMessageDTO' => ['errors' => ['cantidad']]]);
        $this->postJson('/api/beneficios-aplicados/'.$applied, array_replace($body, ['cantidad' => 5]), $this->admin)->assertOk();
        $this->getJson('/api/patrocinios/'.$this->patrocinio, $this->admin)->assertJsonPath('dataResponse.beneficios_total', 1)->assertJsonPath('dataResponse.beneficios_agotados', 1)->assertJsonPath('dataResponse.avance_beneficios', 100);
        $this->postJson('/api/beneficios/'.$id.'/aplicados', array_replace($body, ['fecha' => '2028-01-01', 'cantidad' => 1]), $this->admin)->assertUnprocessable();
        $this->patchJson('/api/beneficios/'.$id.'/estado', ['activo' => false], $this->admin)->assertOk();
        $this->postJson('/api/beneficios-aplicados/'.$applied, $body, $this->admin)->assertStatus(409);
        $this->getJson('/api/patrocinios/'.$this->patrocinio, $this->admin)->assertJsonPath('dataResponse.beneficios_total', 0)->assertJsonPath('dataResponse.avance_beneficios', 0);
        $this->patchJson('/api/beneficios/'.$id.'/estado', ['activo' => true], $this->admin)->assertOk();
        $this->deleteJson('/api/beneficios-aplicados/'.$applied, [], $this->admin)->assertOk();
        $this->getJson('/api/beneficios', $this->admin)->assertJsonPath('dataResponse.beneficios.0.usados', 0);
    }

    public function test_application_files_cleanup_and_scope_of_associated_event(): void
    {
        $id = $this->benefit(); $event = $this->event();
        $body = ['nombre' => 'Uso', 'fecha' => '2026-11-23', 'cantidad' => 1, 'evento_id' => $event];
        $applied = $this->post('/api/beneficios/'.$id.'/aplicados', $body + ['imagen' => UploadedFile::fake()->image('imagen.png'), 'documento' => UploadedFile::fake()->image('evidencia.png')], $this->admin)->assertCreated()->json('dataResponse.id');
        $row = DB::table('beneficios_aplicados')->find($applied);
        $this->post('/api/beneficios-aplicados/'.$applied, $body + ['quitar_imagen' => 1], $this->admin)->assertOk();
        Storage::disk('local')->assertMissing($row->imagen_path);
        Storage::disk('local')->assertExists($row->documento_path);
        $foreign = DB::table('embotelladores')->insertGetId(['nombre' => 'Privado', 'estados' => '[]']);
        DB::table('eventos')->where('id', $event)->update(['ambito_id' => $foreign]);
        $this->getJson('/api/beneficios/'.$id.'/aplicados', $this->headers)->assertJsonCount(0, 'dataResponse.aplicados');
        $this->get('/api/beneficios-aplicados/'.$applied.'/documento', $this->headers)->assertNotFound();
        $this->grant('BENEFICIOS.CONSULTAR');
        $this->get('/api/beneficios-aplicados/'.$applied.'/documento', $this->headers)->assertOk();
        $this->deleteJson('/api/beneficios-aplicados/'.$applied, [], $this->admin)->assertOk();
        Storage::disk('local')->assertMissing($row->documento_path);
    }

    public function test_document_inline_download_extra_permissions_and_immediate_revocation(): void
    {
        $doc = $this->doc();
        $url = '/api/documentos/'.$doc.'/archivo';
        $this->get($url, $this->headers)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get($url.'?descargar=1', $this->headers)->assertForbidden();
        $body = ['nombre' => 'Cliente', 'usuario' => $this->client->usuario, 'email' => $this->client->email, 'rol_id' => $this->client->rol_id];
        $this->putJson('/api/usuarios/'.$this->client->id, $body + ['permisos_extra' => ['DOCUMENTOS.DESCARGAR']], $this->admin)->assertOk()->assertJsonPath('dataResponse.permisos_extra', ['DOCUMENTOS.DESCARGAR']);
        $this->get($url.'?descargar=1', $this->headers)->assertOk();
        $this->assertSame('DESCARGAR', DB::table('bitacora')->latest('id')->value('accion'));
        $this->getJson('/api/me', $this->headers)->assertOk()->assertJsonPath('dataResponse.usuario.permisos.12.permisos.descargar', true);
        $this->putJson('/api/usuarios/'.$this->client->id, $body, $this->admin)->assertOk()->assertJsonCount(1, 'dataResponse.permisos_extra');
        $this->putJson('/api/usuarios/'.$this->client->id, $body + ['permisos_extra' => ['EVENTOS.CREAR']], $this->admin)->assertUnprocessable();
        $this->putJson('/api/usuarios/'.$this->client->id, $body + ['permisos_extra' => []], $this->admin)->assertOk();
        $this->get($url.'?descargar=1', $this->headers)->assertForbidden();
        $this->grant('DOCUMENTOS.DESCARGAR');
        $this->get($url.'?descargar=1', $this->headers)->assertOk();
        $this->patchJson('/api/documentos/'.$doc.'/estado', ['estado' => 'RETIRADO'], $this->admin)->assertOk();
        $this->get($url, $this->headers)->assertNotFound();
    }

    public function test_documents_require_both_scopes_and_validate_real_file_content(): void
    {
        $event = $this->event(); $doc = $this->doc($event);
        $foreign = DB::table('embotelladores')->insertGetId(['nombre' => 'Privado', 'estados' => '[]']);
        DB::table('eventos')->where('id', $event)->update(['ambito_id' => $foreign]);
        $this->getJson('/api/documentos', $this->headers)->assertJsonPath('dataResponse.paginacion.total', 0);
        $this->get('/api/documentos/'.$doc.'/archivo', $this->headers)->assertNotFound();
        $this->grant('DOCUMENTOS.CONSULTAR');
        $this->get('/api/documentos/'.$doc.'/archivo', $this->headers)->assertOk();
        $this->post('/api/documentos/'.$doc.'/archivo', ['archivo' => UploadedFile::fake()->createWithContent('falso.pptx', 'no es un pptx')], $this->admin)->assertUnprocessable();
        $this->post('/api/documentos/'.$doc.'/archivo', ['archivo' => UploadedFile::fake()->create('grande.pdf', 20481, 'application/pdf')], $this->admin)->assertUnprocessable();
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->deleteJson('/api/documentos/'.$doc, [], $this->admin)->assertStatus(405);
    }

    public function test_sponsor_overlap_sort_filters_and_configuration_never_expand_scope(): void
    {
        DB::table('patrocinios')->where('id', $this->patrocinio)->update(['vigencia_inicio' => '2026-11-01', 'vigencia_fin' => '2026-12-01', 'inversion' => 20]);
        $this->getJson('/api/patrocinios?vigencia_desde=2026-12-01&vigencia_hasta=2026-12-31&orden=-inversion', $this->headers)->assertOk()->assertJsonPath('dataResponse.paginacion.total', 1);
        $this->getJson('/api/patrocinios?vigencia_desde=2027-01-01', $this->headers)->assertJsonPath('dataResponse.paginacion.total', 0);
        $this->getJson('/api/patrocinios?orden=nombre;DROP', $this->admin)->assertUnprocessable();
        $this->getJson('/api/configuracion', $this->headers)->assertJsonPath('dataResponse.visibilidad_por_embotellador', false);
        $this->putJson('/api/configuracion', ['visibilidad_por_embotellador' => true], $this->headers)->assertForbidden();
        $this->grant('CONFIGURACION.EDITAR');
        $this->putJson('/api/configuracion', ['visibilidad_por_embotellador' => true], $this->headers)->assertOk();
        DB::table('patrocinios')->where('id', $this->patrocinio)->update(['estado' => 'BORRADOR']);
        $this->getJson('/api/patrocinios/'.$this->patrocinio, $this->headers)->assertNotFound();
    }
}
