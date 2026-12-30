<?php

use DreamFactory\Core\Agents\Commands\CountDays;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;

/** agents:count-days is known, and planned only where there is something to count. */
class CountDaysTest extends \DreamFactory\Core\Testing\TestCase
{
    public function testItIsPlannedWhileItCounts()
    {
        $this->assertArrayHasKey('agents:count-days', Artisan::all());
        $this->app->forgetInstance(Schedule::class);
        $commands = array_map(static fn($event) => (string)$event->command, $this->app->make(Schedule::class)->events());
        $this->assertCount(CountDays::available() ? 1 : 0, preg_grep('/agents:count-days/', $commands));
        if (!CountDays::available()) {
            $this->assertSame(0, Artisan::call('agents:count-days'));
        }
    }
}
