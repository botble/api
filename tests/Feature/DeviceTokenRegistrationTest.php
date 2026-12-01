<?php

namespace Botble\Api\Tests\Feature;

use Botble\ACL\Models\User;
use Botble\Api\Models\DeviceToken;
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
