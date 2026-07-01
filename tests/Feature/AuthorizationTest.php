<?php

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentShare;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function makeUserWithRole(string $roleName): User
{
    $role = Role::query()->firstOrCreate(['name' => $roleName]);

    return User::factory()->create(['role_id' => $role->id]);
}

function makeDocumentFor(User $owner, string $contents = 'secret document'): Document
{
    Storage::disk('local')->put('documents/'.$owner->id.'/test.bin', Crypt::encryptString($contents));

    return Document::query()->create([
        'owner_id' => $owner->id,
        'file_name' => 'encrypted.bin',
        'original_name' => 'contract.pdf',
        'file_path' => 'documents/'.$owner->id.'/test.bin',
        'file_size' => strlen($contents),
        'mime_type' => 'application/pdf',
        'file_hash' => hash('sha256', $contents),
        'encrypted' => true,
    ]);
}

test('unshared user cannot view update delete or download another user document', function () {
    Storage::fake('local');

    $owner = makeUserWithRole('user');
    $otherUser = makeUserWithRole('user');
    $document = makeDocumentFor($owner);

    $this->actingAs($otherUser)->getJson("/documents/{$document->id}")->assertForbidden();
    $this->actingAs($otherUser)->patchJson("/documents/{$document->id}", [
        'original_name' => 'renamed.pdf',
    ])->assertForbidden();
    $this->actingAs($otherUser)->deleteJson("/documents/{$document->id}")->assertForbidden();
    $this->actingAs($otherUser)->getJson("/documents/{$document->id}/download")->assertForbidden();
});

test('admin cannot list or view user documents for privacy', function () {
    Storage::fake('local');

    $admin = makeUserWithRole('admin');
    $firstOwner = makeUserWithRole('user');
    $secondOwner = makeUserWithRole('user');
    $firstDocument = makeDocumentFor($firstOwner);
    makeDocumentFor($secondOwner);

    $this->actingAs($admin)
        ->getJson('/documents')
        ->assertForbidden();

    $this->actingAs($admin)
        ->getJson("/documents/{$firstDocument->id}")
        ->assertForbidden();
});

test('shared receiver can view but view permission cannot download document', function () {
    Storage::fake('local');

    $owner = makeUserWithRole('user');
    $receiver = makeUserWithRole('user');
    $document = makeDocumentFor($owner);

    DocumentShare::query()->create([
        'document_id' => $document->id,
        'sender_id' => $owner->id,
        'receiver_id' => $receiver->id,
        'permission' => 'view',
        'status' => 'sent',
    ]);

    $this->actingAs($receiver)
        ->getJson("/documents/{$document->id}")
        ->assertSuccessful()
        ->assertJsonPath('id', $document->id);

    $this->actingAs($receiver)
        ->getJson("/documents/{$document->id}/download")
        ->assertForbidden();
});

test('shared receiver only sees their own share metadata on document detail', function () {
    Storage::fake('local');

    $owner = makeUserWithRole('user');
    $firstReceiver = makeUserWithRole('user');
    $secondReceiver = makeUserWithRole('user');
    $document = makeDocumentFor($owner);

    DocumentShare::query()->create([
        'document_id' => $document->id,
        'sender_id' => $owner->id,
        'receiver_id' => $firstReceiver->id,
        'permission' => 'view',
        'status' => 'sent',
    ]);

    DocumentShare::query()->create([
        'document_id' => $document->id,
        'sender_id' => $owner->id,
        'receiver_id' => $secondReceiver->id,
        'permission' => 'download',
        'status' => 'sent',
    ]);

    $this->actingAs($firstReceiver)
        ->getJson("/documents/{$document->id}")
        ->assertSuccessful()
        ->assertJsonCount(1, 'shares')
        ->assertJsonPath('shares.0.receiver_id', $firstReceiver->id);
});

test('receiver with download permission can download shared document', function () {
    Storage::fake('local');

    $owner = makeUserWithRole('user');
    $receiver = makeUserWithRole('user');
    $document = makeDocumentFor($owner, 'downloadable contents');

    $share = DocumentShare::query()->create([
        'document_id' => $document->id,
        'sender_id' => $owner->id,
        'receiver_id' => $receiver->id,
        'permission' => 'download',
        'status' => 'sent',
    ]);

    $this->actingAs($receiver)
        ->get("/documents/{$document->id}/download")
        ->assertSuccessful()
        ->assertContent('downloadable contents');

    $share->refresh();

    expect($share->status)->toBe('downloaded')
        ->and($share->downloaded_at)->not->toBeNull();

    expect(AuditLog::query()
        ->whereBelongsTo($receiver)
        ->where('activity', 'download')
        ->exists())->toBeTrue();
});

test('download is rejected when decrypted document hash does not match metadata', function () {
    Storage::fake('local');

    $owner = makeUserWithRole('user');
    $document = makeDocumentFor($owner, 'original contents');

    $document->update([
        'file_hash' => hash('sha256', 'different contents'),
    ]);

    $this->actingAs($owner)
        ->get("/documents/{$document->id}/download")
        ->assertStatus(409);
});

test('document cannot be shared to admin users', function () {
    Storage::fake('local');

    $owner = makeUserWithRole('user');
    $admin = makeUserWithRole('admin');
    $document = makeDocumentFor($owner);

    $this->actingAs($owner)
        ->postJson('/document-shares', [
            'document_id' => $document->id,
            'receiver_id' => $admin->id,
            'permission' => 'view',
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', "Dokumen hanya dapat dibagikan ke pengguna dengan role user. {$admin->email} bukan user biasa.");

    $this->assertDatabaseMissing('document_shares', [
        'document_id' => $document->id,
        'receiver_id' => $admin->id,
    ]);
});

test('document can be shared to multiple users with different permissions', function () {
    Storage::fake('local');

    $owner = makeUserWithRole('user');
    $viewReceiver = makeUserWithRole('user');
    $downloadReceiver = makeUserWithRole('user');
    $document = makeDocumentFor($owner);

    $this->actingAs($owner)
        ->postJson('/document-shares', [
            'document_id' => $document->id,
            'recipients' => [
                [
                    'receiver_id' => $viewReceiver->id,
                    'permission' => 'view',
                ],
                [
                    'receiver_id' => $downloadReceiver->id,
                    'permission' => 'download',
                ],
            ],
            'message' => 'Please review this document.',
        ])
        ->assertCreated()
        ->assertJsonPath('shared_count', 2)
        ->assertJsonCount(2, 'shares');

    $this->assertDatabaseHas('document_shares', [
        'document_id' => $document->id,
        'receiver_id' => $viewReceiver->id,
        'permission' => 'view',
        'message' => 'Please review this document.',
    ]);

    $this->assertDatabaseHas('document_shares', [
        'document_id' => $document->id,
        'receiver_id' => $downloadReceiver->id,
        'permission' => 'download',
        'message' => 'Please review this document.',
    ]);

    expect(AuditLog::query()
        ->whereBelongsTo($owner)
        ->where('activity', 'share_file')
        ->count())->toBe(2);
});

test('multi recipient share rejects duplicate receivers before writing data', function () {
    Storage::fake('local');

    $owner = makeUserWithRole('user');
    $receiver = makeUserWithRole('user');
    $document = makeDocumentFor($owner);

    $this->actingAs($owner)
        ->postJson('/document-shares', [
            'document_id' => $document->id,
            'recipients' => [
                [
                    'receiver_id' => $receiver->id,
                    'permission' => 'view',
                ],
                [
                    'receiver_id' => $receiver->id,
                    'permission' => 'download',
                ],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('recipients.1.receiver_id');

    $this->assertDatabaseMissing('document_shares', [
        'document_id' => $document->id,
        'receiver_id' => $receiver->id,
    ]);
});

test('updating share permission records an audit log', function () {
    Storage::fake('local');

    $owner = makeUserWithRole('user');
    $receiver = makeUserWithRole('user');
    $document = makeDocumentFor($owner);

    $share = DocumentShare::query()->create([
        'document_id' => $document->id,
        'sender_id' => $owner->id,
        'receiver_id' => $receiver->id,
        'permission' => 'view',
        'status' => 'sent',
    ]);

    $this->actingAs($owner)
        ->putJson("/document-shares/{$share->id}", [
            'permission' => 'download',
            'message' => 'Updated access level.',
        ])
        ->assertSuccessful()
        ->assertJsonPath('permission', 'download');

    expect(AuditLog::query()
        ->whereBelongsTo($owner)
        ->where('activity', 'share_file')
        ->where('description', 'Document share permission updated.')
        ->where('metadata->document_id', $document->id)
        ->where('metadata->receiver_id', $receiver->id)
        ->where('metadata->old_permission', 'view')
        ->where('metadata->new_permission', 'download')
        ->exists())->toBeTrue();
});

test('admin cannot inspect document shares for privacy', function () {
    Storage::fake('local');

    $admin = makeUserWithRole('admin');
    $owner = makeUserWithRole('user');
    $receiver = makeUserWithRole('user');
    $document = makeDocumentFor($owner);

    $share = DocumentShare::query()->create([
        'document_id' => $document->id,
        'sender_id' => $owner->id,
        'receiver_id' => $receiver->id,
        'permission' => 'view',
        'status' => 'sent',
    ]);

    $this->actingAs($admin)
        ->getJson('/document-shares')
        ->assertForbidden();

    $this->actingAs($admin)
        ->getJson("/document-shares/{$share->id}")
        ->assertForbidden();
});

test('only admin can read audit logs', function () {
    $admin = makeUserWithRole('admin');
    $user = makeUserWithRole('user');
    $auditLog = AuditLog::query()->create([
        'user_id' => $user->id,
        'activity' => 'upload',
        'description' => 'Document uploaded.',
    ]);

    $this->actingAs($user)->getJson('/audit-logs')->assertForbidden();
    $this->actingAs($user)->getJson("/audit-logs/{$auditLog->id}")->assertForbidden();

    $this->actingAs($admin)->getJson('/audit-logs')->assertSuccessful();
    $this->actingAs($admin)
        ->getJson("/audit-logs/{$auditLog->id}")
        ->assertSuccessful()
        ->assertJsonPath('id', $auditLog->id);
});
