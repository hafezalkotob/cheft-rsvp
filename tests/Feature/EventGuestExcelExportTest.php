<?php

namespace Tests\Feature;

use App\Models\ClubLevel;
use App\Models\PaidClubMembership;
use App\Models\PaymentOrder;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserClubMembership;
use DOMDocument;
use DOMXPath;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PharData;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class EventGuestExcelExportTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        Http::preventStrayRequests();
        Queue::fake();
        Setting::updateOrCreate(['group' => 'accounts', 'key' => 'club_enabled'], ['value' => '1']);
    }

    private function event(): Event
    {
        return Event::create(['title' => 'Excel fixture', 'venue' => 'Hall', 'status' => 'published', 'timezone' => 'UTC']);
    }

    private function invitation(Event $event, User $user, array $attributes = []): Invitation
    {
        return $event->invitations()->create($attributes + ['guest_id' => $user->id, 'guest_name' => $user->displayName(),
            'mobile' => $user->mobile, 'token' => (string) Str::uuid(), 'card_token' => (string) Str::uuid(), 'code' => Str::random(10), 'launched_at' => now(), 'response' => 'pending']);
    }

    private function rows(Event $event, array $filters = []): array
    {
        $response = $this->get(route('rsvp.admin.event.guests.export', ['event' => $event] + $filters))->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('event-'.$event->id.'-guests-', $response->headers->get('Content-Disposition'));
        $path = tempnam(sys_get_temp_dir(), 'guests-excel-');
        $zip = $path.'.zip';
        rename($path, $zip);
        try {
            file_put_contents($zip, $response->streamedContent());
            $archive = new PharData($zip);
            $document = new DOMDocument;
            $this->assertTrue($document->loadXML($archive['xl/worksheets/sheet1.xml']->getContent()));
            $xpath = new DOMXPath($document);
            $xpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $result = [];
            foreach ($xpath->query('//s:sheetData/s:row') as $row) {
                $values = [];
                foreach ($xpath->query('s:c', $row) as $cell) {
                    $values[] = $xpath->evaluate('string(s:is/s:t)', $cell);
                }
                $this->assertCount(5, $values);
                $result[] = $values;
            }
            unset($archive);

            return $result;
        } finally {
            unlink($zip);
        }
    }

    public function test_gold_and_platinum_pending_responses_match_list_and_export_even_after_invitation_is_launched(): void
    {
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $event = $this->event();
        $gold = ClubLevel::factory()->create(['slug' => 'gold', 'position' => 20, 'title_translations' => ['fa_IR' => 'گلد']]);
        $platinum = ClubLevel::factory()->create(['slug' => 'platinum', 'position' => 30, 'title_translations' => ['fa_IR' => 'پلاتینیوم']]);
        $silver = ClubLevel::factory()->create(['slug' => 'silver', 'position' => 10]);
        $invitations = [];
        foreach ([[$gold, 'pending'], [$platinum, 'pending'], [$gold, 'confirmed'], [$gold, 'declined'], [$platinum, 'cancelled'], [$silver, 'pending']] as [$level, $response]) {
            $user = $this->makeUser(attributes: ['first_name' => 'علی', 'last_name' => 'کریمی']);
            UserClubMembership::create(['user_id' => $user->id, 'club_level_id' => $level->id]);
            $invitations[] = $this->invitation($event, $user, ['response' => $response]);
        }
        $invitations[0]->update(['launched_at' => null]);
        $paid = $this->makeUser(attributes: ['first_name' => 'سارا', 'last_name' => 'رضایی']);
        UserClubMembership::create(['user_id' => $paid->id, 'club_level_id' => $silver->id]);
        PaidClubMembership::create(['payment_order_id' => PaymentOrder::factory()->create(['user_id' => $paid->id, 'status' => 'paid'])->id,
            'user_id' => $paid->id, 'club_level_id' => $gold->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'paid_base' => 1000]);
        $paidInvitation = $this->invitation($event, $paid);
        $this->invitation($this->event(), $invitations[0]->guest);
        $filters = ['club_level_ids' => [$gold->id, $platinum->id], 'response' => 'pending'];
        $page = $this->get(route('rsvp.admin.event.guests', ['event' => $event] + $filters))->assertOk()
            ->assertSee('name="club_level_ids[]"', false)->assertSee('name="response"', false)
            ->assertSee('data-ui-download', false)->assertSee(route('rsvp.admin.event.guests.export', $event, false), false);
        $this->assertSame([$invitations[0]->id, $invitations[1]->id, $paidInvitation->id], $page->viewData('invitations')->pluck('id')->all());
        $rows = $this->rows($event, $filters);
        $this->assertCount(4, $rows);
        $this->assertSame([__('users.mobile'), __('users.first_name'), __('users.last_name'), __('extended.correspondence'), __('community.level')], $rows[0]);
        $this->assertSame(['گلد', 'پلاتینیوم', 'گلد'], array_column(array_slice($rows, 1), 4));
        $this->assertSame('سارا', $rows[3][1]);
        $this->assertCount(2, $this->rows($event, $filters + ['state' => 'pending']));
        $this->assertCount(6, $this->rows($event, array_replace($filters, ['response' => 'not_confirmed'])));
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_export_preserves_invited_number_and_salutation_and_keeps_other_events_out(): void
    {
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $event = $this->event();
        $user = $this->makeUser(attributes: ['first_name' => '=1+1', 'last_name' => 'کریمی']);
        $user->correspondenceProfile()->create(['custom_salutation' => 'جناب دکتر']);
        $this->invitation($event, $user, ['mobile' => '+989121234567']);
        $this->invitation($this->event(), $this->makeUser());
        $rows = $this->rows($event, ['q' => '+989121234567']);
        $this->assertCount(2, $rows);
        $this->assertSame(['09121234567', '=1+1', 'کریمی', 'جناب دکتر', ''], $rows[1]);
    }

    public function test_old_single_level_links_remain_supported_and_invalid_filters_are_rejected(): void
    {
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $event = $this->event();
        $gold = ClubLevel::factory()->create();
        $a = $this->makeUser();
        UserClubMembership::create(['user_id' => $a->id, 'club_level_id' => $gold->id]);
        $this->invitation($event, $a);
        $this->invitation($event, $this->makeUser());
        $this->assertCount(2, $this->rows($event, ['club_level_id' => $gold->id]));
        foreach ([['club_level_ids' => ['bad']], ['club_level_ids' => [[$gold->id]]], ['response' => 'bad']] as $filters) {
            $this->getJson(route('rsvp.admin.event.guests.export', ['event' => $event] + $filters))->assertUnprocessable();
            $this->getJson(route('rsvp.admin.event.guests', ['event' => $event] + $filters))->assertUnprocessable();
        }
    }

    public function test_export_requires_workspace_invite_and_users_access_and_does_not_require_manage_permission(): void
    {
        $event = $this->event();
        $url = route('rsvp.admin.event.guests.export', $event);
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($this->makeUser())->get($url)->assertForbidden();
        $role = Role::where('name', Role::ADMIN)->firstOrFail();
        foreach (['rsvp.invite', 'users.view'] as $missing) {
            $names = array_diff(['panel.access', 'rsvp.report', 'rsvp.invite', 'users.view'], [$missing]);
            $role->permissions()->sync(Permission::whereIn('name', $names)->pluck('id'));
            $this->actingAs($this->makeUser(Role::ADMIN))->get($url)->assertForbidden();
        }
        $role->permissions()->sync(Permission::whereIn('name', ['panel.access', 'rsvp.workspace', 'rsvp.invite', 'users.view'])->pluck('id'));
        $this->actingAs($this->makeUser(Role::ADMIN));
        $this->assertCount(1, $this->rows($event));
        $this->get(route('rsvp.admin.event.guests.export', 999999))->assertNotFound();
    }

    public function test_all_matching_invitation_rows_are_exported_across_batches_without_loading_messages(): void
    {
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $event = $this->event();
        $user = $this->makeUser();
        $now = now();
        foreach (array_chunk(range(1, 505), 100) as $chunk) {
            DB::table('rsvp_invitations')->insert(array_map(fn ($n) => [
                'event_id' => $event->id, 'guest_id' => null, 'guest_name' => 'Historical guest',
                'mobile' => '+98935'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), 'token' => 'export-token-'.$n, 'card_token' => 'export-card-'.$n, 'code' => 'export-'.$n,
                'response' => 'pending', 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }
        $rows = $this->rows($event, ['page' => 3, 'response' => 'pending']);
        $this->assertCount(506, $rows);
        $this->assertSame(['09350000001', '', '', '', ''], $rows[1]);
        $this->assertSame('09350000505', $rows[505][0]);
        $this->assertCount(505, array_unique(array_column(array_slice($rows, 1), 0)));
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
