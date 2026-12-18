@extends('marketplace.layout')

{{-- Task 25 (OD-039): public organizer landing page + sign-up. Design notes: design-system/pages/organizers.md.
     Owner rules, test-enforced: no organizer pricing terms anywhere on this page or in its assets; the page describes
     what an organizer gets but links to no working page; sign-up creates a Customer, files a pending organizer
     application for the admin queue, and an admin approves the role.
     No inline script or style here: the page is served with script-src 'self'; style-src 'self'. --}}

@section('title', __('public.org_title'))
@section('description', __('public.org_description'))
@section('skip-href', '#main')
@section('skip-label', __('public.org_skip'))

@section('head')
    <link rel="stylesheet" href="/marketplace-assets/organizers.css?v={{ $assetVersion }}">
    <script src="/marketplace-assets/organizers.js?v={{ $assetVersion }}" defer></script>
@endsection

@section('nav')
    <a href="/">{{ __('public.org_nav_events') }}</a>
    <a href="#why">{{ __('public.org_nav_why') }}</a>
    <a href="#facilities">{{ __('public.org_nav_facilities') }}</a>
    <a class="bar-host" href="#signup">{{ __('public.org_nav_signup') }}</a>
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
                <span class="hero-line o-l0">{{ __('public.org_h1_1') }}</span>
                <span class="hero-line o-l1">{{ __('public.org_h1_2') }}</span>
            </h1>
            <p class="hero-lede o-l2">{{ __('public.org_lede') }}</p>
            <div class="hero-actions o-l3">
                <a class="btn btn--primary" href="#signup" data-magnetic>{{ __('public.org_cta_signup') }}</a>
                <a class="btn btn--ghost" href="#why">{{ __('public.org_nav_why') }}</a>
            </div>
            <p class="ohero-note o-l3">{{ __('public.org_note_approval') }}</p>
        </div>

        {{-- Without JavaScript this is a finished picture (gate 1 scanned first, gate 2 second). With it, the
             visitor scans the sample ticket at either gate, in any order. Nothing here talks to the server. --}}
        <div class="demo o-l4" data-demo role="group" aria-labelledby="demo-lead"
             data-lead-live="{{ __('public.org_demo_lead_live') }}"
             data-idle-label="{{ __('public.org_demo_idle') }}"
             data-admit-label="{{ __('public.org_demo_admit') }}"
             data-admit-detail="{{ __('public.org_demo_admit_detail') }}"
             data-refuse-label="{{ __('public.org_demo_refuse') }}"
             data-refuse-detail="{{ __('public.org_demo_refuse_detail') }}">
            <p class="demo-lead" id="demo-lead" data-demo-lead>{{ __('public.org_demo_lead') }}</p>

            <div class="demo-ticket is-used" data-demo-ticket>
                <div class="demo-ticket-main">
                    <span class="sample-tag">{{ __('public.org_demo_sample') }}</span>
                    <span class="demo-ticket-name">{{ __('public.org_demo_event') }}</span>
                    <span class="demo-ticket-meta">{{ __('public.org_demo_meta') }}</span>
                </div>
                <div class="demo-ticket-stub" aria-hidden="true"><span class="demo-qr"></span></div>
                <span class="demo-stamp" aria-hidden="true">{{ __('public.org_demo_used') }}</span>
            </div>

            <div class="demo-gates">
                <div class="demo-gate" data-demo-gate="{{ __('public.org_gate_1') }}" data-result="admit">
                    <p class="demo-gate-name">{{ __('public.org_gate_1') }}</p>
                    <div class="demo-phone">
                        <p class="demo-screen">
                            <strong data-demo-verdict>{{ __('public.org_demo_admit') }}</strong>
                            <span data-demo-detail>{{ __('public.org_demo_admit_detail') }}</span>
                        </p>
                    </div>
                    <button class="btn demo-scan" type="button" data-demo-scan hidden aria-label="{{ __('public.org_demo_scan_gate_1') }}">{{ __('public.org_demo_scan_here') }}</button>
                </div>
                <div class="demo-gate" data-demo-gate="{{ __('public.org_gate_2') }}" data-result="refuse">
                    <p class="demo-gate-name">{{ __('public.org_gate_2') }}</p>
                    <div class="demo-phone">
                        <p class="demo-screen">
                            <strong data-demo-verdict>{{ __('public.org_demo_refuse') }}</strong>
                            <span data-demo-detail>{{ str_replace('{gate}', __('public.org_gate_1'), __('public.org_demo_refuse_detail')) }}</span>
                        </p>
                    </div>
                    <button class="btn demo-scan" type="button" data-demo-scan hidden aria-label="{{ __('public.org_demo_scan_gate_2') }}">{{ __('public.org_demo_scan_here') }}</button>
                </div>
            </div>

            <p class="demo-live" aria-live="polite" data-demo-live></p>
            <div class="demo-foot">
                <p class="demo-note">{{ __('public.org_demo_note') }}</p>
                <button class="demo-reset" type="button" data-demo-reset hidden>{{ __('public.org_demo_reset') }}</button>
            </div>
        </div>
    </div>
</section>

<main id="main" class="omain" tabindex="-1">

{{-- WHY: what the gate reports on event day, and what Tickabo does then. Only things that are built. --}}
<section class="why" id="why" aria-labelledby="why-title">
    <div class="wrap">
        <header class="sec-head">
            <h2 id="why-title">{{ __('public.org_why_title') }}</h2>
            <p>{{ __('public.org_why_lede') }}</p>
        </header>

        <div class="why-list">
            <div class="why-row">
                <p class="why-said">{{ __('public.org_why1_said') }}</p>
                <div class="why-does">
                    <h3>{{ __('public.org_why1_title') }}</h3>
                    <p>{{ __('public.org_why1_text') }}</p>
                </div>
            </div>
            <div class="why-row">
                <p class="why-said">{{ __('public.org_why2_said') }}</p>
                <div class="why-does">
                    <h3>{{ __('public.org_why2_title') }}</h3>
                    <p>{{ __('public.org_why2_text') }}</p>
                </div>
            </div>
            <div class="why-row">
                <p class="why-said">{{ __('public.org_why3_said') }}</p>
                <div class="why-does">
                    <h3>{{ __('public.org_why3_title') }}</h3>
                    <p>{{ __('public.org_why3_text') }}</p>
                </div>
            </div>
            <div class="why-row">
                <p class="why-said">{{ __('public.org_why4_said') }}</p>
                <div class="why-does">
                    <h3>{{ __('public.org_why4_title') }}</h3>
                    <p>{{ __('public.org_why4_text') }}</p>
                </div>
            </div>
            <div class="why-row">
                <p class="why-said">{{ __('public.org_why5_said') }}</p>
                <div class="why-does">
                    <h3>{{ __('public.org_why5_title') }}</h3>
                    <p>{{ __('public.org_why5_text') }}</p>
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
            <h2 id="path-title">{{ __('public.org_path_title') }}</h2>
            <p>{{ __('public.org_path_lede') }}</p>
        </header>

        <ol class="path-rail">
            <li class="path-stage">
                <h3>{{ __('public.org_stage_before') }}</h3>
                <dl>
                    <div><dt>{{ __('public.org_stage_before_1_t') }}</dt><dd>{{ __('public.org_stage_before_1') }}</dd></div>
                    <div><dt>{{ __('public.org_stage_before_2_t') }}</dt><dd>{{ __('public.org_stage_before_2') }}</dd></div>
                </dl>
            </li>
            <li class="path-stage">
                <h3>{{ __('public.org_stage_day') }}</h3>
                <dl>
                    <div><dt>{{ __('public.org_stage_day_1_t') }}</dt><dd>{{ __('public.org_stage_day_1') }}</dd></div>
                    <div><dt>{{ __('public.org_stage_day_2_t') }}</dt><dd>{{ __('public.org_stage_day_2') }}</dd></div>
                </dl>
            </li>
            <li class="path-stage">
                <h3>{{ __('public.org_stage_settle') }}</h3>
                <dl>
                    <div><dt>{{ __('public.org_stage_settle_1_t') }}</dt><dd>{{ __('public.org_stage_settle_1') }}</dd></div>
                </dl>
            </li>
        </ol>

        <p class="path-note">{{ __('public.org_path_note') }}</p>
    </div>
</section>

{{-- SIGN-UP: name, email and password go to the existing registration API, which always creates a Customer and
     files a pending organizer application for the admin queue. There is no role field here and none is sent;
     the organizer role is granted by an admin afterwards. --}}
<section class="join" id="signup" aria-labelledby="join-title">
    <div class="wrap join-grid">
        <div class="join-copy">
            <h2 id="join-title">{{ __('public.org_join_title') }}</h2>
            <p class="join-lede">{{ __('public.org_join_lede') }}</p>

            <h3>{{ __('public.org_join_after_title') }}</h3>
            <ol class="join-steps">
                <li>{{ __('public.org_join_step_1') }}</li>
                <li>{{ __('public.org_join_step_2') }}</li>
                <li>{{ __('public.org_join_step_3') }}</li>
            </ol>
        </div>

        <div class="join-panel">
            <form class="org-form join-form" method="post" novalidate aria-labelledby="join-form-title" data-signup
                  data-endpoint="{{ $registerPath }}"
                  data-busy-label="{{ __('public.org_form_busy') }}"
                  data-msg-name="{{ __('public.org_msg_name') }}"
                  data-msg-email="{{ __('public.org_msg_email') }}"
                  data-msg-password="{{ __('public.org_msg_password') }}"
                  data-msg-password-leaked="{{ __('public.org_msg_password_leaked') }}"
                  data-msg-fields="{{ __('public.org_msg_fields') }}"
                  data-msg-refused="{{ __('public.org_msg_refused') }}"
                  data-msg-throttled="{{ __('public.org_msg_throttled') }}"
                  data-msg-network="{{ __('public.org_msg_network') }}"
                  data-msg-server="{{ __('public.org_msg_server') }}">
                <h3 id="join-form-title">{{ __('public.org_form_title') }}</h3>

                <p class="join-error" role="alert" tabindex="-1" data-signup-error hidden></p>

                <label for="su-name">{{ __('public.org_your_name') }}</label>
                <input id="su-name" name="name" autocomplete="name" maxlength="100" required aria-describedby="su-name-err">
                <p class="join-field-error" id="su-name-err" data-error-for="name" hidden></p>

                <label for="su-email">{{ __('public.org_email') }}</label>
                <input id="su-email" name="email" type="email" inputmode="email" autocomplete="email" autocapitalize="none" spellcheck="false" maxlength="255" required aria-describedby="su-email-err">
                <p class="join-field-error" id="su-email-err" data-error-for="email" hidden></p>

                <label for="su-password">{{ __('public.org_password') }}</label>
                <input id="su-password" name="password" type="password" autocomplete="new-password" maxlength="128" required aria-describedby="su-password-hint su-password-err">
                <p class="join-hint" id="su-password-hint">{{ __('public.org_password_hint') }}</p>
                <p class="join-field-error" id="su-password-err" data-error-for="password" hidden></p>
                <label class="join-reveal" hidden data-signup-reveal><input type="checkbox"> {{ __('public.org_show_password') }}</label>

                <button class="btn btn--primary" type="submit">{{ __('public.org_signup_button') }}</button>
                <p class="org-note" data-needs-js>{{ __('public.org_needs_js') }}</p>
                <p class="org-note">{{ __('public.org_signup_note') }}</p>
            </form>

            {{-- Brief F point 10b: a duplicate-email sign-up used to dead-end at the refusal above.
                 The next step is shown instead: sign in with the existing account and check the
                 application status / attach ID proof on the application page (its sign-in also
                 carries the "Forgot your password?" link). Shown by organizers.js on a 422 refusal. --}}
            <div class="org-form join-existing" data-signup-existing tabindex="-1" hidden>
                <h3>{{ __('public.org_existing_title') }}</h3>
                <p>{{ __('public.org_existing_text') }}</p>
                <p><a class="btn btn--primary" href="/organizer-application">{{ __('public.org_view_application') }}</a></p>
            </div>

            {{-- Shown by organizers.js only after POST /api/auth/register answers 201. --}}
            <div class="org-form join-done" data-signup-done tabindex="-1" hidden aria-labelledby="join-done-title">
                <h3 id="join-done-title">{{ __('public.org_done_title') }}</h3>
                <p><strong class="join-done-email" data-signup-email></strong> {{ __('public.org_done_email') }}</p>
                <p class="join-status">{{ __('public.org_done_status') }}</p>
                <p>{{ __('public.org_done_text_1') }}</p>
                <p>{{ __('public.org_done_text_2') }}</p>
                {{-- Owner rule (2026-11-30, updated 2026-12-09): after sign-up a new page opens and the next step
                     lives on that new page — never embedded mid-sign-up-page. Signup files an organizer
                     application, so the next page is the applicant's own application page (status + ID proof),
                     not the customer account page: this link opens it (sign in there with the new credentials). --}}
                <p>{{ __('public.org_done_text_3') }}</p>
                <p><a class="btn btn--primary" href="/organizer-application">{{ __('public.org_view_application') }}</a></p>
            </div>
        </div>
    </div>
</section>

</main>
@endsection
