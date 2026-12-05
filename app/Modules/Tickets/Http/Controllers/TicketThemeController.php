<?php

namespace App\Modules\Tickets\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Services\OrganizerEventAccess;
use App\Modules\Tickets\Services\TicketRenderer;
use App\Modules\Tickets\Themes\BannerStore;
use App\Modules\Tickets\Themes\ThemeSave;
use App\Modules\Tickets\Themes\TicketThemes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * OD-031 (Task 15): the organizer chooses how its event's tickets look. Same access rule as editing the
 * event (events.update; 403 + audit for anyone else). Presentation only: tickets, QR credentials,
 * validation, snapshots and orders are never touched by the change itself — and already-issued tickets
 * keep the theme snapshotted at sale (portal QA #6), so a change alters only tickets sold after it.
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
        $themes = collect(TicketThemes::builtIn())->map(function ($t, $key) {
            $resolved = TicketThemes::resolve($key, null);

            return $resolved + ['default' => $key === TicketThemes::defaultKey(), 'class_gradients' => TicketThemes::classGradients($resolved)];
        })->values();

        return response()->json(['data' => [
            'themes' => $themes->all(),
            'header_background_presets' => TicketThemes::headerBackgroundPresets(),
            'asset_specs' => TicketThemes::assetSpecs(),
            'custom' => ['layouts' => TicketThemes::layouts(), 'colors' => 'hex #RRGGBB', 'banner' => $this->bannerRules()],
        ]]);
    }

    public function show(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'events.view', 'ticket_theme.view');

        return response()->json(['data' => $this->present($model)]);
    }

    public function update(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'events.update', 'ticket_theme.update');
        $saved = ThemeSave::apply($model, $request->validate(ThemeSave::rules()));
        $this->audit->record('event.ticket_theme_updated', 'success', $request->user()->id, 'event', $model->id,
            ['theme' => $saved['theme']] + ($saved['class'] !== null ? ['class' => $saved['class']] : [])
            + ['previous' => $saved['previous']] + ($saved['custom'] ?? []) + $saved['options']);

        return response()->json(['data' => $this->present($saved['event'])]);
    }

    public function uploadBanner(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'events.update', 'ticket_theme.banner');
        $request->validate(['banner' => ['required', 'file']]); // type/size/pixels are checked from the bytes by BannerStore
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

        return CustomerTicketController::htmlResponse($this->renderer->preview($model, ThemeSave::previewClass($model, $request->query('class'))));
    }

    private function present($event): array
    {
        $theme = TicketThemes::forEvent($event);

        // OD-042 (Fix 2): the picker (organizer + admin) gets the whole catalogue + the class gradients
        // in the same response, so one call renders the picker.
        return [
            'event_id' => $event->id,
            'theme' => $theme,
            'explicit' => $event->ticket_theme !== null,
            'has_banner' => (bool) $event->ticket_banner_path,
            'has_background' => TicketThemes::backgroundPath($event->ticket_theme_colors) !== null,
            // FINAL A4 TICKET SPEC: the full-page background upload is Admin + Moderator only —
            // this (organizer) side has no background endpoint at all, so the picker hides the
            // upload here; the server enforces it by the missing route, not by this flag.
            'can_upload_background' => false,
            'asset_specs' => TicketThemes::assetSpecs(),
            'header_background_presets' => TicketThemes::headerBackgroundPresets(),
            'display_options' => $options = TicketThemes::displayOptions($event->ticket_theme_colors),
            // The colour of text placed over the header image (banner-aware). Named apart from
            // `theme.text_color_resolved`, which is the BODY text colour and follows the page
            // background: the two used to share one name and could disagree.
            'header_text_color' => TicketThemes::resolveTextColor($theme, $event->ticket_banner_path, $options['text_color']),
            // Per-category saved designs (OD-042): the picker shows which categories already have
            // their own design, and the Save step picks the category to save for.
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

    private function bannerRules(): array
    {
        $c = (array) config('ticket_themes.banner');

        return ['types' => ['png', 'jpeg', 'webp'], 'max_kb' => $c['max_kb'], 'min_px' => $c['min_px'], 'max_px' => $c['max_px'], 'stored_max_width' => $c['store_max_width']];
    }
}
