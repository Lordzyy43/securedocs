<?php

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function () {
    Auth::logout();
});

test('active user can login and an audit log is recorded', function () {
    $role = Role::query()->create(['name' => 'user']);
    $user = User::factory()->create([
        'email' => 'active@example.com',
        'role_id' => $role->id,
    ]);

    $this->postJson('/login', [
        'email' => 'active@example.com',
        'password' => 'password',
    ])
        ->assertSuccessful()
        ->assertJsonPath('user.email', $user->email)
        ->assertJsonPath('user.role.name', 'user');

    $this->assertAuthenticatedAs($user);

    expect(AuditLog::query()
        ->whereBelongsTo($user)
        ->where('activity', 'login')
        ->where('status', 'success')
        ->exists())->toBeTrue();
});

test('login fails with invalid credentials and records failed login', function () {
    $user = User::factory()->create(['email' => 'active@example.com']);

    $this->postJson('/login', [
        'email' => 'active@example.com',
        'password' => 'wrong-password',
    ])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Email atau password salah.')
        ->assertJsonPath('errors', []);

    $this->assertGuest();

    expect(AuditLog::query()
        ->whereBelongsTo($user)
        ->where('activity', 'failed_login')
        ->where('status', 'failure')
        ->exists())->toBeTrue();
});

test('login fails with unknown email and returns generic credential error', function () {
    $this->postJson('/login', [
        'email' => 'unknown@example.com',
        'password' => 'password',
    ])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Email atau password salah.')
        ->assertJsonPath('errors', []);

    $this->assertGuest();

    expect(AuditLog::query()
        ->whereNull('user_id')
        ->where('activity', 'failed_login')
        ->where('status', 'failure')
        ->exists())->toBeTrue();
});

test('inactive user cannot login and is audited', function () {
    $user = User::factory()->create([
        'email' => 'inactive@example.com',
        'status' => 'inactive',
    ]);

    $this->postJson('/login', [
        'email' => 'inactive@example.com',
        'password' => 'password',
    ])
        ->assertForbidden()
        ->assertJsonPath('message', 'Akun inactive. Silakan hubungi IT kantor.');

    $this->assertGuest();

    expect(AuditLog::query()
        ->whereBelongsTo($user)
        ->where('activity', 'failed_login')
        ->where('status', 'failure')
        ->exists())->toBeTrue();
});

test('inactive authenticated user is logged out when accessing protected route', function () {
    $user = User::factory()->create([
        'status' => 'inactive',
    ]);

    $this->actingAs($user)
        ->getJson('/me')
        ->assertForbidden()
        ->assertJsonPath('message', 'Akun inactive. Silakan hubungi IT kantor.');

    $this->assertGuest();

    expect(AuditLog::query()
        ->whereBelongsTo($user)
        ->where('activity', 'inactive_session_blocked')
        ->where('status', 'failure')
        ->exists())->toBeTrue();
});

test('authenticated user can fetch current user and logout', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson('/me')
        ->assertSuccessful()
        ->assertJsonPath('email', $user->email);

    $this->postJson('/logout')
        ->assertSuccessful()
        ->assertJsonPath('message', 'Logged out.');

    $this->assertGuest();

    expect(AuditLog::query()
        ->whereBelongsTo($user)
        ->where('activity', 'logout')
        ->where('status', 'success')
        ->exists())->toBeTrue();
});

test('user with temporary password must change it before accessing protected features', function () {
    $role = Role::query()->create(['name' => 'user']);
    $user = User::factory()->create([
        'email' => 'temporary@example.com',
        'role_id' => $role->id,
        'force_password_change' => true,
    ]);

    $this->postJson('/login', [
        'email' => 'temporary@example.com',
        'password' => 'password',
    ])
        ->assertSuccessful()
        ->assertJsonPath('user.force_password_change', true);

    $this->getJson('/documents')
        ->assertForbidden()
        ->assertJsonPath('code', 'password_change_required');

    $this->putJson('/change-password', [
        'current_password' => 'password',
        'password' => 'Changedpassword123!',
        'password_confirmation' => 'Changedpassword123!',
    ])
        ->assertSuccessful()
        ->assertJsonPath('must_login_again', true)
        ->assertJsonPath('user.force_password_change', false);

    $this->getJson('/documents')
        ->assertUnauthorized();

    expect($user->refresh()->force_password_change)->toBeFalse();
});

test('user without pin must create pin before accessing dashboard features', function () {
    $role = Role::query()->create(['name' => 'user']);
    $user = User::factory()->create([
        'email' => 'nopin@example.com',
        'role_id' => $role->id,
        'pin_hash' => null,
    ]);

    $this->postJson('/login', [
        'email' => 'nopin@example.com',
        'password' => 'password',
    ])
        ->assertSuccessful()
        ->assertJsonPath('user.has_pin', false)
        ->assertJsonPath('user.pin_verified', false);

    $this->getJson('/documents')
        ->assertForbidden()
        ->assertJsonPath('code', 'pin_setup_required');

    $this->postJson('/pin/setup', [
        'pin' => '123456',
        'pin_confirmation' => '123456',
    ])
        ->assertSuccessful()
        ->assertJsonPath('user.has_pin', true)
        ->assertJsonPath('user.pin_verified', true);

    expect($user->refresh()->pin_hash)->toStartWith('$2y$')
        ->and($user->pin_hash)->not->toBe('123456')
        ->and(Hash::check('123456', $user->pin_hash))->toBeTrue();

    $this->getJson('/documents')
        ->assertSuccessful();
});

test('user with existing pin must verify pin before accessing dashboard features', function () {
    $role = Role::query()->create(['name' => 'user']);
    $user = User::factory()->create([
        'email' => 'withpin@example.com',
        'role_id' => $role->id,
        'pin_hash' => Hash::make('654321'),
    ]);

    $this->postJson('/login', [
        'email' => 'withpin@example.com',
        'password' => 'password',
    ])
        ->assertSuccessful()
        ->assertJsonPath('user.has_pin', true)
        ->assertJsonPath('user.pin_verified', false);

    $this->getJson('/documents')
        ->assertForbidden()
        ->assertJsonPath('code', 'pin_verification_required');

    $this->postJson('/pin/verify', [
        'pin' => '000000',
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('pin');

    $this->postJson('/pin/verify', [
        'pin' => '654321',
    ])
        ->assertSuccessful()
        ->assertJsonPath('user.pin_verified', true);

    $this->getJson('/documents')
        ->assertSuccessful();

    expect(AuditLog::query()
        ->whereBelongsTo($user)
        ->where('activity', 'pin_verified')
        ->exists())->toBeTrue();
});

test('pin verification is locked temporarily after three wrong attempts', function () {
    $user = User::factory()->create([
        'pin_hash' => Hash::make('654321'),
    ]);

    $this->postJson('/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertSuccessful();

    foreach (range(1, 3) as $attempt) {
        $this->postJson('/pin/verify', [
            'pin' => '000000',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('pin');
    }

    $this->postJson('/pin/verify', [
        'pin' => '654321',
    ])
        ->assertStatus(429)
        ->assertJsonValidationErrors('pin');
});

test('verified user can change pin securely', function () {
    $user = User::factory()->create([
        'pin_hash' => Hash::make('123456'),
    ]);

    $this->actingAs($user)
        ->putJson('/pin/change', [
            'current_pin' => '000000',
            'pin' => '654321',
            'pin_confirmation' => '654321',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('current_pin')
        ->assertJsonPath('message', 'PIN saat ini salah.');

    $this->actingAs($user)
        ->putJson('/pin/change', [
            'current_pin' => '123456',
            'pin' => '654321',
            'pin_confirmation' => '654321',
        ])
        ->assertSuccessful()
        ->assertJsonPath('message', 'PIN berhasil diganti.')
        ->assertJsonPath('user.has_pin', true)
        ->assertJsonPath('user.pin_verified', true);

    expect(Hash::check('654321', $user->refresh()->pin_hash))->toBeTrue()
        ->and($user->pin_hash)->toStartWith('$2y$')
        ->and($user->pin_hash)->not->toBe('654321')
        ->and(Hash::check('123456', $user->pin_hash))->toBeFalse()
        ->and(AuditLog::query()
            ->whereBelongsTo($user)
            ->where('activity', 'pin_change')
            ->exists())->toBeTrue();
});
