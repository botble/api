<?php

namespace Botble\Api\Tests\Feature;

use Botble\ACL\Models\User;
use Botble\ACL\Services\ActivateUserService;
use Botble\Api\Models\DeviceToken;
use Botble\Api\Models\PushNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Anybody may sign in to the admin of a demo: it must not push to registered devices, hand out tokens or lose its keys.
 */
class DemoModeTest extends TestCase
{
    use DatabaseTransactions;

    public function test_demo_mode_refuses_every_change(): void
    {
        config(['core.base.general.demo_mode_enabled' => true]);
        Http::preventStrayRequests();

        $user = $this->createSuperUser();
        $token = $user->createToken('kept')->accessToken;
        DeviceToken::query()->forceCreate(['token' => Str::random(20), 'platform' => 'android', 'is_active' => true]);
        $notifications = PushNotification::query()->count();

        $this->actingAs($user);

        $requests = [
            ['PUT', route('api.settings.update'), ['api_enabled' => 1]],
            ['POST', route('api.send-notification'), ['title' => 'Demo', 'message' => 'Demo', 'target' => 'all']],
            ['POST', route('api.upload-service-account'), []],
            ['POST', route('api.remove-service-account'), []],
            ['POST', route('api.sanctum-token.store'), ['name' => 'demo']],
            ['DELETE', route('api.sanctum-token.destroy', $token->getKey()), []],
        ];

        foreach ($requests as [$method, $url, $data]) {
            $this->json($method, $url, $data)
                ->assertJsonPath('error', true)
                ->assertJsonPath('message', trans('core/base::system.disabled_in_demo_mode'));
        }

        $this->assertSame($notifications, PushNotification::query()->count());
        $this->assertSame(['kept'], $user->tokens()->pluck('name')->all());
    }

    public function test_the_token_routes_keep_their_names(): void
    {
        foreach (['index', 'create', 'store', 'destroy'] as $action) {
            $this->assertTrue(Route::has('api.sanctum-token.' . $action));
        }

        $this->actingAs($this->createSuperUser())
            ->postJson(route('api.sanctum-token.store'), ['name' => 'allowed'])
            ->assertJsonPath('error', false);
    }

    protected function createSuperUser(): User
    {
        $user = User::query()->forceCreate([
            'first_name' => 'Demo',
            'last_name' => 'Admin',
            'username' => Str::lower(Str::random(12)),
            'email' => Str::lower(Str::random(12)) . '@example.com',
            'password' => 'password',
            'super_user' => 1,
        ]);

        app(ActivateUserService::class)->activate($user);

        return $user->fresh();
    }
}
