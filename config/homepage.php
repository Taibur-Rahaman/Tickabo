<?php

/*
 * OD-046: the public home page (GET /) and its admin editor (/admin/homepage).
 *
 * Everything an admin can change on the home page without touching code is declared here:
 *   texts     one entry per text on the page, with the shipped copy as its default
 *   social    the footer's social links (empty = that icon is hidden)
 *   sections  the parts of the page that can be switched off
 *   featured  how many events the admin may feature, and the fallback when none is picked
 *   artwork   image slots: per event (header / footer strip / promo poster) and for the site
 *             (hero background, plus the default image for each of the three event slots)
 * Admin overrides live in the `homepage_settings` table (App\Modules\Marketplace\Services\HomepageContent);
 * an entry with no override shows its default from this file.
 *
 * Adding a text = adding an entry to 'texts' and using it in resources/views/marketplace/homepage.blade.php.
 */

$t = static fn (string $label, string $default, array $options = []): array => ['label' => $label, 'default' => $default] + $options;
$long = ['max' => 600, 'multiline' => true];
$optional = ['optional' => true];

return [

    /*
    | City filter of the hero search (?city=<key>). An event matches when its venue contains any of the
    | spellings. The label shown in the select is the text "city.<key>". "All of Bangladesh" is no filter.
    */
    'cities' => [
        'dhaka' => ['ঢাকা', 'Dhaka'],
        'chattogram' => ['চট্টগ্রাম', 'Chattogram', 'Chittagong'],
        'sylhet' => ['সিলেট', 'Sylhet'],
        'khulna' => ['খুলনা', 'Khulna'],
        'rajshahi' => ['রাজশাহী', 'Rajshahi'],
    ],

    /* Categories offered as hero quick tags and as filter pills above the event cards (keys of Event::CATEGORIES). */
    'quick_categories' => ['concert', 'meetup', 'workshop', 'conference', 'run'],

    /*
    | Artwork (App\Modules\Marketplace\Artwork\ArtworkStore). The file is checked from its own bytes
    | (PNG, JPEG or WebP), decoded and re-encoded with GD, and only that copy is kept under a random name.
    | Pixel limits are the ticket banner's (config/ticket_themes.php 'banner': min_px, max_px, max_pixels).
    | The slot sizes are the recommended sizes shown to the uploader; any valid image is accepted.
    */
    'artwork' => [
        'disk' => env('HOMEPAGE_ARTWORK_DISK', 'local'),
        'max_kb' => 2048,
        // Per event: the three slots an organizer (own events) or an admin (any event) fills.
        'slots' => [
            'header' => ['width' => 1400, 'height' => 560, 'store_max_width' => 1600],
            'footer' => ['width' => 1400, 'height' => 100, 'store_max_width' => 1600],
            'promo' => ['width' => 1600, 'height' => 1000, 'store_max_width' => 1600],
        ],
        // For the site: the hero band's background, and the image each event slot falls back to.
        'site_slots' => [
            'hero_background' => ['width' => 1920, 'height' => 720, 'store_max_width' => 1920],
            'header' => ['width' => 1400, 'height' => 560, 'store_max_width' => 1600],
            'footer' => ['width' => 1400, 'height' => 100, 'store_max_width' => 1600],
            'promo' => ['width' => 1600, 'height' => 1000, 'store_max_width' => 1600],
        ],
        // Built-in images, used when nothing has been uploaded for a slot.
        'defaults' => [
            'hero_background' => null, // no image: the hero keeps its lavender band
            'header' => 'marketplace-assets/artwork/default-header.svg',
            'footer' => 'marketplace-assets/artwork/default-footer.svg',
            'promo' => 'marketplace-assets/artwork/default-promo.svg',
        ],
    ],

    /* Footer social links. A link must be https and on one of the platform's own hosts. Empty = icon hidden. */
    'social' => [
        'facebook' => ['label' => 'Facebook', 'hosts' => ['facebook.com', 'fb.com', 'fb.me']],
        'youtube' => ['label' => 'YouTube', 'hosts' => ['youtube.com', 'youtu.be']],
        'instagram' => ['label' => 'Instagram', 'hosts' => ['instagram.com']],
        'linkedin' => ['label' => 'LinkedIn', 'hosts' => ['linkedin.com', 'lnkd.in']],
    ],

    /* Parts of the page an admin can switch off. All on by default. */
    'sections' => [
        'featured' => ['label' => 'Featured events slider', 'default' => true],
        'upcoming' => ['label' => 'Upcoming events (the card grid)', 'default' => true],
        'hero_art' => ['label' => 'Hero picture (the featured event\'s 1400×560 artwork beside the search)', 'default' => true],
    ],

    'featured' => [
        'max' => 8,       // most events an admin may pick for the slider
        'fallback' => 3,  // nothing picked (or nothing picked is still upcoming): the next N upcoming events
    ],

    /*
    | Words an admin text may not contain, so the page can never show commission or platform-charge wording
    | (the same patterns the public-page tests check). The editor refuses a text that matches any of them.
    */
    'forbidden_terms' => [
        '/commission/iu',
        '/\bfees?\b/iu',
        '/কমিশন/u',
        '/(?<![\x{0980}-\x{09FF}])ফি(?![\x{0980}-\x{09FF}])/u',
        '/সার্ভিস চার্জ|প্ল্যাটফর্ম চার্জ/u',
        '/(?:10|১০)\s?%/u',
    ],

    /* Group headings of the editor, in the order they appear on the page. Key = the part of a text key before the dot. */
    'groups' => [
        'meta' => 'Browser tab and search engines',
        'brand' => 'Logo',
        'nav' => 'Header and menu',
        'account' => 'Signed-in profile menu (header)',
        'hero' => 'Hero and search',
        'city' => 'City names (search filter)',
        'category' => 'Categories',
        'featured' => 'Featured events',
        'events' => 'Upcoming events',
        'card' => 'Event cards',
        'promo' => 'Promo card',
        'calendar' => 'Calendar',
        'upload' => 'Artwork upload section',
        'faq' => 'FAQ',
        'organizer' => 'Organizer panel',
        'footer' => 'Footer and newsletter',
        'mobile' => 'Phone bottom bar',
        'lang' => 'Language switch',
    ],

    /*
    | One entry per text. 'max' defaults to 160 characters; 'multiline' gives the editor a text area;
    | 'optional' texts may be saved empty, which hides that piece of the page.
    */
    'texts' => [
        // ---- Browser tab and search engines
        'meta.title' => $t('Page title (browser tab)', 'Tickabo — ইভেন্ট খুঁজুন। টিকিট কাটুন।'),
        'meta.description' => $t('Search engine description', 'কনসার্ট, শো, কনফারেন্স, রান, ওয়ার্কশপ ও আরও অনেক ইভেন্ট — এক জায়গায়। তারিখ, ভেন্যু, দাম আর টিকিট আছে কি না দেখে টিকিট কাটুন।', $long),

        // ---- Logo
        'brand.name' => $t('Logo name', 'Tickabo', ['max' => 40]),
        'brand.tagline' => $t('Logo tagline', 'Discover. Book. Experience.', ['max' => 80] + $optional),
        'brand.home_label' => $t('Logo link, read aloud by screen readers', 'Tickabo হোম', ['max' => 80]),

        // ---- Header and menu
        'nav.skip' => $t('Skip link (keyboard users)', 'ইভেন্টের তালিকায় যান'),
        'nav.events' => $t('Menu: events', 'ইভেন্ট', ['max' => 40]),
        'nav.calendar' => $t('Menu: calendar', 'ক্যালেন্ডার', ['max' => 40]),
        'nav.organizers' => $t('Menu: become an organizer', 'আয়োজক হোন', ['max' => 40]),
        'nav.faq' => $t('Menu: FAQ', 'প্রশ্ন (FAQ)', ['max' => 40]),
        'nav.login' => $t('Button: log in', 'লগইন', ['max' => 40]),
        'nav.signup' => $t('Button: create account', 'অ্যাকাউন্ট তৈরি', ['max' => 40]),
        'nav.search_label' => $t('Search icon, read aloud', 'খুঁজুন', ['max' => 60]),
        'nav.menu_label' => $t('Menu button, read aloud', 'মেনু', ['max' => 60]),
        'nav.main_label' => $t('Main menu, read aloud', 'প্রধান মেনু', ['max' => 60]),
        'nav.mobile_label' => $t('Phone menu, read aloud', 'মোবাইল মেনু', ['max' => 60]),

        // ---- Signed-in profile menu (Phase 5 / Brief C). Once a customer is signed in, the header shows their
        // profile menu instead of "log in" / "create account". Only that customer ever receives it
        // (resources/views/marketplace/account-menu.blade.php, mounted from GET /account/menu).
        'account.menu_label' => $t('Profile menu button, read aloud', 'প্রোফাইল মেনু', ['max' => 60]),
        'account.profile' => $t('Profile menu: profile', 'প্রোফাইল', ['max' => 40]),
        'account.tickets' => $t('Profile menu: my tickets', 'আমার টিকিট', ['max' => 40]),
        'account.upcoming' => $t('Profile menu: the word after the number of upcoming tickets, read aloud', 'আসন্ন', ['max' => 40]),
        'account.orders' => $t('Profile menu: order history', 'অর্ডার হিস্ট্রি', ['max' => 40]),
        'account.signout' => $t('Profile menu: sign out', 'সাইন আউট', ['max' => 40]),

        // ---- Hero and search
        'hero.eyebrow' => $t('Small line above the headline', 'Discover. Book. Experience.', ['max' => 80] + $optional),
        'hero.title_1' => $t('Headline, first line', 'ইভেন্ট খুঁজুন।', ['max' => 80]),
        'hero.title_2' => $t('Headline, second line (purple)', 'টিকিট কাটুন।', ['max' => 80] + $optional),
        'hero.lead' => $t('Text under the headline', 'কনসার্ট, শো, কনফারেন্স, রান, ওয়ার্কশপ ও আরও অনেক ইভেন্ট — এক জায়গায়। আপনার পছন্দের ইভেন্টের টিকিট এখন হাতের মুঠোয়।', $long + $optional),
        'hero.search_placeholder' => $t('Search box hint', 'ইভেন্টের নাম, শিল্পী বা ভেন্যু খুঁজুন…'),
        'hero.search_label' => $t('Search box, read aloud', 'ইভেন্ট খুঁজুন', ['max' => 80]),
        'hero.city_label' => $t('City list, read aloud', 'শহর বেছে নিন', ['max' => 80]),
        'hero.city_all' => $t('City list: no filter', 'সারা বাংলাদেশ', ['max' => 60]),
        'hero.search_button' => $t('Search button', 'খুঁজুন', ['max' => 40]),
        'hero.quick_label' => $t('Label before the quick tags', 'জনপ্রিয়:', ['max' => 40] + $optional),
        'hero.float_title' => $t('Floating card on the picture: title', 'QR টিকিট ও সহজ চেক-ইন', ['max' => 80] + $optional),
        'hero.float_text' => $t('Floating card on the picture: text', 'কিনলেই ই-টিকিট, গেটে স্ক্যান', ['max' => 120] + $optional),

        // ---- City names
        'city.dhaka' => $t('Dhaka', 'ঢাকা', ['max' => 40]),
        'city.chattogram' => $t('Chattogram', 'চট্টগ্রাম', ['max' => 40]),
        'city.sylhet' => $t('Sylhet', 'সিলেট', ['max' => 40]),
        'city.khulna' => $t('Khulna', 'খুলনা', ['max' => 40]),
        'city.rajshahi' => $t('Rajshahi', 'রাজশাহী', ['max' => 40]),

        // ---- Categories
        'category.all' => $t('All categories', 'সব ক্যাটাগরি', ['max' => 40]),
        'category.concert' => $t('Concert', 'কনসার্ট', ['max' => 40]),
        'category.show' => $t('Show', 'শো', ['max' => 40]),
        'category.meetup' => $t('Meetup', 'মিটআপ', ['max' => 40]),
        'category.workshop' => $t('Workshop', 'ওয়ার্কশপ', ['max' => 40]),
        'category.conference' => $t('Conference', 'কনফারেন্স', ['max' => 40]),
        'category.run' => $t('Run', 'রান', ['max' => 40]),
        'category.theatre' => $t('Theatre', 'থিয়েটার', ['max' => 40]),
        'category.other' => $t('Other', 'অন্যান্য', ['max' => 40]),
        'category.swipe_hint' => $t('Swipe cue under the row (phones)', 'সোয়াইপ করুন →', ['max' => 60]),
        'category.nav_label' => $t('Category row, read aloud', 'ক্যাটাগরি', ['max' => 60]),

        // ---- Featured events
        'featured.title' => $t('Section title', 'ফিচার্ড ইভেন্ট', ['max' => 80]),
        'featured.link' => $t('Link beside the title', 'সব ইভেন্ট →', ['max' => 60] + $optional),
        'featured.badge' => $t('Badge on a slide', 'Featured', ['max' => 30] + $optional),
        'featured.prev_label' => $t('Previous button, read aloud', 'আগের ফিচার্ড ইভেন্ট', ['max' => 80]),
        'featured.next_label' => $t('Next button, read aloud', 'পরের ফিচার্ড ইভেন্ট', ['max' => 80]),
        'featured.dot_label' => $t('Slide dot, read aloud (a number follows)', 'ফিচার্ড ইভেন্ট', ['max' => 80]),

        // ---- Upcoming events
        'events.title' => $t('Section title', 'আসন্ন ইভেন্টসমূহ', ['max' => 80]),
        'events.link' => $t('Link beside the title', 'ক্যালেন্ডারে দেখুন →', ['max' => 60] + $optional),
        'events.filter_all' => $t('Filter pill: all events', 'সব ইভেন্ট', ['max' => 40]),
        'events.filter_label' => $t('Filter pills, read aloud', 'ইভেন্ট ফিল্টার', ['max' => 60]),
        'events.summary_search' => $t('Filter summary: search', 'খোঁজ:', ['max' => 40]),
        'events.summary_city' => $t('Filter summary: city', 'শহর:', ['max' => 40]),
        'events.summary_category' => $t('Filter summary: category', 'ক্যাটাগরি:', ['max' => 40]),
        'events.summary_count' => $t('Filter summary: word after the number', 'ইভেন্ট', ['max' => 40]),
        'events.clear_filters' => $t('Filter summary: clear link', 'ফিল্টার মুছুন', ['max' => 60]),
        'events.empty_none' => $t('Empty state: nothing published yet', 'এখনো কোনো ইভেন্ট প্রকাশিত হয়নি।', ['max' => 240]),
        'events.empty_filtered' => $t('Empty state: nothing matches the filter', 'এই ফিল্টারে কোনো ইভেন্ট পাওয়া যায়নি। অন্য ক্যাটাগরি বেছে দেখুন।', ['max' => 240]),
        'events.full_list' => $t('Link to the full list page', 'পুরো তালিকা দেখুন', ['max' => 60]),
        'events.more_note' => $t('Note before the full list link (shown when there are more events than fit)', 'আরও ইভেন্ট আছে।', ['max' => 120] + $optional),

        // ---- Event cards
        'card.buy' => $t('Button: buy tickets', 'টিকিট কাটুন →', ['max' => 40]),
        'card.register' => $t('Button: free event', 'রেজিস্ট্রেশন করুন →', ['max' => 40]),
        'card.details' => $t('Button: not on sale now', 'বিস্তারিত দেখুন →', ['max' => 40]),
        'card.free' => $t('Price: free', 'ফ্রি', ['max' => 30]),
        'card.free_note' => $t('Price: note after "free"', '(রেজিস্ট্রেশন প্রয়োজন)', ['max' => 60] + $optional),
        'card.from' => $t('Price: word after the amount', 'থেকে', ['max' => 30] + $optional),
        'card.status_on_sale' => $t('Badge: on sale', 'টিকিট পাওয়া যাচ্ছে', ['max' => 60]),
        'card.status_sold_out' => $t('Badge: sold out', 'সোল্ড আউট', ['max' => 60]),
        'card.status_soon' => $t('Badge: sale opens later', 'শীঘ্রই আসছে', ['max' => 60]),
        'card.status_closed' => $t('Badge: sale closed', 'বিক্রি বন্ধ', ['max' => 60]),
        'card.status_no_tickets' => $t('Badge: no tickets released yet', 'টিকিট এখনো ছাড়া হয়নি', ['max' => 60]),
        'card.opens_prefix' => $t('Words before the sale opening date', 'বিক্রি শুরু', ['max' => 40]),

        // ---- Promo card
        'promo.title_1' => $t('Title, first line', 'নতুন ইভেন্ট', ['max' => 60]),
        'promo.title_2' => $t('Title, second line', 'মিস করবেন না!', ['max' => 60] + $optional),
        'promo.text' => $t('Text', 'নতুন ইভেন্টের খবর পেতে ইমেইল দিয়ে সাবস্ক্রাইব করুন।', ['max' => 240] + $optional),
        'promo.button' => $t('Button (goes to the newsletter form)', 'আপডেট পেতে সাবস্ক্রাইব করুন', ['max' => 60]),

        // ---- Calendar
        'calendar.title' => $t('Section title', 'ইভেন্ট ক্যালেন্ডার', ['max' => 80]),
        'calendar.link' => $t('Link beside the title', 'সব ইভেন্ট দেখুন →', ['max' => 60] + $optional),
        'calendar.prev_label' => $t('Previous month, read aloud', 'আগের মাস', ['max' => 60]),
        'calendar.next_label' => $t('Next month, read aloud', 'পরের মাস', ['max' => 60]),
        'calendar.count_word' => $t('Word after the number of events on a day', 'ইভেন্ট', ['max' => 40]),
        'calendar.empty' => $t('A date with no events', 'এই তারিখে কোনো ইভেন্ট নেই।', ['max' => 160]),
        'calendar.book' => $t('Button on a day\'s event', 'বুক করুন', ['max' => 40]),
        'calendar.ics' => $t('Link: calendar file', 'ক্যালেন্ডারে যোগ করুন (.ics)', ['max' => 80]),
        'calendar.google' => $t('Link: Google Calendar', 'Google Calendar', ['max' => 60]),

        // ---- Artwork upload section
        'upload.title' => $t('Section title', 'ইভেন্টের ছবি ও আর্টওয়ার্ক আপলোড', ['max' => 100]),
        'upload.who_title' => $t('Role question', 'কে আপলোড করছেন?', ['max' => 80]),
        'upload.who_text' => $t('Text under the role question', 'ইভেন্টের ছবি আয়োজক নিজে এবং অ্যাডমিন — দুজনেই আপলোড করতে পারবেন।', ['max' => 240]),
        'upload.role_label' => $t('Role switch, read aloud', 'ভূমিকা বেছে নিন', ['max' => 60]),
        'upload.role_organizer' => $t('Role: organizer', 'আয়োজক', ['max' => 40]),
        'upload.role_admin' => $t('Role: admin', 'অ্যাডমিন', ['max' => 40]),
        'upload.note_organizer' => $t('Note for an organizer', 'আয়োজক হিসেবে: আপনি আপনার নিজের ইভেন্টের হেডার আর্টওয়ার্ক, ফুটার স্ট্রিপ ও প্রোমো পোস্টার আপলোড করতে পারবেন।', $long),
        'upload.note_admin' => $t('Note for an admin', 'অ্যাডমিন হিসেবে: আপনি যেকোনো ইভেন্টের হেডার আর্টওয়ার্ক, ফুটার স্ট্রিপ ও প্রোমো পোস্টার আপলোড বা বদলাতে পারবেন।', $long),
        'upload.signin_text' => $t('Signed-out prompt', 'আর্টওয়ার্ক আপলোড করতে আয়োজক বা অ্যাডমিন অ্যাকাউন্টে সাইন ইন করুন।', ['max' => 240]),
        'upload.signin_link' => $t('Signed-out prompt: link to the account page', 'অ্যাকাউন্ট পাতায় যান →', ['max' => 60]),
        'upload.noscript' => $t('Shown when JavaScript is off', 'আপলোড করতে ব্রাউজারে JavaScript চালু করুন।', ['max' => 160]),
        'upload.email' => $t('Sign-in: email label', 'ইমেইল', ['max' => 40]),
        'upload.password' => $t('Sign-in: password label', 'পাসওয়ার্ড', ['max' => 40]),
        'upload.signin_button' => $t('Sign-in button', 'সাইন ইন', ['max' => 40]),
        'upload.signout' => $t('Sign-out link', 'সাইন আউট', ['max' => 40]),
        'upload.pick_event' => $t('Organizer: event list label', 'আপনার ইভেন্ট বেছে নিন', ['max' => 80]),
        'upload.pick_placeholder' => $t('Organizer: event list, nothing chosen', '— ইভেন্ট বেছে নিন —', ['max' => 80]),
        'upload.code_label' => $t('Admin: event code label', 'ইভেন্ট কোড (EV-XXXXXX)', ['max' => 80]),
        'upload.code_button' => $t('Admin: find button', 'খুঁজুন', ['max' => 40]),
        'upload.slot_header' => $t('Slot name: header artwork', 'হেডার আর্টওয়ার্ক', ['max' => 60]),
        'upload.slot_footer' => $t('Slot name: footer strip', 'ফুটার স্ট্রিপ', ['max' => 60]),
        'upload.slot_promo' => $t('Slot name: promo poster', 'প্রোমো পোস্টার', ['max' => 60]),
        'upload.recommended' => $t('Words before the recommended size', 'সুপারিশকৃত সাইজ:', ['max' => 60]),
        'upload.formats' => $t('Accepted formats and size limit', 'JPG / PNG / WebP · সর্বোচ্চ ২ MB', ['max' => 80]),
        'upload.preview_alt' => $t('Preview image, read aloud (after the slot name)', 'প্রিভিউ', ['max' => 40]),
        'upload.choose' => $t('Button: choose a picture', 'ছবি বেছে নিন', ['max' => 40]),
        'upload.remove' => $t('Button: remove the picture', 'সরিয়ে দিন', ['max' => 40]),
        'upload.foot' => $t('Note at the bottom of the section', 'প্রতিটা স্লটে সুপারিশকৃত সাইজ লেখা আছে — হেডার আর্টওয়ার্ক 1400×560, ফুটার স্ট্রিপ 1400×100, প্রোমো পোস্টার 1600×1000। অন্য সাইজের ছবি দিলেও চলবে, তবে ঠিক সাইজের ছবিতে ডিজাইন সবচেয়ে সুন্দর দেখায়। হোমপেজের ছবিগুলো আসে প্রথম ফিচার্ড ইভেন্টের আর্টওয়ার্ক থেকে; ইভেন্ট প্রকাশিত না হলে ছবি হোমপেজে দেখা যায় না।', ['max' => 900, 'multiline' => true] + $optional),
        'upload.msg_signing_in' => $t('Message: signing in', 'সাইন ইন হচ্ছে…', ['max' => 120]),
        'upload.msg_too_many' => $t('Message: too many attempts', 'অনেকবার চেষ্টা হয়েছে। একটু পরে আবার চেষ্টা করুন।', ['max' => 160]),
        'upload.msg_bad_login' => $t('Message: wrong email or password', 'ইমেইল বা পাসওয়ার্ড ঠিক নেই।', ['max' => 160]),
        'upload.msg_offline' => $t('Message: no connection', 'ইন্টারনেট সংযোগ পাওয়া যায়নি।', ['max' => 160]),
        'upload.msg_signed_in' => $t('Message: signed in as (a name follows)', 'সাইন ইন:', ['max' => 60]),
        'upload.msg_loading_events' => $t('Message: loading the organizer\'s events', 'আপনার ইভেন্টগুলো আনা হচ্ছে…', ['max' => 120]),
        'upload.msg_no_events' => $t('Message: the account has no events', 'এই অ্যাকাউন্টে কোনো আয়োজকের ইভেন্ট নেই।', ['max' => 160]),
        'upload.msg_draft' => $t('Event list: draft marker', '(খসড়া)', ['max' => 40]),
        'upload.msg_cancelled' => $t('Event list: cancelled marker', '(বাতিল)', ['max' => 40]),
        'upload.msg_loading' => $t('Message: loading', 'লোড হচ্ছে…', ['max' => 80]),
        'upload.msg_forbidden' => $t('Message: not allowed for this event', 'এই ইভেন্টে আপনার অনুমতি নেই।', ['max' => 160]),
        'upload.msg_not_found' => $t('Message: event not found', 'ইভেন্টটি পাওয়া যায়নি।', ['max' => 160]),
        'upload.msg_searching' => $t('Message: searching', 'খোঁজা হচ্ছে…', ['max' => 80]),
        'upload.msg_admin_forbidden' => $t('Message: the account is not an admin', 'এই অ্যাকাউন্টে অ্যাডমিন অনুমতি নেই।', ['max' => 160]),
        'upload.msg_code_not_found' => $t('Message: no event with that code', 'এই কোডে কোনো ইভেন্ট পাওয়া যায়নি।', ['max' => 160]),
        'upload.msg_search_failed' => $t('Message: search failed', 'এখন খোঁজা গেল না।', ['max' => 160]),
        'upload.msg_unpublished' => $t('Message: the event is not published yet', 'ইভেন্টটি এখনো প্রকাশিত হয়নি; প্রকাশের পর ছবি হোমপেজে দেখা যাবে।', ['max' => 240]),
        'upload.msg_current_upload' => $t('Slot status: an uploaded picture', 'বর্তমান: আপলোড করা ছবি', ['max' => 120]),
        'upload.msg_current_hidden' => $t('Slot status: uploaded, event not published', 'আপলোড করা আছে — ইভেন্ট প্রকাশিত হলে দেখা যাবে', ['max' => 160]),
        'upload.msg_current_default' => $t('Slot status: the default picture', 'বর্তমান: ডিফল্ট ছবি', ['max' => 120]),
        'upload.msg_size_ok' => $t('Size check: exact size (green)', '✓ সাইজ একদম ঠিক আছে', ['max' => 120]),
        'upload.msg_size_is' => $t('Size check: words before the picture\'s size (amber)', 'ছবির সাইজ', ['max' => 60]),
        'upload.msg_size_recommended' => $t('Size check: words before the recommended size', 'সুপারিশকৃত সাইজ', ['max' => 60]),
        'upload.msg_size_any' => $t('Size check: other sizes work too', 'অন্য সাইজও চলবে।', ['max' => 120]),
        'upload.msg_uploading' => $t('Message: uploading', 'আপলোড হচ্ছে…', ['max' => 80]),
        'upload.msg_uploaded' => $t('Message: uploaded', 'আপলোড হয়েছে।', ['max' => 80]),
        'upload.msg_upload_failed' => $t('Message: upload failed', 'আপলোড করা গেল না।', ['max' => 160]),
        'upload.msg_not_image' => $t('Message: the file is not a picture', 'এই ফাইলটি ছবি হিসেবে পড়া গেল না। PNG, JPEG বা WebP দিন।', ['max' => 200]),
        'upload.msg_remove_failed' => $t('Message: remove failed', 'সরানো গেল না।', ['max' => 160]),

        // ---- FAQ (eight slots; a slot shows when it has both a question and an answer)
        'faq.title' => $t('Section title', 'সাধারণ প্রশ্ন (FAQ)', ['max' => 80]),
        'faq.q1' => $t('Question 1', 'Tickabo কী?', ['max' => 200] + $optional),
        'faq.a1' => $t('Answer 1', 'Tickabo হলো বাংলাদেশের ইভেন্ট টিকিটিং প্ল্যাটফর্ম — কনসার্ট, শো, কনফারেন্স, রান, ওয়ার্কশপসহ সব ধরনের ইভেন্টের টিকিট এখানে খুঁজে পাবেন, কিনতে পারবেন, আবার নিজে ইভেন্ট আয়োজন করে টিকিটও বিক্রি করতে পারবেন।', ['max' => 1200, 'multiline' => true] + $optional),
        'faq.q2' => $t('Question 2', 'টিকিটের পেমেন্ট কীভাবে করা হয়?', ['max' => 200] + $optional),
        'faq.a2' => $t('Answer 2', 'বিকাশ, নগদসহ জনপ্রিয় পেমেন্ট মাধ্যম ও কার্ডে পেমেন্ট করা যায়। পেমেন্ট সম্পন্ন হলেই QR কোডসহ ই-টিকিট আপনার অ্যাকাউন্টে ও ইমেইলে পৌঁছে যাবে।', ['max' => 1200, 'multiline' => true] + $optional),
        'faq.q3' => $t('Question 3', 'কীভাবে টিকিট কিনব?', ['max' => 200] + $optional),
        'faq.a3' => $t('Answer 3', 'পছন্দের ইভেন্ট বেছে নিন, "টিকিট কাটুন" বাটনে চাপ দিন, আসন ও টিকিটের সংখ্যা বেছে পেমেন্ট সম্পন্ন করুন — ব্যাস! ইভেন্টের দিন গেটে QR কোড স্ক্যান করলেই প্রবেশ।', ['max' => 1200, 'multiline' => true] + $optional),
        'faq.q4' => $t('Question 4', 'ইভেন্ট আয়োজন করতে কী করতে হবে?', ['max' => 200] + $optional),
        'faq.a4' => $t('Answer 4', 'আয়োজক অ্যাকাউন্ট খুলে ইভেন্ট তৈরি করুন, টিকিটের ধরন ও দাম ঠিক করুন, আর হেডার আর্টওয়ার্ক (1400×560), ফুটার স্ট্রিপ (1400×100) ও প্রোমো পোস্টার (1600×1000) আপলোড করুন। অ্যাডমিনও যেকোনো ইভেন্টের ছবি আপলোড বা বদলাতে পারেন।', ['max' => 1200, 'multiline' => true] + $optional),
        'faq.q5' => $t('Question 5', '', ['max' => 200] + $optional),
        'faq.a5' => $t('Answer 5', '', ['max' => 1200, 'multiline' => true] + $optional),
        'faq.q6' => $t('Question 6', '', ['max' => 200] + $optional),
        'faq.a6' => $t('Answer 6', '', ['max' => 1200, 'multiline' => true] + $optional),
        'faq.q7' => $t('Question 7', '', ['max' => 200] + $optional),
        'faq.a7' => $t('Answer 7', '', ['max' => 1200, 'multiline' => true] + $optional),
        'faq.q8' => $t('Question 8', '', ['max' => 200] + $optional),
        'faq.a8' => $t('Answer 8', '', ['max' => 1200, 'multiline' => true] + $optional),

        // ---- Organizer panel
        'organizer.title' => $t('Title', 'আপনি কি ইভেন্ট আয়োজন করেন?', ['max' => 120]),
        'organizer.text' => $t('Text', 'Tickabo-তে আপনার ইভেন্ট প্রকাশ করুন, টিকিট বিক্রি করুন এবং হাজারো মানুষের কাছে পৌঁছে যান।', $long + $optional),
        'organizer.benefit_1' => $t('Benefit 1', 'সহজ ইভেন্ট তৈরি ও ব্যবস্থাপনা', ['max' => 120] + $optional),
        'organizer.benefit_2' => $t('Benefit 2', 'নিজস্ব টিকিট ডিজাইন ও QR চেক-ইন', ['max' => 120] + $optional),
        'organizer.benefit_3' => $t('Benefit 3', 'রিয়েল-টাইম বিক্রির রিপোর্ট', ['max' => 120] + $optional),
        'organizer.benefit_4' => $t('Benefit 4', 'ছবি আপলোড — আয়োজক নিজে অথবা অ্যাডমিন', ['max' => 120] + $optional),
        'organizer.benefit_5' => $t('Benefit 5', '', ['max' => 120] + $optional),
        'organizer.benefit_6' => $t('Benefit 6', '', ['max' => 120] + $optional),
        'organizer.card_title' => $t('Card title', 'আয়োজক হিসেবে যোগ দিন', ['max' => 80]),
        'organizer.card_text' => $t('Card text (above the size chips)', 'ইভেন্টের ছবির জন্য এই সাইজগুলো ব্যবহার করুন — প্রতিটা আপলোডের জায়গায় সাইজ লেখা থাকে:', ['max' => 300] + $optional),
        'organizer.cta' => $t('Button: join as an organizer', 'আয়োজক হিসেবে যোগ দিন →', ['max' => 60]),
        'organizer.cta_upload' => $t('Button: go to the upload section', 'আর্টওয়ার্ক আপলোড করুন →', ['max' => 60] + $optional),

        // ---- Footer and newsletter
        'footer.tagline' => $t('Line under the logo', 'বাংলাদেশের সব সেরা ইভেন্টের টিকিট, এক ঠিকানায়।', ['max' => 200] + $optional),
        'footer.social_label' => $t('Social links, read aloud', 'সোশ্যাল মিডিয়া', ['max' => 60]),
        'footer.links_title' => $t('Column title: quick links', 'দ্রুত লিংক', ['max' => 60]),
        'footer.help_title' => $t('Column title: help', 'সাহায্য', ['max' => 60]),
        'footer.help_faq' => $t('Help link: FAQ', 'সাধারণ প্রশ্ন (FAQ)', ['max' => 60] + $optional),
        'footer.help_contact' => $t('Help link: contact', 'যোগাযোগ', ['max' => 60] + $optional),
        'footer.help_support' => $t('Help link: support', 'সাপোর্ট', ['max' => 60] + $optional),
        'footer.news_title' => $t('Newsletter: title', 'নতুন ইভেন্টের আপডেট পান', ['max' => 80]),
        'footer.news_placeholder' => $t('Newsletter: email box hint', 'আপনার ইমেইল ঠিকানা', ['max' => 80]),
        'footer.news_label' => $t('Newsletter: email box, read aloud', 'ইমেইল ঠিকানা', ['max' => 60]),
        'footer.news_button_label' => $t('Newsletter: button, read aloud', 'সাবস্ক্রাইব', ['max' => 60]),
        'footer.news_ok' => $t('Newsletter: subscribed', 'সাবস্ক্রাইব হয়েছে। ধন্যবাদ!', ['max' => 160]),
        'footer.news_already' => $t('Newsletter: already subscribed', 'এই ইমেইল আগেই সাবস্ক্রাইব করা আছে।', ['max' => 160]),
        'footer.news_invalid' => $t('Newsletter: not a valid email', 'সঠিক ইমেইল ঠিকানা লিখুন।', ['max' => 160]),
        'footer.news_empty' => $t('Newsletter: nothing typed', 'আগে আপনার ইমেইল ঠিকানা লিখুন।', ['max' => 160]),
        'footer.news_busy' => $t('Newsletter: too many attempts', 'অনেকবার চেষ্টা হয়েছে। একটু পরে আবার চেষ্টা করুন।', ['max' => 160]),
        'footer.news_failed' => $t('Newsletter: could not subscribe', 'এখন সাবস্ক্রাইব করা গেল না। একটু পরে আবার চেষ্টা করুন।', ['max' => 160]),
        'footer.news_offline' => $t('Newsletter: no connection', 'ইন্টারনেট সংযোগ পাওয়া যায়নি। আবার চেষ্টা করুন।', ['max' => 160]),
        'footer.copyright' => $t('Copyright line (after "© year")', 'Tickabo. সর্বস্বত্ব সংরক্ষিত।', ['max' => 160]),

        // ---- Phone bottom bar
        'mobile.nav_label' => $t('Bottom bar, read aloud', 'মোবাইল নেভিগেশন', ['max' => 60]),
        'mobile.home' => $t('Home', 'হোম', ['max' => 30]),
        'mobile.events' => $t('Events', 'ইভেন্ট', ['max' => 30]),
        'mobile.search_label' => $t('Search button, read aloud', 'খুঁজুন', ['max' => 60]),
        'mobile.calendar' => $t('Calendar', 'ক্যালেন্ডার', ['max' => 30]),
        'mobile.account' => $t('Account', 'অ্যাকাউন্ট', ['max' => 30]),

        // ---- Language switch (Phase 4). Language names are shown in their own script, so a
        // reader can find their language: 'English' in both locales, 'বাংলা' in both locales.
        'lang.to_english' => $t('Switch label: show the page in English', 'English', ['max' => 30]),
        'lang.to_bengali' => $t('Switch label: show the page in Bengali', 'বাংলা', ['max' => 30]),
    ],
];
