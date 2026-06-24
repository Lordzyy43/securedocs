<?php

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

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
        ->assertJsonPath('message', 'Your account is inactive.');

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
        ->assertJsonPath('message', 'Your account is inactive.');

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
