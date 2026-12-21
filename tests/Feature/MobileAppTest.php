<?php

namespace Tests\Feature;

use App\Http\Controllers\MobileSyncController;
use App\Models\MobileDraft;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileAppTest extends TestCase
{
    use RefreshDatabase;

    private function ticket(User $user, string $state): array
    {
        $response = $this->actingAs($user)->withSession(['native_app_state' => $state])->get('/native/connect')->assertOk()->assertViewIs('mobile-return');
        parse_str(parse_url($response->viewData('deviceUrl'), PHP_URL_QUERY), $data);
        $this->assertSame('127.0.0.1', parse_url($response->viewData('deviceUrl'), PHP_URL_HOST));

        return $data;
    }

    public function test_handoff_is_automatic_single_use_expiring_and_rechecks_permissions(): void
    {
        $state = Str::random(64);
        $this->get('/native/entry?state='.$state.'&unified=1')->assertRedirect('/native/connect')->assertSessionHas('native_app_state', $state);
        $this->get('/native/connect')->assertRedirect('/login');
        foreach (['tecnico', 'supervisor', 'consulta'] as $role) {
            $user = User::factory()->create(['role' => $role, 'active' => true, 'must_change_password' => false]);
            $data = $this->ticket($user, $state);
            $this->postJson('/api/mobile/handoff', array_replace($data, ['state' => Str::random(64)]))->assertUnauthorized();
            $auth = $this->postJson('/api/mobile/handoff', $data)->assertOk()->assertJsonPath('user.id', $user->id)->json();
            $this->assertSame(hash('sha256', $state), DB::table('mobile_tokens')->where('token_hash', hash('sha256', $auth['token']))->value('app_state_hash'));
            $this->postJson('/api/mobile/handoff', $data)->assertUnauthorized();
            if ($role !== 'tecnico') {
                $this->withToken($auth['token'])->postJson('/api/mobile/changes', [])->assertForbidden();
            }
        }
        $expired = $this->ticket($user, $state);
        $this->travel(2)->minutes();
        $this->postJson('/api/mobile/handoff', $expired)->assertUnauthorized();
        $this->travelBack();
        $revoked = $this->ticket($user, $state);
        $user->update(['active' => false]);
        $this->postJson('/api/mobile/handoff', $revoked)->assertForbidden();
    }

    public function test_admin_remains_online_and_device_redirects_are_restricted(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'active' => true, 'must_change_password' => false]);
        $this->actingAs($user)->withSession(['native_app_state' => Str::random(64)])->get('/native/connect')->assertRedirect('/');
        $this->assertDatabaseCount('mobile_handoffs', 0);
        $this->getJson('/native/entry?'.http_build_query(['state' => Str::random(64), 'path' => '//evil.example']))->assertUnprocessable();
        config(['mobile.enabled' => true, 'mobile.server_url' => 'https://kardex.example']);
        Http::preventStrayRequests();
        $this->withSession(['mobile.app_state' => Str::random(64)])->get('/mobile/handoff?state='.Str::random(64).'&code='.Str::random(64))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_logout_revokes_this_app_only_and_keeps_unconfirmed_drafts(): void
    {
        $user = User::factory()->create(['active' => true, 'must_change_password' => false]);
        $state = Str::random(64);
        $service = app(MobileSyncController::class);
        $auth = $service->credentials($user, $state);
        $other = $service->credentials($user, Str::random(64));
        $this->actingAs($user)->withSession(['native_app_state' => $state])->post('/logout')->assertOk()->assertViewIs('mobile-return');
        $this->assertDatabaseMissing('mobile_tokens', ['token_hash' => hash('sha256', $auth['token'])]);
        $this->assertDatabaseHas('mobile_tokens', ['token_hash' => hash('sha256', $other['token'])]);
        config(['mobile.enabled' => true]);
        $draft = MobileDraft::create(['id' => (string) Str::uuid(), 'owner_id' => $user->id, 'payload' => ['date' => '2026-11-21'], 'photos' => []]);
        $this->withSession(['mobile.app_state' => $state])->get('/mobile/signout?state='.Str::random(64))->assertForbidden();
        $this->get('/mobile/signout?state='.$state)->assertRedirect('/mobile')->assertSessionMissing('mobile.owner');
        $this->assertDatabaseHas('mobile_drafts', ['id' => $draft->id]);
    }
}
