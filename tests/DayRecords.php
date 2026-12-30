<?php

use DreamFactory\Core\Agents\Http\Middleware\ActivityLedger;
use DreamFactory\Core\Agents\Support\DayCount;
use DreamFactory\Core\Agents\Support\OldKeys;
use DreamFactory\Core\Agents\Support\WeekReport;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Entries of the log for the tests of the count, and the count done by hand. */
trait DayRecords
{
    private const NAMES = 'df_test_agents_days';

    /** @var int[] */
    private array $apps = [];
    private int $person;
    private ?string $placeBefore = null;
    /** The key of the admin interface, when the tests had to make one. */
    private ?int $interface = null;

    private function begin(): void
    {
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        if (!DayCount::available()) {
            Artisan::call('migrate', ['--force' => true, '--realpath' => true, '--path' => realpath(__DIR__ . '/../database/migrations')]);
        }
        $this->clean();
        $this->placeBefore = DB::table('system_custom')->where('name', 'ui_server_address')->value('value');
        foreach (['', '_two', '_three'] as $n) {
            $this->apps[] = $this->makeApp(self::NAMES . $n);
        }
        if (!DB::table('app')->where('name', ActivityLedger::CONSOLE_APP)->exists()) {
            $this->interface = $this->makeApp(ActivityLedger::CONSOLE_APP);
        }
        $this->person = (int)DB::table('user')->insertGetId(['name' => self::NAMES, 'email' => self::NAMES . '@example.org',
            'password' => 'none', 'is_active' => true, 'is_sys_admin' => false, 'created_date' => now()->subYear(), 'last_modified_date' => now()]);
    }

    private function end(): void
    {
        $this->travelBack();
        $this->clean();
        DB::table('app')->where('id', $this->interface ?? 0)->delete();
        DB::table('system_custom')->where('name', 'ui_server_address')->delete();
        if ($this->placeBefore !== null) {
            DB::table('system_custom')->insert(['name' => 'ui_server_address', 'value' => $this->placeBefore, 'created_date' => now(), 'last_modified_date' => now()]);
        }
        // Services close their connections when they go, and need the application for it.
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
    }

    private function clean(): void
    {
        foreach ([ActivityLedger::TABLE, OldKeys::TABLE, DayCount::TABLE, DayCount::MARK] as $table) {
            DB::table($table)->delete();
        }
        DB::table('app')->where('name', 'like', self::NAMES . '%')->orWhere('name', 'ai-agent-app-role-99999')->delete();
        DB::table('user')->where('name', self::NAMES)->delete();
    }

    private function makeApp(string $name): int
    {
        $id = (int)App::create(['name' => $name, 'is_active' => true, 'type' => 0, 'api_key' => bin2hex(random_bytes(32))])->id;
        DB::table('app')->where('id', $id)->update(['created_date' => now()->subYear()]);

        return $id;
    }

    private function place(string $zone): void
    {
        DB::table('system_custom')->where('name', 'ui_server_address')->delete();
        DB::table('system_custom')->insert(['name' => 'ui_server_address', 'value' => json_encode(['timezone' => $zone]),
            'created_date' => now(), 'last_modified_date' => now()]);
    }

    private function insert(array $more): int
    {
        return (int)DB::table(ActivityLedger::TABLE)->insertGetId($more + ['trace_id' => 'some-trace', 'service_name' => 'claims', 'table_name' => 'claim',
            'verb' => 'GET', 'status_code' => 200, 'outcome' => 'ok', 'app_id' => $this->apps[0], 'role_id' => 4, 'occurred_at' => now()->subMinutes(5)]);
    }

    /** Calls of all kinds, also those that do not count, in no order of time. */
    private function manyRows(int $number, int $olderThan = 120): void
    {
        mt_srand(4711 + $number);
        $of = static fn(array $values) => $values[mt_rand(0, count($values) - 1)];
        $admin = (int)User::whereIsSysAdmin(true)->value('id');
        $interface = (int)DB::table('app')->where('name', ActivityLedger::CONSOLE_APP)->value('id');
        $rows = [];
        for ($i = 0; $i < $number; $i++) {
            [$app, $user, $agent] = $of([[$this->apps[0], null, null], [$this->apps[1], $this->person, null], [$this->apps[2], null, 5],
                [null, $this->person, null], [null, $admin, null], [null, null, null], [$interface, $admin, null], [$interface, $this->person, null]]);
            $status = $of([200, 200, 200, 201, 403, 401, 429, 404, 500, 400]);
            $rows[] = ['trace_id' => "t$i", 'service_name' => $of(['claims', 'crm']), 'table_name' => $of([null, 'claim', 'member', 'payment']),
                'verb' => $of(['GET', 'GET', 'GET', 'POST', 'PUT', 'PATCH', 'DELETE']), 'status_code' => $status,
                // entries from before the outcome was kept have none
                'outcome' => $of([null, $status === 400 ? 'refused' : \DreamFactory\Core\Agents\Support\CallOutcome::fromStatus($status)]),
                'app_id' => $app, 'user_id' => $user, 'agent_id' => $agent, 'role_id' => $of([null, 4, 5]), 'console' => mt_rand(0, 9) === 0,
                'not_interface' => $app === $interface && $user !== $admin ? true : null,
                'occurred_at' => now()->subSeconds(mt_rand($olderThan, 9 * 86400))];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table(ActivityLedger::TABLE)->insert($chunk);
        }
    }

    /** The same numbers from every entry of the log, one by one. */
    private function raw(int $days = 7): array
    {
        $interface = (int)DB::table('app')->where('name', ActivityLedger::CONSOLE_APP)->value('id');
        $admins = User::whereIsSysAdmin(true)->pluck('id')->all();
        $from = Carbon::now('UTC')->subDays($days - 1)->startOfDay();
        $madeAt = static fn(string $table) => DB::table($table)->pluck('created_date', 'id')->map(static fn($at) => Carbon::parse($at)->utc()->startOfDay());
        [$apps, $people] = [$madeAt('app'), $madeAt('user')];
        $found = [];
        foreach (DB::table(ActivityLedger::TABLE)->get() as $row) {
            // The number of a key or of somebody who came later.
            $person = $row->app_id === null || (int)$row->app_id === $interface ? $row->user_id : null;
            if (($row->app_id && Carbon::parse($row->occurred_at)->lt($apps[$row->app_id])) || ($person && Carbon::parse($row->occurred_at)->lt($people[$person]))) {
                continue;
            }
            if ($row->console || ($row->app_id !== null && (int)$row->app_id === $interface && !$row->not_interface) || Carbon::parse($row->occurred_at)->lt($from)) {
                continue;
            }
            $caller = match (true) {
                $row->agent_id !== null => "agent:$row->agent_id",
                $row->app_id !== null && (int)$row->app_id !== $interface => "key:$row->app_id",
                $row->user_id === null => 'nokey',
                in_array($row->user_id, $admins) => 'admins',
                default => "person:$row->user_id:" . (int)$row->role_id,
            };
            $status = (int)$row->status_code;
            $outcome = $row->outcome ?? match (true) {
                $status < 400 => 'ok', $status === 401, $status === 403 => 'refused', $status === 429 => 'limited', default => 'failed',
            };
            $of = &$found["$caller|$row->role_id|$row->service_name|$row->table_name"];
            $of ??= array_fill(0, 7, 0) + [7 => ''];
            $of[match ([$outcome, $row->verb]) {
                ['ok', 'GET'] => 0, ['ok', 'POST'] => 1, ['ok', 'PUT'], ['ok', 'PATCH'] => 2, ['ok', 'DELETE'] => 3,
                default => ['refused' => 4, 'limited' => 5, 'failed' => 6][$outcome],
            }]++;
            $of[7] = max($of[7], Carbon::parse($row->occurred_at)->utc()->format('Y-m-d\TH:i:s\Z'));
            unset($of);
        }
        ksort($found, SORT_STRING);

        return $found;
    }

    private function week(int $days = 7): array
    {
        $found = [];
        foreach (WeekReport::of($days, ['caller', 'table'], [], 20000, 0)['resource'] as $row) {
            $found["$row[caller]|$row[role_id]|$row[service]|$row[table]"] = array_values(array_slice($row, 4));
        }
        ksort($found, SORT_STRING);

        return $found;
    }

    private function reads(): int
    {
        return array_sum(array_column(WeekReport::of(31, ['day'], [], 100, 0)['resource'], 'read'));
    }

    /** All calls that are counted. */
    private function sumOfDays(): int
    {
        return (int)DB::table(DayCount::TABLE)->selectRaw('sum(' . implode(' + ', array_map([DayCount::class, 'quoted'], DayCount::NUMBERS)) . ') as n')->value('n');
    }
}
