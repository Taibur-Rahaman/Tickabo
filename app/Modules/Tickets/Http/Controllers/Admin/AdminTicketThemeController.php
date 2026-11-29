<?php

namespace App\Modules\Tickets\Http\Controllers\Admin;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Tickets\Http\Controllers\CustomerTicketController;
use App\Modules\Tickets\Services\TicketRenderer;
use App\Modules\Tickets\Themes\BannerStore;
use App\Modules\Tickets\Themes\ThemeSave;
use App\Modules\Tickets\Themes\TicketThemes;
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
        $request->validate(['banner' => ['required', 'file']]);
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
        $data = $request->validate(['background' => ['required', 'file'], 'class' => ThemeSave::classRule()]);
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

    public function preview(Request $request, string $event): Response
    {
        if ($denied = $this->deny($request, 'ticket_theme.preview')) {
            return $denied;
        }
        $model = $this->event($event);

        return CustomerTicketController::htmlResponse($this->renderer->preview($model, ThemeSave::previewClass($model, $request->query('class'))));
    }

    private function present(Event $event): array
    {
        $theme = TicketThemes::forEvent($event);

        return [
            'event_id' => $event->id,
            'theme' => $theme,
            'explicit' => $event->ticket_theme !== null,
            'has_banner' => (bool) $event->ticket_banner_path,
            'has_background' => TicketThemes::backgroundPath($event->ticket_theme_colors) !== null,
            // FINAL A4 TICKET SPEC: the admin side CAN upload the full-page background.
            'can_upload_background' => true,
            'asset_specs' => TicketThemes::assetSpecs(),
            'header_background_presets' => TicketThemes::headerBackgroundPresets(),
            'display_options' => $options = TicketThemes::displayOptions($event->ticket_theme_colors),
            // The colour of text placed over the header image (banner-aware). Named apart from
            // `theme.text_color_resolved`, which is the BODY text colour and follows the page
            // background: the two used to share one name and could disagree.
            'header_text_color' => TicketThemes::resolveTextColor($theme, $event->ticket_banner_path, $options['text_color']),
            // Per-category saved designs (OD-042): same shape as the organizer response.
            'classes' => ThemeSave::classNames($event),
            'class_designs' => TicketThemes::classDesigns($event->ticket_theme_colors),
            'class_backgrounds' => TicketThemes::classBackgrounds($event->ticket_theme_colors),
            'themes' => collect(TicketThemes::builtIn())->map(function ($t, $key) {
                $resolved = TicketThemes::resolve($key, null);

                return $resolved + ['default' => $key === TicketThemes::defaultKey(), 'class_gradients' => TicketThemes::classGradients($resolved)];
            })->values()->all(),
            'class_gradients' => TicketThemes::classGradients($theme),
        ];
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
