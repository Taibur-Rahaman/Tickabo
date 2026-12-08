<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Marketplace\Services\BrandTheme;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Brief E §3: the site colours.
 *
 *  GET    /theme.css                 public, cookie-free: the colours as CSS variables (every page links it)
 *  GET    /api/admin/brand-theme     the colours in use, the defaults and the labels
 *  PUT    /api/admin/brand-theme     { colors: { accent: "#RRGGBB", primary: …, accent_soft: …, background: …, surface: … } }
 *  DELETE /api/admin/brand-theme     back to the default colours
 *
 * Who may change them: Super Admin, or an Admin with the platform-wide `homepage.manage` grant (the same people who
 * edit the home page). Organizers cannot (DECISION-5). Anyone else: 403 + audit row. Every change is audited.
 */
final class BrandThemeController
{
    public const GRANT = 'homepage.manage';

    public function __construct(private readonly AccessControl $access, private readonly AuditLogger $audit) {}

    public function css(): Response
    {
        return response(BrandTheme::css(), 200, [
            'Content-Type' => 'text/css; charset=utf-8',
            // Pages link /theme.css?v=<version>, so a change shows on the next page load; the short max-age is for
            // links without the version.
            'Cache-Control' => 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function show(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'view')) {
            return $denied;
        }

        return response()->json(['data' => $this->present()]);
    }

    public function update(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'update')) {
            return $denied;
        }
        $input = $request->input('colors');
        if (! is_array($input) || $input === []) {
            return response()->json(['message' => 'Send the colours to change.', 'errors' => ['colors' => ['Send the colours to change.']]], 422);
        }
        BrandTheme::save($input);
        $this->audit->record('brand_theme.updated', 'success', $request->user()->id, 'platform_setting', null, ['colors' => BrandTheme::colors()]);

        return response()->json(['data' => $this->present()]);
    }

    public function reset(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'reset')) {
            return $denied;
        }
        BrandTheme::reset();
        $this->audit->record('brand_theme.reset', 'success', $request->user()->id, 'platform_setting', null);

        return response()->json(['data' => $this->present()]);
    }

    /** @return array<string, mixed> */
    private function present(): array
    {
        return [
            'colors' => BrandTheme::colors(),
            'defaults' => BrandTheme::DEFAULTS,
            'labels' => BrandTheme::LABELS,
            'is_default' => BrandTheme::isDefault(),
            'version' => BrandTheme::version(),
        ];
    }

    private function deny(Request $request, string $action): ?JsonResponse
    {
        $user = $request->user();
        if ($this->access->can($user, self::GRANT, null)) {
            return null;
        }
        $this->audit->record('brand_theme', 'denied', $user->id, 'platform_setting', null, ['action' => $action, 'grant' => self::GRANT]);

        return response()->json(['message' => 'Forbidden.'], 403);
    }
}
