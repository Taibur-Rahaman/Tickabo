<?php

namespace App\Modules\Tickets\Themes;

use App\Modules\Events\Models\Event;
use App\Modules\Inventory\Models\TicketType;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The one save path for an event's ticket theme, shared by the organizer picker
 * (TicketThemeController) and the admin override (AdminTicketThemeController), so the two can never
 * drift apart: same rules, same merge, same storage (`events.ticket_theme` / `ticket_theme_colors`).
 */
final class ThemeSave
{
    /** Validation rules for PUT …/ticket-theme (organizer and admin send the same body). */
    public static function rules(): array
    {
        return [
            'theme' => ['required', 'string', Rule::in([...array_keys(TicketThemes::builtIn()), TicketThemes::CUSTOM])],
            'primary' => ['exclude_unless:theme,'.TicketThemes::CUSTOM, 'required', 'string', 'regex:'.TicketThemes::HEX],
            'accent' => ['exclude_unless:theme,'.TicketThemes::CUSTOM, 'required', 'string', 'regex:'.TicketThemes::HEX],
            'layout' => ['exclude_unless:theme,'.TicketThemes::CUSTOM, 'nullable', Rule::in(TicketThemes::layouts())],
            // Phase 6 (Custom Theme builder): optional per-element colours of a custom theme.
            ...array_fill_keys(TicketThemes::CUSTOM_COLOR_KEYS, ['exclude_unless:theme,'.TicketThemes::CUSTOM, 'nullable', 'string', 'regex:'.TicketThemes::HEX]),
            // Display options (OD-042, owner rules 2026-11-28): manual text colour, header fit,
            // page size. Optional on every call; a theme change never wipes them (mergeThemeColors).
            // FINAL A4 TICKET SPEC (owner 2026-11-28 ~09:10 +06): glass opacity, background fit /
            // position, header position — same optional pattern, same merge.
            'text_color' => ['nullable', 'string', Rule::in(TicketThemes::TEXT_COLORS)],
            // Layered Ticket demo Text tone (Auto / light / dark): the header text only, separate
            // from the body text colour above.
            'header_text_tone' => ['nullable', 'string', Rule::in(TicketThemes::HEADER_TEXT_TONES)],
            'fit' => ['nullable', 'string', Rule::in(TicketThemes::FITS)],
            'page_size' => ['nullable', 'string', Rule::in(TicketThemes::PAGE_SIZES)],
            'glass_opacity' => ['nullable', 'integer', 'min:0', 'max:100'],
            'background_fit' => ['nullable', 'string', Rule::in(TicketThemes::BACKGROUND_FITS)],
            'background_position' => ['nullable', 'string', Rule::in(TicketThemes::BACKGROUND_POSITIONS)],
            'header_position' => ['nullable', 'string', Rule::in(TicketThemes::HEADER_POSITIONS)],
            // Per-category save (OD-042, owner rule 2026-11-28): when `class` is given, the design
            // is saved for that ticket category only (mergeClassDesign); the event-level theme is
            // left alone and stays the default for classes without a saved design. Category names
            // are the organizer's/admin's own (OD-031), so any short single-line name is accepted,
            // not only the five seeded ones.
            'class' => self::classRule(),
        ];
    }

    /** `class` on its own (the per-category background upload and the preview use it too). */
    public static function classRule(): array
    {
        return ['nullable', 'string', 'max:'.TicketThemes::CLASS_NAME_MAX, function (string $attribute, mixed $value, Closure $fail) {
            if (TicketThemes::cleanClassName($value) === null) {
                $fail('The category name must be a short single line of text.');
            }
        }];
    }

    /**
     * Applies a validated save. The event row is re-read under a lock and the stored JSON is merged,
     * never replaced, so a save made in between (another category, a background upload) survives.
     *
     * @return array{event: Event, theme: string, class: ?string, custom: ?array, options: array, previous: ?string}
     */
    public static function apply(Event $event, array $data): array
    {
        [$custom, $options, $class] = self::parts($data);

        $previous = DB::transaction(function () use ($event, $data, $custom, $options, $class) {
            $locked = Event::query()->lockForUpdate()->findOrFail($event->id);
            $stored = is_array($locked->ticket_theme_colors) ? $locked->ticket_theme_colors : null;
            $before = $locked->ticket_theme;
            if ($class !== null) {
                if (TicketThemes::classLimitReached($stored, $class)) {
                    throw ValidationException::withMessages(['class' => 'This event already has '.TicketThemes::CLASS_DESIGNS_MAX.' saved category designs.']);
                }
                $locked->forceFill(['ticket_theme_colors' => TicketThemes::mergeClassDesign($stored, $class, $data['theme'], $custom, $options)])->save();
            } else {
                $locked->forceFill(['ticket_theme' => $data['theme'], 'ticket_theme_colors' => TicketThemes::mergeThemeColors($stored, $custom, $options)])->save();
            }

            return $before;
        });

        return ['event' => $event->fresh(), 'theme' => $data['theme'], 'class' => $class, 'custom' => $custom, 'options' => $options, 'previous' => $previous];
    }

    /**
     * Phase 6 (Ticket Studio live preview): the event as it WOULD look with this validated save applied — the
     * same merge apply() does, on an in-memory copy that is never saved. The Studio previews unsaved edits
     * through it, so the preview and the real save can never disagree.
     */
    public static function draft(Event $event, array $data): Event
    {
        [$custom, $options, $class] = self::parts($data);
        $stored = is_array($event->ticket_theme_colors) ? $event->ticket_theme_colors : null;
        $copy = clone $event;
        if ($class !== null) {
            $copy->ticket_theme_colors = TicketThemes::mergeClassDesign($stored, $class, $data['theme'], $custom, $options);
        } else {
            $copy->ticket_theme = $data['theme'];
            $copy->ticket_theme_colors = TicketThemes::mergeThemeColors($stored, $custom, $options);
        }

        return $copy;
    }

    /** @return array{0: ?array, 1: array, 2: ?string} custom colours, display options, category */
    private static function parts(array $data): array
    {
        $custom = null;
        if ($data['theme'] === TicketThemes::CUSTOM) {
            $custom = ['primary' => strtoupper($data['primary']), 'accent' => strtoupper($data['accent']), 'layout' => $data['layout'] ?? 'stub'];
            foreach (TicketThemes::CUSTOM_COLOR_KEYS as $k) {
                if (isset($data[$k]) && is_string($data[$k])) {
                    $custom[$k] = strtoupper($data[$k]);
                }
            }
        }
        $options = array_filter([
            'text_color' => $data['text_color'] ?? null,
            'header_text_tone' => $data['header_text_tone'] ?? null,
            'fit' => $data['fit'] ?? null,
            'page_size' => $data['page_size'] ?? null,
            'glass_opacity' => $data['glass_opacity'] ?? null,
            'background_fit' => $data['background_fit'] ?? null,
            'background_position' => $data['background_position'] ?? null,
            'header_position' => $data['header_position'] ?? null,
        ], fn ($v) => $v !== null);
        $class = isset($data['class']) ? TicketThemes::cleanClassName($data['class']) : null;

        return [$custom, $options, $class];
    }

    /**
     * The Studio's view of an event's theme — ONE builder for the organizer and the admin response, so the
     * two can never drift. $admin only says which upload/edit rights this side's routes have (the server
     * enforces them by route + grant; these flags only tell the page what to show).
     */
    public static function present(Event $event, bool $admin): array
    {
        $theme = TicketThemes::forEvent($event);
        $options = TicketThemes::displayOptions($event->ticket_theme_colors);

        return [
            'event_id' => $event->id,
            'event' => ['id' => $event->id, 'title' => $event->title, 'venue' => $event->venue, 'status' => $event->status,
                'starts_at' => $event->starts_at?->toIso8601String(), 'public_code' => $event->public_code],
            'theme' => $theme,
            'explicit' => $event->ticket_theme !== null,
            'has_banner' => (bool) $event->ticket_banner_path,
            'has_background' => TicketThemes::backgroundPath($event->ticket_theme_colors) !== null,
            // FINAL A4 TICKET SPEC: the full-page background is Admin + Moderator only — the organizer
            // side has no background route at all; this flag only hides the controls there.
            'can_upload_background' => $admin,
            // Phase 6: the Terms & Conditions are edited by an admin only (no organizer route exists).
            'can_edit_terms' => $admin,
            'terms' => is_string($event->getAttributes()['terms'] ?? null) ? $event->getAttributes()['terms'] : null,
            // Brief H, H-B1: the header lines overlaid on the artwork (admin-only edit, same gate
            // as the terms); the Studio preview shows the stored lines when set, else its samples.
            'can_edit_header_lines' => $admin,
            'header_lines' => TicketThemes::headerLines($event),
            'asset_specs' => TicketThemes::assetSpecs(),
            'header_background_presets' => TicketThemes::headerBackgroundPresets(),
            'background_presets' => TicketThemes::backgroundPresets(),
            'display_options' => $options,
            // The colour of text placed over the header image (banner-aware). Named apart from
            // `theme.text_color_resolved`, which is the BODY text colour and follows the page background.
            // The header tone is its own control (Layered Ticket demo: Text tone Auto / light / dark).
            'header_text_color' => TicketThemes::resolveHeaderTextColor($theme, $event->ticket_banner_path, $options),
            // Per-category saved designs (OD-042): which categories have their own design / background.
            'classes' => self::classNames($event),
            'class_designs' => TicketThemes::classDesigns($event->ticket_theme_colors),
            'class_backgrounds' => TicketThemes::classBackgrounds($event->ticket_theme_colors),
            'themes' => TicketThemes::catalogue(),
            'class_gradients' => TicketThemes::classGradients($theme),
        ];
    }

    /**
     * The preview HTML for GET …/ticket-theme/preview, organizer and admin alike. Without a `theme` query
     * it is the SAVED design of the requested category (as before); with one (Phase 6, the Studio's live
     * preview) the same body a save would send is validated with rules() and previewed on an unsaved copy
     * (draft()), so the organizer sees exactly what Save will store — nothing is written.
     */
    public static function preview(\App\Modules\Tickets\Services\TicketRenderer $renderer, Event $event, \Illuminate\Http\Request $request): string
    {
        if (! $request->query->has('theme')) {
            return $renderer->preview($event, self::previewClass($event, $request->query('class')), [], $renderer->sampleOverrides($request));
        }
        $data = \Illuminate\Support\Facades\Validator::make($request->query(), self::rules() + TicketStudio::presetRules())->validate();
        $draft = self::draft($event, $data);
        $class = isset($data['class']) ? TicketThemes::cleanClassName($data['class']) : null;

        return $renderer->preview($draft, $class ?? 'General', TicketStudio::presetImages($data), $renderer->sampleOverrides($request));
    }

    /**
     * Brief E §8: the category names the picker offers for this event are THIS event's own: its ticket type names,
     * then any name that already has a saved design or background on this event. No other event's categories and no
     * built-in list (General, VIP, VVIP, …) that the event does not have. An event with no ticket types yet offers
     * General only, so the Studio can still show a preview.
     *
     * @return list<string>
     */
    public static function classNames(Event $event): array
    {
        $types = TicketType::query()->where('event_id', $event->id)->orderBy('created_at')->orderBy('id')->pluck('name');
        $names = TicketThemes::classNames(is_array($event->ticket_theme_colors) ? $event->ticket_theme_colors : null, $types, seeded: false);

        return $names !== [] ? $names : ['General'];
    }

    /** The category a preview is rendered for: a name this event knows, else General. */
    public static function previewClass(Event $event, mixed $requested): string
    {
        $clean = TicketThemes::cleanClassName($requested);
        if ($clean === null) {
            return 'General';
        }
        foreach (self::classNames($event) as $name) {
            if (mb_strtolower($name) === mb_strtolower($clean)) {
                return $name;
            }
        }

        return 'General';
    }
}
