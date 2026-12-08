<?php

namespace Tests\Feature\BriefE;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief E follow-up item 6 (group B): on the admin Theme colours page each of the 5 colour pickers
 * has a visible hex-code textbox next to it. Typing a hex sets the colour; picker and textbox stay
 * in sync; values save to the server as hex (the API already stored hex — only the box was missing).
 */
final class ThemeColoursHexTest extends TestCase
{
    use RefreshDatabase;

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    public function test_each_colour_picker_has_a_hex_textbox_next_to_it(): void
    {
        $html = $this->panelPage('/admin', $this->user(Role::SUPER_ADMIN))->assertOk()->getContent();
        foreach (['accent' => 'Main colour', 'primary' => 'Text colour', 'accent_soft' => 'Soft colour',
            'background' => 'Page background', 'surface' => 'Card background'] as $key => $label) {
            $this->assertStringContainsString($label, $html, $label.' is on the page');
            // The textbox sits right after its picker, inside the same label.
            $this->assertMatchesRegularExpression(
                '#<input[^>]*data-color="'.$key.'"[^>]*>\s*<input[^>]*type="text"[^>]*data-hex-for="'.$key.'"[^>]*>#',
                $html, 'a hex textbox sits next to the '.$label.' picker');
            $this->assertMatchesRegularExpression(
                '#<input[^>]*maxlength="7"[^>]*data-hex-for="'.$key.'"[^>]*>#',
                $html, 'the '.$label.' hex textbox takes a #RRGGBB value');
        }
        $js = file_get_contents(public_path('admin-assets/admin-dashboard.js'));
        foreach (['syncHexFromPicker', 'syncPickerFromHex', 'data-hex-for'] as $needle) {
            $this->assertStringContainsString($needle, $js, $needle.' wires the picker/textbox sync');
        }
    }

    public function test_hex_textbox_values_round_trip_through_the_api_as_hex(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        // Values exactly as typed into the textboxes (lowercase hex, with the leading #).
        $typed = ['accent' => '#0e7490', 'primary' => '#101828', 'accent_soft' => '#ecfeff',
            'background' => '#f8fafc', 'surface' => '#ffffff'];
        $this->as($super)->putJson('/api/admin/brand-theme', ['colors' => $typed])->assertOk()
            ->assertJsonPath('data.colors.accent', '#0E7490')
            ->assertJsonPath('data.colors.primary', '#101828')
            ->assertJsonPath('data.colors.accent_soft', '#ECFEFF')
            ->assertJsonPath('data.colors.background', '#F8FAFC')
            ->assertJsonPath('data.colors.surface', '#FFFFFF')
            ->assertJsonPath('data.is_default', false);
        $this->as($super)->getJson('/api/admin/brand-theme')->assertOk()
            ->assertJsonPath('data.colors', ['accent' => '#0E7490', 'primary' => '#101828', 'accent_soft' => '#ECFEFF',
                'background' => '#F8FAFC', 'surface' => '#FFFFFF']);
        // A value that is not a hex code never saves — the textbox marks it invalid client-side and
        // the server rejects it too.
        $this->as($super)->putJson('/api/admin/brand-theme', ['colors' => ['accent' => 'red']])
            ->assertUnprocessable()->assertJsonValidationErrors('accent');
        $this->as($super)->putJson('/api/admin/brand-theme', ['colors' => ['accent' => '#0E74']])
            ->assertUnprocessable()->assertJsonValidationErrors('accent');
    }
}
