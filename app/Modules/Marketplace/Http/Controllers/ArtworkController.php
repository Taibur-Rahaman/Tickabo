<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Events\Models\Event;
use App\Modules\Marketplace\Artwork\ArtworkStore;
use App\Modules\Marketplace\Services\HomepageContent;
use App\Support\PublicCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * OD-046: the public home page images. Read-only, no session, rate limited per IP.
 *
 *  GET /artwork/{code}/{slot}   an event's own header / footer / promo image; published events only
 *  GET /artwork/site/{slot}     a site image: hero_background, or the default header / footer / promo
 *
 * Nothing in the URL is ever used as a file path. The slot must be one of the fixed names, the event is
 * looked up by its public code, and the file served is the path stored for that event and slot, and only
 * when that path has the exact shape ArtworkStore writes. A slot with no upload answers with a redirect
 * to the site's image for that slot (or 404 when the site has none), never with someone else's file.
 */
final class ArtworkController
{
    public function event(string $code, string $slot): Response
    {
        abort_unless(PublicCode::isValid('EV', 6, $code) && in_array($slot, ArtworkStore::SLOTS, true), 404);
        $event = Event::query()->where('public_code', $code)->where('status', Event::STATUS_PUBLISHED)->firstOrFail();
        $path = $event->{ArtworkStore::column($slot)};

        if (! ArtworkStore::isValidPath($event, $slot, $path) || ! Storage::disk(ArtworkStore::disk())->exists($path)) {
            return self::fallback($slot);
        }

        return self::image($path);
    }

    public function site(string $slot): Response
    {
        abort_unless(in_array($slot, ArtworkStore::SITE_SLOTS, true), 404);
        $path = HomepageContent::siteArtworkPath($slot);

        if ($path === null || ! Storage::disk(ArtworkStore::disk())->exists($path)) {
            $builtIn = ArtworkStore::builtInUrl($slot);
            abort_if($builtIn === null, 404);

            return new RedirectResponse(url($builtIn), 302, ['Cache-Control' => 'no-store']);
        }

        return self::image($path);
    }

    /** No upload for this event slot (or it was removed): the site's image for the slot. */
    private static function fallback(string $slot): Response
    {
        $url = HomepageContent::siteArtworkUrl($slot);
        abort_if($url === null, 404);

        return new RedirectResponse(str_starts_with($url, '/') ? url($url) : $url, 302, ['Cache-Control' => 'no-store']);
    }

    private static function image(string $path): Response
    {
        return response((string) Storage::disk(ArtworkStore::disk())->get($path), 200, [
            'Content-Type' => str_ends_with($path, '.webp') ? 'image/webp' : (str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg'),
            // The page links each image with ?v=<hash of the stored name>, so a new upload is a new URL:
            // the artwork can be cached for a year (immutable). Item 31 (§N11): the banner was
            // re-downloaded after 10 minutes on every repeat visit, so it kept loading slowly.
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
        ]);
    }
}
