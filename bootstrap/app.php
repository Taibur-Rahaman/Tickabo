<?php

use App\Modules\Identity\Http\Middleware\AuthenticateDevice;
use App\Modules\Identity\Http\Middleware\EnsureActiveUser;
use App\Modules\Identity\Http\Middleware\PanelShell;
use App\Modules\Identity\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Phase 4 language: the request locale (?lang=, then the tickabo_locale cookie, else
        // English) is set before anything renders. Global on purpose: the public pages run
        // withoutMiddleware('web'), so a group middleware would never see them.
        $middleware->append(SetLocale::class);
        $middleware->alias([
            'active' => EnsureActiveUser::class,
            'device' => AuthenticateDevice::class,
            // PATCH-13: panel pages answer the login shell to anonymous visitors, the panel to a bearer token.
            'panel.shell' => PanelShell::class,
            // Brief E §5: admin routes need an admin-portal sign-in, organizer routes an organizer-portal one.
            'portal' => \App\Modules\Identity\Http\Middleware\EnsurePortal::class,
        ]);
        // Bearer-token API: no redirect to a login page for unauthenticated API calls.
        // Same for the scanner app shell (GET /scanner/app): the PWA fetches it with a
        // bearer <redacted> never by browser navigation, so a guest gets a bare 401
        // (the app clears the stored token on 401) instead of a redirect to '/'.
        $middleware->redirectGuestsTo(fn (Request $request) => ($request->is('api/*') || $request->is('scanner/app')) ? null : '/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
