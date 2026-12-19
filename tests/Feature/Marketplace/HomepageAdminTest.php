<?php

namespace Tests\Feature\Marketplace;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Marketplace\Models\HomepageSetting;
use App\Modules\Marketplace\Services\HomepageContent;
use Database\Seeders\Support\MarketplaceFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * OD-046: the home page editor (/admin/homepage). An admin changes every text, the social links, the featured
 * events and the section switches from the admin panel, and the public home page shows the change at once.
 */
class HomepageAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->super = $this->user(Role::SUPER_ADMIN);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function home(string $query = ''): string
    {
        $this->app['auth']->forgetGuards();

        // The editor edits the Bengali copy, so these tests view the page in Bengali.
        // withCredentials: JSON helpers send no cookies unless it is on (browser fetch does),
        // and the tests below also read locale-dependent API answers in Bengali.
        return $this->withUnencryptedCookie('tickabo_locale', 'bn')->withCredentials()->get('/'.$query)->assertOk()->getContent();
    }

    private function event(string $title, string $startsIn, array $attrs = []): Event
    {
        $starts = now()->modify($startsIn);

        return MarketplaceFixtures::event($attrs + ['title' => $title, 'venue' => 'Test Venue, Dhaka', 'starts_at' => $starts, 'ends_at' => $starts->copy()->addHours(3)]);
    }

    private function audit(string $action)
    {
        return DB::table('audit_logs')->where('action', $action)->get();
    }

    // ---------------------------------------------------------------- who may edit

    public function test_only_a_super_admin_or_an_admin_with_the_homepage_grant_may_use_the_editor_api(): void
    {
        $granted = $this->user(Role::ADMIN, null, ['homepage.manage']);
        $plain = $this->user(Role::ADMIN);
        $otherGrant = $this->user(Role::ADMIN, null, ['events.theme', 'admin.users.view']);
        $organizer = $this->user(Role::ORGANIZER, $this->organizer()->id);
        $customer = $this->user(Role::CUSTOMER);

        $calls = [
            ['getJson', '/api/admin/homepage', []],
            ['putJson', '/api/admin/homepage/texts', ['texts' => ['hero.title_1' => 'X']]],
            ['putJson', '/api/admin/homepage/social', ['social' => ['facebook' => '']]],
            ['putJson', '/api/admin/homepage/sections', ['sections' => ['featured' => false]]],
            ['putJson', '/api/admin/homepage/featured', ['events' => []]],
            ['getJson', '/api/admin/homepage/events', []],
            ['deleteJson', '/api/admin/homepage/artwork/header', []],
        ];
        foreach ([$plain, $otherGrant, $organizer, $customer] as $denied) {
            foreach ($calls as [$method, $url, $body]) {
                $this->as($denied)->{$method}($url, $body)->assertForbidden();
            }
        }
        $this->assertSame(0, HomepageSetting::query()->count(), 'a refused call changes nothing');
        $denials = $this->audit('homepage');
        $this->assertSame(4 * count($calls), $denials->count());
        $meta = json_decode($denials->first()->metadata, true);
        $this->assertSame(['admin_grant_required', 'view', 'homepage.manage'], [$meta['reason'], $meta['action'], $meta['grant']]);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/admin/homepage')->assertUnauthorized();
        $this->putJson('/api/admin/homepage/texts', ['texts' => ['hero.title_1' => 'X']])->assertUnauthorized();

        foreach ([$this->super, $granted] as $allowed) {
            $this->as($allowed)->getJson('/api/admin/homepage')->assertOk();
        }
    }

    public function test_the_homepage_grant_can_be_given_to_an_admin_and_nothing_else_unlocks_it(): void
    {
        $this->assertContains('homepage.manage', \App\Modules\Identity\Services\RoleAssignmentService::ADMIN_GRANTABLE);
        $target = $this->user(Role::CUSTOMER);
        $this->as($this->super)->postJson("/api/admin/users/{$target->id}/roles", ['action' => 'assign', 'role' => 'admin', 'permissions' => ['homepage.manage']])->assertOk();
        $this->as($target->fresh())->getJson('/api/admin/homepage')->assertOk();
        // The grant is for the home page only.
        $this->as($target->fresh())->getJson('/api/admin/users')->assertForbidden();
        $this->as($target->fresh())->getJson('/api/admin/payment-gateways')->assertForbidden();
    }

    // ---------------------------------------------------------------- the editor's payload

    public function test_the_editor_lists_every_text_with_its_original_wording(): void
    {
        $data = $this->as($this->super)->getJson('/api/admin/homepage')->assertOk()->json('data');

        $fields = collect($data['groups'])->flatMap(fn ($g) => $g['fields'])->keyBy('key');
        $this->assertSame(array_keys(config('homepage.texts')), $fields->keys()->all(), 'one field per text, in page order');
        $this->assertGreaterThan(140, $fields->count()); // Brief E §4: the upload section's texts left with the section
        $headline = $fields['hero.title_1'];
        $this->assertSame(['ইভেন্ট খুঁজুন।', 'ইভেন্ট খুঁজুন।', false, false], [$headline['value'], $headline['default'], $headline['changed'], $headline['optional']]);
        $this->assertTrue($fields['hero.lead']['multiline']);
        $this->assertTrue($fields['hero.eyebrow']['optional']);
        // Groups follow the page, top to bottom.
        $this->assertSame(array_values(config('homepage.groups')), array_column($data['groups'], 'title'));

        $this->assertSame(['facebook', 'youtube', 'instagram', 'linkedin'], array_column($data['social'], 'name'));
        $this->assertSame(['', '', '', ''], array_column($data['social'], 'url'));
        $this->assertSame(['featured' => true, 'upcoming' => true, 'hero_art' => true], array_column($data['sections'], 'on', 'name'));
        $this->assertSame(['max' => 8, 'events' => []], $data['featured']);
        $this->assertSame(['hero_background', 'header', 'footer', 'promo'], array_keys($data['artwork']));
        $this->assertNull($data['artwork']['hero_background']['default_url']);
        $this->assertSame(2048, $data['limits']['max_kb']);
    }

    // ---------------------------------------------------------------- texts

    public function test_an_edited_text_is_on_the_home_page_at_once_and_reset_brings_the_original_back(): void
    {
        $this->assertStringContainsString('<h1>ইভেন্ট খুঁজুন।<br><span class="accent">টিকিট কাটুন।</span></h1>', $this->home());

        $res = $this->as($this->super)->putJson('/api/admin/homepage/texts', ['texts' => [
            'hero.title_1' => 'আজকের সেরা ইভেন্ট',
            'events.title' => 'জনপ্রিয় ইভেন্ট',
            'footer.copyright' => 'Tickabo লিমিটেড।',
        ]])->assertOk()->assertJsonPath('changed', ['hero.title_1', 'events.title', 'footer.copyright']);
        $field = collect($res->json('data.groups'))->flatMap(fn ($g) => $g['fields'])->firstWhere('key', 'hero.title_1');
        $this->assertSame(['আজকের সেরা ইভেন্ট', 'ইভেন্ট খুঁজুন।', true], [$field['value'], $field['default'], $field['changed']]);

        $html = $this->home();
        $this->assertStringContainsString('<h1>আজকের সেরা ইভেন্ট<br><span class="accent">টিকিট কাটুন।</span></h1>', $html);
        $this->assertStringContainsString('<h2 class="sec-title" id="evTitle">জনপ্রিয় ইভেন্ট</h2>', $html);
        $this->assertStringContainsString('Tickabo লিমিটেড।</span>', $html);
        $this->assertStringNotContainsString('ইভেন্ট খুঁজুন।<br>', $html);

        // Audited: which texts, by whom. The wording itself is not copied into the audit trail.
        $row = $this->audit('homepage.texts_updated')->sole();
        $this->assertSame($this->super->id, $row->actor_user_id);
        $this->assertSame(['hero.title_1', 'events.title', 'footer.copyright'], json_decode($row->metadata, true)['keys']);
        $this->assertStringNotContainsString('আজকের', (string) $row->metadata);

        // Reset (null) removes the override; so does saving the original wording by hand.
        $this->as($this->super)->putJson('/api/admin/homepage/texts', ['texts' => ['hero.title_1' => null, 'events.title' => 'আসন্ন ইভেন্টসমূহ']])
            ->assertOk()->assertJsonPath('changed', ['hero.title_1', 'events.title']);
        $this->assertSame(['text:footer.copyright'], HomepageSetting::query()->pluck('key')->all());
        $this->assertStringContainsString('<h1>ইভেন্ট খুঁজুন।<br>', $this->home());
        // Saving what is already there changes nothing and is not audited again.
        $this->as($this->super)->putJson('/api/admin/homepage/texts', ['texts' => ['hero.title_1' => 'ইভেন্ট খুঁজুন।']])->assertOk()->assertJsonPath('changed', []);
        $this->assertSame(2, $this->audit('homepage.texts_updated')->count());
    }

    public function test_an_optional_text_saved_empty_removes_that_piece_and_a_required_one_cannot_be_emptied(): void
    {
        $this->as($this->super)->putJson('/api/admin/homepage/texts', ['texts' => [
            'hero.eyebrow' => '', 'hero.title_2' => '', 'hero.float_title' => '', 'hero.float_text' => '', 'featured.badge' => '', 'faq.q2' => '',
            'organizer.benefit_4' => '', 'organizer.benefit_5' => 'নতুন সুবিধা', 'faq.q5' => 'নতুন প্রশ্ন?', 'faq.a5' => "প্রথম লাইন\nদ্বিতীয় লাইন",
        ]])->assertOk();
        $this->event('Any', '+2 days');

        $html = $this->home();
        $this->assertStringNotContainsString('class="eyebrow"', $html);
        $this->assertStringContainsString('<h1>ইভেন্ট খুঁজুন।</h1>', $html);
        $this->assertStringNotContainsString('class="float-card"', $html);
        $this->assertStringNotContainsString('class="f-badge"', $html);
        // FAQ: question 2 is gone (a slot needs both halves), question 5 is new, with its line break kept.
        $this->assertSame(5, substr_count($html, 'class="faq-q"')); // six defaults (Brief L), question 2 emptied
        $this->assertStringNotContainsString('টিকিটের পেমেন্ট কীভাবে করা হয়?', $html);
        $this->assertStringContainsString('নতুন প্রশ্ন?', $html);
        $this->assertStringContainsString('প্রথম লাইন<br>'."\n".'দ্বিতীয় লাইন', $html);
        $this->assertStringNotContainsString('ছবি আপলোড — আয়োজক নিজে অথবা অ্যাডমিন', $html);
        $this->assertStringContainsString('নতুন সুবিধা</li>', $html);

        // A required text cannot be emptied, and one bad text stops the whole save.
        $this->as($this->super)->putJson('/api/admin/homepage/texts', ['texts' => ['hero.title_1' => '   ', 'events.title' => 'ঠিক আছে']])
            ->assertUnprocessable()->assertJsonValidationErrors('texts.hero.title_1')->assertJsonMissingValidationErrors('texts.events.title');
        $this->assertStringContainsString('<h2 class="sec-title" id="evTitle">আসন্ন ইভেন্টসমূহ</h2>', $this->home(), 'nothing from a refused save is stored');
    }

    public function test_texts_are_validated_and_never_treated_as_markup(): void
    {
        $put = fn (array $texts) => $this->as($this->super)->putJson('/api/admin/homepage/texts', ['texts' => $texts]);

        $put(['no.such.text' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('texts.no.such.text');
        $put(['hero.title_1' => str_repeat('ক', 81)])->assertUnprocessable()->assertJsonValidationErrors('texts.hero.title_1');
        $put(['hero.title_1' => ['array']])->assertUnprocessable();
        $put(['hero.title_1' => "bad\x07char"])->assertUnprocessable();
        $put([])->assertUnprocessable()->assertJsonValidationErrors('texts');
        $this->as($this->super)->putJson('/api/admin/homepage/texts', ['texts' => 'nope'])->assertUnprocessable();
        $this->assertSame(0, HomepageSetting::query()->count());

        // Markup is stored as typed and shown as text. A single-line text cannot smuggle a line break.
        $put(['hero.title_1' => '<script>alert(1)</script> & "quotes"', 'nav.events' => "ইভেন্ট\nসব"])->assertOk();
        $html = $this->home();
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;quotes&quot;', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('<a href="/#events">ইভেন্ট সব</a>', $html);
    }

    public function test_commission_and_platform_charge_wording_is_refused(): void
    {
        foreach (['মাত্র ১০% কমিশন', 'Low commission', 'No booking fee', 'Fees apply', 'সার্ভিস চার্জ প্রযোজ্য', 'প্ল্যাটফর্ম চার্জ', 'ফি নেই', 'only 10 % for us', '১০% মাত্র'] as $bad) {
            $this->as($this->super)->putJson('/api/admin/homepage/texts', ['texts' => ['hero.lead' => $bad]])
                ->assertUnprocessable()->assertJsonValidationErrors('texts.hero.lead');
        }
        $this->assertSame(0, HomepageSetting::query()->count());
        // Ordinary words that merely contain those letters are fine ("ফ্রি", "কফি", "coffee").
        $this->as($this->super)->putJson('/api/admin/homepage/texts', ['texts' => ['hero.lead' => 'ফ্রি কফি আর coffee, ১০০% মজা']])->assertOk();
        $this->assertStringContainsString('ফ্রি কফি আর coffee, ১০০% মজা', $this->home());
        // The shipped wording passes its own rule.
        foreach (config('homepage.texts') as $key => $def) {
            foreach (config('homepage.forbidden_terms') as $pattern) {
                $this->assertDoesNotMatchRegularExpression($pattern, $def['default'], $key);
            }
        }
    }

    public function test_every_text_on_the_page_is_an_editable_field_and_every_field_is_used(): void
    {
        // Phase 5 / Brief C: the signed-in profile menu is part of the home page header (mounted from GET /account/menu),
        // so its view is held to the same rules as the page: every word an editable text, none typed in.
        $views = file_get_contents(resource_path('views/marketplace/homepage.blade.php')).file_get_contents(resource_path('views/marketplace/partials/promo-card.blade.php'))
            .file_get_contents(resource_path('views/marketplace/account-menu.blade.php'));
        $js = (string) file_get_contents(public_path('marketplace-assets/home.js'));

        // No wording is typed into the page or its script: stripped of comments, neither holds a Bengali letter.
        // (The script keeps the ten Bengali digits to write numbers; a digit is not a text.)
        $markup = preg_replace('/\{\{--.*?--\}\}/s', '', $views);
        $this->assertDoesNotMatchRegularExpression('/[\x{0980}-\x{09E5}\x{09F0}-\x{09FF}]/u', $markup, 'a Bengali text is hard-coded in the home page view');
        $code = preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $js);
        $this->assertDoesNotMatchRegularExpression('/[\x{0980}-\x{09E5}\x{09F0}-\x{09FF}]/u', $code, 'a Bengali text is hard-coded in the home page script');
        // English wording in the view would be a visible text node between tags; there is none outside Blade output.
        $this->assertDoesNotMatchRegularExpression('/>\s*[A-Za-z][A-Za-z ,.!?\']{3,}\s*</', preg_replace('/@php.*?@endphp/s', '', $markup));

        // Every registered text is used by the view or by the script.
        foreach (array_keys(config('homepage.texts')) as $key) {
            [$group, $name] = explode('.', $key, 2);
            $used = str_contains($views, "'".$key."'")
                || str_contains($js, "T('".$key."')")
                || ($group === 'category' && str_contains($views, "'category.'.\$key"))
                || ($group === 'city' && str_contains($views, "\$x('city.'.\$c)"))
                || ($group === 'faq' && preg_match('/^[qa]\d$/', $name) && str_contains($views, "'faq.q'.\$n") && str_contains($views, "'faq.a'.\$n"))
                || ($group === 'organizer' && str_starts_with($name, 'benefit_') && str_contains($views, "'organizer.benefit_'.\$n"));
            $this->assertTrue($used, "the text {$key} is in the editor but nothing shows it");
        }
        // Every message the script asks for exists, and reaches it through the page.
        preg_match_all("/T\\('([a-z_.0-9]+)'\\)/", $js, $asked);
        $this->assertNotEmpty($asked[1]);
        $onPage = json_decode(html_entity_decode((string) preg_match('/data-texts="([^"]*)"/', $this->home(), $m) ? $m[1] : '{}'), true);
        foreach (array_unique($asked[1]) as $key) {
            $this->assertArrayHasKey($key, config('homepage.texts'), "the script asks for {$key}");
            $this->assertArrayHasKey($key, $onPage, "{$key} is passed to the script");
        }
    }

    public function test_an_edited_message_reaches_the_script_and_the_newsletter_answer(): void
    {
        $this->as($this->super)->putJson('/api/admin/homepage/texts', ['texts' => ['footer.news_ok' => 'ধন্যবাদ, খবর পাবেন।', 'footer.news_busy' => 'হয়ে গেছে।']])->assertOk();
        preg_match('/data-texts="([^"]*)"/', $this->home(), $m);
        $texts = json_decode(html_entity_decode($m[1]), true);
        $this->assertSame('ধন্যবাদ, খবর পাবেন।', $texts['footer.news_ok']);
        $this->assertSame('হয়ে গেছে।', $texts['footer.news_busy']);
        $this->postJson('/api/newsletter/subscribe', ['email' => 'x@example.com'])->assertCreated()->assertJsonPath('message', 'ধন্যবাদ, খবর পাবেন।');
        $this->assertStringContainsString('ধন্যবাদ, খবর পাবেন।', $this->home('?newsletter=subscribed'));
    }

    public function test_category_and_city_names_are_editable_and_filters_keep_working(): void
    {
        $this->event('Dhaka Gig', '+2 days', ['category' => 'concert', 'venue' => 'ICCB, Dhaka']);
        $this->as($this->super)->putJson('/api/admin/homepage/texts', ['texts' => ['category.concert' => 'গানের আসর', 'city.dhaka' => 'রাজধানী']])->assertOk();

        $html = $this->home('?category=concert&city=dhaka');
        $this->assertStringContainsString('<span class="c-cat">গানের আসর</span>', $html);
        $this->assertStringContainsString('<option value="dhaka" selected>রাজধানী</option>', $html);
        $this->assertStringContainsString('Dhaka Gig', $html);
        // The filter is on the key, not the label: the renamed city still filters, by its new name too.
        $this->assertStringContainsString('Dhaka Gig', $this->home('?city='.rawurlencode('রাজধানী')));
        $this->assertStringContainsString('Dhaka Gig', $this->home('?city='.rawurlencode('ঢাকা')));
    }

    // ---------------------------------------------------------------- social links

    public function test_social_links_show_only_when_set_and_only_to_the_platforms_themselves(): void
    {
        $this->assertStringNotContainsString('class="social"', $this->home());

        $this->as($this->super)->putJson('/api/admin/homepage/social', ['social' => [
            'facebook' => 'https://www.facebook.com/tickabo', 'youtube' => 'https://youtu.be/abc', 'instagram' => '', 'linkedin' => '',
        ]])->assertOk()->assertJsonPath('data.social.0.url', 'https://www.facebook.com/tickabo')->assertJsonPath('data.social.2.url', '');

        $html = $this->home();
        $this->assertSame(1, preg_match('#<ul class="social"[^>]*>(.*?)</ul>#s', $html, $m));
        $this->assertSame(2, substr_count($m[1], '<li>'));
        $this->assertStringContainsString('<a href="https://www.facebook.com/tickabo" target="_blank" rel="noopener noreferrer" aria-label="Facebook"', $m[1]);
        $this->assertStringContainsString('data-social="youtube"', $m[1]);
        $this->assertStringNotContainsString('Instagram', $html);
        $this->assertStringNotContainsString('LinkedIn', $html);
        $meta = json_decode($this->audit('homepage.social_updated')->sole()->metadata, true);
        $this->assertSame([['facebook', 'youtube'], ['instagram', 'linkedin']], [$meta['shown'], $meta['hidden']]);

        // Add one, remove one: an empty link takes its button away.
        $this->as($this->super)->putJson('/api/admin/homepage/social', ['social' => ['facebook' => '', 'linkedin' => 'https://www.linkedin.com/company/tickabo']])->assertOk();
        $html = $this->home();
        $this->assertStringNotContainsString('aria-label="Facebook"', $html);
        $this->assertStringContainsString('aria-label="LinkedIn"', $html);
        $this->assertStringContainsString('aria-label="YouTube"', $html, 'a link not sent is left as it was');

        // Not https, another site, a look-alike host, credentials, a script: all refused, nothing changed.
        foreach (['http://facebook.com/x', 'https://example.com/facebook.com', 'https://facebook.com.evil.test/x', 'https://notfacebook.com/x',
            'https://user:pw@facebook.com/x', 'javascript:alert(1)', 'https://facebook.com/x y', 'facebook.com/x', '//facebook.com/x'] as $bad) {
            $this->as($this->super)->putJson('/api/admin/homepage/social', ['social' => ['facebook' => $bad]])
                ->assertUnprocessable()->assertJsonValidationErrors('social.facebook');
        }
        $this->as($this->super)->putJson('/api/admin/homepage/social', ['social' => ['tiktok' => 'https://www.tiktok.com/@x']])->assertUnprocessable();
        $this->assertStringNotContainsString('aria-label="Facebook"', $this->home());
    }

    // ---------------------------------------------------------------- sections + featured

    public function test_sections_are_switched_from_the_editor(): void
    {
        $this->event('Listed', '+2 days');
        $this->as($this->super)->putJson('/api/admin/homepage/sections', ['sections' => ['featured' => false, 'upcoming' => false]])->assertOk()
            ->assertJsonPath('data.sections.0.on', false)->assertJsonPath('data.sections.1.on', false)->assertJsonPath('data.sections.2.on', true);
        $html = $this->home();
        $this->assertStringNotContainsString('data-slider', $html);
        $this->assertStringNotContainsString('id="events"', $html);
        $this->assertSame(['featured' => false, 'upcoming' => false], json_decode($this->audit('homepage.sections_updated')->sole()->metadata, true));

        $this->as($this->super)->putJson('/api/admin/homepage/sections', ['sections' => ['upcoming' => true]])->assertOk();
        $this->assertStringContainsString('id="events"', $this->home());
        $this->assertStringNotContainsString('data-slider', $this->home(), 'a switch not sent keeps its setting');

        $this->as($this->super)->putJson('/api/admin/homepage/sections', ['sections' => ['featured' => 'maybe']])->assertUnprocessable();
        $this->as($this->super)->putJson('/api/admin/homepage/sections', ['sections' => ['nonsense' => true]])->assertUnprocessable();
        $this->as($this->super)->putJson('/api/admin/homepage/sections', [])->assertUnprocessable();
    }

    public function test_the_admin_picks_the_featured_events_and_their_order(): void
    {
        $a = $this->event('Alpha', '+2 days');
        $b = $this->event('Bravo', '+4 days');
        $c = $this->event('Charlie', '+6 days');
        $d = $this->event('Delta', '+8 days');
        $draft = $this->event('Echo Draft', '+3 days', ['status' => Event::STATUS_DRAFT]);

        $slides = function (): array {
            preg_match('#data-slider.*?</section>#s', $this->home(), $m);
            preg_match_all('#<h3>(?:<a[^>]*>)?([^<]+)#', $m[0] ?? '', $t); // Brief K card stretched link

            return $t[1];
        };
        $this->assertSame([], $slides(), 'item 9: with nothing picked, the Featured section shows nothing');

        $res = $this->as($this->super)->putJson('/api/admin/homepage/featured', ['events' => [$d->public_code, strtolower($a->public_code), $draft->public_code, $d->public_code]])
            ->assertOk();
        $this->assertSame([$d->public_code, $a->public_code, $draft->public_code], array_column($res->json('data.featured.events'), 'code'), 'in order, duplicates dropped');
        $this->assertSame([true, true, false], array_column($res->json('data.featured.events'), 'shown'), 'a draft waits in the list');
        $this->assertSame(['Delta', 'Alpha'], $slides());
        $this->assertSame([$d->public_code, $a->public_code, $draft->public_code], json_decode($this->audit('homepage.featured_updated')->sole()->metadata, true)['events']);

        // Reorder, then clear: with nothing picked the Featured section shows nothing again.
        $this->as($this->super)->putJson('/api/admin/homepage/featured', ['events' => [$c->public_code, $b->public_code, $d->public_code]])->assertOk();
        $this->assertSame(['Charlie', 'Bravo', 'Delta'], $slides());
        $this->as($this->super)->putJson('/api/admin/homepage/featured', ['events' => []])->assertOk()->assertJsonPath('data.featured.events', []);
        $this->assertSame([], $slides());
        $this->assertSame(0, HomepageSetting::query()->where('key', 'featured')->count());

        // Refused: a code that is no event, a malformed code, too many, a missing list.
        $this->as($this->super)->putJson('/api/admin/homepage/featured', ['events' => [$a->public_code, 'EV-ZZZZZZ']])->assertUnprocessable()->assertJsonValidationErrors('events.1');
        $this->as($this->super)->putJson('/api/admin/homepage/featured', ['events' => ['not-a-code']])->assertUnprocessable()->assertJsonValidationErrors('events.0');
        $this->as($this->super)->putJson('/api/admin/homepage/featured', ['events' => array_fill(0, 9, $a->public_code)])->assertUnprocessable();
        $this->as($this->super)->putJson('/api/admin/homepage/featured', [])->assertUnprocessable();
        $this->assertSame([], $slides(), 'a refused save leaves the cleared list cleared');
    }

    public function test_the_event_picker_finds_events_by_title_or_code_showable_ones_first(): void
    {
        $shown = $this->event('Jazz Evening', '+5 days');
        $draft = $this->event('Jazz Draft', '+2 days', ['status' => Event::STATUS_DRAFT]);
        $this->event('Jazz Cancelled', '+2 days', ['status' => Event::STATUS_CANCELLED]);
        $this->event('Rock Night', '+3 days');

        $rows = $this->as($this->super)->getJson('/api/admin/homepage/events?q=jazz')->assertOk()->json('data');
        $this->assertSame(['Jazz Evening', 'Jazz Draft'], array_column($rows, 'title'), 'cancelled events are never offered');
        $this->assertSame([true, false], array_column($rows, 'shown'));
        $this->assertSame([$shown->public_code], array_column($this->getJson('/api/admin/homepage/events?q='.$shown->public_code)->json('data'), 'code'));
        $this->assertCount(3, $this->getJson('/api/admin/homepage/events')->assertOk()->json('data'));
        $this->assertSame($draft->public_code, $rows[1]['code']);
        $this->assertSame(['code', 'title', 'venue', 'status', 'starts_at', 'shown'], array_keys($rows[0]));
    }

    // ---------------------------------------------------------------- the page

    public function test_the_editor_page_is_a_data_free_shell_with_strict_headers(): void
    {
        $this->as($this->super)->putJson('/api/admin/homepage/texts', ['texts' => ['hero.title_1' => 'গোপন নয়, তবু পাতায় নয়']])->assertOk();
        $this->app['auth']->forgetGuards();

        $res = $this->get('/admin/homepage')->assertOk();
        $csp = (string) $res->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringContainsString("connect-src 'self'", $csp);
        $this->assertStringNotContainsString('unsafe-inline', $csp);
        $res->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertEmpty($res->headers->getCookies());

        $html = $res->getContent();
        $this->assertStringNotContainsString('গোপন নয়', $html, 'the shell carries no page content');
        $this->assertStringNotContainsString('data-panel-nav', $html, 'no admin links for a visitor');
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, 'no inline script');
        $this->assertDoesNotMatchRegularExpression('#\sstyle="#', $html, 'no inline style');
        // PATCH-13: the visitor gets the login shell only; the editor markup comes with an admin's bearer token.
        foreach (['id="loginForm"', '/admin-assets/homepage.js', '/panel-assets/session.js', '<meta name="tickabo-session" content="shell">'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        foreach (['id="textGroups"', 'id="siteSlots"', 'id="socialForm"', 'id="featuredList"', 'id="sectionsForm"'] as $needle) {
            $this->assertStringNotContainsString($needle, $html, 'no editor markup in the anonymous shell');
        }
        $signedIn = $this->panelPage('/admin/homepage', $this->super)->assertOk()->getContent();
        foreach (['id="loginForm"', 'id="textGroups"', 'id="siteSlots"', 'id="socialForm"', 'id="featuredList"', 'id="sectionsForm"', '/admin-assets/homepage.js'] as $needle) {
            $this->assertStringContainsString($needle, $signedIn);
        }
        $this->assertStringNotContainsString('গোপন নয়', $signedIn, 'the editor markup carries no page content: the data comes from the API');
        // Signed in as an admin, the same URL also carries the admin nav, with this page marked.
        // Brief F point 18: the old nav strip is gone — the console sidebar marks it instead.
        $nav = $this->get('/admin/homepage', ['Authorization' => 'Bearer '.$this->super->createToken('t')->plainTextToken])->assertOk()->getContent();
        $this->assertStringContainsString('<a class="side-link" href="/admin/homepage" aria-current="page">', $nav);
        // The admin dashboard links to it; no public page does.
        $this->app['auth']->forgetGuards();
        // PATCH-13: that link is dashboard markup, so it comes with the admin's bearer token, not to a visitor.
        $this->assertStringNotContainsString('<a href="/admin/homepage">', $this->get('/admin')->assertOk()->getContent());
        $this->assertStringContainsString('<a href="/admin/homepage">', $this->panelPage('/admin', $this->super)->assertOk()->getContent());
        $this->assertStringNotContainsString('/admin/homepage', $this->home());

        $js = (string) file_get_contents(public_path('admin-assets/homepage.js'));
        foreach (['localStorage', 'sessionStorage', 'innerHTML', 'document.cookie'] as $never) {
            $this->assertStringNotContainsString($never, $js);
        }
        foreach (["'/admin/homepage/texts'", "'/admin/homepage/social'", "'/admin/homepage/sections'", "'/admin/homepage/featured'", "'/admin/homepage/artwork/'", "'/admin/events/'"] as $endpoint) {
            $this->assertStringContainsString($endpoint, $js);
        }
    }

    public function test_the_editor_renders_inside_the_full_width_admin_shell(): void
    {
        // Item 34 (§N14): the editor was squeezed into the ~430px sign-in shell (.shell-main, max-width 480px)
        // because body.console-on was only added after the data loaded and only when #topSearch existed.
        // The signed-in page must carry the console shell (sidebar + top bar) with the editor inside it,
        // the script must switch the shell on as soon as the editor opens, the stylesheet must keep the shell
        // full-width whenever the console markup is present, and the asset links must be versioned so the
        // fresh files reach the browser.
        $signedIn = $this->panelPage('/admin/homepage', $this->super)->assertOk()->getContent();
        $this->assertStringContainsString('<div class="console">', $signedIn, 'the admin console shell renders');
        $this->assertStringContainsString('id="topSearch"', $signedIn, 'the console top bar renders');
        $this->assertLessThan(strpos($signedIn, 'id="textFilter"'), strpos($signedIn, '<div class="console">'), 'the editor sits inside the console, not the narrow public container');
        $this->assertLessThan(strpos($signedIn, 'id="textFilter"'), strpos($signedIn, '<div class="pages">'), 'the editor sits inside the console pages area');
        foreach (['/panel-assets/console.css?v=', '/admin-assets/homepage.css?v=', '/admin-assets/homepage.js?v='] as $versioned) {
            $this->assertStringContainsString($versioned, $signedIn, 'a versioned link, so a cached older file cannot keep the squeezed shell');
        }
        // The anonymous shell keeps the narrow sign-in shell: no console, no editor.
        $this->app['auth']->forgetGuards();
        $anon = $this->get('/admin/homepage')->assertOk()->getContent();
        $this->assertStringNotContainsString('<div class="console">', $anon);
        $this->assertStringNotContainsString('id="topSearch"', $anon);

        $js = (string) file_get_contents(public_path('admin-assets/homepage.js'));
        $this->assertStringNotContainsString("if ($('topSearch')) document.body.classList.add('console-on')", $js, 'the shell no longer waits on the top-search element');
        $this->assertLessThan(strpos($js, 'await load()'), strpos($js, "document.body.classList.add('console-on')"), 'the full-width shell applies before the data loads, like /admin');
        $this->assertStringContainsString("document.body.classList.remove('console-on')", $js, 'sign-out still drops the console shell');

        $css = (string) file_get_contents(public_path('admin-assets/homepage.css'));
        $this->assertStringContainsString('.shell-main:has(.console) { max-width: none; margin: 0; padding: 0; }', $css, 'the shell is full-width whenever the console markup is present, even if the class is never added');
        $this->assertStringContainsString('body:has(.shell-main .console) .bar { display: none; }', $css, 'the public header hides with the console, like /admin');
    }

    public function test_settings_are_read_through_one_place_and_survive_a_cold_cache(): void
    {
        // The editor stores the Bengali copy; read it back in Bengali. (A plain setLocale would
        // be overwritten by the middleware on the next request, which reads the cookie.)
        $this->withUnencryptedCookie('tickabo_locale', 'bn')->withCredentials();
        $this->as($this->super)->putJson('/api/admin/homepage/texts', ['texts' => ['hero.title_1' => 'ক্যাশ পরীক্ষা']])->assertOk();
        $this->assertSame('ক্যাশ পরীক্ষা', HomepageContent::text('hero.title_1'));
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertSame('ক্যাশ পরীক্ষা', HomepageContent::text('hero.title_1'));
        $this->assertSame('', HomepageContent::text('no.such.key'));
        // A row for a text that no longer exists is ignored, not shown and not an error.
        HomepageSetting::query()->create(['key' => 'text:gone.text', 'value' => 'old']);
        HomepageContent::flush();
        $this->assertArrayNotHasKey('gone.text', HomepageContent::texts());
        $this->home();
    }
}
