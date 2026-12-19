<?php

namespace Tests\Feature\Marketplace;

use Tests\TestCase;

/**
 * Brief L G-02: every var(--x) used without a fallback in the guest scope
 * (checkout / lookup / complete: site.css + guest.css + tickabo-brand.css)
 * must be defined in a :root block of one of those loaded sheets.
 * --tk-* comes from the dynamic /theme.css and is exempt; --ev-* is defined
 * under .page-event and only used there.
 */
class BriefLCssVarsTest extends TestCase
{
    public function test_guest_scope_has_no_undefined_css_variables(): void
    {
        $files = [
            'public/marketplace-assets/site.css',
            'public/marketplace-assets/guest.css',
            'public/css/tickabo-brand.css',
        ];

        $defined = [];
        $used = [];
        foreach ($files as $file) {
            $css = preg_replace('#/\*.*?\*/#s', '', file_get_contents(base_path($file)));

            preg_match_all('/:root\s*\{([^{}]*)\}/s', $css, $roots);
            foreach ($roots[1] as $root) {
                preg_match_all('/(--[\w-]+)\s*:/', $root, $defs);
                $defined = array_merge($defined, $defs[1]);
            }
            preg_match_all('/var\(\s*(--[\w-]+)(\s*,)?/', $css, $vars, PREG_SET_ORDER);
            foreach ($vars as $var) {
                if (($var[2] ?? '') === '' && ! str_starts_with($var[1], '--tk-') && ! str_starts_with($var[1], '--ev-')) {
                    $used[$var[1]] = $file;
                }
            }
        }

        $undefined = array_diff_key($used, array_flip($defined));
        $this->assertSame([], $undefined, 'Undefined CSS variables in guest scope: '.json_encode($undefined));
    }
}
