<?php

namespace App\Modules\Tickets\Http\Controllers\Admin;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Tickets\Http\Controllers\CustomerTicketController;
use App\Modules\Tickets\Services\TicketRenderer;
use App\Modules\Tickets\Themes\BannerStore;
use App\Modules\Tickets\Themes\ThemeSave;
use App\Modules\Tickets\Themes\TicketStudio;
use App\Modules\Tickets\Themes\TicketThemes;
use App\Support\ImageUploads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * OD-042 (Fix 2): the admin side of the per-event ticket theme. One theme per event — the organizer
 * picks it (TicketThemeController), and an admin can change it here. Same validation + same storage
 * (`events.ticket_theme` / `ticket_theme_colors`), same audit action (`event.ticket_theme_updated`,
 * with `by_admin: true`), so the organizer's picker and the admin override can never drift apart.
 * Field contract for the PDF download fix (Fix 1): the download reads the same columns through
 * `TicketThemes::forEvent($event, $ticketClass)` + `TicketThemes::gradientForClass()`.
 *
 *  GET /api/admin/events/{event}/ticket-theme          current theme + catalogue + class gradients
 *  PUT /api/admin/events/{event}/ticket-theme          change the theme (same body as the organizer route)
 *  GET /api/admin/events/{event}/ticket-theme/preview   themed sample HTML (General class)
 */
final class AdminTicketThemeController
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly BannerStore $banners,
        private readonly TicketRenderer $renderer,
        private readonly AuditLogger $audit,
    ) {}

    /** Phase 6 (Ticket Studio): the event dropdown for the admin side — every active/upcoming event. */
    public function studioEvents(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'ticket_studio.events')) {
            return $denied;
        }

        return response()->json(['data' => TicketStudio::events(null)]);
    }

    /** Phase 6: the Sample Fest preview (no event, nothing stored). */
    public function samplePreview(Request $request): Response|JsonResponse
    {
        if ($denied = $this->deny($request, 'ticket_studio.sample')) {
            return $denied;
        }

        return CustomerTicketController::htmlResponse(TicketStudio::samplePreview($this->renderer, $request));
    }

    public function show(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->deny($request, 'ticket_theme.view')) {
            return $denied;
        }
        $model = $this->event($event);

        return response()->json(['data' => $this->present($model)]);
    }

    public function update(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->deny($request, 'ticket_theme.update')) {
            return $denied;
        }
        $model = $this->event($event);
        $saved = ThemeSave::apply($model, $request->validate(ThemeSave::rules()));
        $this->audit->record('event.ticket_theme_updated', 'success', $request->user()->id, 'event', $model->id,
            ['theme' => $saved['theme']] + ($saved['class'] !== null ? ['class' => $saved['class']] : [])
            + ['previous' => $saved['previous'], 'by_admin' => true] + ($saved['custom'] ?? []) + $saved['options']);

        return response()->json(['data' => $this->present($saved['event'])]);
    }

    /**
     * Admin header-banner endpoints (OD-042, owner rule 2026-11-28): the header upload belongs to
     * moderator + organizer + admin — "moderator" is the admin panel here (no separate moderator
     * role exists; Super Admin or an Admin with the `events.theme` grant). Same BannerStore path as
     * the organizer side, same audit actions (with `by_admin: true`). The FULL-BACKGROUND upload
     * (FINAL A4 TICKET SPEC) is moderator + admin only and lives in uploadBackground() below —
     * the organizer side has no background endpoint at all.
     */
    public function uploadBanner(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->deny($request, 'ticket_theme.banner')) {
            return $denied;
        }
        $model = $this->event($event);
        // H-I1: name a failed upload itself before the `file` rule answers with the generic "failed to upload".
        if (($file = $request->file('banner')) !== null
            && ($message = ImageUploads::uploadErrorMessage($file, (int) config('ticket_themes.banner.max_kb'))) !== null) {
            throw ValidationException::withMessages(['banner' => $message]);
        }
        // H-I1: when no file arrives at all, say so plainly instead of "The banner field is required."
        $request->validate(['banner' => ['required', 'file']],
            ['banner.required' => 'No image was received. Choose a PNG, JPEG or WebP image and try again.']);
        $this->banners->store($model, $request->file('banner'));
        $this->audit->record('event.ticket_banner_uploaded', 'success', $request->user()->id, 'event', $model->id,
            ['bytes' => $request->file('banner')->getSize(), 'by_admin' => true]);

        return response()->json(['data' => $this->present($model->fresh())], 201);
    }

    public function usePresetBanner(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->deny($request, 'ticket_theme.banner')) {
            return $denied;
        }
        $model = $this->event($event);
        $presets = collect(TicketThemes::headerBackgroundPresets())->keyBy('key');
        $data = $request->validate(['preset' => ['required', 'string', Rule::in($presets->keys()->all())]]);
        $preset = $presets[$data['preset']];
        $path = public_path(ltrim($preset['url'], '/'));
        $file = new UploadedFile($path, basename($path), 'image/png', null, true);
        $this->banners->store($model, $file);
        $this->audit->record('event.ticket_banner_preset', 'success', $request->user()->id, 'event', $model->id,
            ['preset' => $data['preset'], 'bytes' => filesize($path), 'by_admin' => true]);

        return response()->json(['data' => $this->present($model->fresh())], 201);
    }

    public function removeBanner(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->deny($request, 'ticket_theme.banner')) {
            return $denied;
        }
        $model = $this->event($event);
        if ($this->banners->remove($model)) {
            $this->audit->record('event.ticket_banner_removed', 'success', $request->user()->id, 'event', $model->id, ['by_admin' => true]);
        }

        return response()->json(['data' => $this->present($model->fresh())]);
    }

    /**
     * FINAL A4 TICKET SPEC (owner 2026-11-28 ~09:10 +06, authoritative): the FULL-PAGE background
     * upload (layer 1) — Admin + Moderator ONLY. "Moderator" is the admin panel here (no separate
     * moderator role exists; Super Admin or an Admin with the `events.theme` grant — same deny()
     * as the header endpoints). The organizer side has NO background endpoint at all, so an
     * organizer cannot upload a background even by calling the API directly. Same BannerStore
     * path as the header banner, same audit actions (with `by_admin: true`).
     */
    public function uploadBackground(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->deny($request, 'ticket_theme.background')) {
            return $denied;
        }
        $model = $this->event($event);
        // Optional `class`: the background is saved for that ticket category only and wins for it
        // at render; without it this is the event-level background, as before.
        // H-I1: name a failed upload itself before the `file` rule answers with the generic "failed to upload".
        if (($file = $request->file('background')) !== null
            && ($message = ImageUploads::uploadErrorMessage($file, (int) config('ticket_themes.background.max_kb'))) !== null) {
            throw ValidationException::withMessages(['background' => $message]);
        }
        // H-I1: when no file arrives at all, say so plainly instead of "The background field is required."
        $data = $request->validate(['background' => ['required', 'file'], 'class' => ThemeSave::classRule()],
            ['background.required' => 'No image was received. Choose a PNG, JPEG or WebP image and try again.']);
        $class = isset($data['class']) ? TicketThemes::cleanClassName($data['class']) : null;
        if ($class !== null && TicketThemes::classLimitReached($model->ticket_theme_colors, $class)) {
            throw ValidationException::withMessages(['class' => 'This event already has '.TicketThemes::CLASS_DESIGNS_MAX.' saved category designs.']);
        }
        $this->banners->storeBackground($model, $request->file('background'), $class);
        $this->audit->record('event.ticket_background_uploaded', 'success', $request->user()->id, 'event', $model->id,
            ['bytes' => $request->file('background')->getSize(), 'by_admin' => true] + ($class !== null ? ['class' => $class] : []));

        return response()->json(['data' => $this->present($model->fresh())], 201);
    }

    public function removeBackground(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->deny($request, 'ticket_theme.background')) {
            return $denied;
        }
        $model = $this->event($event);
        $data = $request->validate(['class' => ThemeSave::classRule()]);
        $class = isset($data['class']) ? TicketThemes::cleanClassName($data['class']) : null;
        if ($this->banners->removeBackground($model, $class)) {
            $this->audit->record('event.ticket_background_removed', 'success', $request->user()->id, 'event', $model->id,
                ['by_admin' => true] + ($class !== null ? ['class' => $class] : []));
        }

        return response()->json(['data' => $this->present($model->fresh())]);
    }

    /**
     * Phase 6 (Ticket Studio, panel 1): a full-page background PRESET (Purple Night / Sunset). Same
     * Admin + Moderator gate as the upload, and the preset file goes through the same BannerStore
     * validation + GD re-encode, so a preset can never bring an unvalidated file in. Optional `class`.
     */
    public function usePresetBackground(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->deny($request, 'ticket_theme.background')) {
            return $denied;
        }
        $model = $this->event($event);
        $presets = collect(TicketThemes::backgroundPresets())->keyBy('key');
        $data = $request->validate(['preset' => ['required', 'string', Rule::in($presets->keys()->all())], 'class' => ThemeSave::classRule()]);
        $class = isset($data['class']) ? TicketThemes::cleanClassName($data['class']) : null;
        if ($class !== null && TicketThemes::classLimitReached($model->ticket_theme_colors, $class)) {
            throw ValidationException::withMessages(['class' => 'This event already has '.TicketThemes::CLASS_DESIGNS_MAX.' saved category designs.']);
        }
        $path = public_path(ltrim($presets[$data['preset']]['url'], '/'));
        $this->banners->storeBackground($model, new UploadedFile($path, basename($path), 'image/png', null, true), $class);
        $this->audit->record('event.ticket_background_preset', 'success', $request->user()->id, 'event', $model->id,
            ['preset' => $data['preset'], 'by_admin' => true] + ($class !== null ? ['class' => $class] : []));

        return response()->json(['data' => $this->present($model->fresh())], 201);
    }

    /**
     * Phase 6 (Brief D): the event's Terms & Conditions, ADMIN ONLY (the organizer API has no such route).
     * One term per line; empty = back to the standard terms. Printed on the PDF and the HTML ticket.
     */
    public function updateTerms(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->deny($request, 'ticket_terms.update')) {
            return $denied;
        }
        $model = $this->event($event);
        $data = $request->validate(['terms' => ['present', 'nullable', 'string', 'max:5000']]);
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) ($data['terms'] ?? '')) ?: []), fn ($l) => $l !== ''));
        if (count($lines) > 30) {
            throw ValidationException::withMessages(['terms' => 'At most 30 terms.']);
        }
        $terms = $lines === [] ? null : implode("\n", $lines);
        $model->forceFill(['terms' => $terms])->save();
        $this->audit->record('event.ticket_terms_updated', 'success', $request->user()->id, 'event', $model->id,
            ['by_admin' => true, 'lines' => count($lines)]);

        return response()->json(['data' => $this->present($model->fresh())]);
    }

    /**
     * Brief H, H-B1: the event's header lines (season / tagline / artists), ADMIN ONLY (the
     * organizer API has no such route). Empty = the line does not render. Printed on the PDF
     * and the HTML ticket from the event's columns, frozen into a ticket's snapshot at sale.
     */
    public function updateHeaderLines(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->deny($request, 'ticket_header_lines.update')) {
            return $denied;
        }
        $model = $this->event($event);
        $data = $request->validate([
            'season_line' => ['nullable', 'string', 'max:60'],
            'tagline' => ['nullable', 'string', 'max:120'],
            'artists_line' => ['nullable', 'string', 'max:120'],
        ]);
        $clean = fn (mixed $v): ?string => is_string($v) && trim($v) !== '' ? trim($v) : null;
        $model->forceFill([
            'season_line' => $clean($data['season_line'] ?? null),
            'tagline' => $clean($data['tagline'] ?? null),
            'artists_line' => $clean($data['artists_line'] ?? null),
        ])->save();
        $this->audit->record('event.ticket_header_lines_updated', 'success', $request->user()->id, 'event', $model->id,
            ['by_admin' => true]);

        return response()->json(['data' => $this->present($model->fresh())]);
    }

    public function preview(Request $request, string $event): Response
    {
        if ($denied = $this->deny($request, 'ticket_theme.preview')) {
            return $denied;
        }
        $model = $this->event($event);

        return CustomerTicketController::htmlResponse(ThemeSave::preview($this->renderer, $model, $request));
    }

    private function present(Event $event): array
    {
        // Phase 6: one builder for both sides (ThemeSave::present). The admin side CAN upload the
        // full-page background and edit the terms.
        return ThemeSave::present($event, admin: true);
    }

    private function event(string $eventId): Event
    {
        abort_unless(Str::isUuid($eventId), 404);

        return Event::query()->findOrFail($eventId);
    }

    /** Super Admin, or an Admin with a platform-wide `events.theme` grant. Everyone else: 403 + audit row. */
    private function deny(Request $request, string $action): ?JsonResponse
    {
        $user = $request->user();
        if ($this->access->can($user, 'events.theme', null)) {
            return null;
        }
        $this->audit->record('ticket_theme', 'denied', $user->id, 'event', null, [
            'reason' => 'admin_grant_required', 'action' => $action, 'grant' => 'events.theme',
        ]);

        return response()->json(['message' => 'Forbidden.'], 403);
    }
}
