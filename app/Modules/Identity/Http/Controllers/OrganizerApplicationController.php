<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\OrganizerApplication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Phase 3.2 (OD-037): organizer applicant flow. A signed-in user submits ID proof; an admin
 * reviews it through the admin queue. Registration still creates CUSTOMER only — approval must
 * NEVER create a self-serve organizer role (the role is granted by the admin queue, same path
 * UserAdminController uses). Organizer signup files the pending application with no ID proof yet
 * (DOCUMENT_TYPE_NOT_SUBMITTED); the applicant attaches the proof here afterwards. No email is
 * sent; the admin contacts the applicant manually.
 */
final class OrganizerApplicationController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(private readonly AuditLogger $audit) {}

    public function page(): Response
    {
        return response()->view('organizer-application', [
            'apiBase' => rtrim(url('/api'), '/'),
            'assetVersion' => self::assetVersion(),
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }

    /**
     * Submit ID proof. One open application per user — a second pending one is 409. The file is
     * stored on the local disk under an unguessable hash name; it is never reachable by a public URL.
     * Exception: an open application filed by organizer signup has no proof yet
     * (DOCUMENT_TYPE_NOT_SUBMITTED) — submitting here attaches the proof to that same
     * application instead of a 409, so the applicant can complete the request they already filed.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'document_type' => ['required', Rule::in(OrganizerApplication::DOCUMENT_TYPES)],
            'document' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ]);

        $open = OrganizerApplication::query()
            ->where('user_id', $user->id)->where('status', OrganizerApplication::STATUS_PENDING)->first();
        if ($open && $open->document_path !== null) {
            return response()->json(['message' => 'You already have a pending application.'], 409);
        }

        // Uuid name + the original extension (openable when downloaded), still unguessable as a path.
        $path = Storage::disk('local')->putFileAs(
            'organizer-applications/'.$user->id,
            $request->file('document'),
            Str::uuid()->toString().'.'.$request->file('document')->getClientOriginalExtension()
        );
        if ($open) {
            $open->forceFill([
                'document_type' => $data['document_type'],
                'document_path' => $path,
            ])->save();
            $app = $open->fresh();
            $this->audit->record('organizer.application.submitted', 'success', $user->id, 'organizer_application', $app->id, [
                'document_type' => $data['document_type'],
            ]);

            return response()->json(['data' => $this->row($app)], 200);
        }
        $app = OrganizerApplication::create([
            'user_id' => $user->id,
            'document_type' => $data['document_type'],
            'document_path' => $path,
            'status' => OrganizerApplication::STATUS_PENDING,
        ]);
        $this->audit->record('organizer.application.submitted', 'success', $user->id, 'organizer_application', $app->id, [
            'document_type' => $data['document_type'],
        ]);

        return response()->json(['data' => $this->row($app)], 201);
    }

    /**
     * Cache-busting stamp for the organizer-application assets (Brief G §A: the
     * unversioned links let a stale cached stylesheet hide the live 7fr/5fr
     * two-column layout). Mirrors TicketThemePageController::assetVersion().
     */
    private static function assetVersion(): string
    {
        $mtimes = array_map(fn ($f) => is_file($p = public_path($f)) ? filemtime($p) : 0,
            ['history-assets/history.css', 'applicant-assets/organizer-application.css', 'applicant-assets/organizer-application.js']);

        return (string) max($mtimes);
    }

    /** The signed-in user's own application (latest), if any — nothing of anyone else's. */
    public function mine(Request $request): JsonResponse
    {
        $app = OrganizerApplication::query()->where('user_id', $request->user()->id)
            ->orderByDesc('created_at')->orderBy('id')->first();

        return response()->json(['data' => $app ? $this->row($app) : null]);
    }

    /** @return array<string, mixed> */
    private function row(OrganizerApplication $app): array
    {
        return [
            'id' => $app->id,
            'user_id' => $app->user_id,
            'document_type' => $app->document_type,
            'status' => $app->status,
            'review_reason' => $app->review_reason,
            'submitted_at' => $app->created_at?->toIso8601String(),
            'updated_at' => $app->updated_at?->toIso8601String(),
        ];
    }
}
