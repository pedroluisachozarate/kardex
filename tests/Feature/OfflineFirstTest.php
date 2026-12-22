<?php

namespace Tests\Feature;

use App\Http\Controllers\MobileSyncController;
use App\Livewire\ProjectWorkspace;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Equipment;
use App\Models\Intervention;
use App\Models\MobileDraft;
use App\Models\Photo;
use App\Models\Project;
use App\Models\User;
use App\Services\Device\DeviceProfile;
use App\Services\Device\Outbox;
use App\Services\KardexPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class OfflineFirstTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        DB::setDefaultConnection('sqlite');
        foreach (array_keys(DB::getConnections()) as $name) {
            if (str_starts_with($name, 'profile_')) {
                DB::purge($name);
            }
        }
        parent::tearDown();
    }

    private function person(string $role = 'tecnico'): User
    {
        return User::factory()->create(['role' => $role, 'active' => true, 'must_change_password' => false]);
    }

    private function fixture(): array
    {
        $tech = $this->person();
        $p = Project::create(['client_id' => Client::create(['name' => 'Cliente'])->id, 'name' => 'Asignado', 'description' => 'S', 'next_kardex' => 2]);
        $p->users()->attach($tech);
        $t = $p->templates()->create(['name' => 'Equipo', 'fields' => [], 'preventive' => ['Inspección'], 'corrective' => []]);
        $a = $p->assets()->create(['equipment_id' => Equipment::create(['name' => 'Motor'])->id, 'template_id' => $t->id,
            'number' => 1, 'next_intervention' => 2, 'technical_data' => []]);
        $i = $a->interventions()->create(['number' => 1, 'type' => 'preventivo', 'date' => today(), 'created_by' => $tech->id]);
        $i->activities()->create(['name' => 'Inspección']);
        $token = app(MobileSyncController::class)->credentials($tech)['token'];

        return [$tech, $p, $i->fresh(), ['Authorization' => 'Bearer '.$token]];
    }

    private function payload(Intervention $i): array
    {
        return ['uuid' => (string) Str::uuid(), 'project_id' => $i->asset->project_id, 'template_id' => $i->asset->template_id,
            'template_version' => $i->asset->template->syncVersion(), 'asset_id' => $i->asset->id, 'intervention_id' => $i->id,
            'version' => $i->version, 'type' => $i->type, 'date' => today()->toDateString(), 'review' => false,
            'conclusions' => 'Completado', 'activities' => [['result' => 'realizado', 'photos' => []]],
            'measurements' => [['name' => 'Voltaje', 'value' => '12', 'unit' => 'V']],
            'parts' => [['name' => 'Cable', 'quantity' => 1, 'status' => 'cambiado']]];
    }

    public function test_online_handover_preserves_offline_changes_and_photos_as_a_conflict(): void
    {
        Storage::fake('local');
        [$tech, $project, $record, $headers] = $this->fixture();
        $a = $headers + ['X-Kardex-Device' => (string) Str::uuid()];
        $b = $headers + ['X-Kardex-Device' => (string) Str::uuid()];
        $this->postJson('/api/mobile/records/1/reserve', [], $a)->assertOk()->assertJsonPath('reserved_here', true);
        $old = $this->payload($record);
        $old['observations'] = 'Trabajo sin conexión';
        $photo = (string) Str::uuid();
        $old['activities'][0]['photos'][] = $photo;
        for ($n = 0; $n < 2; $n++) {
            $this->postJson('/api/mobile/records/1/reserve', [], $b)->assertOk()
                ->assertJsonPath('reserved_here', true)->assertJsonPath('version', $record->version + 1);
        }
        $this->postJson('/api/mobile/replica', ['pending' => []], $a)->assertOk()
            ->assertJsonPath('projects.0.assets.0.interventions.0.reserved_here', false);
        $this->postJson('/api/mobile/records/1/finish', ['version' => $record->version], $a)->assertJsonPath('released', false);
        $this->postJson('/api/mobile/records/1/technical', ['technical' => [], 'version' => $record->version], $a)->assertStatus(409);
        $this->postJson('/api/mobile/changes', $this->payload($record->fresh()), $b)->assertOk()->assertJsonPath('conflict', false);
        $this->post('/api/mobile/evidence', ['uuid' => $photo, 'project_id' => $project->id,
            'photo' => UploadedFile::fake()->image('offline.jpg')], $a)->assertOk();
        $receipt = $this->postJson('/api/mobile/changes', $old, $a)->assertOk()->assertJsonPath('conflict', true)->json();
        $this->postJson('/api/mobile/changes', $old, $a)->assertExactJson($receipt);
        $this->assertNull($record->fresh()->reserved_by);
        $this->assertSame('Completado', $record->fresh()->conclusions);
        $this->assertNull($record->fresh()->observations);
        $copy = DB::table('sync_operations')->where('uuid', $old['uuid'])->value('payload');
        $this->assertSame('Trabajo sin conexión', json_decode($copy, true)['observations']);
        $supervisor = $this->person('supervisor');
        $project->users()->attach($supervisor);
        $this->actingAs($supervisor)->get(route('conflicts.photo', [$record, $photo]))->assertOk();
    }

    public function test_legacy_reservation_recovery_and_mobile_logout(): void
    {
        [$tech, $project, $record, $headers] = $this->fixture();
        $record->update(['reserved_by' => $tech->id, 'reservation_device' => null]);
        $a = $headers + ['X-Kardex-Device' => (string) Str::uuid()];
        $v = $this->postJson('/api/mobile/records/1/reserve', [], $a)->assertOk()->assertJsonPath('reserved_here', true)->json('version');
        $other = $this->person();
        $project->users()->attach($other);
        $otherHeaders = ['Authorization' => 'Bearer '.app(MobileSyncController::class)->credentials($other)['token']];
        $this->postJson('/api/mobile/records/1/reserve', [], $otherHeaders)->assertJsonPath('reserved_here', false);
        $this->assertSame($tech->id, $record->fresh()->reserved_by);
        $this->postJson('/api/mobile/records/1/finish', ['version' => $v], $a)->assertJsonPath('released', true);
        $this->assertNull($record->fresh()->reserved_by);
        $this->postJson('/api/mobile/records/1/reserve', [], $a)->assertOk();
        $this->postJson('/api/mobile/logout', [], $a)->assertNoContent();
        $this->assertNull($record->fresh()->reserved_by);
    }

    public function test_web_close_releases_only_clean_editor_and_logout_releases_own_web_reservation(): void
    {
        [$tech, $project, $record, $headers] = $this->fixture();
        $this->postJson('/api/mobile/records/1/reserve', [], $headers)->assertOk();
        $this->actingAs($tech);
        Livewire::test(ProjectWorkspace::class, ['project' => $project])->call('openRecord', $record->id)
            ->assertSet('modal', 'edit')->call('closeModal');
        $this->assertNull($record->fresh()->reserved_by);
        Livewire::test(ProjectWorkspace::class, ['project' => $project])->call('openRecord', $record->id)
            ->set('form.observations', 'Sin guardar')->call('closeModal');
        $this->assertSame($tech->id, $record->fresh()->reserved_by);
        $this->post('/logout')->assertRedirect();
        $this->assertNull($record->fresh()->reserved_by);
    }

    public function test_app_recovers_legacy_version_before_edit_and_never_releases_a_pending_save(): void
    {
        Storage::fake('local');
        [$tech, $project, $record, $headers] = $this->fixture();
        $record->update(['reserved_by' => $tech->id]);
        $before = $this->postJson('/api/mobile/replica', ['pending' => []], $headers)->json();
        $headers['X-Kardex-Device'] = (string) Str::uuid();
        $reservation = $this->postJson('/api/mobile/records/1/reserve', [], $headers)->assertOk()->json();
        $after = $this->postJson('/api/mobile/replica', ['pending' => []], $headers)->json();
        auth()->forgetUser();
        config(['mobile.enabled' => true, 'mobile.server_url' => 'https://kardex.example']);
        Storage::disk('local')->put('profiles/'.$tech->id.'.installation', $headers['X-Kardex-Device']);
        Http::fake(['*/replica' => Http::sequence()->push($before)->push($after),
            '*/reserve' => Http::response($reservation), '*/finish' => Http::response(['released' => true])]);
        $this->withSession(['mobile.owner' => $tech->id, 'mobile.user' => $tech->only('id','name','role'),
            'mobile.token' => Crypt::encryptString('token')])->get('/mobile')->assertRedirect('/');
        DB::setDefaultConnection('profile_'.$tech->id);
        $local = Project::findOrFail($project->id);
        Livewire::test(ProjectWorkspace::class, ['project' => $local])->call('openRecord', 1)
            ->assertSet('modal', 'edit')->assertSet('editorVersion', $reservation['version'])
            ->set('form.observations', 'Pendiente tras actualizar')->call('saveCurrentMaintenance')->assertHasNoErrors();
        $uuid = Intervention::first()->pending_uuid;
        $this->assertNotNull($uuid);
        Livewire::test(ProjectWorkspace::class, ['project' => $local])->call('openRecord', 1)
            ->assertSet('modal', 'edit')->call('closeModal');
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/finish'));
        $this->assertSame($uuid, Intervention::first()->pending_uuid);
        $this->assertSame('Pendiente tras actualizar', Intervention::first()->observations);
        DB::setDefaultConnection('sqlite');
    }

    public function test_possible_duplicate_waits_for_assigned_supervisor_and_replays_once(): void
    {
        [$tech, $p, $i, $headers] = $this->fixture();
        $i->asset->equipment->update(['serial' => 'AB 123']);
        $supervisor = $this->person('supervisor');
        $p->users()->attach($supervisor);
        $d = array_replace($this->payload($i), ['asset_id' => null, 'intervention_id' => null,
            'technical' => [null, null, 'ab123', 'XX']]);
        $url = '/device/reviews/'.$d['uuid'];
        for ($n = 0; $n < 2; $n++) {
            $this->postJson('/api/mobile/changes', $d, $headers)->assertStatus(409)->assertJsonPath('duplicate_pending', true);
        }
        $this->assertDatabaseCount('equipment_reviews', 1);
        $this->assertSame(1, $p->assets()->count());
        $this->actingAs($tech)->postJson($url, ['asset' => 0])->assertForbidden();
        $this->actingAs($supervisor)->get('/proyectos/'.$p->id)->assertOk()->assertSee('Posible equipo duplicado');
        $this->postJson($url, ['asset' => 999])->assertStatus(422);
        $this->postJson($url, ['asset' => $i->asset->id])->assertOk();
        $answer = $this->postJson('/api/mobile/changes', $d, $headers)->assertOk()
            ->assertJsonPath('number', 2)->assertJsonPath('asset_id', $i->asset->id)->json();
        $this->postJson('/api/mobile/changes', $d, $headers)->assertExactJson($answer);
        $this->assertSame(1, $p->assets()->count());
        $this->assertSame(2, Intervention::count());
        $this->assertDatabaseCount('equipment_reviews', 0);
    }

    public function test_duplicate_receipt_moves_local_maintenance_without_deleting_pending_work(): void
    {
        Storage::fake('local');
        [$tech, $p, $i] = $this->fixture();
        $this->actingAs($tech)->withSession(['mobile.owner' => $tech->id, 'mobile.token' => Crypt::encryptString('token')]);
        config(['mobile.enabled' => true, 'mobile.server_url' => 'https://kardex.example']);
        $i->asset->update(['remote_id' => 45, 'next_intervention' => 1000000000]);
        $i->update(['remote_id' => 19]);
        $asset = $p->assets()->create(['equipment_id' => Equipment::create(['name' => 'Nuevo'])->id,
            'template_id' => $i->asset->template_id, 'number' => 1000000000, 'technical_data' => []]);
        foreach ([1, 2] as $n) {
            $local[$n] = $asset->interventions()->create(['created_by' => $tech->id, 'number' => $n,
                'type' => 'preventivo', 'date' => today(), 'conclusions' => 'Prueba '.$n]);
            DeviceProfile::queue($local[$n], false);
        }
        $uuid = $local[1]->pending_uuid;
        Http::fake(['*/changes' => Http::sequence()->push(['uuid' => $uuid, 'duplicate_pending' => true], 409)
            ->push(['uuid' => $uuid, 'asset_id' => 45, 'asset_number' => 1, 'intervention_id' => 20, 'number' => 2,
                'version' => 1, 'photos' => [], 'conflict' => false, 'status' => 'borrador'])]);
        $this->assertFalse(app(Outbox::class)->send($local[1]));
        $this->assertSame($uuid, $local[1]->fresh()->pending_uuid);
        $this->assertTrue(app(Outbox::class)->send($local[1]->fresh()));
        $this->assertSame(1, $p->assets()->count());
        $this->assertSame(3, $i->asset->interventions()->count());
        $this->assertSame(20, $local[1]->fresh()->remote_id);
        $this->assertSame($local[2]->pending_uuid, $local[2]->fresh()->pending_uuid);
        $this->assertSame('Prueba 2', $local[2]->fresh()->conclusions);
    }

    public function test_existing_record_is_writable_offline_only_on_reserved_profile_and_technical_data_is_locked(): void
    {
        Storage::fake('local');
        [$tech, $p, $i, $headers] = $this->fixture();
        $headers['X-Kardex-Device'] = (string) Str::uuid();
        $this->postJson('/api/mobile/records/1/reserve', [], $headers)->assertOk();
        $snapshot = $this->postJson('/api/mobile/replica', ['pending' => []], $headers)->assertOk()->json();
        auth()->forgetUser();
        config(['mobile.enabled' => true, 'mobile.server_url' => 'https://kardex.example']);
        Storage::disk('local')->put('profiles/'.$tech->id.'.installation', $headers['X-Kardex-Device']);
        Http::fake(['*/replica' => Http::sequence()->push($snapshot)->pushFailedConnection()]);
        $this->withSession(['mobile.owner' => $tech->id, 'mobile.user' => $tech->only('id','name','role'),
            'mobile.token' => Crypt::encryptString('token')])->get('/mobile')->assertRedirect('/');
        $this->postJson('/device/sync?editing=1')->assertOk()->assertJsonPath('online', false)
            ->assertJsonPath('editor.writable', true)->assertJsonPath('editor.provisional', false);
        DB::setDefaultConnection('profile_'.$tech->id);
        $project = Project::findOrFail($p->id);
        Livewire::test(ProjectWorkspace::class, ['project' => $project])->call('openRecord', 1)
            ->assertSet('modal', 'edit')->set('technical.0', 'Prohibido')->call('saveCurrentMaintenance')->assertHasErrors('technical');
        Livewire::test(ProjectWorkspace::class, ['project' => $project])->call('openRecord', 1)
            ->set('form.observations', 'Reservado sin red')->call('saveCurrentMaintenance')->assertHasNoErrors();
        $this->assertSame('Reservado sin red', Intervention::first()->observations);
        $this->assertNotNull(Intervention::first()->pending_uuid);
        DB::setDefaultConnection('sqlite');
    }

    public function test_push_is_atomic_and_idempotent_and_allocates_numbers_after_all_photos(): void
    {
        Storage::fake('local');
        [$tech, $p, $i, $h] = $this->fixture();
        $d = array_replace($this->payload($i), ['asset_id' => null, 'intervention_id' => null, 'review' => true]);
        $uuid = (string) Str::uuid();
        $d['activities'][0]['photos'][] = $uuid;
        $this->postJson('/api/mobile/changes', $d, $h)->assertStatus(409);
        $this->assertSame(1, Intervention::count());
        $this->post('/api/mobile/evidence', ['project_id' => $p->id, 'uuid' => $uuid,
            'photo' => UploadedFile::fake()->image('evidence.jpg')], $h)->assertOk();
        $r = $this->postJson('/api/mobile/changes', $d, $h)->assertOk()->assertJsonPath('status', 'revision')
            ->assertJsonPath('asset_number', 2)->assertJsonPath('number', 1)->json();
        $this->postJson('/api/mobile/changes', $d, $h)->assertExactJson($r);
        $this->assertSame(2, Intervention::count());
        $this->assertSame(1, Photo::count());
        $this->assertSame('Cable', Intervention::find($r['intervention_id'])->parts[0]['name']);
        $this->assertSame('12', Intervention::find($r['intervention_id'])->measurements[0]['value']);
        $d['asset_id'] = $r['asset_id'];
        $d['activities'][0]['photos'] = [];
        $d['uuid'] = (string) Str::uuid();
        $this->postJson('/api/mobile/changes', $d, $h)->assertOk()->assertJsonPath('number', 2);
        $this->assertSame(2, $p->assets()->count());
    }

    public function test_reservation_manual_release_and_conflict_keep_both_versions(): void
    {
        [$tech, $p, $i, $h] = $this->fixture();
        $other = $this->person();
        $supervisor = $this->person('supervisor');
        $p->users()->attach([$other->id, $supervisor->id]);
        $this->actingAs($tech)->get(route('interventions.show', $i))->assertOk();
        $this->assertSame($tech->id, $i->fresh()->reserved_by);
        $this->actingAs($other)->get(route('interventions.show', $i))->assertSee('En edición por')->assertSee($tech->name)->assertSee('Consultar Kardex');
        $this->patch(route('interventions.update', $i), ['date' => today()->toDateString()])->assertStatus(409);
        $this->post(route('interventions.unlock', $i))->assertForbidden();
        $this->actingAs($supervisor)->post(route('interventions.unlock', $i))->assertRedirect();
        $this->assertNull($i->fresh()->reserved_by);
        $d = $this->payload($i);
        $this->postJson('/api/mobile/changes', $d, $h)->assertOk()->assertJsonPath('conflict', true);
        $this->postJson('/api/mobile/changes', $d, $h)->assertOk()->assertJsonPath('conflict', true);
        $this->assertNull($i->fresh()->conclusions);
        $this->assertDatabaseCount('sync_operations', 1);
        $this->actingAs($supervisor)->get(route('interventions.show', $i))->assertOk()->assertSee('Conflicto – revisar')->assertSee('Completado');
    }

    public function test_pull_filters_projects_and_discarded_changes_are_audited_once(): void
    {
        [$tech, $p, $i, $h] = $this->fixture();
        Project::create(['client_id' => $p->client_id, 'name' => 'Privado', 'description' => 'S']);
        $snapshot = $this->postJson('/api/mobile/replica', ['pending' => []], $h)->assertOk()
            ->assertJsonCount(1, 'projects')->assertJsonPath('projects.0.assets.0.interventions.0.activities.0.name', 'Inspección')->json();
        $this->assertStringNotContainsString('password', json_encode($snapshot));
        $this->postJson('/api/mobile/replica', ['pending' => [], 'digest' => $snapshot['digest']], $h)->assertJsonMissingPath('projects');
        $p->users()->detach($tech);
        $request = ['pending' => [['uuid' => (string) Str::uuid(), 'project_id' => $p->id]]];
        $this->postJson('/api/mobile/replica', $request, $h)->assertJsonCount(0, 'projects')
            ->assertJsonPath('discarded.0', $request['pending'][0]['uuid']);
        $this->postJson('/api/mobile/replica', $request, $h)->assertOk();
        $this->assertSame(1, AuditLog::where('action', 'Cambio local descartado')->count());
        $tech->update(['active' => false]);
        $request['pending'][0]['uuid'] = (string) Str::uuid();
        $this->postJson('/api/mobile/replica', $request, $h)->assertForbidden()->assertJsonPath('purge', true)->assertJsonMissingPath('projects');
        $this->postJson('/api/mobile/changes', $this->payload($i), $h)->assertForbidden();
        $this->assertSame(2, AuditLog::where('action', 'Cambio local descartado')->count());
    }

    public function test_project_revocation_requires_audit_confirmation_and_keeps_the_other_project(): void
    {
        Storage::fake('local');
        [$tech, $project, $i, $headers] = $this->fixture();
        $second = Project::create(['client_id' => $project->client_id, 'name' => 'Vigente', 'description' => 'S']);
        $second->users()->attach($tech);
        $snapshot = $this->postJson('/api/mobile/replica', ['pending' => []], $headers)->assertOk()->json();
        $project->users()->detach($tech);
        $uuid = (string) Str::uuid();
        $revoked = $this->postJson('/api/mobile/replica', ['pending' => [['uuid' => $uuid, 'project_id' => $project->id]]], $headers)
            ->assertJsonPath('discarded.0', $uuid)->assertJsonCount(1, 'assigned')->json();
        auth()->forgetUser();
        config(['mobile.enabled' => true, 'mobile.server_url' => 'https://kardex.example']);
        Http::fake(['*/replica' => Http::sequence()
            ->push($snapshot)
            ->push(['user_id' => $tech->id, 'assigned' => [], 'digest' => $snapshot['digest']])
            ->push(array_replace($revoked, ['discarded' => []]))
            ->push($revoked)]);
        $this->withSession(['mobile.owner' => $tech->id, 'mobile.user' => $tech->only('id', 'name', 'role'),
            'mobile.token' => Crypt::encryptString('token')])->get('/mobile')->assertRedirect('/');
        $db = DB::connection('profile_'.$tech->id);
        $db->table('interventions')->update(['pending_uuid' => $uuid]);
        $this->postJson('/device/sync')->assertJsonPath('retry', true);
        $this->assertSame(2, $db->table('projects')->count());
        $this->postJson('/device/sync')->assertJsonPath('retry', true);
        $this->assertSame($uuid, $db->table('interventions')->value('pending_uuid'));
        $this->postJson('/device/sync')->assertJsonPath('removed.0', $project->id)->assertJsonPath('pending', 0);
        $this->assertSame([$second->id], $db->table('projects')->pluck('id')->all());
        $this->assertSame(0, $db->table('equipment')->count());
        $this->assertSame(0, $db->table('activities')->count());
        $this->get('/proyectos')->assertOk()->assertSee('Vigente')->assertDontSee('Asignado');
    }

    public function test_real_handoff_maintains_an_isolated_replica_using_the_main_screens(): void
    {
        Storage::fake('local');
        [$tech, $p, $i, $h] = $this->fixture();
        $snapshot = $this->postJson('/api/mobile/replica', ['pending' => []], $h)->assertOk()->json();
        auth()->forgetUser();
        $state = Str::random(64);
        config(['mobile.enabled' => true, 'mobile.desktop_runtime' => true, 'mobile.server_url' => 'https://kardex.example']);
        Http::fake(['*/handoff' => Http::response(['token' => 'device-token', 'user' => $tech->only('id', 'name', 'role')]),
            '*/replica' => Http::response($snapshot)]);
        $this->withSession(['mobile.app_state' => $state])->get('/mobile/handoff?state='.$state.'&code='.Str::random(64))
            ->assertRedirect('/')->assertSessionHas('mobile.owner', $tech->id);
        $this->assertSame('device-token', Crypt::decryptString(session('mobile.token')));
        $this->get('/proyectos')->assertOk()->assertSee('Asignado')->assertDontSee('Liberar espacio')->assertDontSee('Descargar mis proyectos');
        $this->get('/proyectos/'.$p->id)->assertOk()->assertSee('Motor')->assertSee('Agregar equipo');
        $this->get('/mobile/offline')->assertNotFound();
        $this->assertSame(1, DB::connection('profile_'.$tech->id)->table('activities')->count());
        $this->assertSame(1, Intervention::count());
    }

    public function test_lost_acknowledgement_replays_same_attempt_preserving_later_edits(): void
    {
        [$tech, $p, $i] = $this->fixture();
        $this->actingAs($tech)->withSession(['mobile.owner' => $tech->id, 'mobile.token' => Crypt::encryptString('token')]);
        config(['mobile.enabled' => true, 'mobile.server_url' => 'https://kardex.example']);
        $i->asset->update(['remote_id' => 8]);
        $i->update(['remote_id' => 4]);
        DeviceProfile::queue($i, false);
        $first = $i->pending_uuid;
        $answer = ['uuid' => $first, 'intervention_id' => 4, 'asset_id' => 8, 'number' => 1, 'asset_number' => 1,
            'status' => 'borrador', 'version' => 2, 'photos' => [], 'conflict' => false];
        $attempts = 0;
        Http::fake(function ($request) use (&$attempts, $answer, $first) {
            $this->assertSame($first, $request['uuid']);
            if (++$attempts === 1) {
                throw new ConnectionException('offline');
            }

            return Http::response($answer);
        });
        try {
            app(Outbox::class)->send($i);
            $this->fail('Expected connection error');
        } catch (ConnectionException) {
            $this->assertSame($first, $i->fresh()->pending_uuid);
        }
        $i->update(['conclusions' => 'Segunda edición']);
        DeviceProfile::queue($i, true);
        app(Outbox::class)->send($i);
        $this->assertSame($i->pending_uuid, $i->fresh()->pending_uuid);
        $this->assertSame('Segunda edición', $i->fresh()->conclusions);
        $this->assertSame('Pendiente de envío', $i->fresh()->status_label);
        $this->assertSame(2, $i->fresh()->version);
    }

    public function test_seven_day_cutoff_permissions(): void
    {
        Storage::fake('local');
        [$tech, $p, $i] = $this->fixture();
        $this->actingAs($tech)->withSession(['mobile.owner' => $tech->id]);
        config(['mobile.enabled' => true]);
        DB::table('device_state')->insert(['user_id' => $tech->id, 'verified_at' => now()->subDays(5)]);
        $this->assertTrue(DeviceProfile::state()['warning']);
        $this->assertTrue(DeviceProfile::canEdit($i));
        $this->assertSame('Provisional', $i->number_label);
        $this->assertSame('Provisional', $i->asset->kardex_code);
        $i->update(['remote_id' => 23]);
        $this->assertFalse(DeviceProfile::canEdit($i));
        $i->update(['created_by' => $this->person()->id]);
        $this->assertFalse(DeviceProfile::canEdit($i));
        $i->update(['reserved_by' => $tech->id]);
        $this->assertFalse(DeviceProfile::canEdit($i));
        $i->update(['reservation_device' => 'here']);
        $this->assertTrue(DeviceProfile::canEdit($i));
        $this->travel(2)->days();
        $this->assertFalse(DeviceProfile::canEdit($i));
        $this->postJson('/device/clean')->assertNotFound();
    }

    public function test_native_livewire_saves_and_queues_review_without_connectivity(): void
    {
        Storage::fake('local');
        [$tech, $p, $original, $h] = $this->fixture();
        $snapshot = $this->postJson('/api/mobile/replica', ['pending' => []], $h)->assertOk()->json();
        auth()->forgetUser();
        $state = Str::random(64);
        config(['mobile.enabled' => true, 'mobile.server_url' => 'https://kardex.example']);
        $online = true;
        Http::fake(function ($request) use (&$online, $snapshot, $tech) {
            if (! $online) {
                throw new ConnectionException('offline');
            }

            return Http::response(str_ends_with($request->url(), '/handoff') ?
                ['token' => 'secret', 'user' => $tech->only('id', 'name', 'role')] : $snapshot);
        });
        $this->withSession(['mobile.app_state' => $state])->get('/mobile/handoff?state='.$state.'&code='.Str::random(64))->assertRedirect('/');
        $online = false;
        $this->postJson('/device/sync')->assertOk()->assertJsonPath('online', false)->assertJsonPath('expired', false);
        $db = DB::connection('profile_'.$tech->id);
        // Livewire::test bypasses web middleware; explicitly select the device connection.
        DB::setDefaultConnection('profile_'.$tech->id);
        $project = Project::on('profile_'.$tech->id)->findOrFail($p->id);
        $bucket = $original->asset->template_id.'_preventivo';
        Livewire::test(ProjectWorkspace::class, ['project' => $project])
            ->call('open', 'asset')->set('technical.0', 'Marca nueva')
            ->set('form.conclusions', 'OK')->set("activityData.$bucket.0.result", 'realizado')
            ->call('addLine', 'measurements')->set('form.measurements.0.name', 'Voltaje')->set('form.measurements.0.value', '24')
            ->call('saveCurrentMaintenance', true)->assertHasNoErrors()->assertSee('Pendiente de envío')->assertSee('Provisional');
        $this->assertSame(1, $db->table('interventions')->whereNotNull('pending_uuid')->count());
        $this->assertSame(1, Intervention::on('sqlite')->count());
        $this->postJson('/device/sync')->assertJsonPath('pending', 1);
        $this->get('/intervenciones/2/imprimir')->assertOk()->assertHeader('content-type', 'application/pdf');
        Livewire::test(ProjectWorkspace::class, ['project' => $project])->call('openRecord', 1)->assertSet('modal', 'view');
        $this->post('/logout')->assertSessionHasErrors('review');
        $this->assertSame($tech->id, session('mobile.owner'));
        $this->travel(7)->days();
        $this->postJson('/device/sync')->assertJsonPath('expired', true)->assertJsonPath('pending', 1);
        Livewire::test(ProjectWorkspace::class, ['project' => $project])->call('openRecord', 1)->assertSet('modal', 'view');
        DB::setDefaultConnection('sqlite');
    }

    public function test_migration_precedes_new_work_and_disabled_profile_is_erased_only_on_authenticated_response(): void
    {
        Storage::fake('local');
        [$tech, $p, $i, $h] = $this->fixture();
        $snapshot = $this->postJson('/api/mobile/replica', ['pending' => []], $h)->assertOk()->json();
        auth()->forgetUser();
        $draft = MobileDraft::create(['id' => (string) Str::uuid(), 'owner_id' => $tech->id, 'payload' => ['project_id' => $p->id], 'photos' => []]);
        config(['mobile.enabled' => true, 'mobile.server_url' => 'https://kardex.example']);
        $mode = 'offline';
        Http::fake(function ($request) use (&$mode, $snapshot, $tech, $draft) {
            if ($mode === 'offline') {
                throw new ConnectionException('offline');
            }
            if ($mode === 'purge') {
                return Http::response(['purge' => true, 'user_id' => $tech->id], 403);
            }
            if (str_ends_with($request->url(), '/drafts')) {
                return Http::response(['intervention_id' => 101, 'uuid' => $draft->id]);
            }
            if (str_ends_with($request->url(), '/complete')) {
                return Http::response(['intervention_id' => 101, 'complete' => true]);
            }

            return Http::response($snapshot);
        });
        $this->withSession(['mobile.owner' => $tech->id, 'mobile.user' => $tech->only('id', 'name', 'role'),
            'mobile.token' => Crypt::encryptString('old-token')])->get('/mobile')->assertRedirect('/');
        $this->assertSame('local', $draft->fresh()->sync_status);
        $mode = 'online';
        $this->postJson('/device/sync')->assertOk()->assertJsonPath('pending', 0)->assertJsonPath('online', true);
        $this->assertSame('synced', $draft->fresh()->sync_status);
        $db = DB::connection('profile_'.$tech->id);
        $this->assertSame(1, $db->table('projects')->count());
        $mode = 'purge';
        $this->postJson('/device/sync')->assertJsonPath('purged', true)->assertSessionMissing('mobile.owner');
        $this->assertSame(0, $db->table('projects')->count());
        $this->assertSame(0, $db->table('users')->count());
        $this->assertDatabaseCount('mobile_drafts', 0);
    }

    public function test_failed_photo_does_not_block_opening_other_evidence_or_retrying_after_reconnection(): void
    {
        Storage::fake('local');
        [$tech, $project, $record, $headers] = $this->fixture();
        foreach ([1, 2] as $id) {
            Photo::withoutEvents(fn () => $record->activities->first()->photos()->create(['path' => "private/test-$id.jpg", 'uploaded_by' => $tech->id]));
        }
        $snapshot = $this->postJson('/api/mobile/replica', ['pending' => []], $headers)->assertOk()->json();
        auth()->forgetUser();
        config(['mobile.enabled' => true, 'mobile.server_url' => 'https://kardex.example']);
        $image = UploadedFile::fake()->image('test.jpg');
        $bytes = file_get_contents($image->getRealPath());
        Http::fake([
            '*/replica' => Http::response($snapshot),
            '*/reserve' => Http::response(['reserved_here' => true, 'reserved_by' => $tech->id, 'version' => 1]),
            '*/photos/1' => Http::sequence()->push('bad data')->push('', 503)->push($bytes),
            '*/photos/2' => Http::response($bytes),
        ]);
        $this->withSession(['mobile.owner' => $tech->id, 'mobile.user' => $tech->only('id', 'name', 'role'),
            'mobile.token' => Crypt::encryptString('token')])->get('/mobile')->assertRedirect('/');
        $this->get('/intervenciones/1')->assertOk()->assertSee('Editar Kardex');
        $prefix = 'replica/'.$tech->id.'/';
        Storage::disk('local')->assertMissing($prefix.'1.img')->assertExists($prefix.'2.img.thumb.jpg');
        $this->postJson('/device/sync')->assertOk()->assertJsonPath('online', true)->assertJsonPath('photos_pending', true);
        $this->get('/proyectos/'.$project->id)->assertOk();
        $this->postJson('/device/sync')->assertOk()->assertJsonPath('photos_pending', false);
        Storage::disk('local')->assertExists($prefix.'1.img.thumb.jpg');
        $this->get('/intervenciones/1')->assertOk()->assertDontSee('Foto disponible con conexión');
    }

    public function test_only_opened_records_download_images_and_the_local_pdf_uses_them(): void
    {
        Storage::fake('local');
        [$tech, $p, $i, $h] = $this->fixture();
        $image = UploadedFile::fake()->image('photo.jpg');
        $bytes = file_get_contents($image->getRealPath());
        Photo::withoutEvents(fn () => $i->activities->first()->photos()->create(['path' => 'private/server.jpg', 'uploaded_by' => $tech->id]));
        $snapshot = $this->postJson('/api/mobile/replica', ['pending' => []], $h)->assertOk()->json();
        Storage::disk('local')->put('private/server.jpg', $bytes);
        $response = $this->get('/api/mobile/photos/1', $h + ['X-Kardex-Image' => 'jpeg']);
        $response->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring($response->getContent())[2]);
        $this->assertStringNotContainsString('private/server.jpg', json_encode($snapshot));
        auth()->forgetUser();
        config(['mobile.enabled' => true, 'mobile.server_url' => 'https://kardex.example']);
        Http::fake(['*/replica' => Http::response($snapshot), '*/photos/1' => Http::response($bytes),
            '*/reserve' => Http::response(['editor' => $tech->only('id', 'name', 'role'), 'reserved_by' => $tech->id, 'version' => 1])]);
        $this->withSession(['mobile.owner' => $tech->id, 'mobile.user' => $tech->only('id', 'name', 'role'),
            'mobile.token' => Crypt::encryptString('token')])->get('/mobile')->assertRedirect('/');
        $this->get('/proyectos/'.$p->id)->assertOk();
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/photos/'));
        $this->withoutExceptionHandling();
        $this->assertSame(1, Intervention::on('profile_'.$tech->id)->count());
        $this->get('/intervenciones/1')->assertOk();
        $path = 'replica/'.$tech->id.'/1.img';
        Storage::disk('local')->assertExists([$path, $path.'.thumb.jpg']);
        $record = Intervention::on('profile_'.$tech->id)->firstOrFail();
        $data = app(KardexPdf::class)->data($record);
        $this->assertStringStartsWith('data:image/jpeg;base64,', $data['photos'][0]['source']);
        $this->getJson('/intervenciones/1/imprimir')->assertOk()->assertJsonStructure(['pdf', 'filename', 'title', 'status', 'type', 'missing']);
    }
}
