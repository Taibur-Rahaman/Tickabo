{{-- OD-050: the full scanner app, served only to a signed-in account (GET /scanner/app).
     A fragment, not a page: the sign-in shell (scanner.blade.php) injects it into #appRoot after
     sign-in, or from its cached copy when offline. No <html>/<head>/<body> here, no secrets,
     no data — the shell already holds the public config. The #banner lives in the shell.
     The sign-in form lives in the shell only, never here: step 1 shows the signed-in state. --}}

<header class="bar">
    <div class="brand">
        {{-- The same status light as on the Setup tab, visible on every tab. --}}
        <span id="lightDot" class="light" aria-hidden="true"></span>
        <span class="brand-name">Tickabo</span><span class="brand-tag">STAFF</span>
    </div>
    <div class="chips">
        <span id="net" class="chip">…</span>
        <span id="snapChip" class="chip">{{ __('public.scapp_no_list') }}</span>
        <span id="queueChip" class="chip">{{ __('public.scapp_queue_chip') }}</span>
    </div>
</header>

{{-- OD-047: the "you are stuck on this step" popup. Small, like a phone notification, with a close button. --}}
<div id="notice" class="notice" role="status" aria-live="polite" hidden>
    <button id="noticeOpen" class="notice-main" type="button">
        <span class="notice-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 8v5"/><path d="M12 16.5v.5"/><circle cx="12" cy="12" r="9"/></svg>
        </span>
        <span class="notice-text">
            <span id="noticeTitle" class="notice-title"></span>
            <span id="noticeBody" class="notice-body"></span>
        </span>
    </button>
    <button id="noticeClose" class="notice-close" type="button" aria-label="{{ __('public.scapp_close') }}">
        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
    </button>
</div>

<main>
    {{-- SCAN --}}
    <section id="view-scan" class="view">
        <div id="verdict" class="verdict idle" aria-live="assertive">
            <div class="verdict-word" id="verdictWord">{{ __('public.scapp_ready') }}</div>
            <div class="verdict-detail" id="verdictDetail">{{ __('public.scapp_aim') }}</div>
            <div class="verdict-mode" id="verdictMode"></div>
        </div>
        {{-- Brief O (owner order 2026-12-23): Refresh ticket list + Sync on the scanner main page,
             above the camera. Same path as the automatic 1-minute refresh+sync; status shows the
             last synced time and the queued offline-scan count. --}}
        <div class="syncbar" id="syncBar">
            <div class="row syncbar-btns">
                <button id="refreshListBtn" class="btn syncbar-btn" type="button">{{ __('public.scapp_snapshot_refresh') }}</button>
                <button id="syncNowBtn" class="btn primary syncbar-btn" type="button">{{ __('public.scapp_sync') }}</button>
            </div>
            <p id="autoSyncStatus" class="muted small syncbar-status" role="status" aria-live="polite">{{ __('public.scapp_auto_sync_note') }}</p>
        </div>
        <div class="camera">
            <video id="video" playsinline muted></video>
            <canvas id="frame" hidden></canvas>
            <div class="camera-corners" aria-hidden="true"></div>
            <div id="cameraMsg" class="camera-msg">{{ __('public.scapp_camera_off') }}</div>
        </div>
        <div class="row">
            <button id="camBtn" class="btn primary big">{{ __('public.scapp_camera_on') }}</button>
        </div>
        <form id="manualForm" class="row" autocomplete="off">
            <input id="manualInput" class="input" type="password" inputmode="text" placeholder="{{ __('public.scapp_manual_placeholder') }}" aria-label="{{ __('public.scapp_manual_label') }}" spellcheck="false" autocapitalize="off">
            <button class="btn" type="submit">{{ __('public.scapp_verify') }}</button>
        </form>
        {{-- Portal QA #3 / owner correction: a visible Load Ticket button on the scan page itself (bottom),
             not buried in Setup → More options. Same snapshot download as the Setup refresh button:
             it loads the offline tickets (the downloaded snapshot) so the gate can scan without net. --}}
        <div class="row">
            <button id="loadTicketsBtn" class="btn wide" type="button">Load Ticket</button>
        </div>
    </section>

    {{-- QUEUE --}}
    <section id="view-queue" class="view" hidden>
        <div class="row space">
            <h2>{{ __('public.scapp_queue_title') }}</h2>
            <button id="syncBtn" class="btn primary small">{{ __('public.scapp_sync_now') }}</button>
        </div>
        <p id="queueSummary" class="muted small"></p>
        <h3>{{ __('public.scapp_attention') }}</h3>
        <ul id="attentionList" class="list"></ul>
        <h3>{{ __('public.scapp_waiting_sync') }}</h3>
        <ul id="pendingList" class="list"></ul>
    </section>

    {{-- RECENT --}}
    <section id="view-recent" class="view" hidden>
        <div class="row space">
            <h2>{{ __('public.scapp_recent_title') }}</h2>
            <button id="recentBtn" class="btn small">{{ __('public.scapp_refresh') }}</button>
        </div>
        <p id="recentSource" class="muted small"></p>
        <ul id="recentList" class="list"></ul>
    </section>

    {{-- SETUP: a five-step guide. Sign-in stays in view; everything optional lives under "More options". --}}
    <section id="view-setup" class="view" hidden>
        <div id="statusCard" class="status" aria-live="polite">
            <span id="light" class="light big" aria-hidden="true"></span>
            <div class="status-text">
                <div id="statusTitle" class="status-title"></div>
                <div id="statusDetail" class="status-detail"></div>
            </div>
        </div>

        <ol id="steps" class="steps">
            <li class="step" data-step="1">
                <div class="step-head">
                    <span class="step-dot">{{ \App\Modules\Marketplace\Support\Display::digits(1) }}</span>
                    <div><div class="step-label">{{ __('public.scapp_step_1') }}</div><div class="step-title">{{ __('public.scapp_staff_signin') }}</div></div>
                </div>
                <div class="step-body">
                    <div id="staffBox" class="step-note"></div>
                    {{-- Phase 3A gate: the sign-in form lives in the login shell (GET /scanner), never
                         here — step 1 shows the signed-in state only. --}}
                </div>
            </li>
            <li class="step" data-step="2">
                <div class="step-head">
                    <span class="step-dot">{{ \App\Modules\Marketplace\Support\Display::digits(2) }}</span>
                    <div><div class="step-label">{{ __('public.scapp_step_2') }}</div><div class="step-title">{{ __('public.scapp_connect_title') }}</div></div>
                </div>
                <div class="step-body">
                    <p id="connectNote" class="step-note"></p>
                    {{-- Brief H H-D1: there is no separate staff account signup — registration creates a
                         Customer only; staff join via a gate code or a connect request. Say so here, in the
                         signed-in app only (never in the sign-in shell). --}}
                    <p id="noStaffAccountNote" class="step-note muted small">{{ __('public.scapp_no_staff_account') }}</p>
                    <button id="connectBtn" class="btn primary wide" type="button">{{ __('public.scapp_connect_btn') }}</button>
                </div>
            </li>
            <li class="step" data-step="3">
                <div class="step-head">
                    <span class="step-dot">{{ \App\Modules\Marketplace\Support\Display::digits(3) }}</span>
                    <div><div class="step-label">{{ __('public.scapp_step_3') }}</div><div class="step-title">{{ __('public.scapp_approval_title') }}</div></div>
                </div>
                <div class="step-body">
                    <p id="approvalNote" class="step-note"></p>
                    <div id="codeBox" class="codebox" hidden>
                        <span class="codebox-label">{{ __('public.scapp_your_code') }}</span>
                        <span id="connectCode" class="codebox-code"></span>
                    </div>
                    <button id="connectCancelBtn" class="btn quiet" type="button" hidden>{{ __('public.scapp_cancel_request') }}</button>
                </div>
            </li>
            <li class="step" data-step="4">
                <div class="step-head">
                    <span class="step-dot">{{ \App\Modules\Marketplace\Support\Display::digits(4) }}</span>
                    <div><div class="step-label">{{ __('public.scapp_step_4') }}</div><div class="step-title">{{ __('public.scapp_device_setup') }}</div></div>
                </div>
                <div class="step-body">
                    <p id="deviceNote" class="step-note"></p>
                </div>
            </li>
            <li class="step" data-step="5">
                <div class="step-head">
                    <span class="step-dot">{{ \App\Modules\Marketplace\Support\Display::digits(5) }}</span>
                    <div><div class="step-label">{{ __('public.scapp_step_5') }}</div><div class="step-title">{{ __('public.scapp_ready_title') }}</div></div>
                </div>
                <div class="step-body">
                    <p id="readyNote" class="step-note"></p>
                    <button id="goScanBtn" class="btn primary wide" type="button" hidden>{{ __('public.scapp_start_scan') }}</button>
                </div>
            </li>
        </ol>

        <details id="moreBox" class="more">
            <summary>{{ __('public.scapp_more') }}</summary>
            <div class="more-body">
                <button id="reconnectBtn" class="btn wide" type="button" hidden>{{ __('public.scapp_reconnect') }}</button>

                <h3>{{ __('public.scapp_your_device') }}</h3>
                <div id="deviceInfo" class="card">…</div>
                <p class="muted small">{{ __('public.scapp_device_note') }}</p>
                <div class="card">
                    <p class="muted small">{{ __('public.scapp_pubkey_note') }}</p>
                    <code id="pubKey" class="mono">…</code>
                    <button id="copyKey" class="btn small" type="button">{{ __('public.scapp_copy') }}</button>
                </div>
                <form id="deviceForm" class="stack" autocomplete="off">
                    <input id="deviceId" class="input" placeholder="{{ __('public.scapp_device_id_placeholder') }}" aria-label="{{ __('public.scapp_device_id') }}" spellcheck="false">
                    <input id="deviceToken" class="input" type="password" placeholder="{{ __('public.scapp_device_token_placeholder') }}" aria-label="{{ __('public.scapp_device_token') }}" spellcheck="false" autocomplete="off">
                    <p id="deviceTokenHint" class="muted small"></p>
                    <button class="btn" type="submit">{{ __('public.scapp_save_device') }}</button>
                </form>

                <h3>{{ __('public.scapp_your_duty') }}</h3>
                <div id="assignmentSummary" class="card">…</div>
                <div class="stack">
                    <label for="assignmentSelect" class="muted small">{{ __('public.scapp_your_duties') }}</label>
                    <select id="assignmentSelect" class="input">
                        <option value="">{{ __('public.scapp_signin_for_duty') }}</option>
                    </select>
                    <p id="assignmentHint" class="muted small"></p>
                </div>
                <p class="muted small">{{ __('public.scapp_or_type_ids') }}</p>
                <form id="scopeForm" class="stack" autocomplete="off">
                    <input id="eventId" class="input" placeholder="{{ __('public.scapp_event_id') }}" aria-label="{{ __('public.scapp_event_id') }}" spellcheck="false">
                    <input id="gateId" class="input" placeholder="{{ __('public.scapp_gate_id') }}" aria-label="{{ __('public.scapp_gate_id') }}" spellcheck="false">
                    <button class="btn" type="submit">{{ __('public.scapp_save_download') }}</button>
                </form>

                <h3>{{ __('public.scapp_join_title') }}</h3>
                <p class="muted small">{{ __('public.scapp_join_note') }}</p>
                <form id="joinForm" class="stack" autocomplete="off">
                    <input id="joinCode" class="input mono" placeholder="{{ __('public.scapp_join_placeholder') }}" aria-label="{{ __('public.scapp_gate_code') }}" spellcheck="false" autocapitalize="characters" autocomplete="off" maxlength="16" inputmode="text">
                    <button class="btn" type="submit">{{ __('public.scapp_join_btn') }}</button>
                </form>

                <h3>{{ __('public.scapp_snapshot_title') }}</h3>
                <div id="snapBox" class="card"></div>
                <button id="snapBtn" class="btn" type="button">{{ __('public.scapp_snapshot_refresh') }}</button>

                <h3>{{ __('public.scapp_app') }}</h3>
                <button id="installBtn" class="btn" type="button" hidden>{{ __('public.scapp_install') }}</button>
                <p class="muted small">{{ __('public.scapp_version') }} {{ $version }}</p>
            </div>
        </details>

        <button id="logoutBtn" class="btn danger wide" type="button">{{ __('public.scapp_sign_out') }}</button>
    </section>
</main>

<nav class="tabs">
    <button data-view="scan" class="tab active">
        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 8V6a2 2 0 0 1 2-2h2M16 4h2a2 2 0 0 1 2 2v2M20 16v2a2 2 0 0 1-2 2h-2M8 20H6a2 2 0 0 1-2-2v-2M7 12h10"/></svg>
        <span>{{ __('public.scapp_tab_scan') }}</span>
    </button>
    <button data-view="queue" class="tab">
        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 11a8 8 0 0 0-14.5-4.6L4 8M4 4v4h4M4 13a8 8 0 0 0 14.5 4.6L20 16M20 20v-4h-4"/></svg>
        <span>{{ __('public.scapp_tab_sync') }} <span id="tabBadge" class="badge" hidden></span></span>
    </button>
    <button data-view="recent" class="tab">
        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/></svg>
        <span>{{ __('public.scapp_tab_recent') }}</span>
    </button>
    <button data-view="setup" class="tab">
        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 7h9M18 7h1M5 12h2M11 12h8M5 17h9M18 17h1"/><circle cx="16" cy="7" r="2"/><circle cx="9" cy="12" r="2"/><circle cx="16" cy="17" r="2"/></svg>
        <span>{{ __('public.scapp_tab_setup') }}</span>
    </button>
</nav>
