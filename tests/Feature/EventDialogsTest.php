<?php
namespace Tests\Feature;
use App\Models\Role;
use Hafezalkotob\CheftRsvp\Models\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;
class EventDialogsTest extends TestCase
{
    use RefreshDatabase, InteractsWithAccess;
    public function test_event_dialogs_render_save_and_reopen_invalid_input(): void
    {
        $this->setUpAccess();
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $event = Event::create(['title'=>'Existing', 'venue'=>'Venue', 'status'=>'draft', 'timezone'=>'UTC', 'max_companions'=>0]);
        $this->get(route('rsvp.admin.index'))->assertOk()->assertSee('id="rsvp-event-new"', false)->assertSee('id="rsvp-event-edit-'.$event->id.'"', false);
        $data = ['title'=>'New event', 'venue'=>'New venue', 'status'=>'draft', 'max_companions'=>0, 'early_minutes'=>30, 'late_minutes'=>15, '_event_form'=>'new'];
        $this->post(route('rsvp.admin.store'), $data)->assertRedirect(route('rsvp.admin.index'));
        $this->assertDatabaseHas('rsvp_events', ['title'=>'New event']);
        $data['_event_form'] = 'edit-'.$event->id;
        $this->put(route('rsvp.admin.update', $event), $data)->assertRedirect(route('rsvp.admin.index'));
        $this->from(route('rsvp.admin.index'))->put(route('rsvp.admin.update', $event), [...$data, 'title'=>''])->assertSessionHasErrors('title');
        $this->get(route('rsvp.admin.index'))->assertOk()->assertSee('data-rsvp-event-reopen="edit-'.$event->id.'"', false);
    }
}
