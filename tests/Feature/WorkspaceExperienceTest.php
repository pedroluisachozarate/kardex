<?php

namespace Tests\Feature;

use App\Livewire\ProjectWorkspace;
use App\Models\Client;
use App\Models\Equipment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WorkspaceExperienceTest extends TestCase
{
    use RefreshDatabase;

    public function test_text_recovery_rechecks_access_and_does_not_save_or_change_record_identity(): void
    {
        $user = User::factory()->create(['role'=>'tecnico','active'=>true,'must_change_password'=>false]);
        $project = Project::create(['client_id'=>Client::create(['name'=>'Entidad'])->id,'name'=>'Proyecto','description'=>'Servicio']);
        $project->users()->attach($user);
        $template = $project->templates()->create(['name'=>'Equipo','fields'=>[],'preventive'=>[],'corrective'=>[]]);
        $asset = $project->assets()->create(['template_id'=>$template->id,'equipment_id'=>Equipment::create(['name'=>'Equipo'])->id,'number'=>1,'technical_data'=>[]]);
        $record = $asset->interventions()->create(['number'=>1,'date'=>'2026-11-23','type'=>'preventivo','status'=>'borrador','created_by'=>$user->id]);
        $this->actingAs($user);
        $recovery = ['mode'=>'edit','id'=>$record->id,'values'=>['form'=>['observations'=>'Texto recuperado','template_id'=>999,'type'=>'correctivo']]];
        Livewire::test(ProjectWorkspace::class,['project'=>$project])->call('restoreRecovery',$recovery)
            ->assertSet('modal','edit')->assertSet('form.observations','Texto recuperado')
            ->assertSet('form.template_id',$template->id)->assertSet('form.type','preventivo');
        $this->assertNull($record->fresh()->observations);
        $record->update(['status'=>'finalizado']);
        Livewire::test(ProjectWorkspace::class,['project'=>$project])->call('restoreRecovery',$recovery)->assertStatus(409);
        $this->actingAs(User::factory()->create(['role'=>'tecnico','active'=>true,'must_change_password'=>false]));
        Livewire::test(ProjectWorkspace::class,['project'=>$project])->assertForbidden();
    }

}
