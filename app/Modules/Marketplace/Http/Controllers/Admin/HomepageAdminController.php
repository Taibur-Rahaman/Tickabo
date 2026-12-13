<?php

namespace App\Modules\Marketplace\Http\Controllers\Admin;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Identity\Services\PanelNavigation;
use App\Modules\Marketplace\Artwork\ArtworkStore;
use App\Modules\Marketplace\Http\Controllers\EventArtworkController;
use App\Modules\Marketplace\Services\HomepageContent;
use App\Support\ImageUploads;
use App\Support\PublicCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * OD-046: the home page editor. An admin changes the home page here the way a WordPress admin would:
 * open the field, change the text or the picture, save. No code, no deploy.
 *
 *  GET    /admin/homepage                      the editor shell (no data in the page; sign-in like the other panels)
 *  GET    /api/admin/homepage                  everything editable: texts, social links, sections, featured, images
 *  PUT    /api/admin/homepage/texts            { texts: { "<key>": "new text" | null } }   null = back to the original
 *  PUT    /api/admin/homepage/social           { social: { facebook: "<https link>" | "" , … } }   "" = icon hidden
 *  PUT    /api/admin/homepage/sections         { sections: { featured: bool, upcoming: bool, hero_art: bool } }
 *  PUT    /api/admin/homepage/featured         { events: ["EV-XXXXXX", …] }   in display order; [] = no featured section
 *  GET    /api/admin/homepage/events?q=        events to pick from (title or code), upcoming published first
 *  POST   /api/admin/homepage/artwork/{slot}   a site image: hero_background | header | footer | promo
 *  DELETE /api/admin/homepage/artwork/{slot}
 * Per-event artwork is EventArtworkController's admin routes (/api/admin/events/{event}/artwork…).
 *
 * Who: Super Admin, or an Admin with the platform-wide `homepage.manage` grant. Anyone else: 403 + audit row.
 * Every change is audited. Nothing here reaches events, orders, tickets, payments or validation.
 */
final class HomepageAdminController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' blob:; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(
        private readonly AccessControl $access,
        private readonly ArtworkStore $store,
        private readonly AuditLogger $audit,
        private readonly PanelNavigation $nav,
    ) {}

    public function page(Request $request): Response
    {
        // The shell is public and data-free. A request that carries a signed-in admin's bearer token (the page
        // script sends one after sign-in) also gets the admin nav; nobody else gets any link.
        $navArea = $this->nav->areaFor($request->user('sanctum'), [PanelNavigation::ADMIN]);

        return response()->view('admin-homepage', ['apiBase' => rtrim(url('/api'), '/'), 'navArea' => $navArea, 'assetVersion' => self::assetVersion()])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => $navArea === null ? 'no-cache' : 'no-store, private',
            'Vary' => 'Authorization',
        ]);
    }

    /** Cache-busting stamp for console.css / homepage.css / homepage.js (item 34: the page's links were unversioned, so a cached older homepage.js kept the squeezed shell in the browser). */
    private static function assetVersion(): string
    {
        $mtimes = array_map(fn ($f) => is_file($p = public_path($f)) ? filemtime($p) : 0, ['panel-assets/console.css', 'admin-assets/homepage.css', 'admin-assets/homepage.js']);

        return (string) max($mtimes);
    }

    public function show(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'view')) {
            return $denied;
        }

        return response()->json(['data' => $this->present()]);
    }

    public function updateTexts(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'texts.update')) {
            return $denied;
        }
        // Read from the raw body: the framework turns an empty string into null on its way in, and here the two
        // mean different things ("" = show nothing for this optional text, null = back to the original wording).
        $raw = $request->isJson() ? json_decode($request->getContent(), true) : null;
        $input = is_array($raw) ? ($raw['texts'] ?? null) : $request->input('texts');
        if (! is_array($input) || $input === [] || count($input) > 400) {
            throw ValidationException::withMessages(['texts' => 'Send the texts to change.']);
        }
        $clean = [];
        $errors = [];
        foreach ($input as $key => $value) {
            [$text, $error] = HomepageContent::checkText((string) $key, $value);
            if ($error !== null) {
                $errors['texts.'.$key] = $error;
            } else {
                $clean[(string) $key] = $text;
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors); // nothing is saved unless every text passes
        }
        $changed = HomepageContent::saveTexts($clean, $request->user()->id);
        if ($changed !== []) {
            // Which texts changed, never their content: the audit trail is not a second copy of the page.
            $this->audit->record('homepage.texts_updated', 'success', $request->user()->id, 'homepage', null, [
                'keys' => array_slice($changed, 0, 60), 'count' => count($changed),
            ]);
        }

        return response()->json(['data' => $this->present(), 'changed' => $changed]);
    }

    public function updateSocial(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'social.update')) {
            return $denied;
        }
        $input = $request->input('social');
        if (! is_array($input) || $input === []) {
            throw ValidationException::withMessages(['social' => 'Send the links to change.']);
        }
        $clean = [];
        $errors = [];
        foreach ($input as $name => $value) {
            [$url, $error] = HomepageContent::checkSocial((string) $name, $value);
            if ($error !== null) {
                $errors['social.'.$name] = $error;
            } else {
                $clean[(string) $name] = (string) $url;
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        HomepageContent::saveSocial($clean, $request->user()->id);
        $this->audit->record('homepage.social_updated', 'success', $request->user()->id, 'homepage', null, [
            'shown' => array_keys(array_filter($clean, fn ($u) => $u !== '')),
            'hidden' => array_keys(array_filter($clean, fn ($u) => $u === '')),
        ]);

        return response()->json(['data' => $this->present()]);
    }

    public function updateSections(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'sections.update')) {
            return $denied;
        }
        $known = array_keys((array) config('homepage.sections', []));
        $rules = ['sections' => ['required', 'array']];
        foreach ($known as $name) {
            $rules['sections.'.$name] = ['sometimes', 'required', 'boolean'];
        }
        $data = $request->validate($rules);
        $sections = array_map('boolval', array_intersect_key((array) ($data['sections'] ?? []), array_flip($known)));
        if ($sections === []) {
            throw ValidationException::withMessages(['sections' => 'Send at least one section to switch.']);
        }
        HomepageContent::saveSections($sections, $request->user()->id);
        $this->audit->record('homepage.sections_updated', 'success', $request->user()->id, 'homepage', null, $sections);

        return response()->json(['data' => $this->present()]);
    }

    public function updateFeatured(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'featured.update')) {
            return $denied;
        }
        $max = max(1, (int) config('homepage.featured.max', 8));
        $data = $request->validate([
            'events' => ['present', 'array', 'max:'.$max],
            'events.*' => ['required', 'string', 'max:12'],
        ]);
        $codes = [];
        foreach ($data['events'] as $i => $raw) {
            $code = strtoupper(trim($raw));
            if (! PublicCode::isValid('EV', 6, $code)) {
                throw ValidationException::withMessages(['events.'.$i => 'An event code looks like EV-XXXXXX.']);
            }
            if (! in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }
        $known = Event::query()->whereIn('public_code', $codes)->pluck('public_code')->all();
        foreach ($codes as $i => $code) {
            if (! in_array($code, $known, true)) {
                throw ValidationException::withMessages(['events.'.$i => "There is no event with the code {$code}."]);
            }
        }
        HomepageContent::saveFeatured($codes, $request->user()->id);
        $this->audit->record('homepage.featured_updated', 'success', $request->user()->id, 'homepage', null, ['events' => $codes]);

        return response()->json(['data' => $this->present()]);
    }

    /** Events an admin can pick from (the featured list, the per-event artwork picker). Upcoming published first. */
    public function events(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'events.search')) {
            return $denied;
        }
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $query = Event::query()->where('status', '!=', Event::STATUS_CANCELLED);
        $q = trim((string) ($data['q'] ?? ''));
        if ($q !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
            $query->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('public_code', 'like', $like)->orWhere('venue', 'like', $like));
        }
        $now = now();
        $rows = $query->get(['id', 'public_code', 'title', 'venue', 'status', 'starts_at'])
            ->sortBy(fn (Event $e) => [
                $e->status === Event::STATUS_PUBLISHED && $e->starts_at?->gte($now) ? 0 : 1, // what the home page can show first
                $e->starts_at?->gte($now) ? $e->starts_at->getTimestamp() : PHP_INT_MAX - (int) $e->starts_at?->getTimestamp(),
            ])->take(25)->values();

        return response()->json(['data' => $rows->map(fn (Event $e) => [
            'code' => $e->public_code,
            'title' => $e->title,
            'venue' => $e->venue,
            'status' => $e->status,
            'starts_at' => $e->starts_at?->toIso8601ZuluString(),
            'shown' => $e->status === Event::STATUS_PUBLISHED && $e->starts_at !== null && $e->starts_at->gte($now),
        ])->all()]);
    }

    public function uploadArtwork(Request $request, string $slot): JsonResponse
    {
        if ($denied = $this->deny($request, 'artwork.upload')) {
            return $denied;
        }
        abort_unless(in_array($slot, ArtworkStore::SITE_SLOTS, true), 404);
        // H-I1: name a failed upload itself before the `file` rule answers with the generic "failed to upload".
        if (($file = $request->file('image')) !== null
            && ($message = ImageUploads::uploadErrorMessage($file, (int) config('homepage.artwork.max_kb', 2048))) !== null) {
            throw ValidationException::withMessages(['image' => $message]);
        }
        // H-I1: when no file arrives at all, say so plainly instead of "The image field is required."
        $request->validate(['image' => ['required', 'file']],
            ['image.required' => 'No image was received. Choose a PNG, JPEG or WebP image and try again.']); // type, size and pixels are checked from the bytes by ArtworkStore
        $file = $request->file('image');
        $size = @getimagesize((string) $file->getRealPath()) ?: [null, null];
        $path = $this->store->storeSite($slot, $file);
        $old = HomepageContent::setSiteArtwork($slot, $path, $request->user()->id);
        if ($old !== null && $old !== $path) {
            $this->store->deleteSite($slot, $old);
        }
        $this->audit->record('homepage.artwork_uploaded', 'success', $request->user()->id, 'homepage', null, [
            'slot' => $slot, 'bytes' => $file->getSize(), 'width' => $size[0], 'height' => $size[1],
        ]);

        return response()->json(['data' => $this->present()], 201);
    }

    public function removeArtwork(Request $request, string $slot): JsonResponse
    {
        if ($denied = $this->deny($request, 'artwork.remove')) {
            return $denied;
        }
        abort_unless(in_array($slot, ArtworkStore::SITE_SLOTS, true), 404);
        $old = HomepageContent::setSiteArtwork($slot, null, $request->user()->id);
        if ($old !== null) {
            $this->store->deleteSite($slot, $old);
            $this->audit->record('homepage.artwork_removed', 'success', $request->user()->id, 'homepage', null, ['slot' => $slot]);
        }

        return response()->json(['data' => $this->present()]);
    }

    private function present(): array
    {
        $artwork = [];
        foreach (ArtworkStore::SITE_SLOTS as $slot) {
            $path = HomepageContent::siteArtworkPath($slot);
            $artwork[$slot] = [
                'has_upload' => $path !== null,
                'url' => ArtworkStore::siteUrl($slot, $path),
                'default_url' => ArtworkStore::builtInUrl($slot),
                'recommended' => ArtworkStore::recommended($slot, true),
            ];
        }
        $social = [];
        foreach (HomepageContent::social() as $name => $link) {
            $social[] = ['name' => $name, 'label' => $link['label'], 'url' => $link['url'], 'hosts' => (array) config("homepage.social.{$name}.hosts", [])];
        }
        $sections = [];
        foreach (HomepageContent::sections() as $name => $on) {
            $sections[] = ['name' => $name, 'label' => (string) config("homepage.sections.{$name}.label", $name), 'on' => $on];
        }

        return [
            'groups' => HomepageContent::editorGroups(),
            'social' => $social,
            'sections' => $sections,
            'featured' => [
                'max' => max(1, (int) config('homepage.featured.max', 8)),
                'events' => HomepageContent::featuredForEditor(),
            ],
            'artwork' => $artwork,
            'event_slots' => array_map(fn (string $slot) => ['slot' => $slot] + ArtworkStore::recommended($slot), ArtworkStore::SLOTS),
            'limits' => ['max_kb' => (int) config('homepage.artwork.max_kb', 2048), 'types' => ['png', 'jpeg', 'webp']],
        ];
    }

    /** Super Admin, or an Admin with a platform-wide `homepage.manage` grant. Everyone else: 403 + audit row. */
    private function deny(Request $request, string $action): ?JsonResponse
    {
        $user = $request->user();
        if ($this->access->can($user, EventArtworkController::ADMIN_GRANT, null)) {
            return null;
        }
        $this->audit->record('homepage', 'denied', $user->id, 'homepage', null, [
            'reason' => 'admin_grant_required', 'action' => $action, 'grant' => EventArtworkController::ADMIN_GRANT,
        ]);

        return response()->json(['message' => 'Forbidden.'], 403);
    }
}
