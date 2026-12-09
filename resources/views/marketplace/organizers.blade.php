@extends('marketplace.layout')

{{-- Task 25 (OD-039): public organizer landing page + sign-up. Design notes: design-system/pages/organizers.md.
     Owner rules, test-enforced: no organizer pricing terms anywhere on this page or in its assets; the page describes
     what an organizer gets but links to no working page; sign-up creates a Customer, files a pending organizer
     application for the admin queue, and an admin approves the role.
     No inline script or style here: the page is served with script-src 'self'; style-src 'self'. --}}

@section('title', 'Tickabo: ইভেন্ট আয়োজকদের জন্য')
@section('description', 'ইভেন্ট আয়োজকদের জন্য Tickabo: নেট ছাড়াও গেটে স্ক্যান, এক কোডে গেট স্টাফ, ইমেইলে টিকিট আর PDF প্রবেশপত্র। সাইন আপ করুন; অ্যাডমিনের অনুমোদনের পর আয়োজকের কাজ শুরু।')
@section('skip-href', '#main')
@section('skip-label', 'মূল লেখায় যান')

@section('head')
    <link rel="stylesheet" href="/marketplace-assets/organizers.css?v={{ $assetVersion }}">
    <script src="/marketplace-assets/organizers.js?v={{ $assetVersion }}" defer></script>
@endsection

@section('nav')
    <a href="/">ইভেন্ট</a>
    <a href="#why">কেন Tickabo</a>
    <a href="#facilities">যা যা পাবেন</a>
    <a class="bar-host" href="#signup">সাইন আপ</a>
@endsection

{{-- Task 25: the home page's search form, ticket button and footer anchors point at home sections that do not exist here; suppress them so this page has exactly one form and only its own links. --}}
@section('nav-search')@endsection
@section('header-cta')@endsection
@section('footer-links')@endsection

@section('content')
{{-- HERO: the same stage as the home page. The bold moment here is the gate demo: one sample ticket, two gates. --}}
<section class="hero ohero" aria-labelledby="ohero-title">
    <canvas class="hero-stage" aria-hidden="true"></canvas>
    <div class="hero-inner ohero-inner">
        <div class="hero-copy">
            <h1 id="ohero-title">
                <span class="hero-line o-l0">এক টিকিট, এক প্রবেশ।</span>
                <span class="hero-line o-l1">যে গেটেই স্ক্যান হোক।</span>
            </h1>
            <p class="hero-lede o-l2">Tickabo-তে ইভেন্ট খুলুন, টিকিট বিক্রি করুন, আর গেটে স্টাফের ফোনেই স্ক্যান করুন। একই টিকিট আরেক গেটে দেখালে স্ক্যানার জানিয়ে দেয়, ওটা আগেই ব্যবহার হয়েছে।</p>
            <div class="hero-actions o-l3">
                <a class="btn btn--primary" href="#signup" data-magnetic>আয়োজক হিসেবে সাইন আপ করুন</a>
                <a class="btn btn--ghost" href="#why">কেন Tickabo</a>
            </div>
            <p class="ohero-note o-l3">সাইন আপের পর একজন অ্যাডমিন আয়োজকের ভূমিকা অনুমোদন করেন। তারপর কাজ শুরু।</p>
        </div>

        {{-- Without JavaScript this is a finished picture (gate 1 scanned first, gate 2 second). With it, the
             visitor scans the sample ticket at either gate, in any order. Nothing here talks to the server. --}}
        <div class="demo o-l4" data-demo role="group" aria-labelledby="demo-lead"
             data-lead-live="নমুনা টিকিটটা যেকোনো গেটে স্ক্যান করুন, তারপর অন্য গেটে আবার।"
             data-idle-label="স্ক্যানের অপেক্ষায়"
             data-admit-label="ঢুকতে দিন"
             data-admit-detail="প্রথম স্ক্যান। টিকিট ঠিক আছে।"
             data-refuse-label="ঢুকতে দেবেন না"
             data-refuse-detail="টিকিটটা আগেই ব্যবহার হয়েছে। প্রথম স্ক্যান: {gate}।">
            <p class="demo-lead" id="demo-lead" data-demo-lead>একই টিকিট প্রথমে গেট ১ আর পরে গেট ২ থেকে স্ক্যান হলে যা দেখায়:</p>

            <div class="demo-ticket is-used" data-demo-ticket>
                <div class="demo-ticket-main">
                    <span class="sample-tag">নমুনা টিকিট</span>
                    <span class="demo-ticket-name">আপনার ইভেন্ট</span>
                    <span class="demo-ticket-meta">সাধারণ প্রবেশ, একজন</span>
                </div>
                <div class="demo-ticket-stub" aria-hidden="true"><span class="demo-qr"></span></div>
                <span class="demo-stamp" aria-hidden="true">ব্যবহৃত</span>
            </div>

            <div class="demo-gates">
                <div class="demo-gate" data-demo-gate="গেট ১" data-result="admit">
                    <p class="demo-gate-name">গেট ১</p>
                    <div class="demo-phone">
                        <p class="demo-screen">
                            <strong data-demo-verdict>ঢুকতে দিন</strong>
                            <span data-demo-detail>প্রথম স্ক্যান। টিকিট ঠিক আছে।</span>
                        </p>
                    </div>
                    <button class="btn demo-scan" type="button" data-demo-scan hidden aria-label="গেট ১-এ স্ক্যান করুন">এখানে স্ক্যান করুন</button>
                </div>
                <div class="demo-gate" data-demo-gate="গেট ২" data-result="refuse">
                    <p class="demo-gate-name">গেট ২</p>
                    <div class="demo-phone">
                        <p class="demo-screen">
                            <strong data-demo-verdict>ঢুকতে দেবেন না</strong>
                            <span data-demo-detail>টিকিটটা আগেই ব্যবহার হয়েছে। প্রথম স্ক্যান: গেট ১।</span>
                        </p>
                    </div>
                    <button class="btn demo-scan" type="button" data-demo-scan hidden aria-label="গেট ২-এ স্ক্যান করুন">এখানে স্ক্যান করুন</button>
                </div>
            </div>

            <p class="demo-live" aria-live="polite" data-demo-live></p>
            <div class="demo-foot">
                <p class="demo-note">নমুনা, আসল স্ক্যান নয়। দুই গেটের ফোনই অনলাইনে থাকলে ঠিক এভাবে কাজ করে; নেট না থাকলে কী হয়, নিচে লেখা আছে।</p>
                <button class="demo-reset" type="button" data-demo-reset hidden>আবার শুরু করুন</button>
            </div>
        </div>
    </div>
</section>

<main id="main" class="omain" tabindex="-1">

{{-- WHY: what the gate reports on event day, and what Tickabo does then. Only things that are built. --}}
<section class="why" id="why" aria-labelledby="why-title">
    <div class="wrap">
        <header class="sec-head">
            <h2 id="why-title">কেন Tickabo</h2>
            <p>ইভেন্টের দিনে গেট থেকে যে খবরগুলো আসে, আর Tickabo তখন যা করে।</p>
        </header>

        <div class="why-list">
            <div class="why-row">
                <p class="why-said">“নেট চলে গেছে, স্ক্যান হচ্ছে না।”</p>
                <div class="why-does">
                    <h3>নেট ছাড়াও স্ক্যান চলে</h3>
                    <p>গেট খোলার আগে ফোনে নামানো তালিকা দিয়ে স্টাফের ফোন নেট ছাড়াই টিকিট যাচাই করে, আর নিজে একবার স্ক্যান করা টিকিট দ্বিতীয়বার নেয় না। নেট ফিরলে সব স্ক্যান সার্ভারে জমা পড়ে। একই টিকিট দুই ফোনে স্ক্যান হয়ে থাকলে যে স্ক্যান আগে জমা পড়েছে সেটাই গণ্য হয়; অন্যটা মুছে যায় না, আপনার তালিকায় আলাদা করে চিহ্নিত থাকে।</p>
                </div>
            </div>
            <div class="why-row">
                <p class="why-said">“এই টিকিট তো একটু আগেই ঢুকেছে!”</p>
                <div class="why-does">
                    <h3>প্রথম স্ক্যানটাই ঢোকে</h3>
                    <p>একই QR আবার দেখালে, যে গেটেই হোক, স্ক্যানার সঙ্গে সঙ্গে জানায় টিকিটটা আগেই ব্যবহার হয়েছে। পরের স্ক্যানগুলো বাতিল হয়, কিন্তু সময়, গেট আর স্টাফের নামসহ তালিকায় থেকে যায়।</p>
                </div>
            </div>
            <div class="why-row">
                <p class="why-said">“নতুন স্টাফ এসেছে, ওর ফোনে কী সেটআপ দেব?”</p>
                <div class="why-does">
                    <h3>এক কোডে গেট স্টাফ</h3>
                    <p>প্রতি গেটের জন্য একটা গেট কোড বানান। স্টাফ নিজের ফোনে স্ক্যানার খুলে সাইন ইন করে কোডটা একবার বসালেই সেই গেটে স্ক্যান শুরু করতে পারে। কোড বাতিল করলে স্ক্যান সঙ্গে সঙ্গে বন্ধ।</p>
                </div>
            </div>
            <div class="why-row">
                <p class="why-said">“ক্রেতা বলছেন টিকিট হাতে পাননি।”</p>
                <div class="why-does">
                    <h3>টিকিট যায় ইমেইলে, সঙ্গে PDF প্রবেশপত্র</h3>
                    <p>কেনা শেষ হতেই QR-সহ টিকিট ক্রেতার ইমেইলে যায়। সঙ্গে থাকে PDF প্রবেশপত্র, প্রতি টিকিটে এক পাতা; ছাপিয়ে আনা যায়, ফোনেও দেখানো যায়। ইমেইল না পৌঁছালেও টিকিট ক্রেতার অ্যাকাউন্টে থেকে যায়।</p>
                </div>
            </div>
            <div class="why-row">
                <p class="why-said">“সব ইভেন্টের টিকিট দেখতে একই রকম।”</p>
                <div class="why-does">
                    <h3>টিকিটে আপনার ইভেন্টের চেহারা</h3>
                    <p>প্রতিটি ইভেন্টের টিকিটের জন্য থিম বাছুন: তৈরি ছয়টা থিমের একটা, বা নিজের রং। চাইলে ব্যানার বা লোগোও বসান। থিম বদলালে শুধু চেহারা বদলায়; QR আর স্ক্যান আগের মতোই থাকে।</p>
                </div>
            </div>
        </div>
    </div>
</section>

{{-- FACILITIES: described in the order an event needs them. Descriptions only: no link or control for any of
     these appears before sign-up and admin approval. --}}
<section class="path" id="facilities" aria-labelledby="path-title">
    <div class="wrap">
        <header class="sec-head">
            <h2 id="path-title">আয়োজক হিসেবে যা যা পাবেন</h2>
            <p>ইভেন্টের আগে থেকে হিসাব মেটানো পর্যন্ত, যে ক্রমে কাজগুলো লাগে।</p>
        </header>

        <ol class="path-rail">
            <li class="path-stage">
                <h3>ইভেন্টের আগে</h3>
                <dl>
                    <div><dt>ইভেন্ট তৈরি</dt><dd>নাম, জায়গা আর সময় দিয়ে ইভেন্ট খুলুন। খসড়া হিসেবে গুছিয়ে নিন, তৈরি হলে প্রকাশ করুন।</dd></div>
                    <div><dt>টিকিটের ধরন আর সংখ্যা</dt><dd>যত ধরনের টিকিট দরকার, প্রতিটির দাম আর মোট সংখ্যা ঠিক করুন। কত বিক্রি হলো আর কত বাকি, সব সময় দেখা যায়। বিনা মূল্যের টিকিটও রাখা যায়।</dd></div>
                </dl>
            </li>
            <li class="path-stage">
                <h3>ইভেন্টের দিন</h3>
                <dl>
                    <div><dt>স্টাফের জন্য গেট কোড</dt><dd>প্রতি গেটে আলাদা কোড, যাতে কোন স্টাফ কোন গেটে স্ক্যান করছেন তা আপনার জানা থাকে।</dd></div>
                    <div><dt>স্ক্যানের ইতিহাস</dt><dd>কোন টিকিট কখন, কোন গেটে স্ক্যান হলো আর ফল কী, পুরো তালিকা। সঙ্গে ইভেন্টের হিসাব: কত টিকিট বিক্রি, কতজন ঢুকেছেন, কত টিকিট এখনো ব্যবহার হয়নি।</dd></div>
                </dl>
            </li>
            <li class="path-stage">
                <h3>হিসাব মেটানোর সময়</h3>
                <dl>
                    <div><dt>অনুরোধ করলে টাকা তোলা</dt><dd>পাওনা টাকা তুলতে অনুরোধ জানাবেন। Tickabo-র অ্যাডমিন টাকা পাঠান আর অনুরোধের অবস্থা হালনাগাদ করে দেন। কাজটা হাতে হয়, স্বয়ংক্রিয়ভাবে নয়।</dd></div>
                </dl>
            </li>
        </ol>

        <p class="path-note">এখানে শুধু বর্ণনা। ইভেন্ট খোলা, গেট কোড বা টাকা তোলার অনুরোধের পাতা সাইন আপ করে অ্যাডমিনের অনুমোদন পাওয়ার পরে খোলে।</p>
    </div>
</section>

{{-- SIGN-UP: name, email and password go to the existing registration API, which always creates a Customer and
     files a pending organizer application for the admin queue. There is no role field here and none is sent;
     the organizer role is granted by an admin afterwards. --}}
<section class="join" id="signup" aria-labelledby="join-title">
    <div class="wrap join-grid">
        <div class="join-copy">
            <h2 id="join-title">সাইন আপ করুন</h2>
            <p class="join-lede">আয়োজকের অ্যাকাউন্ট নিজে নিজে চালু হয় না। একজন অ্যাডমিন অনুমোদন করেন।</p>

            <h3>সাইন আপের পর যা হবে</h3>
            <ol class="join-steps">
                <li>আপনার আয়োজকের আবেদন জমা হবে — অ্যাডমিনের অনুমোদনের অপেক্ষায় থাকবে।</li>
                <li>একজন অ্যাডমিন অ্যাকাউন্টটা দেখে আয়োজকের ভূমিকা অনুমোদন করবেন।</li>
                <li>অনুমোদনের পর আয়োজকের কাজের পাতাগুলো খুলবে। তার আগে আয়োজকের কোনো সুবিধা চালু থাকে না।</li>
            </ol>
        </div>

        <div class="join-panel">
            <form class="org-form join-form" method="post" novalidate aria-labelledby="join-form-title" data-signup
                  data-endpoint="{{ $registerPath }}"
                  data-busy-label="অ্যাকাউন্ট তৈরি হচ্ছে…"
                  data-msg-name="নাম লিখুন, ২ থেকে ১০০ অক্ষরের মধ্যে।"
                  data-msg-email="ইমেইল ঠিকানাটা ঠিক নেই। আরেকবার দেখে লিখুন।"
                  data-msg-password="পাসওয়ার্ডে কমপক্ষে ১২ অক্ষর লাগবে, তার মধ্যে ইংরেজি বড় হাতের অক্ষর, ছোট হাতের অক্ষর আর অন্তত একটা সংখ্যা।"
                  data-msg-password-leaked="এই পাসওয়ার্ড ফাঁস হওয়া পাসওয়ার্ডের তালিকায় আছে। অন্য একটা পাসওয়ার্ড দিন।"
                  data-msg-fields="নিচে চিহ্নিত ঘরগুলো ঠিক করে আবার চেষ্টা করুন।"
                  data-msg-refused="সাইন আপ সম্পন্ন করা যায়নি। এই ইমেইলে আগে থেকে অ্যাকাউন্ট থাকলে নতুন করে সাইন আপের দরকার নেই — নিচে আবেদনের অবস্থা দেখার উপায় দেওয়া আছে।"
                  data-msg-throttled="অল্প সময়ে অনেকবার চেষ্টা হয়েছে। {n} সেকেন্ড পরে আবার চেষ্টা করুন।"
                  data-msg-network="সার্ভারে পৌঁছানো যায়নি। নেট সংযোগ দেখে আবার চেষ্টা করুন; আপনার লেখা তথ্য মুছে যায়নি।"
                  data-msg-server="সাইন আপ এই মুহূর্তে করা যাচ্ছে না। একটু পরে আবার চেষ্টা করুন।">
                <h3 id="join-form-title">অ্যাকাউন্ট খুলুন</h3>

                <p class="join-error" role="alert" tabindex="-1" data-signup-error hidden></p>

                <label for="su-name">আপনার নাম</label>
                <input id="su-name" name="name" autocomplete="name" maxlength="100" required aria-describedby="su-name-err">
                <p class="join-field-error" id="su-name-err" data-error-for="name" hidden></p>

                <label for="su-email">ইমেইল</label>
                <input id="su-email" name="email" type="email" inputmode="email" autocomplete="email" autocapitalize="none" spellcheck="false" maxlength="255" required aria-describedby="su-email-err">
                <p class="join-field-error" id="su-email-err" data-error-for="email" hidden></p>

                <label for="su-password">পাসওয়ার্ড</label>
                <input id="su-password" name="password" type="password" autocomplete="new-password" maxlength="128" required aria-describedby="su-password-hint su-password-err">
                <p class="join-hint" id="su-password-hint">কমপক্ষে ১২ অক্ষর। ইংরেজি বড় হাতের অক্ষর, ছোট হাতের অক্ষর আর অন্তত একটা সংখ্যা থাকতে হবে।</p>
                <p class="join-field-error" id="su-password-err" data-error-for="password" hidden></p>
                <label class="join-reveal" hidden data-signup-reveal><input type="checkbox"> পাসওয়ার্ড দেখান</label>

                <button class="btn btn--primary" type="submit">সাইন আপ করুন</button>
                <p class="org-note" data-needs-js>সাইন আপের জন্য ব্রাউজারে JavaScript চালু থাকতে হবে। পাতাটা পুরো খোলার পরে আবার চেষ্টা করুন।</p>
                <p class="org-note">সাইন আপ করলেই আপনার আয়োজকের আবেদন অ্যাডমিনের কাছে যাবে।</p>
            </form>

            {{-- Brief F point 10b: a duplicate-email sign-up used to dead-end at the refusal above.
                 The next step is shown instead: sign in with the existing account and check the
                 application status / attach ID proof on the application page (its sign-in also
                 carries the "Forgot your password?" link). Shown by organizers.js on a 422 refusal. --}}
            <div class="org-form join-existing" data-signup-existing tabindex="-1" hidden>
                <h3>এই ইমেইলে অ্যাকাউন্ট আছে?</h3>
                <p>এই ইমেইলে আগে থেকে অ্যাকাউন্ট থাকলে নতুন করে সাইন আপের দরকার নেই। ওই অ্যাকাউন্ট দিয়ে সাইন ইন করে আপনার আবেদনের অবস্থা দেখুন আর ID proof জমা দিন। পাসওয়ার্ড মনে না থাকলে আবেদনের পাতার সাইন-ইন থেকে পাসওয়ার্ড রিসেট করুন।</p>
                <p><a class="btn btn--primary" href="/organizer-application">আমার আবেদন দেখুন</a></p>
            </div>

            {{-- Shown by organizers.js only after POST /api/auth/register answers 201. --}}
            <div class="org-form join-done" data-signup-done tabindex="-1" hidden aria-labelledby="join-done-title">
                <h3 id="join-done-title">আবেদন জমা হয়েছে</h3>
                <p><strong class="join-done-email" data-signup-email></strong> ইমেইলে আপনার আয়োজকের আবেদন জমা হয়েছে।</p>
                <p class="join-status">অ্যাডমিনের অনুমোদনের অপেক্ষায়</p>
                <p>একজন অ্যাডমিন আয়োজকের ভূমিকা অনুমোদন করবেন। অনুমোদন না হওয়া পর্যন্ত আয়োজকের কোনো সুবিধা চালু থাকবে না।</p>
                <p>অনুমোদনের পর এই ইমেইল আর পাসওয়ার্ড দিয়েই সাইন ইন করবেন। আবার সাইন আপ করার দরকার নেই।</p>
                {{-- Owner rule (2026-11-30, updated 2026-12-09): after sign-up a new page opens and the next step
                     lives on that new page — never embedded mid-sign-up-page. Signup files an organizer
                     application, so the next page is the applicant's own application page (status + ID proof),
                     not the customer account page: this link opens it (sign in there with the new credentials). --}}
                <p>আপনার আবেদনের অবস্থা দেখতে আর ID proof জমা দিতে আবেদনের পাতায় যান — ওই পাতায় গিয়ে এই ইমেইল আর পাসওয়ার্ড দিয়ে সাইন ইন করবেন।</p>
                <p><a class="btn btn--primary" href="/organizer-application">আমার আবেদন দেখুন</a></p>
            </div>
        </div>
    </div>
</section>

</main>
@endsection
