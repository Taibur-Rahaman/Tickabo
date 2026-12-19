<?php

namespace Tests\Feature\Auth;

use App\Modules\Identity\Models\OrganizerApplication;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief L Lane A (HP-01/AC-01/OL-01): plain customer sign-up at /signup, separate from
 * the organizer application at /organizers. "Create account" must create a Customer
 * only — no organizer application, no organizer role — with a mandatory phone number.
 */
class CustomerSignupTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Dhaka-Concert-2026';

    public function test_signup_page_renders_the_customer_form_in_english_by_default(): void
    {
        $res = $this->get('/signup')->assertOk();

        $res->assertSee('Create your account.')
            ->assertSee('name="name"', false)
            ->assertSee('name="email"', false)
            ->assertSee('name="phone"', false)
            ->assertSee('name="password"', false)
            ->assertSee('id="showPasswordBtn"', false)
            ->assertSee('customer-signup.js', false)
            // Language toggle and the separate organizer door.
            ->assertSee('/locale/bn?next=/signup', false)
            ->assertSee('href="/organizers"', false)
            ->assertSee('href="/login"', false);
    }

    public function test_signup_page_renders_in_bangla_when_the_locale_is_bn(): void
    {
        $this->withUnencryptedCookie('tickabo_locale', 'bn')
            ->get('/signup')->assertOk()
            ->assertSee('আপনার অ্যাকাউন্ট খুলুন।')
            ->assertSee('মোবাইল নম্বর')
            ->assertSee('/locale/en?next=/signup', false);
    }

    public function test_customer_signup_creates_a_customer_not_an_organizer(): void
    {
        $res = $this->postJson('/api/auth/register', [
            'name' => 'Rafi Ahmed',
            'email' => 'Rafi@Example.COM',
            'phone' => '+8801712-345678',
            'password' => self::PASSWORD,
            'customer_signup' => true,
        ])->assertCreated();

        $user = User::query()->where('email', 'rafi@example.com')->firstOrFail();
        $this->assertSame('01712345678', $user->phone, 'phone is stored normalized');
        $roles = UserRoleAssignment::query()->where('user_id', $user->id)->with('role')->get();
        $this->assertSame([Role::CUSTOMER], $roles->map(fn ($a) => $a->role->key)->all());
        $this->assertSame(0, OrganizerApplication::query()->count(), 'customer sign-up files no organizer application');
        // Signed in straight away: a customer-portal token comes back for /account.
        $this->assertNotNull($res->json('token'));
        $res->assertJsonPath('portal', 'customer')
            ->assertJsonPath('data.phone', '01712345678');
    }

    public function test_customer_signup_requires_a_valid_phone(): void
    {
        $base = ['name' => 'Rafi Ahmed', 'email' => 'rafi@example.com', 'password' => self::PASSWORD, 'customer_signup' => true];

        $this->postJson('/api/auth/register', $base)
            ->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->postJson('/api/auth/register', $base + ['phone' => '12345'])
            ->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->assertSame(0, User::query()->count());
    }

    public function test_customer_signup_duplicate_email_is_rejected_plainly(): void
    {
        $payload = [
            'name' => 'Rafi Ahmed', 'email' => 'rafi@example.com', 'phone' => '01712345678',
            'password' => self::PASSWORD, 'customer_signup' => true,
        ];
        $this->postJson('/api/auth/register', $payload)->assertCreated();

        $dup = $this->postJson('/api/auth/register', array_merge($payload, ['email' => 'RAFI@example.com']))
            ->assertStatus(422);
        $this->assertSame('This email is already registered — sign in or reset your password.', $dup->json('message'));
        $this->assertSame(1, User::query()->where('email', 'rafi@example.com')->count());
        $this->assertSame(0, OrganizerApplication::query()->count());
    }

    public function test_create_account_links_point_to_signup_not_organizers(): void
    {
        // Homepage nav (desktop + mobile menu): both "Create account" buttons.
        $home = $this->get('/')->assertOk()->getContent();
        $this->assertSame(2, substr_count($home, 'href="/signup"'), 'homepage Create account links go to /signup');
        $this->assertStringNotContainsString('href="/organizers">Create account', $home);

        // Unified login: "New to Tickabo? Create an account".
        $this->get('/login')->assertOk()
            ->assertSee('href="/signup"', false)
            ->assertDontSee('href="/account">Create an account', false);

        // Account sign-in shell.
        $this->get('/account')->assertOk()
            ->assertSee('href="/signup">Create an account', false)
            ->assertDontSee('href="/organizers">Create an account', false);
    }

    public function test_organizer_apply_stays_at_organizers(): void
    {
        $this->get('/organizers')->assertOk();
        // The organizer flag still files the application (unchanged flow, OL-01).
        $this->postJson('/api/auth/register', [
            'name' => 'Org Person', 'email' => 'org@example.com',
            'password' => self::PASSWORD, 'organizer_signup' => true,
        ])->assertCreated();
        $this->assertSame(1, OrganizerApplication::query()->count());
    }
}
