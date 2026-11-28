<?php

namespace App\Modules\Tickets\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Services\OrganizerEventAccess;
use App\Modules\Tickets\Services\TicketRenderer;
use App\Modules\Tickets\Themes\BannerStore;
use App\Modules\Tickets\Themes\TicketThemes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * OD-031 (Task 15): the organizer chooses how its event's tickets look. Same access rule as editing the
 * event (events.update; 403 + audit for anyone else). Presentation only: tickets, QR credentials,
 * validation, snapshots and orders are never touched, so a change applies to already-issued tickets too.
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
        $data = $request->validate([
            'theme' => ['required', 'string', Rule::in([...array_keys(TicketThemes::builtIn()), TicketThemes::CUSTOM])],
            'primary' => ['exclude_unless:theme,'.TicketThemes::CUSTOM, 'required', 'string', 'regex:'.TicketThemes::HEX],
            'accent' => ['exclude_unless:theme,'.TicketThemes::CUSTOM, 'required', 'string', 'regex:'.TicketThemes::HEX],
            'layout' => ['exclude_unless:theme,'.TicketThemes::CUSTOM, 'nullable', Rule::in(TicketThemes::layouts())],
            // Display options (OD-042, owner rules 2026-11-28): manual text colour, header fit,
            // page size. Optional on every call; a theme change never wipes them (mergeThemeColors).
            // FINAL A4 TICKET SPEC (owner 2026-11-28 ~09:10 +06): glass opacity, background fit /
            // position, header position — same optional pattern, same merge.
            'text_color' => ['nullable', 'string', Rule::in(TicketThemes::TEXT_COLORS)],
            'fit' => ['nullable', 'string', Rule::in(TicketThemes::FITS)],
            'page_size' => ['nullable', 'string', Rule::in(TicketThemes::PAGE_SIZES)],
            'glass_opacity' => ['nullable', 'integer', 'min:0', 'max:100'],
            'background_fit' => ['nullable', 'string', Rule::in(TicketThemes::BACKGROUND_FITS)],
            'background_position' => ['nullable', 'string', Rule::in(TicketThemes::BACKGROUND_POSITIONS)],
            'header_position' => ['nullable', 'string', Rule::in(TicketThemes::HEADER_POSITIONS)],
            // Per-category save (OD-042, owner rule 2026-11-28): when `class` is given, the design
            // is saved for that ticket category only (mergeClassDesign); the event-level theme is
            // left alone and stays the default for classes without a saved design.
            'class' => ['nullable', 'string', Rule::in(TicketThemes::CLASSES)],
        ]);
        $custom = $data['theme'] === TicketThemes::CUSTOM
            ? ['primary' => strtoupper($data['primary']), 'accent' => strtoupper($data['accent']), 'layout' => $data['layout'] ?? 'stub']
            : null;
        $options = array_filter([
            'text_color' => $data['text_color'] ?? null,
            'fit' => $data['fit'] ?? null,
            'page_size' => $data['page_size'] ?? null,
            'glass_opacity' => $data['glass_opacity'] ?? null,
            'background_fit' => $data['background_fit'] ?? null,
            'background_position' => $data['background_position'] ?? null,
            'header_position' => $data['header_position'] ?? null,
        ], fn ($v) => $v !== null);
        $before = $model->ticket_theme;
        if (($data['class'] ?? null) !== null) {
            $model->forceFill(['ticket_theme_colors' => TicketThemes::mergeClassDesign($model->ticket_theme_colors, $data['class'], $data['theme'], $custom, $options)])->save();
            $this->audit->record('event.ticket_theme_updated', 'success', $request->user()->id, 'event', $model->id,
                ['theme' => $data['theme'], 'class' => $data['class'], 'previous' => $before] + ($custom ?? []) + $options);
        } else {
            $model->forceFill(['ticket_theme' => $data['theme'], 'ticket_theme_colors' => TicketThemes::mergeThemeColors($model->ticket_theme_colors, $custom, $options)])->save();
            $this->audit->record('event.ticket_theme_updated', 'success', $request->user()->id, 'event', $model->id,
                ['theme' => $data['theme'], 'previous' => $before] + ($custom ?? []) + $options);
        }

        return response()->json(['data' => $this->present($model->fresh())]);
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
        $class = $request->query('class');
        $class = in_array($class, TicketThemes::CLASSES, true) ? $class : 'General';

        return CustomerTicketController::htmlResponse($this->renderer->preview($model, $class));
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
            'text_color_resolved' => TicketThemes::resolveTextColor($theme, $event->ticket_banner_path, $options['text_color']),
            // Per-category saved designs (OD-042): the picker shows which categories already have
            // their own design, and the Save step picks the category to save for.
            'classes' => TicketThemes::CLASSES,
            'class_designs' => TicketThemes::classDesigns($event->ticket_theme_colors),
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
