<?php

namespace App\Modules\Tickets\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Services\OrganizerEventAccess;
use App\Modules\Identity\Services\AccessControl;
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
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * OD-031 (Task 15): the organizer views how its event's tickets look. Same access rule as editing the
 * event (events.update; 403 + audit for anyone else) for the read side. Presentation only: tickets, QR credentials,
 * validation, snapshots and orders are never touched by the change itself — and already-issued tickets
 * keep the theme snapshotted at sale (portal QA #6), so a change alters only tickets sold after it.
 *
 * DECISION-5 (Brief E fix): theme create/change is moderator/admin/super-admin ONLY (the
 * `events.theme` grant, same gate as the admin side). Organizers only LOOK at the designs —
 * update() refuses them server-side (403 + audit), so hiding the save button in the UI is not
 * the only gate; a direct API call cannot bypass it either. Theme changes go through the
 * admin endpoint (AdminTicketThemeController::update).
 */
final class TicketThemeController
{
    public function __construct(
        private readonly OrganizerEventAccess $events,
        private readonly BannerStore $banners,
        private readonly TicketRenderer $renderer,
        private readonly AuditLogger $audit,
    ) {}

    public function catalogue(): JsonResponse
    {
        // OD-042 (Fix 2): every theme carries its per-class gradients, so the picker can preview each class.
        return response()->json(['data' => [
            'themes' => TicketThemes::catalogue(),
            'header_background_presets' => TicketThemes::headerBackgroundPresets(),
            'background_presets' => TicketThemes::backgroundPresets(),
            'asset_specs' => TicketThemes::assetSpecs(),
            'custom' => ['layouts' => TicketThemes::layouts(), 'colors' => 'hex #RRGGBB', 'banner' => $this->bannerRules(), 'background' => $this->backgroundRules()],
        ]]);
    }

    /**
     * Phase 6 (Ticket Studio): the event dropdown — the caller's OWN active/upcoming events only (the
     * organizer scope of events.view: never another organizer's, never cancelled or finished ones).
     * The page always adds "Sample Fest" on top, so an organizer with no events still has a ticket to design.
     */
    public function studioEvents(Request $request, AccessControl $access): JsonResponse
    {
        return response()->json(['data' => TicketStudio::events($access->organizerScope($request->user(), 'events.view'))]);
    }

    /** Phase 6: the Sample Fest preview (no event, nothing stored) for anyone with an organizer scope. */
    public function samplePreview(Request $request, AccessControl $access): Response|JsonResponse
    {
        if ($access->organizerScope($request->user(), 'events.view') === []) {
            $this->audit->record('organizer.access_denied', 'denied', $request->user()->id, 'event', null, ['action' => 'ticket_studio.sample', 'permission' => 'events.view']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return CustomerTicketController::htmlResponse(TicketStudio::samplePreview($this->renderer, $request));
    }

    public function show(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'events.view', 'ticket_theme.view');

        return response()->json(['data' => $this->present($model)]);
    }

    public function update(Request $request, string $event, AccessControl $access): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'events.update', 'ticket_theme.update');
        // DECISION-5 (Brief E fix): theme create/change is moderator/admin/super-admin only —
        // the `events.theme` grant (Super Admin, or an Admin with the grant). The organizer
        // scope check above still runs first, so another organizer/customer keeps the old
        // `organizer.access_denied` outcome; the event's OWN organizer is refused here.
        if (! $access->can($request->user(), 'events.theme', null)) {
            $this->audit->record('ticket_theme', 'denied', $request->user()->id, 'event', $model->id, [
                'reason' => 'admin_grant_required', 'action' => 'ticket_theme.update', 'grant' => 'events.theme',
            ]);

            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $saved = ThemeSave::apply($model, $request->validate(ThemeSave::rules()));
        $this->audit->record('event.ticket_theme_updated', 'success', $request->user()->id, 'event', $model->id,
            ['theme' => $saved['theme']] + ($saved['class'] !== null ? ['class' => $saved['class']] : [])
            + ['previous' => $saved['previous']] + ($saved['custom'] ?? []) + $saved['options']);

        return response()->json(['data' => $this->present($saved['event'])]);
    }

    public function uploadBanner(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'events.update', 'ticket_theme.banner');
        // H-I1: name a failed upload itself (e.g. interrupted) before the `file` rule answers with
        // the generic "failed to upload" — the store reports the same wording for the same failure.
        if (($file = $request->file('banner')) !== null
            && ($message = ImageUploads::uploadErrorMessage($file, (int) config('ticket_themes.banner.max_kb'))) !== null) {
            throw ValidationException::withMessages(['banner' => $message]);
        }
        // H-I1: when no file arrives at all (nothing chosen, or the file was rejected by the server
        // before PHP handed it over), say so plainly instead of "The banner field is required."
        $request->validate(['banner' => ['required', 'file']],
            ['banner.required' => 'No image was received. Choose a PNG, JPEG or WebP image and try again.']); // type/size/pixels are checked from the bytes by BannerStore
        $this->banners->store($model, $request->file('banner'));
        $this->audit->record('event.ticket_banner_uploaded', 'success', $request->user()->id, 'event', $model->id,
            ['bytes' => $request->file('banner')->getSize()]);

        return response()->json(['data' => $this->present($model->fresh())], 201);
    }

    public function removeBanner(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'events.update', 'ticket_theme.banner');
        if ($this->banners->remove($model)) {
            $this->audit->record('event.ticket_banner_removed', 'success', $request->user()->id, 'event', $model->id, []);
        }

        return response()->json(['data' => $this->present($model->fresh())]);
    }

    /**
     * Use one of the owner-supplied header-background presets (OD-042): the preset file is copied
     * through BannerStore exactly like an upload — same type/size/pixel validation, same GD
     * re-encode, same private-disk storage — so a preset can never smuggle an unvalidated file in.
     * The admin side has the same endpoints (AdminTicketThemeController).
     */
    public function usePresetBanner(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'events.update', 'ticket_theme.banner');
        $presets = collect(TicketThemes::headerBackgroundPresets())->keyBy('key');
        $data = $request->validate(['preset' => ['required', 'string', Rule::in($presets->keys()->all())]]);
        $preset = $presets[$data['preset']];
        $path = public_path(ltrim($preset['url'], '/'));
        $file = new UploadedFile($path, basename($path), 'image/png', null, true);
        $this->banners->store($model, $file);
        $this->audit->record('event.ticket_banner_preset', 'success', $request->user()->id, 'event', $model->id,
            ['preset' => $data['preset'], 'bytes' => filesize($path)]);

        return response()->json(['data' => $this->present($model->fresh())], 201);
    }

    public function preview(Request $request, string $event): Response
    {
        $model = $this->events->event($request->user(), $event, 'events.view', 'ticket_theme.preview');

        return CustomerTicketController::htmlResponse(ThemeSave::preview($this->renderer, $model, $request));
    }

    private function present($event): array
    {
        // Phase 6: one builder for both sides (ThemeSave::present); the organizer side has no
        // background or terms routes, so those controls are hidden here.
        return ThemeSave::present($event, admin: false);
    }

    private function bannerRules(): array
    {
        $c = (array) config('ticket_themes.banner');

        return ['types' => ['png', 'jpeg', 'webp'], 'max_kb' => $c['max_kb'], 'min_px' => $c['min_px'], 'max_px' => $c['max_px'], 'max_pixels' => $c['max_pixels'], 'stored_max_width' => $c['store_max_width']];
    }

    /** H-I1: the background limits, so the Studio can check a background file before uploading it. */
    private function backgroundRules(): array
    {
        $c = (array) config('ticket_themes.background');

        return ['types' => ['png', 'jpeg', 'webp'], 'max_kb' => $c['max_kb'], 'min_px' => $c['min_px'], 'max_px' => $c['max_px'], 'max_pixels' => $c['max_pixels'], 'stored_max_width' => $c['store_max_width']];
    }
}
