<?php

namespace Tests\Feature\Scanner;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MyAssignmentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_sees_only_their_own_active_assignments(): void
    {
        [$e1, $g1a, , $g1b] = $this->publishedEvent();
        [$e2, $g2] = $this->publishedEvent();
        [$cancelled, $gc] = $this->publishedEvent();
        $me = $this->user(Role::STAFF);
        $other = $this->user(Role::STAFF);
        $dev = $this->device();

        $keep1 = $this->assign($me, $e1, $g1a, $dev['device']);
        $keep2 = $this->assign($me, $e2, $g2, $dev['device']);
        $upcoming = $this->assign($me, $e1, $g1b, $dev['device']);
        $upcoming->forceFill(['starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2)])->save();
        $revoked = $this->assign($me, $e2, $g2, $this->device()['device']);
        $revoked->forceFill(['status' => 'revoked', 'revoked_at' => now()])->save();
        $expired = $this->assign($me, $e1, $g1a, $this->device()['device']);
        $expired->forceFill(['starts_at' => now()->subDays(2), 'ends_at' => now()->subDay()])->save();
        $this->assign($me, $cancelled, $gc, $dev['device']);
        $cancelled->forceFill(['status' => Event::STATUS_CANCELLED])->save();
        $closedGate = Gate::create(['event_id' => $e1->id, 'name' => 'Closed gate', 'status' => Gate::STATUS_INACTIVE]);
        $this->assign($me, $e1, $closedGate, $dev['device']);
        $othersRow = $this->assign($other, $e1, $g1a, $dev['device']);

        $res = $this->actingAs($me, 'sanctum')->getJson('/api/scanner/assignments')->assertOk();
        $ids = collect($res->json('data'))->pluck('assignment_id')->sort()->values()->all();
        $this->assertEqualsCanonicalizing([$keep1->id, $keep2->id, $upcoming->id], $ids);
        $this->assertNotContains($othersRow->id, $ids);
        $this->assertNotContains($revoked->id, $ids);
        $this->assertNotContains($expired->id, $ids);

        $row = collect($res->json('data'))->firstWhere('assignment_id', $keep1->id);
        $this->assertSame(['id' => $e1->id, 'code' => $e1->public_code, 'title' => 'Dhaka Live', 'starts_at' => $e1->starts_at->toIso8601ZuluString(), 'status' => 'published'], $row['event']);
        $this->assertSame(['id' => $g1a->id, 'name' => 'Gate A'], $row['gate']);
        $this->assertSame(['id' => $dev['device']->id, 'name' => $dev['device']->name, 'status' => 'approved'], $row['device']);

        // No secrets of any kind, and nothing about the other staff member.
        $body = $res->getContent();
        foreach ([$dev['token'], $dev['device']->token_hash, $dev['device']->public_key, $other->email, $other->name] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        // Query-string tampering is ignored: it is always the caller's own list.
        $this->assertEqualsCanonicalizing($ids, collect($this->actingAs($me, 'sanctum')->getJson("/api/scanner/assignments?user_id={$other->id}")->json('data'))->pluck('assignment_id')->all());
    }

    public function test_customer_gets_an_empty_list_not_403_and_guests_are_rejected(): void
    {
        $this->actingAs($this->user(Role::CUSTOMER), 'sanctum')->getJson('/api/scanner/assignments')->assertOk()->assertExactJson(['data' => []]);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/scanner/assignments')->assertUnauthorized();
    }

    public function test_scanner_page_has_the_assignment_picker_and_keeps_manual_entry(): void
    {
        // P3A-2: the picker lives in the signed-in app shell now; GET /scanner is the sign-in shell.
        $html = $this->actingAs($this->user(Role::STAFF), 'sanctum')->get('/scanner/app')->assertOk()->getContent();
        $this->assertStringContainsString('<select id="assignmentSelect"', $html);
        $this->assertStringContainsString('id="assignmentHint"', $html);
        $this->assertStringContainsString('id="eventId"', $html);   // manual fallback kept
        $this->assertStringContainsString('id="gateId"', $html);
        $js = file_get_contents(public_path('scanner-assets/app.js'));
        $this->assertStringContainsString("api('/scanner/assignments')", $js);
        // OD-047: everything a gate worker reads is in Bangla now. With no assignment the hint points at the connect button (or a gate code).
        $this->assertStringContainsString('এখনো কোনো দায়িত্ব নেই। উপরের কানেক্ট বোতামে চাপ দাও, অথবা আয়োজকের কাছ থেকে গেট কোড নাও।', $js);
    }
}
