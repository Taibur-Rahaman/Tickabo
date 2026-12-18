<?php

namespace Tests\Feature\Marketplace;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Marketplace\Artwork\ArtworkStore;
use App\Modules\Marketplace\Services\HomepageContent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * OD-046: home page artwork. Per event (organizer for own events, admin for any event): header, footer strip and
 * promo poster. For the site (admin): the hero background and the image each event slot falls back to.
 * One store, one set of rules, public read-only routes with strict path validation.
 */
class EventArtworkTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ArtworkStore::disk());
        $org = $this->organizer('Dhaka Live');
        [$this->event] = $this->publishedEvent($org);
        $this->host = $this->user(Role::ORGANIZER, $org->id);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function image(int $w, int $h, string $type = 'png', string $append = ''): UploadedFile
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 105, 65, 198));
        ob_start();
        match ($type) {
            'png' => imagepng($img),
            'jpg' => imagejpeg($img, null, 90),
            'webp' => imagewebp($img),
        };
        $bytes = (string) ob_get_clean().$append;
        $path = tempnam(sys_get_temp_dir(), 'art');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, 'evil.php.'.$type, 'application/x-php', null, true);
    }

    private function upload(User $u, string $url, UploadedFile $file)
    {
        return $this->as($u)->post($url, ['image' => $file], ['Accept' => 'application/json']);
    }

    private function organizerUrl(?Event $event = null, string $slot = ''): string
    {
        return '/api/organizer/events/'.($event ?? $this->event)->id.'/artwork'.($slot !== '' ? '/'.$slot : '');
    }

    private function adminUrl(?Event $event = null, string $slot = ''): string
    {
        return '/api/admin/events/'.($event ?? $this->event)->public_code.'/artwork'.($slot !== '' ? '/'.$slot : '');
    }

    private function audit(string $action)
    {
        return DB::table('audit_logs')->where('action', $action)->get();
    }

    // ---------------------------------------------------------------- organizer

    public function test_an_organizer_uploads_artwork_for_their_own_event_and_it_is_served_publicly(): void
    {
        $res = $this->upload($this->host, $this->organizerUrl(slot: 'header'), $this->image(1400, 560, 'png', '<?php echo "pwn"; ?>'))
            ->assertCreated()
            ->assertJsonPath('data.public_code', $this->event->public_code)
            ->assertJsonPath('data.slots.header.has_upload', true)
            ->assertJsonPath('data.slots.header.recommended', ['width' => 1400, 'height' => 560])
            ->assertJsonPath('data.slots.footer.has_upload', false)
            ->assertJsonPath('data.slots.promo.recommended', ['width' => 1600, 'height' => 1000]);

        $path = $this->event->fresh()->artwork_header_path;
        $this->assertMatchesRegularExpression('#^event-artwork/'.$this->event->id.'/header/[A-Za-z0-9]{32}\.png$#', $path);
        $this->assertStringNotContainsString('evil', $path, 'the client file name is ignored');
        $bytes = Storage::disk(ArtworkStore::disk())->get($path);
        $this->assertStringNotContainsString('<?php', $bytes, 're-encoded: the appended payload is gone');
        $this->assertSame([1400, 560], array_slice(getimagesizefromstring($bytes), 0, 2));

        // The API hands back the public URL, and the public route serves exactly that image.
        $url = $res->json('data.slots.header.url');
        $this->assertStringStartsWith(url('/artwork/'.$this->event->public_code.'/header').'?v=', $url);
        $this->app['auth']->forgetGuards();
        $public = $this->get('/artwork/'.$this->event->public_code.'/header')->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($bytes, $public->getContent());
        $this->assertEmpty($public->headers->getCookies(), 'the image route sets no cookie');

        $row = $this->audit('event.artwork_uploaded')->first();
        $this->assertSame($this->event->id, $row->resource_id);
        $meta = json_decode($row->metadata, true);
        $this->assertSame(['header', 'organizer', 1400, 560], [$meta['slot'], $meta['via'], $meta['width'], $meta['height']]);

        $this->as($this->host)->getJson($this->organizerUrl())->assertOk()->assertJsonPath('data.slots.header.has_upload', true);
    }

    public function test_an_organizer_cannot_touch_another_organizers_event(): void
    {
        [$other] = $this->publishedEvent($this->organizer('Someone Else'));

        $this->upload($this->host, $this->organizerUrl($other, 'header'), $this->image(1400, 560))->assertForbidden();
        $this->as($this->host)->getJson($this->organizerUrl($other))->assertForbidden();
        $this->as($this->host)->deleteJson($this->organizerUrl($other, 'header'))->assertForbidden();

        $this->assertNull($other->fresh()->artwork_header_path);
        $this->assertSame([], Storage::disk(ArtworkStore::disk())->allFiles());
        $this->assertSame(3, $this->audit('organizer.access_denied')->count());
        // Nor can an organizer use the admin route, even for their own event.
        $this->upload($this->host, $this->adminUrl(slot: 'header'), $this->image(1400, 560))->assertForbidden();
    }

    public function test_customers_staff_and_visitors_cannot_upload(): void
    {
        foreach ([Role::CUSTOMER, Role::STAFF] as $role) {
            $u = $this->user($role);
            $this->upload($u, $this->organizerUrl(slot: 'promo'), $this->image(1600, 1000))->assertForbidden();
            $this->upload($u, $this->adminUrl(slot: 'promo'), $this->image(1600, 1000))->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->post($this->organizerUrl(slot: 'promo'), ['image' => $this->image(1600, 1000)], ['Accept' => 'application/json'])->assertUnauthorized();
        $this->post($this->adminUrl(slot: 'promo'), ['image' => $this->image(1600, 1000)], ['Accept' => 'application/json'])->assertUnauthorized();
        $this->assertNull($this->event->fresh()->artwork_promo_path);
    }

    // ---------------------------------------------------------------- admin

    public function test_an_admin_uploads_artwork_for_any_event_by_its_public_code(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $granted = $this->user(Role::ADMIN, null, ['homepage.manage']);
        $plain = $this->user(Role::ADMIN);
        $otherGrant = $this->user(Role::ADMIN, null, ['events.theme', 'events.update']);

        $this->upload($super, $this->adminUrl(slot: 'promo'), $this->image(1600, 1000, 'jpg'))->assertCreated()
            ->assertJsonPath('data.slots.promo.has_upload', true);
        $this->assertMatchesRegularExpression('#^event-artwork/'.$this->event->id.'/promo/[A-Za-z0-9]{32}\.webp$#', $this->event->fresh()->artwork_promo_path);
        // The code is accepted in any letter case; the event id works too.
        $this->upload($granted, '/api/admin/events/'.strtolower($this->event->public_code).'/artwork/footer', $this->image(1400, 100))->assertCreated();
        $this->as($granted)->getJson('/api/admin/events/'.$this->event->id.'/artwork')->assertOk()
            ->assertJsonPath('data.slots.footer.has_upload', true)->assertJsonPath('data.slots.promo.has_upload', true);

        // The organizer and the admin change the SAME stored image.
        $this->upload($this->host, $this->organizerUrl(slot: 'promo'), $this->image(800, 500))->assertCreated();
        $this->assertCount(2, Storage::disk(ArtworkStore::disk())->allFiles(), 'one file per slot: the admin upload was replaced, not kept beside it');

        foreach ([$plain, $otherGrant] as $denied) {
            $this->upload($denied, $this->adminUrl(slot: 'header'), $this->image(1400, 560))->assertForbidden();
            $this->as($denied)->getJson($this->adminUrl())->assertForbidden();
            $this->as($denied)->deleteJson($this->adminUrl(slot: 'promo'))->assertForbidden();
        }
        $this->assertNull($this->event->fresh()->artwork_header_path);
        $denials = $this->audit('homepage')->where('result', 'denied');
        $this->assertSame(6, $denials->count());
        $this->assertSame('homepage.manage', json_decode($denials->first()->metadata, true)['grant']);

        $meta = json_decode($this->audit('event.artwork_uploaded')->first()->metadata, true);
        $this->assertSame('admin', $meta['via']);
    }

    public function test_admin_lookup_of_an_unknown_event_or_slot_is_a_404(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $this->as($super)->getJson('/api/admin/events/EV-ZZZZZZ/artwork')->assertNotFound();
        $this->as($super)->getJson('/api/admin/events/not-a-code/artwork')->assertNotFound();
        $this->upload($super, '/api/admin/events/EV-ZZZZZZ/artwork/header', $this->image(1400, 560))->assertNotFound();
        $this->upload($super, $this->adminUrl(slot: 'banner'), $this->image(1400, 560))->assertNotFound();
        $this->upload($this->host, $this->organizerUrl(slot: 'hero_background'), $this->image(1400, 560))->assertNotFound();
    }

    // ---------------------------------------------------------------- validation

    public function test_only_real_images_within_the_limits_are_accepted(): void
    {
        $url = $this->organizerUrl(slot: 'header');
        $text = tempnam(sys_get_temp_dir(), 'art');
        file_put_contents($text, '<?php echo "not an image";');
        $this->upload($this->host, $url, new UploadedFile($text, 'photo.png', 'image/png', null, true))
            ->assertUnprocessable()->assertJsonValidationErrors('image');

        // Too big: over the 2048 KB limit (a real PNG padded past it).
        $this->assertSame(2048, config('homepage.artwork.max_kb'));
        $this->upload($this->host, $url, $this->image(1400, 560, 'png', str_repeat('A', 2049 * 1024)))
            ->assertUnprocessable()->assertJsonValidationErrors('image');
        // Too small, and too large in pixels (the ticket banner's limits).
        $this->upload($this->host, $url, $this->image(40, 40))->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->upload($this->host, $url, $this->image(4100, 80))->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->as($this->host)->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('image');

        $this->assertNull($this->event->fresh()->artwork_header_path);
        $this->assertSame([], Storage::disk(ArtworkStore::disk())->allFiles());
        $this->assertSame(0, $this->audit('event.artwork_uploaded')->count());
    }

    /** H-I1 ("image upload messy"): every refusal names the actual problem, never a raw error. */
    public function test_artwork_upload_failures_name_the_problem(): void
    {
        $url = $this->organizerUrl(slot: 'header');
        $gif = new UploadedFile($this->gifPath(), 'a.gif', 'image/gif', null, true);
        $this->upload($this->host, $url, $gif)
            ->assertUnprocessable()
            ->assertJsonPath('errors.image.0', 'The file is a GIF image — only PNG, JPEG and WebP are accepted.');
        // Oversize: the message names the file's real size, not just the limit.
        $this->upload($this->host, $url, $this->image(1400, 560, 'png', str_repeat('A', 2049 * 1024)))
            ->assertUnprocessable()
            ->assertJsonPath('errors.image.0', 'The image is 2 MB — it must be at most 2048 KB.');
        // Dimensions: the message names the image's real pixel size.
        $this->upload($this->host, $url, $this->image(40, 40))
            ->assertUnprocessable()
            ->assertJsonPath('errors.image.0', 'The image is 40×40 pixels — each side must be between 64 and 4000 pixels.');
        // No file at all: plain words, never a bare field name.
        $this->as($this->host)->postJson($url, [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.image.0', 'No image was received. Choose a PNG, JPEG or WebP image and try again.');
        $this->assertNull($this->event->fresh()->artwork_header_path);
        $this->assertSame([], Storage::disk(ArtworkStore::disk())->allFiles());
    }

    /** H-I1: the stored copy keeps the uploaded aspect ratio — scaled down, never cover-cropped. */
    public function test_a_wide_artwork_image_keeps_its_aspect_ratio_when_stored(): void
    {
        $this->upload($this->host, $this->organizerUrl(slot: 'header'), $this->image(2800, 1120))->assertCreated();
        $path = (string) $this->event->fresh()->artwork_header_path;
        $info = @getimagesizefromstring((string) Storage::disk(ArtworkStore::disk())->get($path));
        $this->assertSame([1600, 640], [$info[0], $info[1]], '2800x1120 scaled to the 1600 store width keeps 2.5:1, not cropped');
    }

    private function gifPath(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'art');
        file_put_contents($path, base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));

        return $path;
    }

    public function test_an_off_size_image_is_accepted_the_size_note_is_only_a_client_warning(): void
    {
        $this->upload($this->host, $this->organizerUrl(slot: 'header'), $this->image(900, 900, 'jpg'))->assertCreated();
        $path = $this->event->fresh()->artwork_header_path;
        $this->assertStringEndsWith('.webp', $path);
        $this->assertSame([900, 900], array_slice(getimagesizefromstring(Storage::disk(ArtworkStore::disk())->get($path)), 0, 2));

        // Wider than the stored maximum: scaled down, never rejected.
        $this->upload($this->host, $this->organizerUrl(slot: 'promo'), $this->image(3200, 2000, 'jpg'))->assertCreated();
        $this->assertSame([1600, 1000], array_slice(getimagesizefromstring(Storage::disk(ArtworkStore::disk())->get($this->event->fresh()->artwork_promo_path)), 0, 2));
    }

    public function test_webp_is_re_encoded_to_webp(): void
    {
        if (! function_exists('imagewebp') || ! function_exists('imagecreatefromwebp')) {
            $this->markTestSkipped('This PHP build has no WebP support in GD.');
        }
        $this->upload($this->host, $this->organizerUrl(slot: 'footer'), $this->image(1400, 100, 'webp'))->assertCreated();
        $path = $this->event->fresh()->artwork_footer_path;
        $this->assertStringEndsWith('.webp', $path);
        $this->assertSame(IMAGETYPE_WEBP, getimagesizefromstring(Storage::disk(ArtworkStore::disk())->get($path))[2]);
        $this->app['auth']->forgetGuards();
        $this->get('/artwork/'.$this->event->public_code.'/footer')->assertOk()->assertHeader('Content-Type', 'image/webp');
    }

    public function test_uploads_are_refused_cleanly_when_gd_is_missing(): void
    {
        $this->app->instance(ArtworkStore::class, new ArtworkStore(false));
        $this->upload($this->host, $this->organizerUrl(slot: 'header'), $this->image(1400, 560))
            ->assertUnprocessable()->assertJsonValidationErrors('image');
    }

    // ---------------------------------------------------------------- replace, remove, fallback

    public function test_replace_deletes_the_old_file_and_remove_brings_the_fallback_back(): void
    {
        $disk = Storage::disk(ArtworkStore::disk());
        $this->upload($this->host, $this->organizerUrl(slot: 'header'), $this->image(1400, 560))->assertCreated();
        $first = $this->event->fresh()->artwork_header_path;
        $this->upload($this->host, $this->organizerUrl(slot: 'header'), $this->image(1400, 560, 'jpg'))->assertCreated();
        $second = $this->event->fresh()->artwork_header_path;
        $this->assertNotSame($first, $second);
        $this->assertFalse($disk->exists($first));
        $this->assertTrue($disk->exists($second));

        $this->as($this->host)->deleteJson($this->organizerUrl(slot: 'header'))->assertOk()
            ->assertJsonPath('data.slots.header.has_upload', false)->assertJsonPath('data.slots.header.url', null);
        $this->assertNull($this->event->fresh()->artwork_header_path);
        $this->assertFalse($disk->exists($second));
        $this->assertSame('organizer', json_decode($this->audit('event.artwork_removed')->first()->metadata, true)['via']);
        // Removing again changes nothing and is not audited twice.
        $this->as($this->host)->deleteJson($this->organizerUrl(slot: 'header'))->assertOk();
        $this->assertSame(1, $this->audit('event.artwork_removed')->count());

        // No upload: the public route answers with the site's image for that slot (the built-in picture).
        $this->app['auth']->forgetGuards();
        $this->get('/artwork/'.$this->event->public_code.'/header')
            ->assertRedirect(url(ArtworkStore::builtInUrl('header')));
        $this->assertFileExists(public_path(ltrim(ArtworkStore::builtInUrl('header'), '/')));
    }

    // Brief E follow-up item 9: site slots belong to the site, event slots belong to the event.
    // The organizer's uploads show only on that event's own card / featured slide — the footer
    // strip and the subscribe box stay the site's own images.
    public function test_the_home_page_shows_the_featured_events_own_banner_only_on_its_own_slide(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('src="'.ArtworkStore::builtInUrl('header').'"', $html);

        foreach (['header' => [1400, 560], 'footer' => [1400, 100], 'promo' => [1600, 1000]] as $slot => [$w, $h]) {
            $this->upload($this->host, $this->organizerUrl(slot: $slot), $this->image($w, $h))->assertCreated();
        }
        $this->app['auth']->forgetGuards();

        // No pick yet: no Featured section at all, even though the event has artwork.
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('id="featured"', $html);

        // Pick it: the slide shows the event's own header banner…
        HomepageContent::saveFeatured([$this->event->public_code], null);
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<div class="f-img"><a[^>]*><img src="'.preg_quote(url('/artwork/'.$this->event->public_code.'/header'), '#').'\?v=[0-9a-f]{12}"#', $html);
        // …but the footer strip and the subscribe box stay the site's own images.
        $this->assertStringContainsString('src="'.ArtworkStore::builtInUrl('footer').'" alt="" loading="lazy" data-art-slot="footer"', $html);
        $this->assertStringContainsString('<div class="p-img"><img src="'.ArtworkStore::builtInUrl('promo').'" alt="" loading="lazy" data-art-slot="promo">', $html);
        $this->assertStringNotContainsString('src="'.url('/artwork/'.$this->event->public_code.'/footer'), $html);
        // Brief E §9: the hero picture is never an event's banner — it stays the site's own image.
        $this->assertStringNotContainsString('<img class="main" src="'.url('/artwork/'.$this->event->public_code.'/header'), $html); // its own featured card may still show it
        $this->assertStringContainsString('src="'.ArtworkStore::builtInUrl('header').'" alt="" width="1400"', $html);
    }

    // Item 9, footer slot: the admin's footer upload (from the admin home page editor) is what the
    // footer strip shows; removing it brings the built-in picture back. An event's footer never does.
    public function test_the_admins_footer_upload_is_the_footer_strip_and_an_events_footer_never_is(): void
    {
        $this->upload($this->host, $this->organizerUrl(slot: 'footer'), $this->image(1400, 100))->assertCreated();
        $admin = $this->user(Role::SUPER_ADMIN);

        // The event's footer upload alone changes nothing on the strip: still the built-in site image.
        $this->app['auth']->forgetGuards();
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('src="'.ArtworkStore::builtInUrl('footer').'" alt="" loading="lazy" data-art-slot="footer"', $html);
        $this->assertStringNotContainsString('src="'.url('/artwork/'.$this->event->public_code.'/footer'), $html);

        // The admin uploads a footer image for the site: the strip shows the admin's upload.
        $this->upload($admin, '/api/admin/homepage/artwork/footer', $this->image(1400, 100))->assertCreated();
        $siteFooter = HomepageContent::siteArtworkUrl('footer');
        $this->assertNotNull($siteFooter);
        $this->assertStringNotContainsString(ArtworkStore::builtInUrl('footer'), $siteFooter);
        $this->app['auth']->forgetGuards();
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('src="'.$siteFooter.'" alt="" loading="lazy" data-art-slot="footer"', $html);

        // Removing the admin's upload brings the built-in picture back.
        $this->as($admin)->deleteJson('/api/admin/homepage/artwork/footer')->assertOk();
        $this->app['auth']->forgetGuards();
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('src="'.ArtworkStore::builtInUrl('footer').'" alt="" loading="lazy" data-art-slot="footer"', $html);
    }

    // ---------------------------------------------------------------- public route discipline

    public function test_artwork_of_an_unpublished_event_is_not_public(): void
    {
        $this->upload($this->host, $this->organizerUrl(slot: 'header'), $this->image(1400, 560))->assertCreated();
        $this->event->forceFill(['status' => Event::STATUS_DRAFT])->save();

        $this->as($this->host)->getJson($this->organizerUrl())->assertOk()
            ->assertJsonPath('data.published', false)
            ->assertJsonPath('data.slots.header.has_upload', true)
            ->assertJsonPath('data.slots.header.url', null);
        $this->app['auth']->forgetGuards();
        $this->get('/artwork/'.$this->event->public_code.'/header')->assertNotFound();
    }

    public function test_the_public_route_never_serves_anything_but_the_stored_artwork(): void
    {
        $disk = Storage::disk(ArtworkStore::disk());
        $disk->put('secret.txt', 'top secret');
        [$other] = $this->publishedEvent($this->organizer('Other'));
        $otherPath = 'event-artwork/'.$other->id.'/header/'.str_repeat('z', 32).'.png';
        $disk->put($otherPath, 'other event image');

        $code = $this->event->public_code;
        // Unknown slot, malformed code, traversal in either segment: no such route or a plain 404.
        foreach (["/artwork/{$code}/banner", "/artwork/{$code}/..%2Fsecret.txt", '/artwork/ev-abcdef/header', '/artwork/EV-ZZZZZZ/header',
            '/artwork/..%2F..%2F.env/header', "/artwork/{$code}/header/extra", '/artwork/site/secret', '/artwork/site/..%2Fheader'] as $url) {
            $this->get($url)->assertNotFound();
        }
        // A stored value that this store could not have written for THIS event and slot is never read from disk.
        foreach (['secret.txt', '../secret.txt', $otherPath, 'event-artwork/'.$this->event->id.'/footer/'.str_repeat('a', 32).'.png',
            'event-artwork/'.$this->event->id.'/header/'.str_repeat('a', 32).'.php', 'ticket-banners/'.$this->event->id.'/'.str_repeat('a', 32).'.png'] as $tampered) {
            DB::table('events')->where('id', $this->event->id)->update(['artwork_header_path' => $tampered]);
            $res = $this->get("/artwork/{$code}/header");
            $res->assertRedirect(url(ArtworkStore::builtInUrl('header')));
            $this->assertStringNotContainsString('secret', (string) $res->getContent());
        }
        $this->assertFalse(ArtworkStore::isValidPath($this->event, 'header', $otherPath));
        $this->assertTrue(ArtworkStore::isValidPath($other, 'header', $otherPath));
    }

    public function test_the_public_image_routes_are_rate_limited_per_ip(): void
    {
        config(['tickabo.rate_limits.artwork_per_minute' => 3, 'cache.default' => 'array']);
        for ($i = 0; $i < 3; $i++) {
            $this->get('/artwork/site/header')->assertRedirect();
        }
        $this->get('/artwork/site/header')->assertStatus(429);
        $this->get('/artwork/'.$this->event->public_code.'/header')->assertStatus(429);
    }

    // ---------------------------------------------------------------- site images (admin panel)

    public function test_an_admin_sets_the_hero_background_and_the_default_slot_images(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $disk = Storage::disk(ArtworkStore::disk());

        // Nothing uploaded: no hero background at all, and the built-in pictures for the three slots.
        $this->get('/')->assertOk()->assertDontSee('class="hero-bg"', false);
        $this->get('/artwork/site/hero_background')->assertNotFound();

        $res = $this->upload($super, '/api/admin/homepage/artwork/hero_background', $this->image(1920, 720, 'jpg', '<?php ?>'))->assertCreated()
            ->assertJsonPath('data.artwork.hero_background.has_upload', true)
            ->assertJsonPath('data.artwork.hero_background.recommended', ['width' => 1920, 'height' => 720])
            ->assertJsonPath('data.artwork.header.has_upload', false);
        $path = HomepageContent::siteArtworkPath('hero_background');
        $this->assertMatchesRegularExpression('#^site-artwork/hero_background/[A-Za-z0-9]{32}\.webp$#', $path);
        $this->assertStringNotContainsString('<?php', $disk->get($path));

        $this->app['auth']->forgetGuards();
        $url = $res->json('data.artwork.hero_background.url');
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<img class="hero-bg" src="'.$url.'" alt="" data-art-slot="hero_background">', $html);
        $this->assertStringContainsString('hero--bg', $html);
        $this->get('/artwork/site/hero_background')->assertOk()->assertHeader('Content-Type', 'image/webp');

        // A site default for the header slot: used by the page while the featured event has no header of its own.
        $this->upload($super, '/api/admin/homepage/artwork/header', $this->image(1400, 560))->assertCreated();
        $siteHeader = url('/artwork/site/header');
        $this->app['auth']->forgetGuards();
        $this->assertMatchesRegularExpression('#<img class="main" src="'.preg_quote($siteHeader, '#').'\?v=[0-9a-f]{12}"#', $this->get('/')->getContent());
        // The event route falls back to that site image as well.
        $this->assertStringStartsWith($siteHeader.'?v=', $this->get('/artwork/'.$this->event->public_code.'/header')->assertRedirect()->headers->get('Location'));
        // Brief E §9: an event's own header upload does NOT replace the admin's hero picture.
        $this->upload($this->host, $this->organizerUrl(slot: 'header'), $this->image(1400, 560))->assertCreated();
        $this->app['auth']->forgetGuards();
        $this->assertMatchesRegularExpression('#<img class="main" src="'.preg_quote($siteHeader, '#').'\?v=[0-9a-f]{12}"#', $this->get('/')->getContent());

        // Replace deletes the old file; remove goes back to nothing.
        $this->upload($super, '/api/admin/homepage/artwork/hero_background', $this->image(1920, 720))->assertCreated();
        $this->assertFalse($disk->exists($path));
        $this->as($super)->deleteJson('/api/admin/homepage/artwork/hero_background')->assertOk()->assertJsonPath('data.artwork.hero_background.has_upload', false);
        $this->assertNull(HomepageContent::siteArtworkPath('hero_background'));
        $this->app['auth']->forgetGuards();
        $this->get('/')->assertDontSee('class="hero-bg"', false);
        $this->get('/artwork/site/hero_background')->assertNotFound();

        $this->assertSame(3, $this->audit('homepage.artwork_uploaded')->count());
        $this->assertSame(1, $this->audit('homepage.artwork_removed')->count());
    }

    public function test_site_images_are_admin_only_and_validated_like_event_artwork(): void
    {
        $plain = $this->user(Role::ADMIN);
        $this->upload($plain, '/api/admin/homepage/artwork/hero_background', $this->image(1920, 720))->assertForbidden();
        $this->upload($this->host, '/api/admin/homepage/artwork/hero_background', $this->image(1920, 720))->assertForbidden();
        $this->as($this->host)->deleteJson('/api/admin/homepage/artwork/header')->assertForbidden();

        $granted = $this->user(Role::ADMIN, null, ['homepage.manage']);
        $this->upload($granted, '/api/admin/homepage/artwork/banner', $this->image(1920, 720))->assertNotFound();
        $text = tempnam(sys_get_temp_dir(), 'art');
        file_put_contents($text, 'GIF89a not really');
        $this->upload($granted, '/api/admin/homepage/artwork/promo', new UploadedFile($text, 'p.gif', 'image/gif', null, true))
            ->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->assertSame([], Storage::disk(ArtworkStore::disk())->allFiles());
        $this->upload($granted, '/api/admin/homepage/artwork/promo', $this->image(1600, 1000))->assertCreated();
    }
}
