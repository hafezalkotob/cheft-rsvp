<?php

namespace Tests\Feature;

use App\Support\DatePresenter;
use Carbon\CarbonImmutable;
use Hafezalkotob\CheftRsvp\Models\Slot;
use Tests\TestCase;

class SlotLabelTest extends TestCase
{
    private function slot(string $start, string $end): Slot
    {
        config(['app.display_timezone' => 'Asia/Tehran']);

        return new Slot(['starts_at' => CarbonImmutable::parse($start, 'UTC'), 'ends_at' => CarbonImmutable::parse($end, 'UTC')]);
    }

    public function test_readable_persian_label_uses_real_weekday_and_local_time(): void
    {
        app()->setLocale('fa_IR');
        $this->assertSame('چهارشنبه 20 آبان 1405 — ساعت 13 تا 15', $this->slot('2026-11-11 09:30', '2026-11-11 11:30')->label());
        $this->assertSame('', app(DatePresenter::class)->longDate(null));
        $this->assertSame('', app(DatePresenter::class)->compactTime(null));
    }

    public function test_cross_day_labels_keep_both_dates_and_nonzero_minutes(): void
    {
        app()->setLocale('fa_IR');
        $this->assertSame('چهارشنبه 20 آبان 1405 — ساعت 23:15 تا پنج‌شنبه 21 آبان 1405 — ساعت 00:30', $this->slot('2026-11-11 19:45', '2026-11-11 21:00')->label());
    }

    public function test_english_label_uses_gregorian_names(): void
    {
        app()->setLocale('en_US');
        $this->assertSame('Wednesday 11 November 2026 — 13 to 15', $this->slot('2026-11-11 09:30', '2026-11-11 11:30')->label());
    }
}
