/* Tickabo in-panel navigation (Phase 3.6, OD-037). Vanilla JS, no build step.
 *
 * The nav is a server-rendered Blade partial for ONE role area. This script only shows and hides it:
 *
 *  - Role-gated shells (organizer history, admin payment gateways, refund-request queue) are public shells with an
 *    empty nav slot. After sign-in the shell script calls show(token, signOut); this asks the server for the same
 *    page with the bearer token, and the server answers with the nav of the signed-in user's own area (or none).
 *    The browser never receives another role's links.
 *  - The account ticket page carries the customer nav in the page, hidden, because its links are public pages.
 *    show() only reveals it.
 *
 * The token is used for that one request and is never kept here: not in a variable, not in Web Storage, not in a URL.
 * PATCH-13: on a page mounted by /panel-assets/session.js the slot already holds the server's nav for this account
 * (the mount request is the same bearer request), so show() only reveals it.
 * Sign-out is the shell's own sign-out (revoke the token, forget it, back to the panel's sign-in form).
 */
(function () {
    'use strict';
    let generation = 0;

    const slot = () => document.getElementById('panelNav');
    const legacyButton = () => document.getElementById('logoutBtn');

    function reveal(el, signOut) {
        const nav = el.querySelector('[data-panel-nav]');
        if (!nav) return;
        const btn = nav.querySelector('[data-nav-signout]');
        if (btn) btn.onclick = () => { if (typeof signOut === 'function') signOut(); };
        el.hidden = false;
        // The nav carries the sign-out now; one sign-out control on screen, not two.
        const old = legacyButton();
        if (old) old.hidden = true;
    }

    async function show(token, signOut) {
        const el = slot();
        if (!el) return;
        const mine = ++generation;
        if (el.dataset.navSource === 'page') { reveal(el, signOut); return; }
        // PATCH-13: session.js already mounted this page's signed-in nav (same request, same rule): no second fetch.
        if (el.querySelector('[data-panel-nav]')) { reveal(el, signOut); return; }
        if (!token) return;
        try {
            const res = await fetch(window.location.pathname, {
                headers: { Accept: 'text/html', Authorization: 'Bearer ' + token },
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
            if (!res.ok || mine !== generation) return;
            const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
            if (mine !== generation) return;
            const nav = doc.querySelector('#panelNav [data-panel-nav]');
            el.textContent = '';
            if (!nav) return; // this account has no nav on this page; the shell's own sign-out button stays
            el.appendChild(document.importNode(nav, true));
            reveal(el, signOut);
        } catch (e) { /* offline: the page still works, with the shell's own sign-out button */ }
    }

    function hide() {
        generation++;
        const el = slot();
        if (!el) return;
        el.hidden = true;
        if (el.dataset.navSource !== 'page') el.textContent = '';
    }

    window.TickaboPanelNav = { show: show, hide: hide };
})();
