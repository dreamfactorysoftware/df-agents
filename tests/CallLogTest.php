<?php

use DreamFactory\Core\Agents\Http\Middleware\ActivityLedger;
use DreamFactory\Core\Agents\Support\CallLog;
use DreamFactory\Core\Agents\Support\Refusal;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Utility\FilterValues;
use DreamFactory\Core\Utility\JWTUtilities;
use DreamFactory\Core\Utility\LogContext;
use DreamFactory\Core\Utility\Session;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** From a call in the request log to its lines in the application log, and to no others. */
class CallLogTest extends \DreamFactory\Core\Testing\TestCase
{
    const TRACE = 'one-id-of-a-client';

    private string $file;

    public function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        DB::table(ActivityLedger::TABLE)->delete();
        $this->file = sys_get_temp_dir() . '/call-log-test.log';
        @unlink($this->file);
        config(['logging.default' => 'stack', 'logging.channels.stack' => ['driver' => 'stack', 'channels' => ['of_test']],
            'logging.channels.of_test' => ['driver' => 'single', 'path' => $this->file, 'level' => 'debug']]);
        Log::forgetChannel('stack');
        Log::forgetChannel('of_test');
    }

    public function tearDown(): void
    {
        DB::table(ActivityLedger::TABLE)->delete();
        foreach (glob(sys_get_temp_dir() . '/call-log-test*.log') as $file) {
            unlink($file);
        }
        TraceId::reset();
        Context::flush();
        Session::flush();
        // services close their connection when they go, which needs the application
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    /** One call through the recorder, and its row. */
    private function pass(int $status, ?callable $during = null, string $trace = self::TRACE): object
    {
        Session::flush();
        Session::put('user.id', 1); // of calls without anybody, only some are recorded
        TraceId::reset();
        $request = Request::create('/api/v2/shop/_table/orders', 'GET', [], [], [], ['HTTP_X_DREAMFACTORY_TRACE_ID' => $trace]);
        $this->app->instance('request', $request);
        LogContext::begin();
        $recorder = new ActivityLedger();
        $response = $recorder->handle($request, function (Request $request) use ($status, $during) {
            ActivityLedger::admitted($request);
            $during && $during();

            return new Response('', $status);
        });
        $recorder->terminate($request, $response);
        usleep(2000); // the next call begins in another millisecond

        return DB::table(ActivityLedger::TABLE)->orderByDesc('id')->first();
    }

    private function messages(object $row): array
    {
        return array_column(CallLog::of((int) $row->id, null)[0], 'message');
    }

    public function testEachCallHasItsOwnLinesAlsoWithTheSameNumber(): void
    {
        $first = $this->pass(500, fn () => Log::error("Script stopped.\n#0 somewhere"));
        $second = $this->pass(500, function () { Log::info('Before.'); Log::error('Database is down.'); });
        $third = $this->pass(200);

        $this->assertSame(['Script stopped. #0 somewhere'], $this->messages($first));
        $this->assertSame(['Before.', 'Database is down.'], $this->messages($second));
        $this->assertSame([], $this->messages($third));
        [, $meta] = CallLog::of((int) $second->id, null);
        $this->assertSame([CallLog::FOUND, 1, true, self::TRACE], [$meta['state'], $meta['first_error'], $meta['recorded'], $meta['trace_id']]);
        $this->assertSame(CallLog::NONE, CallLog::of((int) $third->id, null)[1]['state']);

        // the number stands for all of them
        [$lines, $meta] = CallLog::of(null, self::TRACE);
        $this->assertSame([3, null], [count($lines), $meta['id']]);
    }

    public function testAFailedCallWithoutAWordGetsItsLine(): void
    {
        $this->assertSame(['GET shop/_table/orders failed with 503.'], $this->messages($this->pass(503)));
        $this->assertSame([], $this->messages($this->pass(404)));
    }

    public function testASlowCallGetsItsLine(): void
    {
        config(['df-agents.ledger.slow_ms' => 20]);
        $lines = $this->messages($this->pass(200, fn () => usleep(30000)));
        $this->assertCount(1, $lines);
        $this->assertStringStartsWith('GET shop/_table/orders took ', $lines[0]);

        config(['df-agents.ledger.slow_ms' => 0]);
        $this->assertSame([], $this->messages($this->pass(200, fn () => usleep(30000))));
    }

    public function testLinesHaveNoValues(): void
    {
        $row = $this->pass(500, fn () => Log::error("Duplicate entry 'a@b.example' for key 'mail'"));

        $this->assertStringNotContainsString('a@b.example', json_encode(CallLog::of((int) $row->id, null)));
    }

    public function testAMessageThatQuotesAMarkIsNotALineOfThatCall(): void
    {
        $row = $this->pass(200);
        $this->pass(200, fn () => Log::error('He sent {"request":"' . self::TRACE . '","started":' . $row->started_ms . '}'), 'another-client-id');

        $this->assertSame(CallLog::NONE, CallLog::of((int) $row->id, null)[1]['state']);
    }

    public function testWhatCannotBeFoundSaysWhy(): void
    {
        $this->assertSame(CallLog::NOT_RECORDED, CallLog::of(null, 'never-seen-here')[1]['state']);
        $this->assertSame(CallLog::NOT_RECORDED, CallLog::of(987654321, null)[1]['state']);

        $row = $this->pass(200);
        DB::table(ActivityLedger::TABLE)->where('id', $row->id)->update(['started_ms' => null]);
        $this->assertSame(CallLog::NOT_MARKED, CallLog::of((int) $row->id, null)[1]['state']);

        $row = $this->pass(200);
        config(['logging.channels.of_test.driver' => 'syslog']);
        $this->assertSame(CallLog::ELSEWHERE, CallLog::of((int) $row->id, null)[1]['state']);

        config(['logging.channels.of_test.driver' => 'daily']);
        $this->assertSame('call-log-test-' . now()->format('Y-m-d') . '.log', CallLog::of((int) $row->id, null)[1]['file']);
        DB::table(ActivityLedger::TABLE)->where('id', $row->id)->update(['occurred_at' => now()->subDays(40)]);
        $this->assertSame(CallLog::TOO_OLD, CallLog::of((int) $row->id, null)[1]['state']);
    }

    private function answer(string $query): array
    {
        Session::flush();
        TraceId::reset();
        $user = User::whereIsSysAdmin(true)->first();
        $answer = @$this->call('GET', "/api/v2/system/request_log?$query", [], [], [], [
            'HTTP_X_DREAMFACTORY_SESSION_TOKEN' => JWTUtilities::makeJWTByUser($user->id, $user->email),
        ]);

        return [$answer->getStatusCode(), json_decode($answer->getContent(), true)];
    }

    public function testTheAnswers(): void
    {
        $row = $this->pass(500, fn () => Log::error('Stopped.'));
        [$status, $answer] = $this->answer("view=log&id=$row->id");
        $this->assertSame([200, 'Stopped.', 'error', 'found'], [$status, $answer['resource'][0]['message'], $answer['resource'][0]['level'], $answer['meta']['state']]);
        $this->assertSame('not_recorded', $this->answer('view=log&trace_id=never-seen-here')[1]['meta']['state']);
        $this->assertSame(400, $this->answer('view=log')[0]);
        $this->assertSame(400, $this->answer("view=log&id=$row->id&trace_id=" . self::TRACE)[0]);
    }

    public function testSlowCallsTheLongestFirst(): void
    {
        $ids = [];
        foreach ([900, 5000, 1000, 7000] as $ms) {
            $ids[$ms] = (int) $this->pass($ms === 7000 ? 500 : 200)->id;
            DB::table(ActivityLedger::TABLE)->where('id', $ids[$ms])->update(['duration_ms' => $ms]);
        }
        $listed = fn (string $query) => array_column($this->answer($query)[1]['resource'], 'id');

        $this->assertSame([$ids[7000], $ids[5000], $ids[1000]], $listed('slow=true'));
        $this->assertSame([$ids[7000], $ids[5000]], $listed('slow=1001'));
        $this->assertSame([$ids[5000]], $listed('slow=1001&outcome=ok'));
        $this->assertCount(4, $listed('slow=false&service=shop'));
        $this->assertNull($this->answer('slow=true&limit=1')[1]['meta']['next_before']);
    }

    public function testRefusalsForAValueOfTheCaller(): void
    {
        $why = fn (string $end) => Refusal::after("Access to shop/_table/orders $end")->reason;

        $this->assertSame(Refusal::NEEDS_PERSON, $why(FilterValues::NEEDS_PERSON));
        $this->assertSame(Refusal::NO_VALUE, $why(FilterValues::NO_VALUE));
        $this->assertSame(Refusal::OTHER, $why('was stopped.'));
    }
}
