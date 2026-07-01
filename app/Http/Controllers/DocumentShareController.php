<?php

namespace App\Http\Controllers;

use App\Enums\SharePermission;
use App\Enums\ShareStatus;
use App\Enums\UserRole;
use App\Models\Document;
use App\Models\DocumentShare;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class DocumentShareController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('viewAny', DocumentShare::class);

        $shares = DocumentShare::query()
            ->with('document:id,original_name,owner_id,mime_type', 'sender:id,name,email', 'receiver:id,name,email')
            ->when(! $request->user()->hasRole('admin'), function ($query) use ($request) {
                $query->where(function ($query) use ($request) {
                    $query->where('sender_id', $request->user()->id)
                        ->orWhere('receiver_id', $request->user()->id);
                });
            })
            ->latest()
            ->paginate(15);

        return response()->json($shares);
    }

    public function create()
    {
        abort(404);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'document_id' => ['required', 'integer', 'exists:documents,id'],
            'receiver_id' => ['required_without:recipients', 'integer', 'exists:users,id', Rule::notIn([$request->user()->id])],
            'permission' => ['required_with:receiver_id', Rule::in([SharePermission::VIEW->value, SharePermission::DOWNLOAD->value])],
            'recipients' => ['required_without:receiver_id', 'array', 'min:1', 'max:50'],
            'recipients.*.receiver_id' => ['required_with:recipients', 'integer', 'distinct', 'exists:users,id', Rule::notIn([$request->user()->id])],
            'recipients.*.permission' => ['required_with:recipients', Rule::in([SharePermission::VIEW->value, SharePermission::DOWNLOAD->value])],
            'message' => ['nullable', 'string', 'max:1000'],
        ]);

        $document = Document::query()->findOrFail($validated['document_id']);
        Gate::authorize('update', $document);

        $recipients = collect($validated['recipients'] ?? [[
            'receiver_id' => $validated['receiver_id'],
            'permission' => $validated['permission'],
        ]]);

        $receiverIds = $recipients->pluck('receiver_id')->all();
        $receivers = User::query()
            ->with('role')
            ->whereIn('id', $receiverIds)
            ->get()
            ->keyBy('id');

        $inactiveReceiver = $receivers->first(fn(User $receiver) => ! $receiver->isActive());

        if ($inactiveReceiver) {
            return response()->json([
                'message' => "Penerima {$inactiveReceiver->email} sedang inactive. Silakan pilih akun aktif.",
            ], 422);
        }

        $invalidRoleReceiver = $receivers->first(fn(User $receiver) => ! $receiver->hasRole(UserRole::USER));

        if ($invalidRoleReceiver) {
            return response()->json([
                'message' => "Dokumen hanya dapat dibagikan ke pengguna dengan role user. {$invalidRoleReceiver->email} bukan user biasa.",
            ], 422);
        }

        $shares = DB::transaction(function () use ($document, $recipients, $request, $validated) {
            return $recipients->map(function (array $recipient) use ($document, $request, $validated) {
                $share = DocumentShare::query()->updateOrCreate(
                    [
                        'document_id' => $document->id,
                        'receiver_id' => $recipient['receiver_id'],
                    ],
                    [
                        'sender_id' => $request->user()->id,
                        'permission' => $recipient['permission'],
                        'message' => $validated['message'] ?? null,
                        'status' => ShareStatus::SENT->value,
                        'read_at' => null,
                        'downloaded_at' => null,
                    ],
                );

                app(AuditLogger::class)->record($request, 'share_file', 'Document shared.', [
                    'document_id' => $document->id,
                    'receiver_id' => $share->receiver_id,
                    'permission' => $share->permission,
                ]);

                return $share->load('document', 'receiver:id,name,email');
            })->values();
        });

        if (! $request->has('recipients')) {
            return response()->json($shares->first(), 201);
        }

        return response()->json([
            'message' => "{$shares->count()} penerima berhasil diberi akses dokumen.",
            'shared_count' => $shares->count(),
            'shares' => $shares,
        ], 201);
    }

    public function show(Request $request, DocumentShare $documentShare)
    {
        Gate::authorize('view', $documentShare);

        if ($documentShare->receiver_id === $request->user()->id && $documentShare->read_at === null) {
            $documentShare->update([
                'status' => ShareStatus::READ->value,
                'read_at' => now(),
            ]);
        }

        return response()->json($documentShare->load('document', 'sender:id,name,email', 'receiver:id,name,email'));
    }

    public function edit(DocumentShare $documentShare)
    {
        abort(404);
    }

    public function update(Request $request, DocumentShare $documentShare)
    {
        Gate::authorize('update', $documentShare);

        $validated = $request->validate([
            'permission' => ['required', Rule::in([SharePermission::VIEW->value, SharePermission::DOWNLOAD->value])],
            'message' => ['nullable', 'string', 'max:1000'],
        ]);

        $previousPermission = $documentShare->permission;
        $previousMessage = $documentShare->message;

        $documentShare->update($validated);

        app(AuditLogger::class)->record($request, 'share_file', 'Document share permission updated.', [
            'document_id' => $documentShare->document_id,
            'receiver_id' => $documentShare->receiver_id,
            'old_permission' => $previousPermission,
            'new_permission' => $documentShare->permission,
            'message_changed' => $previousMessage !== $documentShare->message,
        ]);

        return response()->json($documentShare);
    }

    public function destroy(Request $request, DocumentShare $documentShare)
    {
        Gate::authorize('delete', $documentShare);

        $documentShare->delete();

        app(AuditLogger::class)->record($request, 'unshare_file', 'Document share revoked.', [
            'document_id' => $documentShare->document_id,
            'receiver_id' => $documentShare->receiver_id,
        ]);

        return response()->noContent();
    }
}
