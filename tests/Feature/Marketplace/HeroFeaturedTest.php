<?php

namespace Tests\Feature\Marketplace;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Marketplace\Artwork\ArtworkStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * H-F4 — Hero upload + Featured section (Brief H, Q12).
 *
 * The live home page showed no Featured section and no hero background (Chrome check 12 Dec 2026:
 * only the "New events" subscribe banner). The rendering path itself is by design: the Featured
 * section renders only once an admin picks an event, and the hero background renders only once
 * an admin uploads one — with nothing picked and nothing uploaded there is nothing to show, and
 * the section never auto-fills (Brief E follow-up item 9). These tests lock the full paths:
 * pick via the editor API -> section renders; hero upload (admin) -> hero image renders and
 * serves; organizer header upload -> the featured slide shows the event's own artwork.
 * They also lock the two real breaks found here: the organizer Pictures tab file picker
 * refused WebP (server and admin editor both accept it), and the editor's hero-picture
 * switch was labelled as the featured event's artwork, which it is not.
 */
class HeroFeaturedTest extends TestCase
{
    use RefreshDatabase;

    private User $super;

    private User $host;

    private Organizer $org;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ArtworkStore::disk());
        $this->super = $this->user(Role::SUPER_ADMIN);
        $this->org = $this->organizer('Dhaka Live');
        [$this->event] = $this->publishedEvent($this->org);
        $this->host = $this->user(Role::ORGANIZER, $this->org->id);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function image(int $w, int $h, string $type = 'png'): UploadedFile
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 105, 65, 198));
        ob_start();
        match ($type) {
            'png' => imagepng($img),
            'jpg' => imagejpeg($img, null, 90),
            'webp' => imagewebp($img),
        };
        $bytes = (string) ob_get_clean();
        $path = tempnam(sys_get_temp_dir(), 'art');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, 'hero.'.$type, 'image/'.$type, null, true);
    }

    private function home(): string
    {
        $this->app['auth']->forgetGuards();

        return $this->get('/')->assertOk()->getContent();
    }

    // ------------------------------------------------------------------ the featured path

    public function test_the_featured_section_renders_only_once_the_admin_picks_an_event(): void
    {
        // Nothing picked: no Featured section at all — not even an empty one (Brief E item 9).
        $this->assertStringNotContainsString('id="featured"', $this->home());
        $this->assertStringNotContainsString('data-slider', $this->home());

        // Picked through the editor API, in the admin's order: the section renders with the event.
        $this->as($this->super)->putJson('/api/admin/homepage/featured', ['events' => [$this->event->public_code]])
            ->assertOk();
        $html = $this->home();
        $this->assertStringContainsString('id="featured"', $html);
        $this->assertStringContainsString('data-slider', $html);
        $this->assertStringContainsString($this->event->title, $html);
        $this->assertStringContainsString(url('/events/'.$this->event->public_code), $html);

        // Switching the Featured section off hides it even with an event picked.
        $this->as($this->super)->putJson('/api/admin/homepage/sections', ['sections' => ['featured' => false]])->assertOk();
        $this->assertStringNotContainsString('data-slider', $this->home());

        // Clearing the pick hides it again once the section is back on.
        $this->as($this->super)->putJson('/api/admin/homepage/sections', ['sections' => ['featured' => true]])->assertOk();
        $this->as($this->super)->putJson('/api/admin/homepage/featured', ['events' => []])->assertOk();
        $this->assertStringNotContainsString('id="featured"', $this->home());
    }

    public function test_the_full_path_organizer_header_upload_plus_admin_hero_upload_plus_featured_pick(): void
    {
        // (1) The organizer uploads the event's own header artwork (the event-page hero image).
        $this->as($this->host)->post('/api/organizer/events/'.$this->event->id.'/artwork/header',
            ['image' => $this->image(1400, 560)], ['Accept' => 'application/json'])->assertCreated();

        // (2) The admin uploads the site hero background.
        $res = $this->as($this->super)->post('/api/admin/homepage/artwork/hero_background',
            ['image' => $this->image(1920, 720, 'jpg')], ['Accept' => 'application/json'])->assertCreated();
        $heroUrl = $res->json('data.artwork.hero_background.url');
        $this->assertStringStartsWith(url('/artwork/site/hero_background').'?v=', $heroUrl);

        // (3) The admin picks the event as featured.
        $this->as($this->super)->putJson('/api/admin/homepage/featured', ['events' => [$this->event->public_code]])->assertOk();

        // The home page now shows both: the hero background image and the Featured section,
        // whose slide shows the picked event's OWN header artwork — never the site hero picture.
        $html = $this->home();
        $this->assertStringContainsString('<img class="hero-bg" src="'.$heroUrl.'" alt="" data-art-slot="hero_background">', $html);
        $this->assertStringContainsString('id="featured"', $html);
        $this->assertStringContainsString('<img src="'.url('/artwork/'.$this->event->public_code.'/header').'?v=', $html);
        $this->assertStringNotContainsString('<img src="'.$heroUrl.'"', $this->slider($html));

        // The uploaded hero background serves as a real image.
        $this->get('/artwork/site/hero_background')->assertOk()->assertHeader('Content-Type', 'image/webp');
    }

    private function slider(string $html): string
    {
        $start = strpos($html, 'data-slider');
        if ($start === false) {
            return '';
        }
        $end = strpos($html, '</section>', $start);

        return $end === false ? substr($html, $start) : substr($html, $start, $end - $start);
    }

    // ------------------------------------------------------------------ the breaks fixed here

    public function test_the_organizer_pictures_tab_lets_the_organizer_pick_a_webp_file(): void
    {
        // The server re-encodes WebP (ArtworkStore) and the admin editor accepts it; the organizer
        // Pictures tab must offer it too, or a WebP hero image cannot even be selected.
        $html = $this->panelPage('/organizer/events/'.$this->event->public_code, $this->host)->assertOk()->getContent();
        $start = strpos($html, 'id="panel-artwork"');
        $end = $start === false ? false : strpos($html, 'id="panel-theme"', $start);
        $panel = $start === false || $end === false ? '' : substr($html, $start, $end - $start);
        $this->assertSame(3, substr_count($panel, 'accept="image/png,image/jpeg,image/webp"'),
            'one file picker per slot (header, footer, promo), each offering WebP');
        $this->assertStringContainsString('PNG, JPEG or WebP', $panel);
    }

    public function test_the_hero_picture_switch_does_not_claim_it_is_a_featured_events_artwork(): void
    {
        // Brief E §9: the hero picture is the site's own header image (an admin upload, else the
        // built-in picture) — never a featured event's artwork. The switch label must say so.
        $label = (string) config('homepage.sections.hero_art.label');
        $this->assertStringNotContainsString("the featured event's", $label);
        $this->assertStringContainsString('never a featured event', $label);
        $this->assertStringContainsString('Hero picture', $label);
    }

    public function test_the_images_tab_says_what_the_site_pictures_really_are(): void
    {
        // The site header/footer/promo pictures are the fallback for ANY event card or slide
        // without its own artwork — not only for "the first featured event".
        $html = $this->panelPage('/admin/homepage', $this->super)->assertOk()->getContent();
        $this->assertStringNotContainsString('first featured event', $html);
        $this->assertStringContainsString('when an event has no picture of its own', $html);
        // …and an event's own pictures never replace the site pictures above.
        $this->assertStringNotContainsString('takes the hero picture', $html);
        $this->assertStringContainsString('never replace the site pictures', $html);
    }
}
