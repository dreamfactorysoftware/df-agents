<?php

require_once __DIR__ . '/DayRecords.php';

use DreamFactory\Core\Agents\Http\Middleware\ActivityLedger;
use DreamFactory\Core\Agents\Resources\RequestLog;
use DreamFactory\Core\Agents\Support\DayCount;
use DreamFactory\Core\Agents\Support\OldKeys;
use DreamFactory\Core\Agents\Support\Refusal;
use DreamFactory\Core\Agents\Support\WeekReport;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Utility\JWTUtilities;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Facades\DB;

/** system/request_log?view=week. */
class WeekReportTest extends \DreamFactory\Core\Testing\TestCase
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

    private function log(string $query, int $status = 200): array
    {
        $user = User::whereIsSysAdmin(true)->first();
        $response = $this->ask($query, ['HTTP_X_DREAMFACTORY_SESSION_TOKEN' => JWTUtilities::makeJWTByUser($user->id, $user->email)]);
        $this->assertSame($status, $response->getStatusCode(), $response->getContent());

        return json_decode($response->getContent(), true);
    }

    private function ask(string $query, array $headers = [])
    {
        Session::flush();
        // The access check sets a session option, which PHP reports as too late once a test has printed something.
        $handler = set_error_handler(function (int $level, string $message, ...$place) use (&$handler) {
            return str_contains($message, 'headers have already been sent') || $handler($level, $message, ...$place);
        });
        try {
            return $this->call('GET', "/api/v2/system/request_log?$query", [], [], [], $headers + ['HTTP_ACCEPT' => 'application/json']);
        } finally {
            restore_error_handler();
        }
    }

    public function testShape()
    {
        [$key] = $this->apps;
        $this->insert(['verb' => 'POST', 'status_code' => 201]);
        $this->insert(['verb' => 'GET', 'occurred_at' => $last = now()->subMinutes(2)]);
        $this->insert(['status_code' => 403, 'outcome' => 'refused', 'occurred_at' => now()->subMinutes(4)]);
        $answer = $this->log('view=week');

        $this->assertSame([['caller' => "key:$key", 'role_id' => 4, 'service' => 'claims', 'table' => 'claim', 'read' => 1, 'create' => 1, 'change' => 0,
            'delete' => 0, 'refused' => 1, 'limited' => 0, 'failed' => 0, 'last_at' => $last->utc()->format('Y-m-d\TH:i:s\Z')]], $answer['resource']);
        $this->assertSame(['from', 'to', 'counted_since', 'complete', 'live_from', 'count', 'views'], array_keys($answer['meta']));
        $this->assertSame([now('UTC')->subDays(6)->format('Y-m-d'), now('UTC')->format('Y-m-d'), true, 1],
            [$answer['meta']['from'], $answer['meta']['to'], $answer['meta']['complete'], $answer['meta']['count']]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $answer['meta']['live_from']);
        $this->assertContains('week', $answer['meta']['views']);
        $this->assertContains('week', $this->log('limit=1')['meta']['views']);
        DayCount::run();
        $this->assertSame($answer['resource'], $this->log('view=week')['resource']);
    }

    public function testWhoMayAndWhatIsWrong()
    {
        $this->assertContains($this->ask('view=week')->getStatusCode(), [400, 401, 403]);
        foreach (['days=0', 'days=32', 'days=x', 'by=column', 'by=caller,column', 'by=,', 'limit=0', 'limit=20001', 'offset=-1', 'app_id=x'] as $wrong) {
            $this->log("view=week&$wrong", 400);
        }
        $this->log('limit=201', 400); // as before for the other views
        $this->log('view=week&limit=20000&days=31');
    }

    public function testGroupsAndFilters()
    {
        $this->manyRows(1500);
        $raw = $this->raw();
        $sum = static fn(array $rows) => array_sum(array_map(static fn($row) => array_sum(array_slice($row, 0, 7)), $rows));
        $made = static fn(array $answer) => array_sum(array_map(static fn($row) => array_sum(array_intersect_key($row, array_flip(
            ['read', 'create', 'change', 'delete', 'refused', 'limited', 'failed']))), $answer['resource']));
        $only = static fn(string $pattern) => array_filter($raw, static fn($key) => preg_match($pattern, $key), ARRAY_FILTER_USE_KEY);
        foreach ([false, true] as $counted) {
            $counted && DayCount::run(60, 1000);
            foreach (['caller', 'service', 'table', 'day', 'day,service', 'table,caller'] as $by) {
                $this->assertSame($sum($raw), $made($this->log("view=week&by=$by")), $by);
            }
            $this->assertSame(['service'], array_slice(array_keys($this->log('view=week&by=service')['resource'][0]), 0, -8));
            $this->assertSame(['crm'], array_unique(array_column($this->log('view=week&service=CRM')['resource'], 'service')));
            $this->assertSame($sum($only('/\|crm\|member$/')), $made($this->log('view=week&service=crm&table=member')));
            $this->assertSame($sum($only('/\|5\|/')), $made($this->log('view=week&role_id=5')));
            $this->assertSame($sum($only("/^key:{$this->apps[1]}\\|/")), $made($this->log('view=week&app_id=' . $this->apps[1])));
            $this->assertSame(["person:{$this->person}:4", "person:{$this->person}:5"], array_values(array_filter(
                array_unique(array_column($this->log('view=week&by=caller')['resource'], 'caller')),
                fn($caller) => preg_match("/^person:{$this->person}:[45]/", $caller)
            )));
        }

        $all = $this->log('view=week');
        $pages = [];
        for ($offset = 0; $offset < $all['meta']['count']; $offset += 50) {
            $page = $this->log("view=week&limit=50&offset=$offset");
            $this->assertSame($all['meta']['count'], $page['meta']['count']);
            array_push($pages, ...$page['resource']);
        }
        $this->assertSame($all['resource'], $pages);
    }

    public function testAiChatHasItsOwnName()
    {
        $chat = $this->makeApp('ai-agent-app-role-99999');
        $this->insert(['app_id' => $chat]);
        $this->insert(['app_id' => $this->apps[2], 'agent_id' => 5]);
        $this->assertEqualsCanonicalizing(["chat:$chat", 'agent:5'], array_column($this->log('view=week')['resource'], 'caller'));
    }

    public function testANumberThatWasGivenAgain()
    {
        [$key, $other] = $this->apps;
        DB::table('app')->where('id', $key)->update(['created_date' => now()->subDays(3)]);
        DB::table('user')->where('id', $this->person)->update(['created_date' => now()->subDays(3)]);
        foreach ([$key, $other] as $app) {
            $this->insert(['app_id' => $app, 'occurred_at' => now()->subDays(5)]);
            $this->insert(['app_id' => $app, 'occurred_at' => now()->subDays(1)]);
        }
        $this->insert(['app_id' => null, 'user_id' => $this->person, 'occurred_at' => now()->subDays(5)]);
        $this->insert(['app_id' => null, 'user_id' => $this->person, 'occurred_at' => now()->subDays(1)]);
        // Its old key was of the one before.
        DB::table(OldKeys::TABLE)->insert(['app_id' => $key, 'name' => 'before', 'digest' => str_repeat('a', 64), 'retired_at' => now()->subDays(4)]);
        $this->insert(['app_id' => $key, 'status_code' => 401, 'outcome' => 'refused', 'reason' => Refusal::OLD_KEY, 'occurred_at' => now()->subDay()]);
        foreach ([false, true] as $counted) {
            $counted && DayCount::run();
            $of = array_column($this->log('view=week')['resource'], null, 'caller');
            $this->assertSame([1, 0], [$of["key:$key"]['read'], $of["key:$key"]['refused']]);
            $this->assertSame(2, $of["key:$other"]['read']);
            $this->assertSame(1, $of["person:{$this->person}:4"]['read']);
            $this->assertSame(4, $this->log('view=week&by=service')['resource'][0]['read']);
        }
    }

    public function testTooManyWaitingAreLeftOut()
    {
        $this->insert([]);
        DayCount::run();
        for ($i = 0; $i < 5; $i++) {
            $this->insert(['occurred_at' => now()->subMinutes(3)]);
        }
        $of = static fn(int $most) => WeekReport::of(7, ['caller', 'table'], [], 10, 0, $most);
        $this->assertSame([6, true], [$of(5)['resource'][0]['read'], $of(5)['meta']['complete']]);
        $this->assertSame([1, false], [$of(4)['resource'][0]['read'], $of(4)['meta']['complete']]);
        $this->assertSame(now('UTC')->subMinutes(3)->format('Y-m-d\TH:i'), substr($of(4)['meta']['live_from'], 0, 16));
    }

    public function testBeforeTheMigrations()
    {
        $migration = include __DIR__ . '/../database/migrations/2026_12_29_000001_create_agent_activity_day_tables.php';
        $migration->down();
        try {
            $this->log('view=week', 404);
            $this->assertNotContains('week', $this->log('')['meta']['views']);
        } finally {
            $migration->up();
        }
    }
}
