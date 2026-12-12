<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\OrganizerEventAccess;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Marketplace\Artwork\ArtworkStore;
use App\Support\ImageUploads;
use App\Support\PublicCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * OD-046: an event's home page artwork (three slots: header 1400x560, footer strip 1400x100, promo poster
 * 1600x1000). One stored image per slot, whoever uploads it: the home page's upload section and the admin
 * panel (/admin/homepage) call the same endpoints and change the same file.
 *
 *  GET    /api/organizer/events/{event}/artwork          own events (events.view), same rule as the ticket theme
 *  POST   /api/organizer/events/{event}/artwork/{slot}   own events (events.update); 403 + audit for anyone else
 *  DELETE /api/organizer/events/{event}/artwork/{slot}
 *  GET    /api/admin/events/{event}/artwork              any event, by EV code (or id): Super Admin, or an Admin
 *  POST   /api/admin/events/{event}/artwork/{slot}       with the platform-wide `homepage.manage` grant. Anyone
 *  DELETE /api/admin/events/{event}/artwork/{slot}       else: 403 + audit row. Unknown event: 404.
 */
final class EventArtworkController
{
    public const ADMIN_GRANT = 'homepage.manage';

    public function __construct(
        private readonly OrganizerEventAccess $events,
        private readonly AccessControl $access,
        private readonly ArtworkStore $store,
        private readonly AuditLogger $audit,
    ) {}

    // ---- Organizer: own events only ----

    public function organizerShow(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'events.view', 'event_artwork.view');

        return response()->json(['data' => self::present($model)]);
    }

    public function organizerUpload(Request $request, string $event, string $slot): JsonResponse
    {
        abort_unless(in_array($slot, ArtworkStore::SLOTS, true), 404);
        $model = $this->events->event($request->user(), $event, 'events.update', 'event_artwork.upload');

        return $this->upload($request, $model, $slot, 'organizer');
    }

    public function organizerRemove(Request $request, string $event, string $slot): JsonResponse
    {
        abort_unless(in_array($slot, ArtworkStore::SLOTS, true), 404);
        $model = $this->events->event($request->user(), $event, 'events.update', 'event_artwork.remove');

        return $this->remove($request, $model, $slot, 'organizer');
    }

    // ---- Admin: any event ----

    public function adminShow(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->deny($request, 'event_artwork.view')) {
            return $denied;
        }

        return response()->json(['data' => self::present($this->adminEvent($event))]);
    }

    public function adminUpload(Request $request, string $event, string $slot): JsonResponse
    {
        if ($denied = $this->deny($request, 'event_artwork.upload')) {
            return $denied;
        }
        abort_unless(in_array($slot, ArtworkStore::SLOTS, true), 404);

        return $this->upload($request, $this->adminEvent($event), $slot, 'admin');
    }

    public function adminRemove(Request $request, string $event, string $slot): JsonResponse
    {
        if ($denied = $this->deny($request, 'event_artwork.remove')) {
            return $denied;
        }
        abort_unless(in_array($slot, ArtworkStore::SLOTS, true), 404);

        return $this->remove($request, $this->adminEvent($event), $slot, 'admin');
    }

    /** Super Admin, or an Admin with a platform-wide `homepage.manage` grant. Everyone else: 403 + audit row. */
    private function deny(Request $request, string $action): ?JsonResponse
    {
        $user = $request->user();
        if ($this->access->can($user, self::ADMIN_GRANT, null)) {
            return null;
        }
        $this->audit->record('homepage', 'denied', $user->id, 'event', null, [
            'reason' => 'admin_grant_required', 'action' => $action, 'grant' => self::ADMIN_GRANT,
        ]);

        return response()->json(['message' => 'Forbidden.'], 403);
    }

    /** The admin names the event by its public code (EV-XXXXXX, any letter case) or by its id. Unknown: 404. */
    private function adminEvent(string $event): Event
    {
        $code = strtoupper(trim($event));
        if (PublicCode::isValid('EV', 6, $code)) {
            return Event::query()->where('public_code', $code)->firstOrFail();
        }
        abort_unless(Str::isUuid($event), 404);

        return Event::query()->findOrFail($event);
    }

    private function upload(Request $request, Event $event, string $slot, string $via): JsonResponse
    {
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
        $this->store->store($event, $slot, $file);
        $this->audit->record('event.artwork_uploaded', 'success', $request->user()->id, 'event', $event->id, [
            'slot' => $slot, 'via' => $via, 'bytes' => $file->getSize(), 'width' => $size[0], 'height' => $size[1],
        ]);

        return response()->json(['data' => self::present($event->fresh())], 201);
    }

    private function remove(Request $request, Event $event, string $slot, string $via): JsonResponse
    {
        if ($this->store->remove($event, $slot)) {
            $this->audit->record('event.artwork_removed', 'success', $request->user()->id, 'event', $event->id, ['slot' => $slot, 'via' => $via]);
        }

        return response()->json(['data' => self::present($event->fresh())]);
    }

    public static function present(Event $event): array
    {
        $slots = [];
        foreach (ArtworkStore::SLOTS as $slot) {
            $path = $event->{ArtworkStore::column($slot)};
            $slots[$slot] = [
                'has_upload' => $path !== null,
                // Public only once the event is published; until then the uploader keeps the local preview.
                'url' => $event->isPublished() ? ArtworkStore::url($event->public_code, $slot, $path) : null,
                'recommended' => ArtworkStore::recommended($slot),
            ];
        }

        return [
            'event_id' => $event->id,
            'public_code' => $event->public_code,
            'title' => $event->title,
            'status' => $event->status,
            'published' => $event->isPublished(),
            // H-I1: the limits the server enforces, so the Studio can check an artwork file in the
            // browser before uploading it (same values ArtworkStore validates against).
            'limits' => [
                'types' => ['png', 'jpeg', 'webp'],
                'max_kb' => (int) config('homepage.artwork.max_kb', 2048),
                'min_px' => (int) config('ticket_themes.banner.min_px'),
                'max_px' => (int) config('ticket_themes.banner.max_px'),
                'max_pixels' => (int) config('ticket_themes.banner.max_pixels'),
            ],
            'slots' => $slots,
        ];
    }
}
