<?php

namespace Botble\Api\Tests\Feature;

use Botble\ACL\Models\User;
use Botble\Api\Models\DeviceToken;
use Botble\Api\Services\PushNotificationService;
use Botble\Member\Models\Member;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * POST /api/v1/device-tokens is public. The token owner must come from the
 * authenticated account only: user_type / user_id sent in the body used to be
 * saved as-is, so anyone could subscribe their device to another account's
 * push notifications.
 */
class DeviceTokenRegistrationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        setting()->set([
            'api_enabled' => 1,
            'api_key' => '',
        ]);
    }

    public function test_anonymous_request_cannot_claim_another_account(): void
    {
        $victim = $this->createUser();
        $fcmToken = 'attacker-' . Str::random(20);

        $this->postJson('api/v1/device-tokens', [
            'token' => $fcmToken,
            'platform' => 'android',
            'user_type' => 'admin',
            'user_id' => $victim->getKey(),
        ])->assertOk();

        $deviceToken = DeviceToken::query()->where('token', $fcmToken)->firstOrFail();

        $this->assertNull($deviceToken->user_type);
        $this->assertNull($deviceToken->user_id);
        $this->assertFalse(DeviceToken::query()->forUser('admin', $victim->getKey())->exists());
    }

    public function test_authenticated_request_is_linked_to_the_token_owner_not_the_body(): void
    {
        if (! class_exists(Member::class)) {
            $this->markTestSkipped('Member plugin is not installed.');
        }

        $owner = Member::query()->forceCreate([
            'first_name' => 'Token',
            'last_name' => 'Owner',
            'email' => 'device-owner-' . Str::lower(Str::random(10)) . '@example.com',
            'password' => 'password',
            'confirmed_at' => now(),
        ]);
        $victim = $this->createUser();
        $fcmToken = 'device-' . Str::random(20);

        $this->withToken($owner->createToken('test')->plainTextToken)
            ->postJson('api/v1/device-tokens', [
                'token' => $fcmToken,
                'platform' => 'ios',
                'user_type' => 'customer',
                'user_id' => $victim->getKey(),
            ])->assertOk();

        $deviceToken = DeviceToken::query()->where('token', $fcmToken)->firstOrFail();

        $this->assertSame('user', $deviceToken->user_type);
        $this->assertEquals($owner->getKey(), $deviceToken->user_id);
    }

    public function test_anonymous_request_cannot_rebind_an_existing_token(): void
    {
        $owner = $this->createUser();
        $victim = $this->createUser();
        $fcmToken = 'device-' . Str::random(20);

        DeviceToken::query()->create([
            'token' => $fcmToken,
            'platform' => 'android',
            'user_type' => 'admin',
            'user_id' => $owner->getKey(),
            'is_active' => true,
        ]);

        $this->postJson('api/v1/device-tokens', [
            'token' => $fcmToken,
            'user_type' => 'admin',
            'user_id' => $victim->getKey(),
        ])->assertOk();

        $deviceToken = DeviceToken::query()->where('token', $fcmToken)->firstOrFail();

        $this->assertSame('admin', $deviceToken->user_type);
        $this->assertEquals($owner->getKey(), $deviceToken->user_id);
    }

    public function test_devices_of_every_account_but_staff_are_customer_devices(): void
    {
        $tokens = [];

        foreach (['customer', 'user', 'admin', null] as $type) {
            $tokens[$type ?? 'anonymous'] = DeviceToken::query()->create([
                'token' => 'audience-' . Str::random(20),
                'platform' => 'android',
                'user_type' => $type,
                'user_id' => $type ? 1 : null,
                'is_active' => true,
            ])->token;
        }

        $sent = [];
        $service = $this->getMockBuilder(PushNotificationService::class)->onlyMethods(['sendToDeviceTokens'])->getMock();
        $service->expects($this->once())->method('sendToDeviceTokens')->willReturnCallback(function ($devices) use (&$sent): array {
            $sent = $devices->pluck('token')->all();

            return ['success' => true];
        });

        $service->sendToUserType('customer', ['title' => 'Sale', 'message' => 'Today']);

        $this->assertContains($tokens['customer'], $sent);
        $this->assertContains($tokens['user'], $sent);
        $this->assertNotContains($tokens['admin'], $sent);
        $this->assertNotContains($tokens['anonymous'], $sent);
        $this->assertSame(count($sent), $service->getDeviceTokensCount()['customers']);
    }

    public function test_an_update_is_validated_like_a_registration(): void
    {
        if (! class_exists(Member::class)) {
            $this->markTestSkipped('Member plugin is not installed.');
        }

        $owner = Member::query()->forceCreate([
            'first_name' => 'Token',
            'last_name' => 'Owner',
            'email' => 'device-update-' . Str::lower(Str::random(10)) . '@example.com',
            'password' => 'password',
            'confirmed_at' => now(),
        ]);
        $device = DeviceToken::query()->create([
            'token' => 'device-' . Str::random(20),
            'platform' => 'android',
            'user_type' => 'user',
            'user_id' => $owner->getKey(),
            'is_active' => true,
        ]);
        $url = 'api/v1/device-tokens/' . $device->getKey();
        $this->withToken($owner->createToken('test')->plainTextToken);

        foreach ([['platform' => 'windows'], ['app_version' => ['1.0']], ['device_id' => Str::random(300)]] as $data) {
            $this->putJson($url, $data)->assertUnprocessable();
        }

        $this->assertSame('android', $device->refresh()->platform);

        $this->putJson($url, ['platform' => 'ios', 'app_version' => '2.0', 'user_id' => 999999])->assertOk();

        $device->refresh();
        $this->assertSame(['ios', '2.0'], [$device->platform, $device->app_version]);
        $this->assertEquals($owner->getKey(), $device->user_id);
    }

    protected function createUser(): User
    {
        $suffix = Str::lower(Str::random(10));

        return User::query()->forceCreate([
            'first_name' => 'Test',
            'last_name' => 'User',
            'username' => 'device-token-' . $suffix,
            'email' => 'device-token-' . $suffix . '@example.com',
            'password' => 'password',
        ]);
    }
}
