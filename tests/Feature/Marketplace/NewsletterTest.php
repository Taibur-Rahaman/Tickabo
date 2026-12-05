<?php

namespace Tests\Feature\Marketplace;

use App\Modules\Marketplace\Models\NewsletterSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** OD-046: POST /api/newsletter/subscribe, the home page footer form. A real endpoint, never a mailto: link. */
class NewsletterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The endpoint answers in the request language; these tests assert the Bengali wording.
        // withCredentials: JSON helpers send no cookies unless it is on (browser fetch does).
        $this->withUnencryptedCookie('tickabo_locale', 'bn')->withCredentials();
    }

    public function test_a_valid_email_is_subscribed_once(): void
    {
        $this->postJson('/api/newsletter/subscribe', ['email' => 'Reader@Example.com'])
            ->assertCreated()
            ->assertJson(['status' => 'subscribed', 'message' => 'সাবস্ক্রাইব হয়েছে। ধন্যবাদ!']);

        $row = NewsletterSubscription::query()->sole();
        $this->assertSame('reader@example.com', $row->email, 'stored lower-case');
        $this->assertNotNull($row->subscribed_at);
    }

    public function test_a_duplicate_is_an_honest_already_subscribed_success(): void
    {
        $this->postJson('/api/newsletter/subscribe', ['email' => 'reader@example.com'])->assertCreated();

        foreach (['reader@example.com', 'READER@example.com', '  reader@example.com  '] as $again) {
            $this->postJson('/api/newsletter/subscribe', ['email' => $again])
                ->assertOk()
                ->assertJson(['status' => 'already_subscribed', 'message' => 'এই ইমেইল আগেই সাবস্ক্রাইব করা আছে।']);
        }
        $this->assertSame(1, NewsletterSubscription::query()->count());
    }

    public function test_an_invalid_or_missing_email_is_a_422_and_stores_nothing(): void
    {
        foreach ([['email' => 'not-an-email'], ['email' => ''], [], ['email' => ['a@b.co']], ['email' => str_repeat('a', 250).'@example.com']] as $body) {
            $this->postJson('/api/newsletter/subscribe', $body)->assertUnprocessable()->assertJsonValidationErrors('email');
        }
        $this->assertSame(0, NewsletterSubscription::query()->count());
    }

    public function test_a_plain_form_post_goes_back_to_the_home_page_with_the_outcome(): void
    {
        $this->post('/api/newsletter/subscribe', ['email' => 'form@example.com'])->assertRedirect(url('/').'?newsletter=subscribed#newsletter');
        $this->post('/api/newsletter/subscribe', ['email' => 'form@example.com'])->assertRedirect(url('/').'?newsletter=already#newsletter');
        $this->post('/api/newsletter/subscribe', ['email' => 'nope'])->assertRedirect(url('/').'?newsletter=invalid#newsletter');
        $this->assertSame(1, NewsletterSubscription::query()->count());
    }

    public function test_the_endpoint_is_public_rate_limited_and_sets_no_cookie(): void
    {
        config(['tickabo.rate_limits.newsletter_per_minute' => 2, 'cache.default' => 'array']);

        $first = $this->postJson('/api/newsletter/subscribe', ['email' => 'a@example.com'])->assertCreated();
        $this->assertEmpty($first->headers->getCookies());
        $this->postJson('/api/newsletter/subscribe', ['email' => 'b@example.com'])->assertCreated();
        $this->postJson('/api/newsletter/subscribe', ['email' => 'c@example.com'])->assertStatus(429);
        $this->assertSame(2, NewsletterSubscription::query()->count());

        $route = Route::getRoutes()->getByName('newsletter.subscribe');
        $this->assertContains('throttle:newsletter', $route->gatherMiddleware());
        $this->assertNotContains('auth:sanctum', $route->gatherMiddleware());
    }

    public function test_only_the_email_and_time_are_kept(): void
    {
        $this->postJson('/api/newsletter/subscribe', ['email' => 'only@example.com', 'name' => 'X', 'subscribed_at' => '2000-01-01', 'id' => 99])->assertCreated();
        $row = (array) DB::table('newsletter_subscriptions')->first();
        $this->assertSame(['id', 'email', 'subscribed_at', 'created_at', 'updated_at'], array_keys($row));
        $this->assertNotSame(99, (int) $row['id']);
        $this->assertStringStartsNotWith('2000-01-01', (string) $row['subscribed_at']);
    }
}
