<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class HostRegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_reports_module_queue_and_due_messages_without_sending(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Artisan::call('sms:health');
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(config('cheft-rsvp.queue'), $report['rsvp_queue']);
        $this->assertSame(0, $report['rsvp_due']);
        $this->assertContains(config('cheft-rsvp.queue'), config('queue.worker_queues'));
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_validation_does_not_flash_the_reception_code(): void
    {
        Route::middleware('web')->post('/_tests/module-validation', function (Request $request) {
            $request->validate(['required' => ['required']]);
        });
        $this->from('/')->post('/_tests/module-validation', ['reception_staff_code' => '123456', 'required' => '', 'label' => 'retain'])
            ->assertSessionHasErrors('required')->assertSessionMissing('_old_input.reception_staff_code')
            ->assertSessionHas('_old_input.label', 'retain');
    }
}
