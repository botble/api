<?php

namespace Botble\Api\Tests\Feature;

use Botble\Api\Facades\ApiHelper;
use Botble\Member\Models\Member;
use Botble\Member\Notifications\ConfirmEmailNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProfileEmailChangeTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(Member::class)) {
            $this->markTestSkipped('Member plugin is not installed.');
        }

        setting()->set(['api_enabled' => 1, 'api_key' => '']);
        Notification::fake();
    }

    public function test_a_new_address_must_be_verified_when_verification_is_on(): void
    {
        $member = $this->createMember(true);
        $email = $this->newEmail();

        $this->updateProfile($member, ['name' => 'Ada Lovelace', 'email' => $email, 'old_password' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('error', false);

        $member->refresh();
        $this->assertSame($email, $member->email);
        $this->assertNull($member->confirmed_at);
        Notification::assertSentTo($member, ConfirmEmailNotification::class);
    }

    public function test_a_profile_saved_with_the_same_address_stays_verified_without_a_password(): void
    {
        $member = $this->createMember(true);

        $this->updateProfile($member, ['name' => 'Ada Lovelace', 'email' => Str::upper($member->email)])
            ->assertOk()
            ->assertJsonPath('error', false);

        $this->assertNotNull($member->refresh()->confirmed_at);
        Notification::assertNothingSent();
    }

    public function test_without_verification_a_new_address_changes_nothing_else(): void
    {
        $member = $this->createMember(false);
        $email = $this->newEmail();

        $this->updateProfile($member, ['name' => 'Ada Lovelace', 'email' => $email, 'old_password' => 'secret123'])->assertOk();

        $this->assertSame($email, $member->refresh()->email);
        $this->assertNotNull($member->confirmed_at);
        Notification::assertNothingSent();
    }

    public function test_a_new_address_needs_the_current_password(): void
    {
        $member = $this->createMember(true);

        $this->updateProfile($member, ['name' => 'Ada Lovelace', 'email' => $this->newEmail()])->assertJsonPath('error', true);

        $this->assertNotNull($member->refresh()->confirmed_at);
    }

    protected function updateProfile(Member $member, array $data)
    {
        return $this->withToken($member->createToken('app')->plainTextToken)->putJson('api/v1/me', $data);
    }

    protected function newEmail(): string
    {
        return 'api-new-' . Str::lower(Str::random(8)) . '@example.com';
    }

    protected function createMember(bool $verifyEmail): Member
    {
        ApiHelper::setConfig([
            'model' => Member::class,
            'guard' => 'member',
            'password_broker' => 'members',
            'verify_email' => $verifyEmail,
        ]);

        return Member::query()->forceCreate([
            'first_name' => 'Api',
            'last_name' => 'Member',
            'email' => 'api-member-' . Str::lower(Str::random(8)) . '@example.com',
            'password' => 'secret123',
            'confirmed_at' => now(),
        ]);
    }
}
