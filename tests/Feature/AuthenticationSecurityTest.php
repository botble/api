<?php

namespace Botble\Api\Tests\Feature;

use Botble\ACL\Models\User;
use Botble\Api\Facades\ApiHelper;
use Botble\Api\Models\DeviceToken;
use Botble\Api\Services\PushNotificationService;
use Botble\Member\Models\Member;
use Exception;
use Illuminate\Contracts\Auth\PasswordBroker;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Password;
use Mockery;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class AuthenticationSecurityTest extends TestCase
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

    protected function tearDown(): void
    {
        remove_filter('api_login_user_is_blocked');
        remove_filter('api_registration_enabled');

        parent::tearDown();
    }

    public function test_register_does_not_create_admin_users_when_no_customer_model_is_set(): void
    {
        $this->useAdminModel();
        $email = 'api-register-' . Str::lower(Str::random(8)) . '@example.com';

        $this->postJson('api/v1/register', [
            'first_name' => 'Api',
            'last_name' => 'Probe',
            'email' => $email,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertNotFound();

        $this->assertFalse(User::query()->where('email', $email)->exists());
    }

    public function test_email_check_on_admin_model_is_closed(): void
    {
        $this->useAdminModel();

        $admin = User::query()->forceCreate([
            'first_name' => 'Admin',
            'last_name' => 'Person',
            'username' => 'api-admin-' . Str::lower(Str::random(8)),
            'email' => 'api-admin-' . Str::lower(Str::random(8)) . '@example.com',
            'password' => 'password',
        ]);

        $this->postJson('api/v1/email/check', ['email' => $admin->email])
            ->assertNotFound()
            ->assertDontSee('Person');
    }

    public function test_email_check_only_reveals_whether_the_account_exists(): void
    {
        $this->useMemberModel();
        $member = $this->createMember();

        $response = $this->postJson('api/v1/email/check', ['email' => $member->email])->assertOk();

        $this->assertSame(['exists' => true], $response->json('data'));
    }

    public function test_login_refuses_blocked_accounts(): void
    {
        $this->useMemberModel();
        $member = $this->createMember();

        add_filter('api_login_user_is_blocked', fn (bool $blocked, $user) => $user->is($member), 10, 2);

        $this->postJson('api/v1/login', ['email' => $member->email, 'password' => 'secret123'])
            ->assertForbidden()
            ->assertJsonPath('data', null);
    }

    public function test_login_still_works_for_active_accounts(): void
    {
        $this->useMemberModel();
        $member = $this->createMember();

        $this->postJson('api/v1/login', ['email' => $member->email, 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token']]);
    }

    public function test_locked_status_and_blocked_at_count_as_blocked(): void
    {
        $model = fn (array $attributes) => (new class () extends Model {})->setRawAttributes($attributes);

        $this->assertTrue(ApiHelper::isBlocked($model(['status' => 'locked'])));
        $this->assertTrue(ApiHelper::isBlocked($model(['blocked_at' => '2026-12-01 00:00:00'])));
        $this->assertFalse(ApiHelper::isBlocked($model(['status' => 'activated', 'blocked_at' => null])));
        $this->assertFalse(ApiHelper::isBlocked($model(['email' => 'no-status@example.com'])));
    }

    public function test_existing_admin_email_and_password_are_not_revealed_on_admin_model(): void
    {
        $this->useAdminModel();
        $admin = $this->createAdmin();

        // Register used to answer 422 "email taken" for admin emails before the controller ran.
        $this->postJson('api/v1/register', [
            'name' => 'Probe',
            'email' => $admin->email,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertNotFound();

        // Login used to answer differently for a right and a wrong admin password.
        $this->postJson('api/v1/login', ['email' => $admin->email, 'password' => 'password'])->assertNotFound();
        $this->postJson('api/v1/login', ['email' => $admin->email, 'password' => 'wrong'])->assertNotFound();
        $this->postJson('api/v1/password/forgot', ['email' => $admin->email])->assertNotFound();
    }

    public function test_register_respects_the_registration_filter(): void
    {
        $this->useMemberModel();
        add_filter('api_registration_enabled', fn () => false);
        $email = 'api-closed-' . Str::lower(Str::random(8)) . '@example.com';

        $this->postJson('api/v1/register', [
            'name' => 'Closed Signup',
            'email' => $email,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertForbidden();

        $this->assertFalse(Member::query()->where('email', $email)->exists());
    }

    public function test_existing_token_stops_working_once_the_account_is_locked(): void
    {
        $this->useMemberModel();
        $member = $this->createMember();
        $token = $member->createToken('test')->plainTextToken;

        $this->withToken($token)->getJson('api/v1/me')->assertOk();

        add_filter('api_login_user_is_blocked', fn (bool $blocked, $user) => $user->is($member), 10, 2);
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('api/v1/me')->assertUnauthorized();
    }

    public function test_admin_tokens_do_not_authenticate_on_the_api(): void
    {
        $this->useMemberModel();
        $admin = $this->createAdmin();

        $this->withToken($admin->createToken('erp')->plainTextToken)
            ->getJson('api/v1/me')
            ->assertUnauthorized();
    }

    public function test_logout_detaches_the_account_device_tokens(): void
    {
        $this->useMemberModel();
        $member = $this->createMember();
        $fcmToken = 'logout-' . Str::random(20);

        DeviceToken::query()->create([
            'token' => $fcmToken,
            'user_type' => 'user',
            'user_id' => $member->getKey(),
            'is_active' => true,
        ]);

        $this->withToken($member->createToken('test')->plainTextToken)->getJson('api/v1/logout')->assertOk();

        $deviceToken = DeviceToken::query()->where('token', $fcmToken)->firstOrFail();
        $this->assertNull($deviceToken->user_id);
        $this->assertNull($deviceToken->user_type);
    }

    public function test_service_account_with_foreign_token_uri_is_refused_before_any_request(): void
    {
        $this->assertTrue(ApiHelper::isGoogleTokenUri('https://oauth2.googleapis.com/token'));
        $this->assertTrue(ApiHelper::isGoogleTokenUri('https://accounts.google.com/o/oauth2/token'));
        $this->assertFalse(ApiHelper::isGoogleTokenUri('http://169.254.169.254/latest/meta-data/'));
        $this->assertFalse(ApiHelper::isGoogleTokenUri(null));

        $path = storage_path('app/firebase/test-foreign-token-uri.json');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode([
            'type' => 'service_account',
            'client_email' => 'x@example.iam.gserviceaccount.com',
            'private_key' => 'not-used',
            'token_uri' => 'http://169.254.169.254/latest/meta-data/',
        ]));

        $method = new ReflectionMethod(PushNotificationService::class, 'getAccessToken');

        try {
            $this->expectException(Exception::class);
            $this->expectExceptionMessage('Invalid token_uri');
            $method->invoke(new PushNotificationService(), $path);
        } finally {
            File::delete($path);
        }
    }

    public function test_login_is_rate_limited_per_email_and_ip(): void
    {
        $this->useMemberModel();

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('api/v1/login', ['email' => 'nobody@example.com', 'password' => 'wrong-password']);
        }

        $this->postJson('api/v1/login', ['email' => 'nobody@example.com', 'password' => 'wrong-password'])
            ->assertStatus(429);

        // Another customer behind the same IP is not locked out.
        $member = $this->createMember();

        $this->postJson('api/v1/login', ['email' => $member->email, 'password' => 'secret123'])
            ->assertOk();
    }

    public function test_array_email_is_rejected_by_validation_not_a_server_error(): void
    {
        $this->useMemberModel();

        $this->postJson('api/v1/login', ['email' => ['a@example.com'], 'password' => 'x'])
            ->assertStatus(422);
    }

    public function test_api_key_is_required_when_configured(): void
    {
        setting()->set('api_key', 'correct-key');

        $this->postJson('api/v1/device-tokens', ['token' => 'key-test-' . Str::random(10)], ['X-API-KEY' => 'wrong-key'])
            ->assertUnauthorized();

        $this->postJson('api/v1/device-tokens', ['token' => 'key-test-' . Str::random(10)], ['X-API-KEY' => 'correct-key'])
            ->assertOk();
    }

    public function test_a_reset_mail_that_cannot_be_sent_is_not_a_server_error(): void
    {
        $this->useMemberModel();
        $member = $this->createMember();

        Password::shouldReceive('broker')->andReturn($broker = Mockery::mock(PasswordBroker::class));
        $broker->shouldReceive('sendResetLink')->once()->andThrow(new RuntimeException('Connection could not be established'));

        $this->postJson('api/v1/password/forgot', ['email' => $member->email])
            ->assertOk()
            ->assertJsonPath('message', trans(PasswordBroker::RESET_LINK_SENT));
    }

    protected function createAdmin(): User
    {
        $suffix = Str::lower(Str::random(8));

        return User::query()->forceCreate([
            'first_name' => 'Admin',
            'last_name' => 'Person',
            'username' => 'api-admin-' . $suffix,
            'email' => 'api-admin-' . $suffix . '@example.com',
            'password' => 'password',
        ]);
    }

    protected function useAdminModel(): void
    {
        ApiHelper::setConfig([
            'model' => User::class,
            'guard' => 'web',
            'password_broker' => 'users',
            'verify_email' => false,
        ]);
    }

    protected function useMemberModel(): void
    {
        if (! class_exists(Member::class)) {
            $this->markTestSkipped('Member plugin is not installed.');
        }

        ApiHelper::setConfig([
            'model' => Member::class,
            'guard' => 'member',
            'password_broker' => 'members',
            'verify_email' => false,
        ]);
    }

    protected function createMember(): Member
    {
        return Member::query()->forceCreate([
            'first_name' => 'Api',
            'last_name' => 'Member',
            'email' => 'api-member-' . Str::lower(Str::random(8)) . '@example.com',
            'password' => 'secret123',
            'confirmed_at' => now(),
        ]);
    }
}
