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
        $themes = collect(TicketThemes::builtIn())->map(fn ($t, $key) => TicketThemes::resolve($key, null) + ['default' => $key === TicketThemes::defaultKey()])->values();

        return response()->json(['data' => [
            'themes' => $themes->all(),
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
        ]);
        $custom = $data['theme'] === TicketThemes::CUSTOM
            ? ['primary' => strtoupper($data['primary']), 'accent' => strtoupper($data['accent']), 'layout' => $data['layout'] ?? 'band']
            : null;
        $before = $model->ticket_theme;
        $model->forceFill(['ticket_theme' => $data['theme'], 'ticket_theme_colors' => $custom])->save();
        $this->audit->record('event.ticket_theme_updated', 'success', $request->user()->id, 'event', $model->id,
            ['theme' => $data['theme'], 'previous' => $before] + ($custom ?? []));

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

    public function preview(Request $request, string $event): Response
    {
        $model = $this->events->event($request->user(), $event, 'events.view', 'ticket_theme.preview');

        return CustomerTicketController::htmlResponse($this->renderer->preview($model));
    }

    private function present($event): array
    {
        return ['event_id' => $event->id, 'theme' => TicketThemes::forEvent($event), 'explicit' => $event->ticket_theme !== null];
    }

    private function bannerRules(): array
    {
        $c = (array) config('ticket_themes.banner');

        return ['types' => ['png', 'jpeg', 'webp'], 'max_kb' => $c['max_kb'], 'min_px' => $c['min_px'], 'max_px' => $c['max_px'], 'stored_max_width' => $c['store_max_width']];
    }
}
