<?php

require_once __DIR__ . '/DayRecords.php';

use DreamFactory\Core\Agents\Commands\CountDays;
use DreamFactory\Core\Agents\Http\Middleware\ActivityLedger;
use DreamFactory\Core\Agents\Support\DayCount;
use DreamFactory\Core\Agents\Support\WeekReport;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The count per day says what the log says, however and by how many it is made. */
class DayCountTest extends \DreamFactory\Core\Testing\TestCase
{
    use \DayRecords;

    public function setUp(): void
    {
        parent::setUp();
        $this->begin();
    }

    public function tearDown(): void
    {
        $this->end();
        parent::tearDown();
    }

    public function testItAddsUpToTheLog()
    {
        $this->manyRows(3000);
        $raw = $this->raw();
        $this->assertGreaterThan(100, count($raw));

        $this->assertSame($raw, $this->week(), 'from the log alone, before anything was counted');
        $this->assertSame(0, DB::table(DayCount::TABLE)->count());

        $this->assertSame(3000, DayCount::run(60, 700));
        $this->assertSame($raw, $this->week(), 'from the count alone');
        $this->assertSame(0, DayCount::run());
        $this->assertSame($raw, $this->week(), 'counted twice');

        $this->manyRows(500, 90);
        $this->assertSame($this->raw(), $this->week(), 'from both');
        $this->assertSame(500, DayCount::run());
        $this->assertSame($this->raw(), $this->week());
    }

    public function testEntriesThatComeOutOfOrderAreCounted()
    {
        $this->insert(['id' => 1000, 'occurred_at' => now()->subHour()]);
        // 1002 is written, 1001 not yet.
        $this->insert(['id' => 1002, 'occurred_at' => now()->subSeconds(5)]);
        DayCount::run();
        $this->assertSame(1000, DayCount::mark()->last_id);
        $this->assertSame(2, $this->reads());

        $this->insert(['id' => 1001, 'occurred_at' => now()->subSeconds(4)]);
        $this->assertSame(3, $this->reads());
        $this->travel(2)->minutes();
        $this->insert(['id' => 1003, 'occurred_at' => now()]);
        DayCount::run();
        $this->assertSame(1002, DayCount::mark()->last_id);
        $this->assertSame(3, $this->sumOfDays());
        $this->assertSame(4, $this->reads());

        // The time and the id in another order than each other.
        $this->insert(['id' => 1005, 'occurred_at' => now()->subMinutes(3)]);
        $this->insert(['id' => 1004, 'occurred_at' => now()]);
        DayCount::run();
        $this->assertSame(1002, DayCount::mark()->last_id);
        // A clock that is a year ahead does not hold up the count.
        $this->travel(2)->minutes();
        $this->insert(['id' => 1006, 'occurred_at' => now()->addYear()]);
        DayCount::run();
        $this->assertSame(1006, DayCount::mark()->last_id);
        $this->assertSame(6, $this->reads());
    }

    public function testTwoCountersAtTheSameTime()
    {
        $this->manyRows(400);
        $raw = $this->raw();
        $second = null;
        DB::listen(function (QueryExecuted $query) use (&$second): void {
            // The first one has added up its entries and has not written them yet.
            if ($second === null && str_contains($query->sql, 'end) as ')) {
                $second = 0;
                $second = DayCount::run();
            }
        });
        $first = DayCount::run();
        $this->assertSame([0, 400], [$first, $second]);
        $this->assertSame($raw, $this->week());
        $this->assertSame(1, DB::table(DayCount::MARK)->count());
    }

    public function testACrashBetweenLeavesNothingHalf()
    {
        $this->manyRows(400);
        DayCount::run(60, 200);
        $before = [DayCount::mark(), $this->sumOfDays()];
        $this->manyRows(400, 90);
        $raw = $this->raw();
        $crash = true;
        DB::listen(function (QueryExecuted $query) use (&$crash): void {
            if ($crash && preg_match('/^(insert into|update) .agent_activity_day. /', $query->sql)) {
                $crash = false;
                throw new \RuntimeException('gone');
            }
        });
        try {
            DayCount::run();
            $this->fail('It went on.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('gone', $e->getMessage());
        }
        $this->assertEquals($before, [DayCount::mark(), $this->sumOfDays()]);
        $this->assertSame($raw, $this->week());
        DayCount::run();
        $this->assertSame($raw, $this->week());
    }

    public function testDaysAreThoseOfTheServer()
    {
        $this->place('Pacific/Auckland');
        $this->travelTo(Carbon::parse('2026-07-15 13:30:00', 'UTC')); // the 16th, 01:30
        $this->insert(['occurred_at' => Carbon::parse('2026-07-15 11:59:59', 'UTC')]);
        $this->insert(['occurred_at' => Carbon::parse('2026-07-15 12:00:00', 'UTC')]);
        $this->insert(['occurred_at' => Carbon::parse('2026-07-15 12:30:00', 'UTC')]);
        foreach ([false, true] as $counted) {
            $counted && DayCount::run();
            $answer = WeekReport::of(2, ['day'], [], 10, 0);
            $this->assertSame([['2026-07-15', 1], ['2026-07-16', 2]], array_map(static fn($row) => [$row['day'], $row['read']], $answer['resource']));
            $this->assertSame(['2026-07-15', '2026-07-16'], [$answer['meta']['from'], $answer['meta']['to']]);
            $this->assertSame('2026-07-15T11:59:59Z', $answer['resource'][0]['last_at']);
        }
    }

    public function testItBeginsWithTheDaysOneCanAskAbout()
    {
        $this->insert(['occurred_at' => now()->subDays(80)]);
        $this->insert(['occurred_at' => now()->subDays(40)]);
        $id = $this->insert(['occurred_at' => now()->subDays(10)]);
        $this->assertSame($id - 1, DayCount::mark()->last_id);
        $this->assertSame(1, DayCount::run());
        $this->assertSame(1, $this->sumOfDays());
        $this->assertSame(now('UTC')->subDays(31)->format('Y-m-d'), DayCount::since(DayCount::mark()));

        // The numbers go when the calls they are of go.
        config(['df-agents.ledger.retention_days' => 5]);
        DayCount::run();
        $this->assertSame(0, $this->sumOfDays());
        $this->assertSame(now('UTC')->subDays(5)->format('Y-m-d'), DayCount::since(DayCount::mark()));
    }

    public function testNamesThatAreLongerThanTheCountKeeps()
    {
        $long = str_repeat('t', 191);
        $this->insert(['service_name' => str_repeat('s', 100), 'table_name' => $long . 'one']);
        $this->insert(['service_name' => str_repeat('s', 100), 'table_name' => $long . 'two']);
        $this->insert(['service_name' => str_repeat('s', 100), 'table_name' => 'größe ☂']);
        DayCount::run();
        $this->assertSame([2, 1], DB::table(DayCount::TABLE)->orderByDesc('reads')->pluck('reads')->map(static fn($n) => (int)$n)->all());
        $this->assertSame(2, WeekReport::of(7, ['table'], ['table' => $long . 'one'], 10, 0)['resource'][0]['read']);
    }

    public function testTheCommandCounts()
    {
        $id = $this->insert([]);
        $this->assertTrue(CountDays::available());
        $this->assertSame(0, Artisan::call('agents:count-days'));
        $this->assertStringContainsString("up to entry $id.", Artisan::output());
        $this->assertSame(1, $this->sumOfDays());
    }

    public function testTheTablesComeAndGo()
    {
        $migration = include __DIR__ . '/../database/migrations/2026_12_29_000001_create_agent_activity_day_tables.php';
        $migration->up(); // there already
        $migration->down();
        $this->assertFalse(Schema::hasTable(DayCount::TABLE));
        $this->assertFalse(CountDays::available());
        $this->assertSame(0, Artisan::call('agents:count-days'));
        $migration->up();
        $this->assertTrue(CountDays::available());
        $this->assertTrue(Schema::hasIndex(DayCount::TABLE, ['cell'], 'unique'));
    }
}
