<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FacebookContactEmailVerificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.facebook.app_id' => 'facebook-app',
            'services.facebook.app_secret' => 'facebook-secret',
        ]);

        Schema::dropIfExists('users');
        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('role');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('background')->nullable();
            $table->string('password');
            $table->string('login_methods')->default('SYSTEM');
            $table->string('google_id')->nullable()->unique();
            $table->string('facebook_id')->nullable()->unique();
            $table->string('avatar_path')->nullable();
            $table->string('verification_code')->nullable();
            $table->timestamp('verification_expires_at')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('pending_email')->nullable();
            $table->string('pending_email_code')->nullable();
            $table->timestamp('pending_email_expires_at')->nullable();
            $table->unsignedTinyInteger('pending_email_attempts')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('users');
        Schema::dropIfExists('personal_access_tokens');

        parent::tearDown();
    }

    public function test_new_facebook_user_must_confirm_and_verify_a_reminder_email(): void
    {
        $this->fakeFacebookProfile(null);

        $this->postJson('/api/auth/facebook', ['access_token' => 'valid-facebook-token'])
            ->assertOk()
            ->assertJson([
                'needs_email' => true,
                'email' => '',
            ]);

        Mail::shouldReceive('raw')
            ->once()
            ->withArgs(fn (string $message, callable $callback) => str_contains($message, 'verification code'));

        $this->postJson('/api/auth/facebook/email', [
            'access_token' => 'valid-facebook-token',
            'email' => 'reminders@example.test',
        ])
            ->assertForbidden()
            ->assertJson([
                'needs_verification' => true,
                'email' => 'reminders@example.test',
            ]);

        $user = User::where('facebook_id', 'facebook-user-1')->firstOrFail();
        $this->assertSame('Alex', $user->first_name);
        $this->assertSame('Morgan Lee', $user->last_name);
        $this->assertSame('FACEBOOK', $user->login_methods);
        $this->assertNull($user->email_verified_at);
        $this->assertNotNull($user->verification_code);
        $this->assertTrue($user->is_active);
    }

    public function test_facebook_email_cannot_take_over_an_existing_account(): void
    {
        $this->fakeFacebookProfile(null);
        User::create([
            'role' => 'CLIENT',
            'first_name' => 'Existing',
            'last_name' => 'Account',
            'email' => 'existing@example.test',
            'password' => Hash::make('password'),
            'login_methods' => 'SYSTEM',
            'email_verified_at' => now(),
            'is_active' => true,
        ]);

        $this->postJson('/api/auth/facebook/email', [
            'access_token' => 'valid-facebook-token',
            'email' => 'existing@example.test',
        ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'That email is already linked to another account. Sign in to that account to manage its login methods.');

        $this->assertDatabaseHas('users', [
            'email' => 'existing@example.test',
            'login_methods' => 'SYSTEM',
            'facebook_id' => null,
        ]);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_system_registration_requires_email_verification_before_login(): void
    {
        $verificationCode = null;

        Mail::shouldReceive('raw')
            ->once()
            ->withArgs(function (string $message, callable $callback) use (&$verificationCode): bool {
                preg_match('/code is: (\d{6})/', $message, $matches);
                $verificationCode = $matches[1] ?? null;

                return true;
            });

        $this->postJson('/api/register', [
            'first_name' => 'Jamie',
            'last_name' => 'Client',
            'email' => 'jamie@example.test',
            'password' => 'secure-password',
        ])
            ->assertCreated()
            ->assertJson([
                'needs_verification' => true,
                'email' => 'jamie@example.test',
            ]);

        $user = User::where('email', 'jamie@example.test')->firstOrFail();
        $this->assertSame('SYSTEM', $user->login_methods);
        $this->assertNull($user->email_verified_at);
        $this->assertNotNull($user->verification_code);
        $this->assertNotNull($verificationCode);

        $this->postJson('/api/login', [
            'email' => 'jamie@example.test',
            'password' => 'secure-password',
        ])
            ->assertForbidden()
            ->assertJson(['needs_verification' => true]);

        $this->postJson('/api/email/verify', [
            'email' => 'jamie@example.test',
            'code' => $verificationCode,
        ])
            ->assertOk()
            ->assertJsonPath('user.login_methods', 'SYSTEM')
            ->assertJsonStructure(['token', 'user']);

        $this->postJson('/api/login', [
            'email' => 'jamie@example.test',
            'password' => 'secure-password',
        ])->assertOk()->assertJsonPath('user.login_methods', 'SYSTEM');
    }

    public function test_google_sign_in_records_login_method_and_uses_verified_google_email(): void
    {
        config(['services.google.client_id' => 'google-app']);
        Http::fake([
            'oauth2.googleapis.com/tokeninfo*' => Http::response([
                'aud' => 'google-app',
                'email_verified' => true,
                'email' => 'google@example.test',
                'sub' => 'google-user-1',
                'given_name' => 'Google',
                'family_name' => 'Client',
            ]),
        ]);

        $this->postJson('/api/auth/google', ['credential' => 'valid-google-token'])
            ->assertOk()
            ->assertJsonPath('user.login_methods', 'GOOGLE');

        $user = User::where('google_id', 'google-user-1')->firstOrFail();
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull($user->verification_code);
        $this->assertNull($user->verification_expires_at);
    }

    public function test_google_sign_in_keeps_an_existing_facebook_method_linked(): void
    {
        config(['services.google.client_id' => 'google-app']);
        Http::fake([
            'oauth2.googleapis.com/tokeninfo*' => Http::response([
                'aud' => 'google-app',
                'email_verified' => true,
                'email' => 'linked@example.test',
                'sub' => 'google-user-2',
            ]),
        ]);

        User::create([
            'role' => 'CLIENT',
            'first_name' => 'Linked',
            'last_name' => 'Account',
            'email' => 'linked@example.test',
            'password' => Hash::make('password'),
            'login_methods' => 'FACEBOOK',
            'facebook_id' => 'facebook-user-2',
            'email_verified_at' => now(),
            'is_active' => true,
        ]);

        $this->postJson('/api/auth/google', ['credential' => 'valid-google-token'])
            ->assertOk()
            ->assertJsonPath('user.login_methods', 'GOOGLE,FACEBOOK');

        $this->assertDatabaseHas('users', [
            'email' => 'linked@example.test',
            'google_id' => 'google-user-2',
            'facebook_id' => 'facebook-user-2',
            'login_methods' => 'GOOGLE,FACEBOOK',
        ]);
    }

    public function test_login_methods_migration_includes_every_linked_social_provider(): void
    {
        $user = User::create([
            'role' => 'CLIENT',
            'first_name' => 'Google',
            'last_name' => 'Client',
            'email' => 'google@example.test',
            'password' => Hash::make('password'),
            'login_methods' => 'GOOGLE',
            'google_id' => 'google-user-1',
            'facebook_id' => 'facebook-user-1',
            'email_verified_at' => now(),
            'is_active' => true,
        ]);

        Schema::table('users', function (Blueprint $table) {
            $table->renameColumn('login_methods', 'login_method');
        });

        $migration = require database_path('migrations/2026_11_23_000002_track_all_linked_login_methods.php');
        $migration->up();

        $this->assertTrue(Schema::hasColumn('users', 'login_methods'));
        $this->assertFalse(Schema::hasColumn('users', 'login_method'));
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'login_methods' => 'GOOGLE,FACEBOOK',
        ]);

        $migration->down();

        $this->assertTrue(Schema::hasColumn('users', 'login_method'));
        $this->assertFalse(Schema::hasColumn('users', 'login_methods'));
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'login_method' => 'GOOGLE',
        ]);
    }

    private function fakeFacebookProfile(?string $email): void
    {
        Http::fake([
            'graph.facebook.com/debug_token*' => Http::response([
                'data' => ['is_valid' => true, 'app_id' => 'facebook-app'],
            ]),
            'graph.facebook.com/me*' => Http::response([
                'id' => 'facebook-user-1',
                'first_name' => 'Alex',
                'last_name' => 'Morgan Lee',
                'name' => 'Alex Morgan Lee',
                'email' => $email,
            ]),
        ]);
    }
}
