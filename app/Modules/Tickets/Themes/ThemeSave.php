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
        $class = isset($data['class']) ? TicketThemes::cleanClassName($data['class']) : null;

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
     * The category names the picker offers for this event: the seeded classes, the event's own
     * ticket type names, and any name that already has a saved design or background.
     *
     * @return list<string>
     */
    public static function classNames(Event $event): array
    {
        $types = TicketType::query()->where('event_id', $event->id)->orderBy('created_at')->orderBy('id')->pluck('name');

        return TicketThemes::classNames(is_array($event->ticket_theme_colors) ? $event->ticket_theme_colors : null, $types);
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
