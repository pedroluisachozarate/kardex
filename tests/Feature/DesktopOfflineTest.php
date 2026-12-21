<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class DesktopOfflineTest extends TestCase
{
    use RefreshDatabase;

    public function test_desktop_uses_the_same_initialization_without_a_second_workspace(): void
    {
        config(['mobile.desktop_runtime' => true, 'mobile.enabled' => true, 'mobile.server_url' => 'https://kardex.example']);
        Http::preventStrayRequests();
        $entry = $this->get('/mobile')->assertOk()->viewData('serverEntry');
        parse_str(parse_url($entry, PHP_URL_QUERY), $data);
        $this->assertSame('desktop', $data['device']);
        $this->assertSame('1', $data['unified']);
        $this->assertSame(session('mobile.app_state'), $data['state']);
        $this->get('/mobile/bootstrap')->assertNotFound();
        $this->get('/mobile/offline')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_desktop_handoff_uses_only_the_configured_origin_and_never_exposes_manual_downloads(): void
    {
        config(['mobile.desktop_origin' => 'http://127.0.0.1:8003']);
        $tech = User::factory()->create(['role' => 'tecnico', 'active' => true, 'must_change_password' => false]);
        $state = Str::random(64);
        $this->actingAs($tech)->get('/native/entry?state='.$state.'&device=desktop&unified=1')->assertRedirect('/native/connect');
        $this->get('/')->assertDontSee('Descargar mis proyectos')->assertDontSee('Borradores del celular')->assertDontSee('data-desktop-frame', false);
        $response = $this->get('/native/connect')->assertOk();
        $this->assertStringStartsWith('http://127.0.0.1:8003/mobile/handoff?', $response->viewData('deviceUrl'));
        $this->actingAs($tech)->get('/native/entry?state='.$state.'&device=https://other.example')->assertSessionMissing('native_app_device');
        $this->assertStringStartsWith('http://127.0.0.1/mobile/handoff?', $this->get('/native/connect')->viewData('deviceUrl'));
    }
}
