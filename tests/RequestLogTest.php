<?php

use DreamFactory\Core\Agents\Http\Middleware\ActivityLedger;
use DreamFactory\Core\Agents\Models\Agent;
use DreamFactory\Core\Agents\Support\OldKeys;
use DreamFactory\Core\Agents\Support\NoRows;
use DreamFactory\Core\Agents\Support\PersonalFields;
use DreamFactory\Core\Agents\Support\Reads;
use DreamFactory\Core\Agents\Support\ToolCallNotes;
use DreamFactory\Core\McpServer\Models\McpRequestLog;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\RoleServiceAccess;
use DreamFactory\Core\Models\Service;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Utility\JWTUtilities;
use DreamFactory\Core\Utility\Session;
use DreamFactory\Core\Utility\TestMark;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The activity ledger records every call with how it ended, and
 * system/request_log reads it back.
 */
class RequestLogTest extends \DreamFactory\Core\Testing\TestCase
{
    const NAME = 'df_test_agents_log';
    const TABLE = 'df_test_agents_log_items';
    const OWNERS = 'df_test_agents_log_owners';

    private Role $role;
    private App $key;

    public function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->cleanup();
        if (Schema::hasTable('dm_setting')) {
            // Somebody said what new keys get: with df-masking the first key would get covered values.
            DB::table('dm_setting')->updateOrInsert(['name' => 'defaults_answered'], ['value' => 'true', 'updated_at' => now()]);
        }
        Cache::flush();

        $this->service = $this->makeService();

        $this->role = Role::create(['name' => static::NAME, 'is_active' => true]);
        $this->allow($this->role, '_table/' . static::TABLE . '/*');
        $this->key = $this->makeKey(static::NAME, $this->role->id);
        $this->made('app', $this->key->id, 24 * 365);
        DB::table(ActivityLedger::TABLE)->delete();
        DB::table(OldKeys::TABLE)->delete();
        Session::flush();
    }

    public function tearDown(): void
    {
        $this->cleanup();
        // Services close their connections when they go, and need the application for it.
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    private function cleanup(): void
    {
        foreach (Agent::whereName(static::NAME)->get() as $agent) {
            $agent->delete();
        }
        foreach (App::where('name', 'like', static::NAME . '%')->get() as $app) {
            $app->delete();
        }
        Role::whereName(static::NAME)->delete();
        Service::whereName(static::NAME)->delete();
        if (is_file($this->file())) {
            unlink($this->file());
        }
    }

    /** A database service with one table in a file of its own, whatever the system database is. */
    private function makeService(): Service
    {
        $file = $this->file();
        touch($file);
        config(['database.connections.' . static::NAME => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']]);
        $database = DB::connection(static::NAME);
        $database->getSchemaBuilder()->create(static::TABLE, function ($t) {
            $t->increments('id');
            $t->string('name');
        });
        // A second table with a relation to the first, which the role does not cover.
        $database->statement(
            'create table ' . static::OWNERS . ' (id integer primary key, item_id integer references ' . static::TABLE . '(id))'
        );
        $database->table(static::TABLE)->insert([['name' => 'Quillfeather'], ['name' => 'Smith'], ['name' => 'Jones']]);
        DB::purge(static::NAME);

        return Service::create([
            'name' => static::NAME, 'label' => static::NAME, 'type' => 'sqlite', 'is_active' => true, 'config' => ['database' => $file],
        ]);
    }

    private function file(): string
    {
        return sys_get_temp_dir() . '/' . static::NAME . '.sqlite';
    }

    private function makeKey(string $name, ?int $roleId = null): App
    {
        return App::create([
            'name' => $name, 'is_active' => true, 'type' => 0, 'role_id' => $roleId, 'api_key' => $this->newKey(),
        ]);
    }

    private function made(string $table, int $id, int $hoursAgo): void
    {
        DB::table($table)->where('id', $id)->update(['created_date' => now()->subHours($hoursAgo)]);
    }

    /** A key of its own for every app, however fast the tests run. */
    private function newKey(): string
    {
        return bin2hex(random_bytes(32));
    }

    private function allow(Role $role, string $component): void
    {
        RoleServiceAccess::create([
            'role_id'        => $role->id,
            'service_id'     => $this->service->id,
            'component'      => $component,
            'verb_mask'      => 1,
            'requestor_mask' => 3,
            'filters'        => [],
            'filter_op'      => 'AND',
        ]);
    }

    /** One call, and the row it left (null when none). */
    private function record(?string $key, string $path = '', string $verb = 'GET', array $headers = [], ?array $body = null): ?object
    {
        $before = (int) DB::table(ActivityLedger::TABLE)->max('id');
        $this->send($verb, '/api/v2/' . static::NAME . '/_table/' . ($path ?: static::TABLE), $key, $headers, $body);
        $rows = DB::table(ActivityLedger::TABLE)->where('id', '>', $before)->get();
        $this->assertLessThanOrEqual(1, $rows->count(), 'more than one row for a call');

        return $rows->first();
    }

    private function send(string $verb, string $uri, ?string $key = null, array $headers = [], ?array $body = null)
    {
        Session::flush();
        TraceId::reset();
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach (array_filter(['X-DreamFactory-API-Key' => $key]) + $headers as $name => $value) {
            $server['HTTP_' . strtoupper(strtr($name, '-', '_'))] = $value;
        }

        // auth_check sets a session option, which PHP reports as too late once a
        // test class has printed something.
        $handler = set_error_handler(function (int $level, string $message, ...$place) use (&$handler) {
            return str_contains($message, 'headers have already been sent') || $handler($level, $message, ...$place);
        });
        try {
            return $this->call($verb, $uri, [], [], [], $server, $body ? json_encode($body) : null);
        } finally {
            restore_error_handler();
        }
    }

    /** A call without credentials through the recorder alone, answered with $status. */
    private function pass(int $status, array $server = [], bool $admitted = false, array $attributes = []): void
    {
        Session::flush();
        $request = Request::create('/api/v2/' . static::NAME . '/_table/' . static::TABLE, 'GET', [], [], [], $server);
        $request->attributes->add($attributes);
        $recorder = new ActivityLedger();
        $response = $recorder->handle($request, function (Request $request) use ($status, $admitted) {
            if ($admitted) {
                ActivityLedger::admitted($request);
            }

            return new Response('', $status);
        });
        $recorder->terminate($request, $response);
    }

    /** A row as recorders have written it from the start, or with the columns in $more. */
    private function insertRow(array $more = []): int
    {
        return DB::table(ActivityLedger::TABLE)->insertGetId($more + [
            'trace_id' => 'some-trace', 'service_name' => 'other', 'verb' => 'GET', 'status_code' => 200, 'occurred_at' => now(),
        ]);
    }

    /** system/request_log as the first administrator. */
    private function log(string $query = '', int $status = 200): array
    {
        $response = $this->send('GET', '/api/v2/system/request_log?' . $query, null, $this->admin());
        $this->assertSame($status, $response->getStatusCode(), $response->getContent());

        return json_decode($response->getContent(), true);
    }

    /** What the admin interface sends with a test. */
    private function mark(): array
    {
        return [TestMark::HEADER => TestMark::make((int) User::whereIsSysAdmin(true)->value('id'))];
    }

    private function admin(): array
    {
        $user = User::whereIsSysAdmin(true)->first();

        return ['X-DreamFactory-Session-Token' => JWTUtilities::makeJWTByUser($user->id, $user->email)];
    }

    public function testAllowedCall()
    {
        $row = $this->record($this->key->api_key, static::TABLE . '?fields=id&filter=' . rawurlencode("name = 'Quillfeather'"));

        $this->assertNotNull($row);
        $this->assertSame('ok', $row->outcome);
        $this->assertNull($row->reason);
        $this->assertNull($row->error);
        $this->assertSame(200, (int) $row->status_code);
        $this->assertSame(1, (int) $row->row_count);
        $this->assertSame('fields=id; filter=name = ?', $row->query_shape);
        $this->assertSame(static::NAME, $row->caller);
        $this->assertSame('127.0.0.1', $row->client_ip);
        $this->assertSame($this->key->id, (int) $row->app_id);
        $this->assertSame($this->role->id, (int) $row->role_id);
        $this->assertSame(static::TABLE, $row->table_name);
        $this->assertStringNotContainsString('Quillfeather', json_encode($row));
    }

    public function testTableTheRoleDoesNotCover()
    {
        $row = $this->record($this->key->api_key, 'user');

        $this->assertSame(['refused', 'not_allowed'], [$row->outcome, $row->reason]);
        $this->assertSame([$this->key->id, $this->role->id, 'user'], [(int) $row->app_id, (int) $row->role_id, $row->table_name]);
        $this->assertNull($row->error);
    }

    public function testRefusedCallNamesWhatTheRoleDoesNotCover()
    {
        // In the path.
        $row = $this->record($this->key->api_key, 'user');
        $this->assertSame([static::NAME, 'user'], [$row->refused_service, $row->refused_table]);

        // Reached through a relation, with a key and as a person.
        $related = static::TABLE . '?related=' . static::OWNERS . '_by_item_id';
        $row = $this->record($this->key->api_key, $related);
        $this->assertSame(['refused', 'not_allowed', static::TABLE], [$row->outcome, $row->reason, $row->table_name]);
        $this->assertSame([static::NAME, static::OWNERS], [$row->refused_service, $row->refused_table]);

        $entry = $this->log('outcome=refused&limit=1')['resource'][0];
        $this->assertSame([static::TABLE, static::NAME, static::OWNERS], [
            $entry['table'], $entry['refused_service'], $entry['refused_table'],
        ]);
        $entry = $this->log('view=summary&table=' . static::TABLE)['resource'][0];
        $this->assertSame([static::NAME, static::OWNERS], [$entry['last_refused_service'], $entry['last_refused_table']]);

        // Covered now.
        $this->allow($this->role, '_table/' . static::OWNERS . '/*');
        Cache::flush();
        $row = $this->record($this->key->api_key, $related);
        $this->assertSame(['ok', null, null], [$row->outcome, $row->refused_service, $row->refused_table]);

        // Refused for who sent it, a call has no such table.
        $this->key->update(['is_active' => false]);
        $row = $this->record($this->key->api_key);
        $this->assertSame(['key_off', null, null], [$row->reason, $row->refused_service, $row->refused_table]);
    }

    public function testPersonalDataFieldsOfTheAnswer()
    {
        foreach ([
            null,
            ['masked' => [], 'real' => []],
            ['masked' => ['ssn', 'e_mail'], 'real' => []],
            ['masked' => ['ssn'], 'real' => ['phone']],
            ['real' => array_map(fn (int $i) => "field_$i", range(1, 30))],
            'ssn',
        ] as $fields) {
            $this->pass(200, [], true, [PersonalFields::ATTRIBUTE => $fields]);
            $this->travel(61)->seconds();
        }

        $found = fn (string $query) => array_map(
            fn (array $call) => [$call['masked_fields'], $call['real_fields'] === null ? null : count($call['real_fields'])],
            $this->log($query)['resource']
        );
        $this->assertSame(
            [[null, null], [[], 20], [['ssn'], 1], [['ssn', 'e_mail'], 0], [[], 0], [null, null]],
            $found('')
        );
        $this->assertSame([[['ssn'], 1], [['ssn', 'e_mail'], 0]], $found('personal=masked'));
        $this->assertSame([[[], 20], [['ssn'], 1]], $found('personal=real'));
        $this->assertSame([[[], 20]], $found('personal=real&limit=1'));
        $this->assertSame([[[], 20], [['ssn'], 1]], $found('personal=real&outcome=ok&console=false'));
        $this->assertSame([], $found('personal=real&console=true'));
        $this->assertSame([], $found('personal=real&outcome=failed'));
        $this->assertSame(['phone'], $this->log('personal=masked&limit=1')['resource'][0]['real_fields']);
        $this->assertCount(3, $this->log('personal=any')['resource']);
        $this->assertCount(1, $this->log('personal=none')['resource']);
        $this->assertCount(2, $this->log('personal=not_known')['resource']);
        $this->log('personal=maybe', 400);
    }

    public function testCoveredColumnsOfACallThatFoundNothing()
    {
        $said = ['filter' => ['amount'], 'compared' => ['email'], 'link' => [['related' => 'orders_by_customer_id', 'column' => 'customer_id']]];
        $empty = ['filter' => [], 'compared' => [], 'link' => []];
        foreach ([$said, $empty, null, ['filter' => ['amount', '', 7, 'amount'], 'link' => [['related' => 'x'], 'y']]] as $each) {
            $this->pass(200, [], true, [NoRows::ATTRIBUTE => $each]);
            $this->travel(61)->seconds();
        }
        $found = fn () => array_column($this->log('')['resource'], 'no_rows');
        $this->assertSame([['filter' => ['amount']] + $empty, null, null, $said], $found());

        // Before the migration, calls are kept as they were.
        Schema::table(ActivityLedger::TABLE, fn ($table) => $table->dropColumn(ActivityLedger::NO_ROWS));
        $this->pass(200, [], true, [NoRows::ATTRIBUTE => $said]);
        $this->assertSame([null, null, null, null, null], $found());
    }

    public function testMaskedFieldsThatNothingCameOf()
    {
        foreach ([
            ['masked' => ['ssn', 'city'], 'real' => ['phone'], 'none' => ['city', 'phone']],
            ['masked' => ['ssn'], 'real' => [], 'none' => []],
            ['masked' => ['ssn'], 'real' => []],
            ['masked' => [], 'real' => ['phone'], 'none' => []],
        ] as $fields) {
            $this->pass(200, [], true, [PersonalFields::ATTRIBUTE => $fields]);
            $this->travel(61)->seconds();
        }
        $none = fn () => array_column($this->log('')['resource'], 'none_fields');
        $this->assertSame([null, null, [], ['city']], $none());

        // Before the migration, calls are kept as they were.
        Schema::table(ActivityLedger::TABLE, fn ($table) => $table->dropColumn(ActivityLedger::NONE_FIELDS));
        $this->pass(200, [], true, [PersonalFields::ATTRIBUTE => ['masked' => ['ssn'], 'real' => [], 'none' => ['ssn']]]);
        $this->assertSame([null, null, null, null, null], $none());
        $this->assertSame(['ssn'], $this->log('limit=1')['resource'][0]['masked_fields']);
    }

    public function testReadsOfOneColumn()
    {
        $row = fn (string $table, array $masked, array $real, array $more = []) => $this->insertRow($more + [
            'service_name' => 'claims', 'table_name' => $table, 'resource' => "_table/$table", 'app_id' => $this->key->id, 'outcome' => 'ok',
            'masked_fields' => json_encode($masked), 'real_fields' => json_encode($real), 'personal' => ($masked ? 1 : 0) + ($real ? 2 : 0),
        ]);
        $many = fn (int $n) => array_map(fn (int $i) => "field_$i", range(1, $n));
        $real = $row('members', [], ['ssn', 'name']);
        $masked = $row('members', ['ssn'], ['name']);
        $related = $row('claims', [], ['amount', 'members_by_member_id.ssn']);
        $deeper = $row('payments', ['claims_by_claim_id.members_by_member_id.ssn'], []);
        $wide = $row('members', [], [...$many(150), 'ssn']);
        $row('members', [], ['name']);
        $row('claims', [], ['ssn', 'members_by_member_id.ssn_note', 'old_members_by_member_id.ssn']);
        $row('members', [], []);
        $row('members', [], ['ssn'], ['service_name' => 'other']);
        $tried = $row('members', [], ['ssn'], ['console' => true]);
        $old = $this->insertRow(['service_name' => 'claims', 'table_name' => 'members', 'resource' => '_table/members']);
        $full = $row('members', [], $many(20));
        $written = $this->insertRow(['service_name' => 'claims', 'table_name' => 'members', 'resource' => '_table/members', 'verb' => 'POST']);
        $refused = $this->insertRow(['service_name' => 'claims', 'table_name' => 'members', 'resource' => '_table/members', 'status_code' => 401, 'outcome' => 'refused']);

        $column = 'service=claims&table=members&column=ssn&outcome=ok&console=false';
        $ids = fn (string $query) => array_column($this->log($query)['resource'], 'id');
        $this->assertSame([$wide, $deeper, $related, $masked, $real], $ids($column));
        $this->assertSame([$wide, $related, $real], $ids("$column&personal=real"));
        $this->assertSame([$deeper, $masked], $ids("$column&personal=masked"));
        $this->assertSame([$wide, $deeper, $related, $masked, $real], $ids(str_replace(['members', 'ssn'], ['MEMBERS', 'SSN'], $column)));
        $this->assertSame([$full, $old], $ids("$column&personal=not_known"));
        $this->assertSame([$tried], $ids('service=claims&table=members&column=ssn&console=true'));
        $this->assertSame([], $ids("$column&app_id=0"));
        $this->assertSame([$refused, $written, $old], $ids('app_id=0'));

        // The same number in the totals, and wherever another package asks for it.
        $summary = $this->log("view=summary&$column&personal=real")['resource'];
        $this->assertSame([3, 1], [array_sum(array_column($summary, 'ok')), array_sum(array_column($summary, 'tests'))]);
        $this->assertSame(3, Reads::ofColumn(Reads::counted(DB::table(ActivityLedger::TABLE)), 'Claims', 'members', 'ssn', 'real')->count());
        $this->assertCount(20, $this->log("$column&limit=1")['resource'][0]['real_fields'], 'the first names only');

        $this->log('column=ssn', 400);
        $this->log('column=ssn&service=claims', 400);
        $this->log('service=claims&table=members&column=ssn&personal=none', 400);
        $this->assertNotNull($this->log()['meta']['fields_since']);
    }

    public function testOneColumnWithSignsInItsName()
    {
        foreach (['50%_x', '50ab_x', 'a"b\\c', 'straße', 'home.city', 'a[bc]d', 'abd', 'ÄNDERUNG'] as $name) {
            $this->insertRow(['service_name' => 'claims', 'table_name' => 'odd', 'resource' => '_table/odd', 'outcome' => 'ok', 'personal' => 2,
                'masked_fields' => '[]', 'real_fields' => PersonalFields::write([$name])]);
        }
        foreach (['50%_x', 'a"b\\c', 'Straße', 'home.city', 'a[bc]d', 'Änderung'] as $name) {
            $this->assertCount(1, $this->log('service=claims&table=odd&column=' . urlencode($name))['resource'], $name);
        }
        $this->assertSame([], $this->log('service=claims&table=odd&column=city')['resource']);
    }

    public function testReadsOfAdministrators()
    {
        $admin = User::whereIsSysAdmin(true)->value('id');
        $own = $this->insertRow(['user_id' => $admin, 'outcome' => 'ok']);
        $withKey = $this->insertRow(['user_id' => $admin, 'app_id' => $this->key->id, 'outcome' => 'ok']);
        $key = $this->insertRow(['app_id' => $this->key->id, 'outcome' => 'ok']);
        $ids = fn (string $query) => array_column($this->log($query)['resource'], 'id');
        $this->assertSame([$withKey, $own], $ids('admins=true'));
        $this->assertSame([$key], $ids('admins=false'));
        $this->assertSame([$key], $ids("admins=false&app_id={$this->key->id}"));
        $this->assertSame([$own], $ids('admins=true&app_id=0'));
    }

    public function testAskingWhetherARoleMayWrite()
    {
        $console = $this->mark();
        $this->assertSame('refused', $this->record($this->key->api_key, '', 'POST', $console)->outcome);
        $this->allow($this->role, '_table/' . static::TABLE);
        RoleServiceAccess::whereRoleId($this->role->id)->update(['verb_mask' => 31]);
        Cache::flush();
        $this->record($this->key->api_key, '', 'POST', $console);
        $this->record($this->key->api_key, '', 'POST');
        $this->record($this->key->api_key, '', 'POST', $console, ['resource' => [['no_such_field' => 1]]]);
        $this->record($this->key->api_key, '', 'GET', $console);

        $calls = $this->log()['resource'];
        $this->assertSame([null, null, null, 'allowed', 'refused'], array_column($calls, 'write_check'));
        $this->assertSame('failed', $calls[3]['outcome'], 'as it always was');
        $this->assertSame(['allowed', 'refused'], array_column($this->log('write_check=true')['resource'], 'write_check'));
        $failed = $this->log('outcome=failed&write_check=false')['resource'];
        $this->assertCount(2, $failed);
        $this->assertSame([null, null], array_column($failed, 'write_check'));
        // The outcomes add up to all of them, and each is what the list has.
        foreach (['', '&write_check=false', '&write_check=true'] as $filter) {
            $counts = array_map(fn (array $c) => $c['calls'], $this->log("counts=true$filter")['meta']['counts']);
            $this->assertSame($counts['all'], array_sum(array_diff_key($counts, ['all' => 1])));
            foreach (array_diff_key($counts, ['all' => 1]) as $outcome => $n) {
                $this->assertCount($n, $this->log("outcome=$outcome$filter")['resource'], $outcome . $filter);
            }
        }
    }

    public function testAdministratorsReadingInTheAdminInterfaceIsALookup()
    {
        $person = User::whereIsSysAdmin(true)->first();
        $console = $this->mark();
        $admin = App::whereName(ActivityLedger::CONSOLE_APP)->value('api_key');
        $this->record($admin, '', 'GET', $this->admin());
        // From before there were marks: labelled, and without the trace id of a test.
        $this->insertRow([
            'user_id' => $person->id, 'console' => true, 'outcome' => 'ok', 'service_name' => static::NAME, 'table_name' => static::TABLE,
        ]);
        $this->record(null, '', 'GET', $this->admin());
        $this->record($this->key->api_key, '', 'GET', $console);
        $this->record($this->key->api_key);

        $lookups = fn (string $query) => array_column($this->log($query)['resource'], 'lookup');
        $this->assertSame([false, false, false, true, true], $lookups(''));
        $this->assertSame([false, false, false], $lookups('lookup=false'));
        $this->assertSame([true, true], $lookups('lookup=true'));

        $summary = fn (string $query) => array_map(
            fn (array $entry) => [$entry['caller'], $entry['ok'], $entry['tests'], $entry['lookup']],
            $this->log('view=summary' . $query)['resource']
        );
        $all = $summary('');
        $this->assertCount(3, $all);
        $this->assertContains([static::NAME, 1, 1, false], $all);
        $this->assertContains([$person->name, 1, 0, false], $all);
        $this->assertContains([$person->name, 0, 0, true], $all);
        $this->assertCount(2, $summary('&lookup=false'));
        $this->assertContains([$person->name, 1, 0, false], $summary('&lookup=false'));
        $this->assertCount(2, $summary('&user_id=' . $person->id . '&verb=get'));
        $this->assertCount(0, $summary('&user_id=' . $person->id . '&verb=post'));
    }

    public function testWhatAnAdministratorTriesIsATestWhateverItSends()
    {
        $key = App::whereName(ActivityLedger::CONSOLE_APP)->value('api_key');
        foreach ([$key, null] as $with) {
            $this->record($with, '', 'GET', $this->admin());
            $this->record($with, '', 'GET', $this->mark() + $this->admin());
        }
        $this->assertSame(['test', 'real', 'test', 'read'], array_column($this->log('')['resource'], 'kind'));
        $this->assertCount(2, $this->log('kind=test')['resource']);
    }

    public function testOnlyReadingIsALookup()
    {
        $row = [
            'user_id' => User::whereIsSysAdmin(true)->value('id'), 'console' => true, 'outcome' => 'ok',
            'app_id'  => App::whereName(ActivityLedger::CONSOLE_APP)->value('id'),
        ];
        $agent = ['service_name' => 'agent', 'verb' => 'POST', 'resource' => 'rpc'];
        $this->insertRow($row);
        $this->insertRow($row);
        $this->insertRow($agent + $row);
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $verb) {
            $this->insertRow(['verb' => $verb] + $row);
        }
        // A tool that was tried, and what it read.
        $this->insertRow($agent + $row + ['trace_id' => 'console-1']);
        $this->insertRow($row + ['trace_id' => 'Console-1', 'table_name' => 'loan']);

        $lookups = fn (string $query) => array_column($this->log($query)['resource'], 'lookup');
        $this->assertSame([false, false, false, false, false, false, true, true, true], $lookups(''));
        $this->assertSame([true, true, true], $lookups('lookup=true'));
        $this->assertSame(array_fill(0, 6, false), $lookups('lookup=false'));

        $summary = function (string $query): array {
            $found = [];
            foreach ($this->log('view=summary' . $query)['resource'] as $entry) {
                $this->assertSame(0, $entry['ok']);
                $this->assertSame($entry['tests'] > 0, $entry['last_test_at'] !== null);
                $name = $entry['service'] . ' ' . $entry['verb'] . ($entry['table'] ? ' ' . $entry['table'] : '');
                $found[$name] = [$entry['tests'], $entry['lookup']];
            }
            ksort($found);

            return $found;
        };
        $tests = [
            'agent POST'     => [1, false],
            'other DELETE'   => [1, false],
            'other GET loan' => [1, false],
            'other PATCH'    => [1, false],
            'other POST'     => [1, false],
            'other PUT'      => [1, false],
        ];
        $all = $tests + ['other GET' => [0, true]];
        ksort($all);
        $this->assertSame($all, $summary(''));
        $this->assertSame($tests, $summary('&lookup=false'));
        $this->assertSame(['agent POST' => [0, true], 'other GET' => [0, true]], $summary('&lookup=true'));
    }

    public function testLookupsAreThoseOfAdministratorsOnly()
    {
        $person = User::create(['name' => static::NAME, 'email' => static::NAME . '@example.com', 'is_active' => true]);
        try {
            $admin = App::whereName(ActivityLedger::CONSOLE_APP)->value('id');
            $row = ['user_id' => $person->id, 'console' => true, 'outcome' => 'refused', 'status_code' => 403];
            $this->insertRow($row);
            $this->insertRow($row + ['app_id' => $admin]);

            $this->assertSame([false, false], array_column($this->log('lookup=false')['resource'], 'lookup'));
            $this->assertSame([], $this->log('lookup=true')['resource']);
            $this->assertSame([false, false], array_column($this->log('view=summary&lookup=false')['resource'], 'lookup'));
        } finally {
            $person->delete();
        }
    }

    public function testAddressesOfAKey()
    {
        $call = fn (string $address, int $hours, array $more = []) => $this->insertRow($more + [
            'app_id' => $this->key->id, 'client_ip' => $address, 'outcome' => 'ok', 'occurred_at' => now()->subHours($hours),
        ]);
        $call('10.0.0.1', 9);
        $call('10.0.0.1', 3, ['outcome' => 'refused', 'status_code' => 403]);
        $call('10.0.0.1', 1, ['console' => true]);
        $call('10.0.0.2', 2, ['console' => false]);
        $call('10.0.0.3', 5, ['console' => true]);
        $call('10.0.0.4', 1, ['app_id' => null]);
        $this->insertRow(['app_id' => $this->key->id, 'occurred_at' => now()->subHours(6)]);
        $this->insertRow(['app_id' => $this->key->id, 'console' => true]);

        $answer = $this->log('view=addresses&app_id=' . $this->key->id);
        $at = fn (int $hours) => now()->subHours($hours)->utc()->format('Y-m-d H');
        $this->assertSame([
            ['10.0.0.1', $at(9), $at(3), 2, 1, 1],
            ['10.0.0.2', $at(2), $at(2), 1, 0, 0],
            ['10.0.0.3', null, null, 0, 0, 1],
        ], array_map(fn (array $entry) => [
            $entry['address'], $this->hour($entry['first_at']), $this->hour($entry['last_at']),
            $entry['calls'], $entry['refused'], $entry['tests'],
        ], $answer['resource']));
        $this->assertSame([false, true], [$answer['meta']['truncated'], $answer['meta']['recorded']]);
        $without = $answer['meta']['without_address'];
        $this->assertSame([1, $at(6)], [$without['calls'], $this->hour($without['last_at'])]);

        $this->assertTrue($this->log('view=addresses&limit=1&app_id=' . $this->key->id)['meta']['truncated']);
        $since = '&since=' . rawurlencode(now()->subHours(4)->utc()->format('Y-m-d H:i:s'));
        $this->assertSame([1, 1], array_column($this->log('view=addresses&app_id=' . $this->key->id . $since)['resource'], 'calls'));
        $this->assertSame(
            ['calls' => 0, 'last_at' => null],
            $this->log('view=addresses&app_id=' . $this->key->id . $since)['meta']['without_address']
        );
        $this->log('view=addresses', 400);
    }

    public function testServicesThatFailAndSinceWhen(): void
    {
        $at = fn (int $minutes) => ['occurred_at' => now()->subMinutes($minutes)->startOfMinute()->format('Y-m-d H:i:s')];
        $utc = fn (int $minutes) => now()->subMinutes($minutes)->startOfMinute()->utc()->format('Y-m-d\TH:i:s\Z');
        $service = ['service_name' => static::NAME];
        $failed = $service + ['outcome' => 'failed', 'status_code' => 500];
        $this->insertRow($at(100) + $failed);
        $this->insertRow($at(90) + $service + ['outcome' => 'ok', 'status_code' => 200]);
        $this->insertRow($at(80) + ['outcome' => 'failed', 'status_code' => 404] + $service);
        $this->insertRow($at(70) + $failed);
        $this->insertRow($at(10) + ['console' => true] + $failed);
        $this->insertRow($at(5) + ['service_name' => 'df_test_gone'] + $failed);

        $answer = $this->log('view=failing');
        $this->assertSame([static::NAME], array_column($answer['resource'], 'service'), 'only services there are');
        $found = $answer['resource'][0];
        $this->assertSame([$utc(70), $utc(10), 500, 2, $utc(90)], array_map(
            fn ($time) => is_string($time) ? \Illuminate\Support\Carbon::parse($time)->utc()->format('Y-m-d\TH:i:s\Z') : $time,
            [$found['since'], $found['last_at'], $found['status'], $found['calls'], $found['answered_at']]
        ));
        $this->assertSame('DF_AGENTS_LEDGER_RETENTION_DAYS', $answer['meta']['retention_setting']);
        $this->assertCount(1, $this->log('view=failing&service=' . strtoupper(static::NAME))['resource']);
        $this->assertSame([], $this->log('view=failing&service=other')['resource']);

        $this->insertRow($at(1) + $service + ['outcome' => 'ok', 'status_code' => 200]);
        $this->assertSame([], $this->log('view=failing')['resource']);
    }

    private function hour(?string $at): ?string
    {
        return $at === null ? null : substr($at, 0, 13);
    }

    public function testKeyAndRoleSwitchedOff()
    {
        $this->role->update(['is_active' => false]);
        $row = $this->record($this->key->api_key);
        $this->assertSame(['refused', 'role_off', static::NAME], [$row->outcome, $row->reason, $row->caller]);

        $this->role->update(['is_active' => true]);
        $this->key->update(['is_active' => false]);
        $row = $this->record($this->key->api_key);
        $this->assertSame(['refused', 'key_off', $this->key->id], [$row->outcome, $row->reason, (int) $row->app_id]);
    }

    public function testKeyWithoutARole()
    {
        $app = $this->makeKey(static::NAME . '_2');
        $row = $this->record($app->api_key);

        $this->assertSame(['refused', 'no_role', $app->id], [$row->outcome, $row->reason, (int) $row->app_id]);
    }

    public function testReplacedAndDeletedKeysAreRecognized()
    {
        $first = $this->key->api_key;
        $second = $this->newKey();
        $this->key->update(['api_key' => $second]);

        $row = $this->record($first);
        $this->assertSame(['refused', 'old_key'], [$row->outcome, $row->reason]);
        $this->assertSame([$this->key->id, static::NAME], [(int) $row->app_id, $row->caller]);
        $this->assertSame('ok', $this->record($second)->outcome);

        $id = $this->key->id;
        $this->key->delete();
        Cache::flush();
        $row = $this->record($second);
        $this->assertSame(['refused', 'old_key', $id, static::NAME], [$row->outcome, $row->reason, (int) $row->app_id, $row->caller]);

        $this->assertSame(
            [hash('sha256', $first), hash('sha256', $second)],
            DB::table(OldKeys::TABLE)->orderBy('id')->pluck('digest')->all(),
            'only a digest is kept'
        );
    }

    public function testDeletedAgentIsNamed()
    {
        $agent = Agent::create(['name' => static::NAME, 'owner_id' => 1, 'role_id' => $this->role->id]);
        $key = App::whereName($agent->backingAppName())->first()->api_key;

        $row = $this->record($key);
        $this->assertSame(['ok', static::NAME, $agent->id], [$row->outcome, $row->caller, (int) $row->agent_id]);

        $agent->delete();
        $row = $this->record($key);
        $this->assertSame(['refused', 'old_key', static::NAME], [$row->outcome, $row->reason, $row->caller]);
    }

    public function testCallsWithoutAKnownKeyAreSampled()
    {
        $row = $this->record(null);
        $this->assertSame(['refused', 'no_key', null], [$row->outcome, $row->reason, $row->caller]);
        $this->assertNull($this->record(null), 'the same again within a minute');

        $this->assertSame('unknown_key', $this->record('nope')->reason);
        $this->assertNull($this->record('another'));

        $this->travel(61)->seconds();
        $this->assertSame('no_key', $this->record(null)->reason);
    }

    public function testATestDoesNotStandForTheCallsOfOthers()
    {
        $old = $this->key->api_key;
        $this->key->update(['api_key' => $this->newKey()]);

        $this->assertTrue((bool) $this->record($old, '', 'GET', $this->mark())->console);
        $row = $this->record($old);
        $this->assertSame(['old_key', false], [$row?->reason, (bool) $row?->console]);
        $this->assertNull($this->record($old), 'the same again within a minute');
    }

    public function testCallsWithoutAKnownKeyAreLimitedInTotal()
    {
        for ($i = 1; $i <= 70; $i++) {
            $this->pass(400, ['REMOTE_ADDR' => "10.1.1.$i"]);
        }
        $this->assertSame(60, DB::table(ActivityLedger::TABLE)->count(), 'from all addresses together');

        $this->travel(61)->seconds();
        $this->pass(400, ['REMOTE_ADDR' => '10.1.2.1']);
        $this->assertSame(61, DB::table(ActivityLedger::TABLE)->count());
    }

    public function testCallsWithoutAKnownKeyAreSampledWhoeverRefusesThem()
    {
        $this->pass(401, [], true);
        $this->pass(401, [], true);

        $this->assertSame(['other'], DB::table(ActivityLedger::TABLE)->pluck('reason')->all());
    }

    public function testRowIsWrittenAfterTheAnswer()
    {
        $request = Request::create('/api/v2/' . static::NAME . '/_table/' . static::TABLE);
        $recorder = new ActivityLedger();

        $response = $recorder->handle($request, fn () => new Response('', 200));
        $this->assertSame(0, DB::table(ActivityLedger::TABLE)->count(), 'the caller has not got the answer yet');

        $recorder->terminate($request, $response);
        $recorder->terminate($request, $response);
        $this->assertSame(1, DB::table(ActivityLedger::TABLE)->count());
    }

    public function testCallOverTheLimit()
    {
        $this->pass(429, [], true);

        $row = DB::table(ActivityLedger::TABLE)->first();
        $this->assertSame(['limited', null, null, 429], [$row->outcome, $row->reason, $row->error, (int) $row->status_code]);
    }

    public function testWrongLogin()
    {
        $login = ['Authorization' => 'Basic ' . base64_encode('nobody@example.com:wrong')];
        $row = $this->record(null, '', 'GET', $login);
        $this->assertSame(['refused', 'bad_login', null], [$row->outcome, $row->reason, $row->caller]);
        $this->assertStringNotContainsString('nobody', json_encode($row));

        $row = $this->record($this->key->api_key, '', 'GET', $login);
        $this->assertSame(['refused', 'bad_login', static::NAME], [$row->outcome, $row->reason, $row->caller]);
    }

    public function testExpiredAgentKey()
    {
        $agent = Agent::create(['name' => static::NAME, 'owner_id' => 1, 'role_id' => $this->role->id, 'key_ttl_hours' => 1]);
        $key = App::whereName($agent->backingAppName())->first()->api_key;
        $this->assertSame('ok', $this->record($key)->outcome);

        $this->travel(2)->hours();
        $row = $this->record($key);
        $this->assertSame(['refused', 'signed_out', static::NAME, 401], [
            $row->outcome, $row->reason, $row->caller, (int) $row->status_code,
        ]);
    }

    public function testInvalidSessionToken()
    {
        $row = $this->record(null, '', 'GET', ['X-DreamFactory-Session-Token' => 'abc.def.ghi']);

        $this->assertSame(['refused', 'signed_out'], [$row->outcome, $row->reason]);

        // Together with a key that was replaced, the token still is the reason, and nobody is named.
        $old = $this->key->api_key;
        $this->key->update(['api_key' => $this->newKey()]);
        $this->travel(61)->seconds();
        $row = $this->record($old, '', 'GET', ['X-DreamFactory-Session-Token' => 'abc.def.ghi']);
        $this->assertSame(['signed_out', null, null], [$row->reason, $row->app_id, $row->caller]);
    }

    public function testTestsAreRecognisedByTheMarkOfTheServer()
    {
        $console = $this->mark();
        $this->assertTrue((bool) $this->record($this->key->api_key, '', 'GET', $console)->console);
        $this->assertTrue((bool) $this->record($this->key->api_key, 'user', 'GET', $console)->console, 'also when refused');
        $this->assertFalse((bool) $this->record($this->key->api_key)->console);
        $this->assertFalse((bool) $this->record($this->key->api_key, '', 'GET', [TestMark::HEADER => '1'])->console);
        // An MCP server passes on no header but the trace id.
        $this->assertTrue((bool) $this->record($this->key->api_key, '', 'GET', ['X-DreamFactory-Trace-Id' => 'console-' . $this->mark()[TestMark::HEADER] . '-17'])->console);
        $this->assertFalse((bool) $this->record($this->key->api_key, '', 'GET', ['X-DreamFactory-Trace-Id' => 'my-console-17'])->console);
        $this->insertRow(['app_id' => App::whereName(ActivityLedger::CONSOLE_APP)->value('id')]);

        $labels = fn (string $query) => array_column($this->log($query)['resource'], 'console');
        $this->assertSame([true, false, true, false, false, true, true], $labels(''), 'nothing is left out unasked');
        $this->assertSame([false, false, false], $labels('console=false'));
        $this->assertSame([true, true, true, true], $labels('console=true'));
        $this->assertSame([true], $labels('console=true&outcome=refused'));
        $this->assertSame([], $labels('console=false&outcome=refused'));

        // The summary counts them apart, also where there is nothing else.
        $summary = array_map(
            fn (array $entry) => [$entry['service'], $entry['table'], $entry['ok'], $entry['refused'], $entry['tests'], $entry['lookup']],
            $this->log('view=summary')['resource']
        );
        $this->assertSame([
            [static::NAME, static::TABLE, 3, 0, 2, false],
            ['other', null, 0, 0, 1, false],
            [static::NAME, 'user', 0, 0, 1, false],
        ], $summary);
        $entry = $this->log('view=summary&table=user')['resource'][0];
        $this->assertSame([null, null, null, null], [
            $entry['first_at'], $entry['last_at'], $entry['last_refused_at'], $entry['last_reason'],
        ]);
        $this->assertNotNull($entry['last_test_at']);
    }

    public function testFailedCallKeepsAnErrorWithoutValues()
    {
        $row = $this->record($this->key->api_key, static::TABLE . '?filter=' . rawurlencode("nofield = 'Quillfeather'"));
        $this->assertSame(['failed', null], [$row->outcome, $row->reason]);
        $this->assertNotEmpty($row->error);
        $this->assertNull($row->row_count);
        $this->assertStringNotContainsString('Quillfeather', json_encode($row));

        $row = $this->record($this->key->api_key, static::TABLE . '/99999');
        $this->assertSame(['failed', 404], [$row->outcome, (int) $row->status_code]);
    }

    public function testClientAddressCanBeSwitchedOff()
    {
        config(['df-agents.ledger.client_ip' => false]);

        $this->assertNull($this->record($this->key->api_key)->client_ip);
    }

    public function testSystemServiceAndPreflightAreNotRecorded()
    {
        $before = DB::table(ActivityLedger::TABLE)->count();
        $this->log();
        $this->send('OPTIONS', '/api/v2/' . static::NAME . '/_table/x', null, [
            'Origin'                        => 'http://app.example.com',
            'Access-Control-Request-Method' => 'GET',
        ]);

        $this->assertSame($before, DB::table(ActivityLedger::TABLE)->count());
    }

    public function testAFailingRecorderDoesNotReachTheCaller()
    {
        Schema::rename(ActivityLedger::TABLE, static::TABLE . '_away');
        try {
            $response = $this->send('GET', '/api/v2/' . static::NAME . '/_table/' . static::TABLE, $this->key->api_key);
            $this->assertSame(200, $response->getStatusCode());
        } finally {
            Schema::rename(static::TABLE . '_away', ActivityLedger::TABLE);
        }
    }

    public function testRecordsWithoutTheNewColumns()
    {
        $files = __DIR__ . '/../database/migrations/2026_12_25_00000';
        $first = require $files . '1_add_outcome_to_agent_activity_ledger.php';
        $second = require $files . '3_add_fields_and_refusal_to_agent_activity_ledger.php';
        $second->down();
        try {
            $this->assertFalse(Schema::hasColumn(ActivityLedger::TABLE, 'refused_table'));
            $row = $this->record($this->key->api_key, 'user');
            $this->assertSame(['refused', 'not_allowed', 'user'], [$row->outcome, $row->reason, $row->table_name]);
            $entry = $this->log('')['resource'][0];
            $this->assertSame(['refused', null, null], [$entry['outcome'], $entry['refused_table'], $entry['real_fields']]);
            $this->assertSame('not_allowed', $this->log('view=summary')['resource'][0]['last_reason']);
            $this->assertSame([], $this->log('personal=real')['resource']);
            $this->log('view=tools');

            $first->down();
            $this->assertFalse(Schema::hasColumn(ActivityLedger::TABLE, 'outcome'));
            $this->assertFalse(Schema::hasColumn(ActivityLedger::TABLE, 'console'));
            $row = $this->record($this->key->api_key);
            $this->assertSame([200, 3], [(int) $row->status_code, (int) $row->row_count]);
            $this->assertNull($this->record($this->key->api_key, 'user'), 'not recorded before that migration');
            $this->log('', 404);
        } finally {
            foreach ([$first, $first, $second, $second] as $migration) {
                $migration->up();
            }
        }
        $this->assertTrue(Schema::hasColumn(ActivityLedger::TABLE, 'refused_table'));
        $this->assertTrue(Schema::hasColumn(ActivityLedger::TABLE, 'caller'));
        $this->assertSame('ok', $this->record($this->key->api_key)->outcome);
    }

    public function testLogListsCallsNewestFirstInPages()
    {
        $this->record($this->key->api_key);
        $this->record($this->key->api_key, 'user');
        $this->record($this->key->api_key, static::TABLE . '/99999');

        $page = $this->log('limit=2');
        $this->assertSame(['failed', 'refused'], array_column($page['resource'], 'outcome'));
        $entry = $page['resource'][1];
        $this->assertSame([static::NAME, static::NAME, static::NAME, 'user', 'not_allowed'], [
            $entry['caller'], $entry['role'], $entry['service'], $entry['table'], $entry['reason'],
        ]);
        $this->assertSame(end($page['resource'])['id'], $page['meta']['next_before']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $page['meta']['since']);

        $rest = $this->log('limit=2&before=' . $page['meta']['next_before']);
        $this->assertSame(['ok'], array_column($rest['resource'], 'outcome'));
        $this->assertNull($rest['meta']['next_before']);
    }

    public function testLogFilters()
    {
        $this->record($this->key->api_key);
        $this->record($this->key->api_key, 'user');
        // A row from before the outcome column.
        $this->insertRow(['status_code' => 403, 'trace_id' => 'from-before']);

        $count = fn (string $query) => count($this->log($query)['resource']);
        $this->assertSame(3, $count(''));
        $this->assertSame(1, $count('trace_id=from-before'));
        $this->assertSame(2, $count('outcome=refused'));
        $this->assertSame(3, $count('outcome=refused,ok'));
        $this->assertSame(1, $count('outcome=refused&limit=1'));
        $this->assertSame(0, $count('outcome=limited'));
        $this->assertSame(2, $count('service=' . strtoupper(static::NAME)));
        $this->assertSame(1, $count('table=user&verb=get&app_id=' . $this->key->id));
        $this->assertSame(0, $count('since=2100-01-01'));
        $this->assertSame(3, $count('until=2100-01-01'));
    }

    public function testOldRowsAreLookedThroughInSteps()
    {
        $refused = $this->insertRow(['status_code' => 403]);
        $row = ['trace_id' => 'some-trace', 'service_name' => 'other', 'verb' => 'GET', 'status_code' => 200, 'occurred_at' => now()];
        // As many as one page looks through: the refused one is the first of the next.
        for ($i = 0; $i < 100; $i++) {
            DB::table(ActivityLedger::TABLE)->insert(array_fill(0, 100, $row));
        }
        $this->record($this->key->api_key, 'user');

        // The page ends early, and says where to go on.
        $page = $this->log('outcome=refused');
        $this->assertSame(['not_allowed'], array_column($page['resource'], 'reason'));
        $this->assertGreaterThan($refused, $page['meta']['next_before']);
        $rest = $this->log('outcome=refused&before=' . $page['meta']['next_before']);
        $this->assertSame([$refused], array_column($rest['resource'], 'id'));
        $this->assertNull($rest['meta']['next_before']);

        // What the other filters leave is counted, not what lies between.
        $this->insertRow(['status_code' => 403, 'service_name' => 'rare']);
        $page = $this->log('outcome=refused&service=rare');
        $this->assertCount(1, $page['resource']);
        $this->assertNull($page['meta']['next_before']);
        $this->assertCount(1, $this->log('outcome=refused&limit=1')['resource']);
    }

    public function testLogSaysSinceWhenRefusedCallsAreKnown()
    {
        $this->assertSame([null, null], $this->starts($this->log()));

        $this->record($this->key->api_key);
        $first = $this->starts($this->log());
        $this->assertNotNull($first[0]);
        $this->assertSame($first[0], $first[1]);

        // After an upgrade: rows from before, then nothing yet, then the first call.
        DB::table(ActivityLedger::TABLE)->delete();
        $this->insertRow(['occurred_at' => now()->subDays(40)]);
        $this->insertRow(['occurred_at' => now()->subDays(20)]);
        $day = fn (int $days) => gmdate('Y-m-d', now()->subDays($days)->getTimestamp());
        $starts = $this->starts($this->log());
        $this->assertStringStartsWith($day(40), $starts[0]);
        $this->assertStringStartsWith($day(0), $starts[1]);
        $this->insertRow(['occurred_at' => now()->subDays(10), 'outcome' => 'ok']);
        $this->insertRow(['outcome' => 'refused', 'status_code' => 403]);
        $starts = $this->starts($this->log());
        $this->assertStringStartsWith($day(40), $starts[0]);
        $this->assertStringStartsWith($day(10), $starts[1]);

        $summary = $this->log('view=summary');
        $this->assertSame($starts, $this->starts($summary));
        $this->assertStringStartsWith($day(30), $summary['meta']['from']);
    }

    /** @return array{0: ?string, 1: ?string} */
    private function starts(array $answer): array
    {
        $this->assertArrayHasKey('refused_since', $answer['meta']);

        $recorded = ['calls' => $answer['meta']['since'], 'refused' => $answer['meta']['refused_since'], 'columns' => $answer['meta']['fields_since']];
        $this->assertSame($recorded, $answer['meta']['recorded_since'], 'one answer');

        return [$answer['meta']['since'], $answer['meta']['refused_since']];
    }

    public function testTheOneAnswerToSinceWhen()
    {
        $this->insertRow(['occurred_at' => now()->subDays(20)]);
        $answer = $this->log('view=recorded');
        $this->assertSame([[], ['recorded_since', 'views']], [$answer['resource'], array_keys($answer['meta'])]);
        $this->assertContains('recorded', $answer['meta']['views']);
        $this->assertSame(['calls', 'refused', 'columns'], array_keys($answer['meta']['recorded_since']));
        if (class_exists('DreamFactory\\Core\\Masking\\Baselines\\RequestLog')) {
            $of = \DreamFactory\Core\Masking\Baselines\RequestLog::starts();
            $this->assertSame(array_map(strtotime(...), array_map('strval', array_values($answer['meta']['recorded_since']))), array_map(strtotime(...), array_map('strval', array_values($of))));
        }
    }

    public function testRowsThatStandForSeveralCallsAreMarked()
    {
        $old = $this->key->api_key;
        $this->record(null);
        $this->record('nope');
        $this->key->update(['api_key' => $this->newKey()]);
        $this->record($old);
        $this->record($this->key->api_key);
        $this->record($this->key->api_key, 'user');
        // Recorders from before wrote every call they saw.
        $this->insertRow();

        $this->assertSame(
            [['', false], ['not_allowed', false], ['', false], ['old_key', true], ['unknown_key', true], ['no_key', true]],
            array_map(fn (array $call) => [(string) $call['reason'], $call['sampled']], $this->log()['resource'])
        );

        $sampled = [];
        foreach ($this->log('view=summary')['resource'] as $entry) {
            $sampled[$entry['app_id'] . $entry['service'] . $entry['table']] = $entry['sampled'];
        }
        ksort($sampled);
        $expected = [
            static::NAME . static::TABLE                  => true,
            'other'                                       => false,
            $this->key->id . static::NAME . static::TABLE => true,
            $this->key->id . static::NAME . 'user'        => false,
        ];
        ksort($expected);
        $this->assertSame($expected, $sampled);
    }

    public function testSummaryAddsUpPerKeyAndTable()
    {
        $this->record($this->key->api_key);
        $this->record($this->key->api_key);
        $this->record($this->key->api_key, 'user');

        $summary = $this->log('view=summary');
        $this->assertFalse($summary['meta']['truncated']);
        $this->assertCount(2, $summary['resource']);
        $first = $summary['resource'][0];
        $this->assertSame([static::TABLE, 2, 0, 0, 0, 6, static::NAME], [
            $first['table'], $first['ok'], $first['refused'], $first['limited'], $first['failed'], $first['rows'], $first['caller'],
        ]);
        $this->assertSame(['user', 1], [$summary['resource'][1]['table'], $summary['resource'][1]['refused']]);

        // A person's row from before the caller column.
        $person = User::whereIsSysAdmin(true)->first();
        $this->insertRow(['user_id' => $person->id]);
        $this->assertSame([$person->name], array_column($this->log('view=summary&service=other')['resource'], 'caller'));
    }

    /** A key made five hours ago with the number of another one, which was deleted six hours ago. */
    private function numberGivenAgain(): \Closure
    {
        $this->made('app', $this->key->id, 5);
        DB::table(OldKeys::TABLE)->insert([
            'digest' => hash('sha256', 'x'), 'app_id' => $this->key->id, 'name' => 'Old portal', 'retired_at' => now()->subHours(6),
        ]);

        return fn (int $hoursAgo, string $caller, array $more = []) => $this->insertRow($more + [
            'app_id' => $this->key->id, 'caller' => $caller, 'outcome' => 'ok', 'table_name' => 'items', 'client_ip' => "10.0.0.$hoursAgo",
            'occurred_at' => now()->subHours($hoursAgo),
        ]);
    }

    public function testCallsOfADeletedKeyStayItsOwnWhenItsNumberIsGivenAgain()
    {
        $call = $this->numberGivenAgain();
        $refused = ['outcome' => 'refused', 'reason' => 'not_allowed', 'status_code' => 403];
        $call(9, 'Old portal');
        $call(8, 'Old portal', $refused);
        // From before the caller was written.
        $this->insertRow(['app_id' => $this->key->id, 'service_name' => 'quiet', 'occurred_at' => now()->subHours(9)]);
        $call(3, static::NAME);
        $call(2, static::NAME, $refused);
        // Somebody still sends the deleted key.
        $call(1, 'Old portal', ['reason' => 'old_key', 'status_code' => 401] + $refused);

        $this->assertSame(
            [['Old portal', true], [static::NAME, false], [static::NAME, false], [null, true], ['Old portal', true], ['Old portal', true]],
            array_map(fn (array $c) => [$c['caller'], $c['key_deleted']], $this->log()['resource'])
        );

        $summary = array_map(
            fn (array $e) => [$e['caller'], $e['key_deleted'], $e['ok'], $e['refused'], $this->hour($e['first_at'])],
            $this->log('view=summary&service=other')['resource']
        );
        $at = fn (int $hours) => now()->subHours($hours)->utc()->format('Y-m-d H');
        $this->assertEqualsCanonicalizing([['Old portal', true, 1, 2, $at(9)], [static::NAME, false, 1, 1, $at(3)]], $summary);

        $this->assertEqualsCanonicalizing(
            [['Old portal', true, 'old_key', 1], ['Old portal', true, 'not_allowed', 1], [static::NAME, false, 'not_allowed', 1]],
            array_map(fn (array $r) => [$r['caller'], $r['key_deleted'], $r['reason'], $r['calls']], $this->log('counts=true')['meta']['refusals'])
        );
    }

    public function testTheNumberOfAKeyFindsTheCallsOfTheOneThatHasIt()
    {
        $call = $this->numberGivenAgain();
        $call(9, 'Old portal');
        $call(3, static::NAME);
        $call(1, 'Old portal', ['outcome' => 'refused', 'reason' => 'old_key', 'status_code' => 401]);
        $key = 'app_id=' . $this->key->id;
        $callers = fn (string $query) => array_column($this->log($query)['resource'], 'caller');
        $before = '&until=' . rawurlencode(now()->subHours(6)->utc()->format('Y-m-d H:i:s'));

        $this->assertSame([static::NAME], $callers($key));
        $this->assertSame([static::NAME], $callers("view=summary&$key"));
        $this->assertSame(1, $this->log("$key&counts=true")['meta']['counts']['all']['calls']);
        $this->assertSame(['10.0.0.3'], array_column($this->log("view=addresses&$key")['resource'], 'address'));
        // The time asked for is from before the key was made.
        $this->assertSame(['Old portal'], $callers($key . $before));
        $this->assertSame(['Old portal'], $callers("view=summary&$key$before"));
        $this->assertSame(['10.0.0.9'], array_column($this->log("view=addresses&$key$before")['resource'], 'address'));

        // Replaced since, a call with the old key is of this one.
        $this->key->update(['api_key' => $this->newKey()]);
        $this->assertSame([[false, 'old_key'], [false, null]], array_map(fn (array $c) => [$c['key_deleted'], $c['reason']], $this->log($key)['resource']));
    }

    public function testCallsOfADeletedPersonStayItsOwnWhenTheNumberIsGivenAgain()
    {
        $person = User::whereIsSysAdmin(true)->first();
        $made = DB::table('user')->where('id', $person->id)->value('created_date');
        $call = fn (int $hours, ?string $caller) => $this->insertRow(['user_id' => $person->id, 'caller' => $caller, 'occurred_at' => now()->subHours($hours)]);
        try {
            $this->made('user', $person->id, 5);
            $call(9, 'Somebody else');
            $withKey = fn (int $hours) => $this->insertRow(['app_id' => $this->key->id, 'user_id' => $person->id, 'service_name' => 'both', 'occurred_at' => now()->subHours($hours)]);
            $withKey(8);
            $call(2, null);
            $withKey(1);
            $this->assertSame([[$person->name, $person->name], ['Somebody else', null]],
                array_map(fn (array $c) => [$c['caller'], $c['user']], $this->log('service=other')['resource']));
            $this->assertEqualsCanonicalizing([$person->name, 'Somebody else'], array_column($this->log('view=summary&service=other')['resource'], 'caller'));
            $this->assertCount(1, $this->log('service=other&user_id=' . $person->id)['resource']);
            // Behind a key it does not matter who used it: one entry, also with calls of both.
            $behind = array_values(array_filter($this->log('view=summary')['resource'], fn (array $e) => $e['service'] === 'both'));
            $this->assertSame([[static::NAME, 2]], array_map(fn (array $e) => [$e['caller'], $e['ok']], $behind));
        } finally {
            DB::table('user')->where('id', $person->id)->update(['created_date' => $made]);
        }
    }

    public function testToolCallsOfADeletedKey()
    {
        if (!Schema::hasTable('mcp_request_log')) {
            $this->markTestSkipped('df-mcp-server is not installed.');
        }
        $this->made('app', $this->key->id, 5);
        foreach ([9 => 'old-trace', 2 => 'new-trace'] as $hours => $trace) {
            DB::table('mcp_request_log')->where('id', $this->toolCall($trace, ['name' => 'get_data', 'arguments' => []], [], ['app_id' => $this->key->id]))
                ->update(['created_at' => now()->subHours($hours)]);
        }
        $tools = fn (string $query = '') => array_map(
            fn (array $t) => [$t['trace_id'], $t['caller'], $t['key_deleted']],
            array_values(array_filter($this->log('view=tools' . $query)['resource'], fn (array $t) => in_array($t['trace_id'], ['old-trace', 'new-trace'], true)))
        );
        $this->assertEqualsCanonicalizing([['new-trace', static::NAME, false], ['old-trace', null, true]], $tools());
        $this->assertSame([['new-trace', static::NAME, false]], $tools('&app_id=' . $this->key->id));
    }

    public function testCountsAreThoseOfTheListWhateverIsListed()
    {
        $row = fn (string $outcome, array $more = []) => $this->insertRow($more + [
            'app_id' => $this->key->id, 'caller' => static::NAME, 'outcome' => $outcome, 'table_name' => 'items',
            'status_code' => ['ok' => 200, 'refused' => 403, 'limited' => 429, 'failed' => 500][$outcome],
        ]);
        $row('ok');
        $row('ok', ['console' => true]);
        $row('refused', ['reason' => 'not_allowed', 'verb' => 'POST']);
        $row('refused', ['reason' => 'not_allowed', 'console' => true]);
        $last = $row('refused', ['reason' => 'not_allowed']);
        $row('failed');
        // From before outcomes were written.
        $this->insertRow(['status_code' => 401]);
        $row('ok', ['service_name' => 'another']);

        $expected = ['all' => [7, 2], 'ok' => [2, 1], 'refused' => [4, 1], 'limited' => [0, 0], 'failed' => [1, 0]];
        foreach (['', '&outcome=refused', '&outcome=ok&console=true', '&console=false&limit=1&before=' . $last] as $query) {
            $meta = $this->log('counts=true&service=other' . $query)['meta'];
            $this->assertSame($expected, array_map(fn (array $n) => [$n['calls'], $n['tests']], $meta['counts']), $query);
        }
        foreach (['all' => '', 'refused' => '&outcome=refused', 'ok' => '&outcome=ok', 'failed' => '&outcome=failed'] as $kind => $query) {
            $this->assertCount($expected[$kind][0], $this->log('service=other' . $query)['resource']);
            $this->assertCount($expected[$kind][1], $this->log('service=other&console=true' . $query)['resource']);
        }

        $this->assertSame([['POST', true, 1, 0], ['GET', false, 1, 0], ['GET', false, 2, 1]], array_map(
            fn (array $r) => [$r['verb'], $r['write'], $r['calls'], $r['tests']],
            $meta['refusals']
        ));
        $this->assertSame([static::NAME, 'items', 'not_allowed', $last], [
            $meta['refusals'][2]['caller'], $meta['refusals'][2]['table'], $meta['refusals'][2]['reason'], $meta['refusals'][2]['last_id'],
        ]);
        $this->assertFalse($meta['refusals_truncated']);
        $this->assertArrayNotHasKey('counts', $this->log()['meta']);
        $this->assertSame([false], array_unique(array_column($meta['refusals'], 'built_in')));
        $this->assertSame([7, 0, 0], [$meta['counts']['all']['calls'], $meta['counts']['all']['sampled_calls'], $meta['counts']['all']['write_checks']]);
        $this->log('counts=maybe', 400);
    }

    public function testEachCallIsOfOneKindAndTheirTotalsStay()
    {
        $person = User::whereIsSysAdmin(true)->value('id');
        $row = fn (string $outcome, array $more = []) => $this->insertRow($more + [
            'outcome' => $outcome, 'table_name' => 'items', 'status_code' => ['ok' => 200, 'refused' => 403, 'limited' => 429, 'failed' => 400][$outcome],
        ]);
        $key = ['app_id' => $this->key->id];
        $check = $key + ['console' => true, 'verb' => 'POST', 'resource' => '_table/items', 'query_shape' => 'records=0'];
        $real = [$row('ok', $key), $row('refused', $key + ['reason' => 'not_allowed']), $row('limited', $key)];
        $test = [
            $row('ok', $key + ['console' => true]),
            $row('refused', $check + ['reason' => 'not_allowed']),
            $row('failed', $check + ['error' => 'No record(s) detected in request.']),
            $row('ok', ['user_id' => $person, 'console' => true, 'verb' => 'PATCH']),
        ];
        $read = [$row('ok', ['user_id' => $person, 'console' => true])];

        $none = ['all' => 0, 'ok' => 0, 'refused' => 0, 'limited' => 0, 'failed' => 0, 'write_checks' => 0, 'sampled' => false];
        $expected = [
            'real' => ['all' => 3, 'ok' => 1, 'refused' => 1, 'limited' => 1] + $none,
            'test' => ['all' => 4, 'ok' => 2, 'refused' => 1, 'failed' => 1, 'write_checks' => 2] + $none,
            'read' => ['all' => 1, 'ok' => 1] + $none,
        ];
        foreach (['', '&kind=real', '&kind=test&outcome=ok', '&kind=read', '&console=false', '&write_check=false&limit=1', '&lookup=true', '&before=' . $real[1]] as $query) {
            $this->assertEquals($expected, $this->log('service=other&counts=true' . $query)['meta']['totals'], $query);
        }
        foreach (['real' => $real, 'test' => $test, 'read' => $read] as $kind => $ids) {
            $calls = $this->log("service=other&kind=$kind")['resource'];
            $this->assertSame(array_reverse($ids), array_column($calls, 'id'), $kind);
            $this->assertSame([$kind], array_values(array_unique(array_column($calls, 'kind'))));
            foreach (['ok', 'refused', 'limited', 'failed'] as $outcome) {
                $this->assertCount($expected[$kind][$outcome], $this->log("service=other&kind=$kind&outcome=$outcome")['resource'], "$kind $outcome");
            }
        }
        $this->assertSame(3, $this->log("service=other&counts=true&app_id={$this->key->id}")['meta']['totals']['test']['all']);
        $this->assertArrayNotHasKey('totals', $this->log('service=other')['meta']);
        $this->log('kind=other', 400);
        $this->log('view=tools&kind=read', 400);
    }

    public function testWithoutAValidMarkItIsACallLikeAnyOther()
    {
        $good = $this->mark()[TestMark::HEADER];
        $user = User::create(['name' => static::NAME, 'email' => static::NAME . '@example.com', 'is_active' => true]);
        $others = TestMark::make($user->id);
        $this->travel(-13)->hours();
        $ended = $this->mark()[TestMark::HEADER];
        $this->travelBack();
        try {
            foreach (['1', 'x', strrev($good), substr($good, 0, -1) . (str_ends_with($good, 'A') ? 'B' : 'A'), $ended, $others] as $label) {
                foreach ([[TestMark::HEADER => $label], ['X-DreamFactory-Trace-Id' => "console-$label-0123456789ab"]] as $headers) {
                    $row = $this->record($this->key->api_key, 'user', 'GET', $headers);
                    $this->assertSame([false, 'refused'], [(bool) $row->console, $row->outcome], json_encode($headers));
                    $this->assertStringStartsNotWith('console-', $row->trace_id);
                }
            }
            $this->record($this->key->api_key, 'user', 'GET', ['X-DreamFactory-Trace-Id' => 'console-0123456789ab']);
        } finally {
            $user->delete();
        }
        $totals = $this->log('counts=true')['meta']['totals'];
        $this->assertSame([13, 13, 0], [$totals['real']['all'], $totals['real']['refused'], $totals['test']['all']]);
    }

    public function testAnAlertIsSentForACallWithoutAValidMark()
    {
        if (!class_exists(\DreamFactory\Core\Alerts\Support\Check::class) || !Schema::hasTable('alert_rules')) {
            $this->markTestSkipped('df-alerts is not installed.');
        }
        $sent = [];
        $stack = \GuzzleHttp\HandlerStack::create(fn () => \GuzzleHttp\Promise\Create::promiseFor(new \GuzzleHttp\Psr7\Response(200)));
        $stack->push(\GuzzleHttp\Middleware::history($sent));
        \DreamFactory\Core\Alerts\Support\ChannelWebhook::$handler = $stack;
        $kept = DB::table('alert_rules')->where('is_active', true)->pluck('id');
        DB::table('alert_rules')->update(['is_active' => false]);
        $channel = \DreamFactory\Core\Alerts\Models\AlertChannel::create(['name' => static::NAME, 'type' => 'webhook', 'is_active' => true,
            'config' => ['url' => 'https://93.184.216.34/hook']]);
        $rule = new \DreamFactory\Core\Alerts\Models\AlertRule(['name' => static::NAME, 'event_pattern' => \DreamFactory\Core\Alerts\Support\Conditions::STOPPED_CALLED,
            'channel_id' => $channel->id, 'severity' => 'warning', 'rate_limit_seconds' => 0, 'is_active' => true]);
        $rule->created_at = now()->subDay();
        $rule->save();
        try {
            $this->key->is_active = false;
            $this->key->save();
            Cache::flush();
            $this->record($this->key->api_key, static::TABLE, 'GET', $this->mark());
            \DreamFactory\Core\Alerts\Support\Check::run();
            $this->assertCount(0, $sent, 'a test made in the admin interface');
            $row = $this->record($this->key->api_key, static::TABLE, 'GET', [TestMark::HEADER => '1', 'X-DreamFactory-Trace-Id' => 'console-0123456789ab']);
            $this->assertSame([false, 'key_off'], [(bool) $row->console, $row->reason]);
            \DreamFactory\Core\Alerts\Support\Check::run();
            $this->assertCount(1, $sent);
            $this->assertStringContainsString('1 call refused', (string) $sent[0]['request']->getBody());
        } finally {
            \DreamFactory\Core\Alerts\Support\ChannelWebhook::$handler = null;
            $rule->delete();
            $channel->delete();
            DB::table('alert_rules')->whereIn('id', $kept)->update(['is_active' => true]);
        }
    }

    public function testTheMarkIsInNoRowAndNoAnswer()
    {
        $mark = $this->mark()[TestMark::HEADER];
        $signature = explode('.', $mark)[2];
        $path = '/api/v2/' . static::NAME . '/_table/';
        foreach ([static::TABLE, 'user', static::TABLE . '?filter=nothing%20to%20see'] as $resource) {
            foreach ([[TestMark::HEADER => $mark], ['X-DreamFactory-Trace-Id' => "console-$mark-0123456789ab"]] as $headers) {
                $answer = $this->send('GET', $path . $resource, $this->key->api_key, $headers);
                $this->assertStringNotContainsString($signature, (string) $answer->baseResponse);
            }
        }
        $rows = DB::table(ActivityLedger::TABLE)->get();
        $this->assertCount(6, $rows);
        $this->assertSame([true], $rows->map(fn ($row) => (bool) $row->console)->unique()->all());
        $this->assertSame(3, $rows->where('trace_id', 'console-0123456789ab')->count());
        $this->assertStringNotContainsString($signature, $rows->toJson());
    }

    public function testATestOverMcpIsOneInBothLogs()
    {
        $client = \DreamFactory\Core\McpServer\Client\McpDaemonClient::class;
        if (!class_exists($client) || !Schema::hasTable('mcp_request_log')) {
            $this->markTestSkipped('needs df-mcp-server');
        }
        $sent = new \ReflectionMethod($client, 'traceId');
        $mark = $this->mark()[TestMark::HEADER];
        $logged = function (array $headers) use ($sent): array {
            TraceId::reset();
            $request = Request::create('/mcp/' . static::NAME, 'POST');
            $request->headers->add($headers);
            $this->app->instance('request', $request);
            [$id, $toDaemon] = [TraceId::get(), $sent->invoke(null)];
            $this->toolCall($id, ['name' => 'get_data']);
            $row = $this->record($this->key->api_key, '', 'GET', ['X-DreamFactory-Trace-Id' => $toDaemon]);
            $this->assertSame($id, $row->trace_id, 'the data call is found by the id of the tool call');

            return [(bool) $row->console, $this->log("view=tools&trace_id=$id")['resource'][0]['console'], $id];
        };
        $trace = 'X-DreamFactory-Trace-Id';
        $this->assertSame([true, true, 'console-0123456789ab'], $logged([$trace => 'console-0123456789ab', TestMark::HEADER => $mark]));
        $this->assertSame([true, true, 'console-0123456789ac'], $logged([$trace => "console-$mark-0123456789ac"]));
        foreach ([[$trace => 'console-0123456789ad'], [$trace => 'console-0123456789ae', TestMark::HEADER => '1'], [$trace => 'some-trace'], []] as $headers) {
            $this->assertSame([false, false], array_slice($logged($headers), 0, 2));
        }
        $this->assertStringNotContainsString(explode('.', $mark)[2], DB::table('mcp_request_log')->get()->toJson());
    }

    public function testOnlyTheKeyOfAnAgentCanAskForAccess()
    {
        $client = \DreamFactory\Core\McpServer\Client\McpDaemonClient::class;
        if (!class_exists($client)) {
            $this->markTestSkipped('needs df-mcp-server');
        }
        $isAgent = new \ReflectionMethod($client, 'isAgentKey');
        $agent = Agent::create(['name' => static::NAME, 'owner_id' => 1, 'role_id' => $this->role->id]);
        $this->assertTrue($isAgent->invoke(null, App::whereName($agent->backingAppName())->first()->api_key));
        $this->assertFalse($isAgent->invoke(null, $this->key->api_key));
        $this->assertFalse($isAgent->invoke(null, null));
    }

    public function testTheKeyOfTheInterfaceWithoutAnAdministratorIsARealCall()
    {
        $app = App::whereName(ActivityLedger::CONSOLE_APP)->first();
        $old = $this->insertRow(['app_id' => $app->id, 'outcome' => 'refused', 'status_code' => 401]);
        $row = $this->record($app->api_key, 'user');
        $this->assertSame([$app->id, 'refused'], [(int) $row->app_id, $row->outcome]);
        $page = $this->record($app->api_key, '', 'GET', $this->admin());
        $marked = $this->record($app->api_key, 'user', 'GET', $this->mark());

        $kinds = fn (string $query) => array_column($this->log($query)['resource'], 'kind', 'id');
        $all = [$marked->id => 'test', $page->id => 'read', $row->id => 'real', $old => 'test'];
        $this->assertEquals($all, $kinds(''));
        foreach (['real', 'test', 'read'] as $kind) {
            $this->assertEquals(array_intersect($all, [$kind]), $kinds("kind=$kind"), $kind);
            $this->assertEquals(array_intersect($all, [$kind]), $kinds("kind=$kind&outcome=refused,ok"), $kind);
        }
        $totals = $this->log('counts=true')['meta']['totals'];
        $this->assertSame([1, 2, 1], [$totals['real']['all'], $totals['test']['all'], $totals['read']['all']]);
        $this->assertSame(1, array_sum(array_column($this->log('view=summary')['resource'], 'refused')));

        // before the migration
        $migration = include __DIR__ . '/../database/migrations/2026_12_28_000002_add_not_interface_to_agent_activity_ledger.php';
        $migration->down();
        try {
            $this->assertNotNull($this->record($app->api_key, 'user'));
            $this->assertSame(['test', 'test', 'read', 'test', 'test'], array_column($this->log('')['resource'], 'kind'));
            $this->log('counts=true&kind=real');
            $this->log('view=summary');
        } finally {
            $migration->up();
        }
    }

    public function testCallsFromOneAddress()
    {
        foreach (['203.0.113.7' => 3, '203.0.113.77' => 1, '2001:db8::7' => 2] as $address => $calls) {
            for ($i = 0; $i < $calls; $i++) {
                $this->insertRow(['client_ip' => $address, 'outcome' => $i ? 'refused' : 'ok', 'status_code' => $i ? 401 : 200, 'console' => $i === 2, 'app_id' => $this->key->id]);
            }
        }
        $this->insertRow(['outcome' => 'ok']);
        $found = $this->log('client_ip=203.0.113.7&counts=true&limit=1');
        $this->assertSame(['203.0.113.7'], array_column($found['resource'], 'client_ip'));
        $this->assertSame([3, 1, 2], [$found['meta']['counts']['all']['calls'], $found['meta']['counts']['ok']['calls'], $found['meta']['counts']['refused']['calls']]);
        $this->assertSame([2, 1, 1, 1], [$found['meta']['totals']['real']['all'], $found['meta']['totals']['real']['ok'], $found['meta']['totals']['real']['refused'], $found['meta']['totals']['test']['all']]);
        $this->assertSame([2], array_column($found['meta']['refusals'], 'calls'));
        $this->assertCount(2, $this->log('client_ip=203.0.113.7&kind=real')['resource']);
        $this->assertCount(2, $this->log('client_ip=2001:DB8:0:0::7')['resource']);
        $this->assertSame([1, 1], [($s = $this->log('view=summary&client_ip=203.0.113.7')['resource'][0])['ok'], $s['refused']]);
        $none = $this->log('client_ip=203.0.113.8&counts=true');
        $this->assertSame([[], 0, 0], [$none['resource'], $none['meta']['counts']['all']['calls'], $none['meta']['totals']['real']['all']]);
        foreach (['203.0.113', 'x', '203.0.113.0/24', "1' or 1=1"] as $wrong) {
            $this->log('client_ip=' . rawurlencode($wrong), 400);
        }

        if (Schema::hasTable('mcp_request_log')) {
            DB::table('mcp_request_log')->delete();
            $this->toolCall('trace-here', ['name' => 'list_apis']);
            $tools = $this->log('view=tools&counts=true&client_ip=10.9.9.9');
            $this->assertSame([['trace-here'], 1], [array_column($tools['resource'], 'trace_id'), $tools['meta']['totals']['real']['all']]);
            $this->assertSame([[], 0], [($t = $this->log('view=tools&counts=true&client_ip=10.9.9.8'))['resource'], $t['meta']['totals']['real']['all']]);
        }
    }

    public function testToolCallsAreCountedByKind()
    {
        if (!Schema::hasTable('mcp_request_log')) {
            $this->markTestSkipped('needs the log of an MCP server');
        }
        $key = 'view=tools&app_id=' . $this->key->id;
        foreach (['some-trace', 'console-one', 'console-two'] as $trace) {
            $this->toolCall($trace, ['name' => 'get_data', 'arguments' => []]);
        }
        foreach (['', '&kind=real', '&kind=test', '&limit=1'] as $query) {
            $this->assertSame(['real' => ['all' => 1], 'test' => ['all' => 2]], $this->log("$key&counts=true$query")['meta']['totals'], $query);
        }
        $this->assertSame(['some-trace'], array_column($this->log("$key&kind=real")['resource'], 'trace_id'));
        $this->assertSame(['console-two', 'console-one'], array_column($this->log("$key&kind=test")['resource'], 'trace_id'));
        $this->assertArrayNotHasKey('totals', $this->log($key)['meta']);
    }

    public function testRowsAToolReadsByItselfAreMarked()
    {
        if (!Schema::hasTable('mcp_request_log')) {
            $this->markTestSkipped('needs the log of an MCP server');
        }
        $label = [ActivityLedger::BY_TOOL_HEADER => '1'];
        $trace = ['X-DreamFactory-Trace-Id' => 'by-tool-trace'];
        $this->record($this->key->api_key, '', 'GET', $trace);
        $this->record($this->key->api_key, '', 'GET', $trace + $label);
        $this->toolCall('by-tool-trace', ['name' => 'aggregate_data', 'arguments' => []]);
        $this->record($this->key->api_key, '', 'GET', $label);
        $this->record($this->key->api_key, '', 'GET', ['X-DreamFactory-Trace-Id' => 'no-tool-call'] + $label);

        $this->assertSame([false, false, true, false], array_column($this->log('app_id=' . $this->key->id)['resource'], 'by_tool'));
        $tool = $this->log('view=tools&trace_id=by-tool-trace')['resource'][0];
        $this->assertSame([false, true], array_column($tool['calls'], 'by_tool'));
    }

    public function testCallsNameTheAgentBehindTheKey()
    {
        if (!Schema::hasTable('mcp_request_log')) {
            $this->markTestSkipped('needs the log of an MCP server');
        }
        DB::table('service')->where('id', $this->service->id)->update(['label' => 'Helper']);
        $refused = ['app_id' => $this->key->id, 'service_name' => 'other', 'outcome' => 'refused', 'reason' => 'not_allowed', 'status_code' => 403];
        $this->insertRow(['trace_id' => 'by-the-app', 'table_name' => 'one'] + $refused);
        $this->insertRow(['trace_id' => 'by-the-agent', 'table_name' => 'two'] + $refused);
        $this->toolCall('by-the-agent', ['name' => 'get_data', 'arguments' => []]);

        $found = $this->log('counts=true&service=other&app_id=' . $this->key->id);
        $this->assertSame(['by-the-agent' => 'Helper', 'by-the-app' => null], array_column($found['resource'], 'by_agent', 'trace_id'));
        $this->assertSame(['name', 'server', 'client'], array_keys($found['resource'][0]['tool']));
        $this->assertSame(['two' => 'Helper', 'one' => null], array_column($found['meta']['refusals'], 'last_by_agent', 'table'));

        DB::table('service')->where('id', $this->service->id)->update(['label' => '']);
        $this->assertSame(static::NAME, $this->log('trace_id=by-the-agent')['resource'][0]['by_agent']);
    }

    public function testSummarySaysWhenAndWhyAKeyWasLastRefused()
    {
        $call = fn (int $hours, string $outcome, ?string $reason = null) => $this->insertRow([
            'app_id'      => $this->key->id, 'role_id' => $this->role->id, 'outcome' => $outcome, 'reason' => $reason,
            'status_code' => $outcome === 'ok' ? 200 : 403, 'occurred_at' => now()->subHours($hours),
        ]);
        $call(9, 'ok');
        $call(7, 'refused', 'role_off');
        $call(5, 'refused', 'not_allowed');
        $call(3, 'ok');
        $this->insertRow(['service_name' => 'quiet', 'outcome' => 'ok']);

        $entry = $this->log('view=summary&service=other')['resource'][0];
        $at = fn (int $hours) => now()->subHours($hours)->utc()->format('Y-m-d H:');
        $this->assertSame([2, 2, 'not_allowed'], [$entry['ok'], $entry['refused'], $entry['last_reason']]);
        $this->assertSame([$at(9), $at(5), $at(3)], [
            substr($entry['first_at'], 0, 14), substr($entry['last_refused_at'], 0, 14), substr($entry['last_at'], 0, 14),
        ]);

        $entry = $this->log('view=summary&service=quiet')['resource'][0];
        $this->assertSame([null, null], [$entry['last_refused_at'], $entry['last_reason']]);
    }

    public function testToolsViewListsMcpCallsWithTheirDataCalls()
    {
        if (!Schema::hasTable('mcp_request_log')) {
            $this->assertSame([], $this->log('view=tools')['resource']);
            return;
        }

        $service = Service::whereName(static::NAME)->value('id');
        DB::table('mcp_request_log')->where('service_id', $service)->delete();
        $trace = $this->record($this->key->api_key, 'user')->trace_id;
        DB::table('mcp_request_log')->insert([
            'service_id' => $service, 'app_id' => $this->key->id, 'role_id' => $this->role->id, 'method' => 'tools/call',
            'tool_name'  => 'get_table_data', 'client_name' => 'client', 'duration_ms' => 5, 'status' => 'error',
            'error_message' => 'Tool returned an error result', 'request_id' => $trace, 'created_at' => now(),
        ]);

        $entries = $this->log('view=tools&server=' . static::NAME)['resource'];
        $this->assertCount(1, $entries);
        $this->assertSame(['get_table_data', 'refused', static::NAME], [$entries[0]['tool'], $entries[0]['outcome'], $entries[0]['caller']]);
        $this->assertSame(['user'], array_column($entries[0]['calls'], 'table'));
        $this->assertCount(1, $this->log('view=tools&outcome=refused')['resource']);
        $this->assertCount(0, $this->log('view=tools&outcome=failed')['resource']);
        $this->assertSame('get_table_data', $this->log('trace_id=' . $trace)['resource'][0]['tool']['name']);
    }

    public function testCallersMayUseShortAndNumericTraceIds()
    {
        if (!Schema::hasTable('mcp_request_log')) {
            $this->markTestSkipped('needs the log of an MCP server');
        }

        $service = Service::whereName(static::NAME)->value('id');
        DB::table('mcp_request_log')->where('service_id', $service)->delete();
        $traces = ['my-trace-1', '1766690000124', '1766690000124.0'];
        foreach ($traces as $trace) {
            $this->record($this->key->api_key, '', 'GET', ['X-DreamFactory-Trace-Id' => $trace]);
            DB::table('mcp_request_log')->insert([
                'service_id' => $service, 'app_id' => $this->key->id, 'method' => 'tools/call', 'tool_name' => "tool $trace",
                'status'     => 'success', 'request_id' => $trace, 'created_at' => now(),
            ]);
        }

        DB::enableQueryLog();
        $entries = $this->log('view=tools&server=' . static::NAME)['resource'];
        $queries = array_filter(DB::getQueryLog(), fn (array $query) => array_intersect($traces, $query['bindings']));
        DB::disableQueryLog();

        $this->assertSame(array_reverse($traces), array_column($entries, 'trace_id'));
        $this->assertSame([1, 1, 1], array_map(fn (array $entry) => count($entry['calls']), $entries));
        $this->assertNotEmpty($queries);
        foreach ($queries as $query) {
            $this->assertContainsOnlyString($query['bindings'], 'a number is compared with every row, not looked up');
        }
        foreach ($this->log()['resource'] as $call) {
            $this->assertSame('tool ' . $call['trace_id'], $call['tool']['name']);
        }

        // Databases that ignore case, or compare numbers, find these as well.
        $this->insertRow(['trace_id' => 'MY-TRACE-1', 'outcome' => 'ok']);
        $this->insertRow(['trace_id' => '1766690000124-b', 'outcome' => 'ok']);
        $calls = array_column($this->log('view=tools&server=' . static::NAME)['resource'], 'calls', 'trace_id');
        $this->assertCount(1, $calls['1766690000124']);
        $this->assertContains(count($calls['my-trace-1']), [1, 2]);
    }

    /** A tool call as an MCP server logs it, with the request and the answer around it. */
    private function toolCall(string $trace, array $params, array $result = [], array $row = []): int
    {
        $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => $row['method'] ?? 'tools/call', 'params' => $params];
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_USER_AGENT' => 'tests', 'REMOTE_ADDR' => '10.9.9.9'];
        $request = Request::create('/mcp/' . static::NAME, 'POST', [], [], [], $server, json_encode($body));
        $this->app->instance('request', $request);

        $logged = McpRequestLog::create($row + [
            'service_id' => $this->service->id, 'app_id' => $this->key->id, 'method' => 'tools/call',
            'tool_name'  => $params['name'] ?? null, 'client_name' => static::NAME, 'duration_ms' => 5, 'status' => 'success',
            'request_id' => $trace,
        ]);
        McpRequestLog::whereId($logged->id)->update(['created_at' => $row['created_at'] ?? now()]);
        event(new RequestHandled($request, new Response(json_encode($result))));
        $this->app->terminate();

        return (int) $logged->id;
    }

    public function testToolCallsHaveArgumentNamesErrorAndClient()
    {
        if (!Schema::hasTable('mcp_request_log')) {
            $this->markTestSkipped('needs the log of an MCP server');
        }

        $hello = fn (string $name) => $this->toolCall('trace-hello', ['clientInfo' => ['name' => $name]], [], ['method' => 'initialize']);
        $arguments = ['table_name' => static::TABLE, 'filter' => "name = 'Quillfeather'", 'limit' => 3, '123-45-6789' => 1];
        $failed = fn (string $text) => ['result' => ['isError' => true, 'content' => [['type' => 'text', 'text' => $text]]]];

        $hello('Some Assistant');
        $this->toolCall(
            'trace-0001',
            ['name' => 'get_table_data', 'arguments' => $arguments],
            $failed('Invalid arguments for get_table_data: Quillfeather, unknown argument 123-45-6789'),
            ['status' => 'error', 'error_message' => 'Tool returned an error result']
        );
        $this->toolCall('console-0002', ['name' => 'list_apis'], ['result' => ['content' => []]]);
        $this->toolCall('trace-0003', ['name' => 'get_tables'], [], ['client_id' => 'x', 'client_name' => 'Registered']);
        $hello('Another Assistant');
        $this->toolCall('trace-0004', ['name' => 'list_apis']);
        $this->toolCall('trace-0005', [
            'name' => 'list_apis', '_meta' => ['io.modelcontextprotocol/clientInfo' => ['name' => 'Third']],
        ]);

        $entries = array_column($this->log('view=tools&server=' . static::NAME)['resource'], null, 'trace_id');
        $first = $entries['trace-0001'];
        $this->assertSame(['table_name', 'filter', 'limit', '?'], $first['arguments']);
        $this->assertSame('filter=name = ?; limit=3', $first['asked']);
        $this->assertNull($entries['trace-0003']['asked']);
        $this->assertSame(['failed', 'Some Assistant', false], [$first['outcome'], $first['client'], $first['console']]);
        $this->assertStringStartsWith('Invalid arguments for get_table_data', $first['error']);
        $this->assertStringNotContainsString('Quillfeather', json_encode($entries));
        $this->assertStringNotContainsString('123-45', json_encode($entries));
        $this->assertSame([[], null, true], [
            $entries['console-0002']['arguments'], $entries['console-0002']['error'], $entries['console-0002']['console'],
        ]);
        $this->assertSame('Registered', $entries['trace-0003']['client']);
        // Two clients with one key at one address: then it is the name of the key.
        $this->assertSame(static::NAME, $entries['trace-0004']['client']);
        $this->assertSame('Third', $entries['trace-0005']['client']);

        $traces = fn (string $query) => array_column($this->log('view=tools&server=' . static::NAME . $query)['resource'], 'trace_id');
        $this->assertSame(['console-0002'], $traces('&console=true'));
        $this->assertCount(4, $traces('&console=false'));

        ToolCallNotes::prune(now()->addMinute());
        $this->assertSame([null], array_unique(array_column(
            $this->log('view=tools&server=' . static::NAME)['resource'],
            'arguments'
        )));
    }

    public function testDataCallsOfToolCallsWithOneTraceId()
    {
        if (!Schema::hasTable('mcp_request_log')) {
            $this->markTestSkipped('needs the log of an MCP server');
        }

        // Three tool calls of one chat turn within a second, each with a data call.
        $this->freezeSecond();
        foreach (['first', 'second', 'third'] as $tool) {
            $this->record($this->key->api_key, static::TABLE . '?fields=' . $tool, 'GET', ['X-DreamFactory-Trace-Id' => 'one-turn']);
            $started = DB::table(ActivityLedger::TABLE)->orderByDesc('id')->value('started_ms');
            $duration = (int) (microtime(true) * 1000) - $started + 250;
            $this->toolCall('one-turn', ['name' => $tool], [], ['duration_ms' => $duration]);
            usleep(500000);
        }

        $entries = $this->log('view=tools&server=' . static::NAME)['resource'];
        $this->assertSame(
            ['third' => ['fields=third'], 'second' => ['fields=second'], 'first' => ['fields=first']],
            array_map(fn (array $calls) => array_column($calls, 'query'), array_column($entries, 'calls', 'tool'))
        );
        $this->assertSame(['third', 'second', 'first'], array_map(
            fn (array $call) => $call['tool']['name'],
            $this->log('trace_id=one-turn')['resource']
        ));
        $this->assertSame([true, true, true], array_column($entries, 'calls_known'));
        // The data calls came from this machine, the tool calls from the client.
        $this->assertSame(['10.9.9.9'], DB::table(ActivityLedger::TABLE)->distinct()->pluck('client_ip')->all());
    }

    public function testOutcomeFilterFindsTheToolCallItsEntryNames()
    {
        if (!Schema::hasTable('mcp_request_log')) {
            $this->markTestSkipped('needs the log of an MCP server');
        }

        // One turn: a tool whose data call was refused, and one that failed by itself.
        $start = (int) (microtime(true) * 1000);
        $refused = $this->toolCall('mixed-turn', ['name' => 'refused'], [], ['status' => 'error', 'duration_ms' => 100]);
        $failed = $this->toolCall('mixed-turn', ['name' => 'failed'], [], ['status' => 'error', 'duration_ms' => 100]);
        foreach ([$refused => $start, $failed => $start + 5000] as $id => $at) {
            DB::table(ToolCallNotes::TABLE)->where('tool_call_id', $id)->update(['started_ms' => $at]);
        }
        $this->insertRow(['trace_id' => 'mixed-turn', 'outcome' => 'refused', 'status_code' => 403, 'started_ms' => $start + 50]);

        foreach (['refused', 'failed'] as $outcome) {
            $entries = $this->log("view=tools&trace_id=mixed-turn&outcome=$outcome")['resource'];
            $this->assertSame([[$outcome, $outcome]], array_map(fn (array $e) => [$e['tool'], $e['outcome']], $entries));
        }

        // The refused one is behind more failed ones than one page looks through: the next pages find it.
        $rest = array_fill(0, 30, [
            'service_id' => $this->service->id, 'method' => 'tools/call', 'tool_name' => 'failed', 'status' => 'error',
            'request_id' => 'mixed-turn', 'duration_ms' => 5, 'created_at' => now(),
        ]);
        DB::table('mcp_request_log')->insert($rest);
        [$found, $before, $pages] = [[], '', 0];
        do {
            $page = $this->log("view=tools&trace_id=mixed-turn&outcome=refused&limit=1$before");
            $found = [...$found, ...array_column($page['resource'], 'tool')];
            $before = '&before=' . $page['meta']['next_before'];
            $pages++;
        } while ($page['meta']['next_before'] !== null && $pages < 20);
        $this->assertSame(['refused'], $found);
        $this->assertGreaterThan(1, $pages);
        DB::table('mcp_request_log')->where('request_id', 'mixed-turn')->whereNotIn('id', [$refused, $failed])->delete();

        // The only tool call with its trace id has the data call, whatever the clocks say.
        McpRequestLog::whereKey($failed)->delete();
        DB::table(ActivityLedger::TABLE)->where('trace_id', 'mixed-turn')->update(['started_ms' => $start + 9000]);
        $this->assertSame(['refused'], array_column($this->log('view=tools&trace_id=mixed-turn')['resource'], 'outcome'));
        $this->assertCount(1, $this->log('view=tools&trace_id=mixed-turn&outcome=refused')['resource']);
    }

    public function testToolCallKeepsItsDataCallsWhenTheClientGoesOnWithTheTraceId()
    {
        if (!Schema::hasTable('mcp_request_log')) {
            $this->markTestSkipped('needs the log of an MCP server');
        }

        $this->insertRow(['trace_id' => 'always-one', 'occurred_at' => now(), 'table_name' => 'early']);
        $this->toolCall('always-one', ['name' => 'get_table_data']);
        $later = array_fill(0, 250, [
            'trace_id' => 'always-one', 'service_name' => 'other', 'verb' => 'GET', 'status_code' => 200,
            'occurred_at' => now()->addHour(),
        ]);
        foreach (range(1, 9) as $ignored) {
            DB::table(ActivityLedger::TABLE)->insert($later);
        }

        $calls = $this->log('view=tools&trace_id=always-one')['resource'][0]['calls'];
        $this->assertSame(['early'], array_column($calls, 'table'));
    }

    public function testRecordsWithATraceIdWhereNoMcpServerIsInstalled()
    {
        $log = 'mcp_request_log';
        $present = Schema::hasTable($log);
        if ($present) {
            Schema::rename($log, $log . '_away');
        }
        try {
            $warnings = [];
            Log::listen(function ($logged) use (&$warnings) {
                $warnings[] = $logged->message;
            });
            $row = $this->record($this->key->api_key, '', 'GET', ['X-DreamFactory-Trace-Id' => 'no-mcp-server']);
            $this->assertSame(['ok', '127.0.0.1'], [$row->outcome, $row->client_ip]);
            $this->assertSame([], preg_grep('/write failed/', $warnings));
        } finally {
            if ($present) {
                Schema::rename($log . '_away', $log);
            }
        }
    }

    public function testNotesFollowTheToolCallThatHasTheIdNow()
    {
        if (!Schema::hasTable('mcp_request_log')) {
            $this->markTestSkipped('needs the log of an MCP server');
        }

        // Notes on a tool call that is gone, and whose id is given out again.
        $next = $this->toolCall('trace-before', ['name' => 'get_tables']) + 1;
        DB::table(ToolCallNotes::TABLE)->where('tool_call_id', $next)->delete();
        DB::table(ToolCallNotes::TABLE)->insert(['tool_call_id' => $next, 'arguments' => 'before']);
        $this->assertSame($next, $this->toolCall('trace-after', ['name' => 'get_tables', 'arguments' => ['after' => 1]]));
        $this->assertSame(['after'], $this->log('view=tools&trace_id=trace-after')['resource'][0]['arguments']);
    }

    public function testDataCallWrittenAfterItsToolCallGetsTheAddressOfTheClient()
    {
        if (!Schema::hasTable('mcp_request_log')) {
            $this->markTestSkipped('needs the log of an MCP server');
        }

        $this->toolCall('late-row', ['name' => 'get_tables'], [], ['duration_ms' => 5000]);
        $trace = ['X-DreamFactory-Trace-Id' => 'late-row'];
        DB::table(ToolCallNotes::TABLE)->update(['started_ms' => DB::raw('started_ms + 4000')]);
        $this->assertSame('10.9.9.9', $this->record($this->key->api_key, '', 'GET', $trace)->client_ip);
        // Long after it, the same trace id says nothing.
        DB::table(ToolCallNotes::TABLE)->update(['started_ms' => DB::raw('started_ms - 60000')]);
        $this->assertSame('127.0.0.1', $this->record($this->key->api_key, '', 'GET', $trace)->client_ip);
    }

    public function testWhetherTheDataCallsOfAToolCallAreKnown()
    {
        if (!Schema::hasTable('mcp_request_log')) {
            $this->markTestSkipped('needs the log of an MCP server');
        }

        // Answered calls are known for 20 hours, refused ones for 10.
        $this->insertRow(['occurred_at' => now()->subHours(20)]);
        $this->insertRow(['occurred_at' => now()->subHours(10), 'outcome' => 'ok']);
        foreach (['success', 'error'] as $status) {
            foreach ([30, 15, 5] as $hours) {
                $this->toolCall("$status-$hours", ['name' => 'x'], [], ['status' => $status, 'created_at' => now()->subHours($hours)]);
            }
        }

        $known = array_column($this->log('view=tools&server=' . static::NAME)['resource'], 'calls_known', 'trace_id');
        ksort($known);
        $this->assertSame([
            'error-15' => false, 'error-30' => false, 'error-5' => true,
            'success-15' => true, 'success-30' => false, 'success-5' => true,
        ], $known);
    }

    public function testCallsOfAgents()
    {
        $agent = Agent::create(['name' => static::NAME, 'owner_id' => 1, 'role_id' => $this->role->id]);
        $this->record($this->key->api_key);
        $this->record($this->key->api_key, 'user');
        $expected = ['true' => 1, 'false' => 2];
        if (Schema::hasTable('mcp_request_log')) {
            $this->record($this->key->api_key, 'user', 'GET', ['X-DreamFactory-Trace-Id' => 'from-a-tool']);
            $this->toolCall('from-a-tool', ['name' => 'get_table_data']);
            $expected['true'] = 2;
        }
        // Last: the agent stays known to the application, which lives on between these calls.
        $this->record(App::whereName($agent->backingAppName())->first()->api_key);

        foreach ($expected as $agents => $count) {
            $this->assertCount($count, $this->log("agents=$agents")['resource']);
            $summary = $this->log("view=summary&agents=$agents")['resource'];
            $this->assertSame($count, array_sum(array_column($summary, 'ok')) + array_sum(array_column($summary, 'refused')));
        }
        $this->assertCount($expected['true'] - 1, $this->log('agents=true&outcome=refused')['resource']);
    }

    public function testLogRejectsWhatItCannotRead()
    {
        foreach ([
            'limit=0', 'limit=201', 'limit=abc', 'app_id=x', 'outcome=maybe', 'view=other', 'since=yesterday', 'until=2026-13-45',
            'console=maybe', 'agents=maybe', 'lookup=maybe', 'view=addresses&app_id=x', 'service=%FF', 'app_id=2147483648', 'user_id=99999999999', 'role_id=99999999999',
            'agent_id=99999999999', 'view=tools&app_id=99999999999', 'view=summary&role_id=99999999999',
        ] as $query) {
            $this->log($query, 400);
        }
        $this->assertSame([], $this->log('app_id=2147483647&before=99999999999')['resource']);
        $this->assertSame(404, $this->send('GET', '/api/v2/system/request_log/5', null, $this->admin())->getStatusCode());
    }

    public function testLogIsForAdministratorsAndReadOnly()
    {
        RoleServiceAccess::create([
            'role_id' => $this->role->id, 'service_id' => Service::whereName('system')->value('id'), 'component' => '*',
            'verb_mask' => 31, 'requestor_mask' => 3, 'filters' => [], 'filter_op' => 'AND',
        ]);
        Cache::flush();
        $this->assertContains($this->send('GET', '/api/v2/system/request_log', $this->key->api_key)->getStatusCode(), [401, 403]);

        foreach (['POST', 'PATCH', 'DELETE'] as $verb) {
            $status = $this->send($verb, '/api/v2/system/request_log', null, $this->admin(), ['resource' => []])->getStatusCode();
            $this->assertGreaterThanOrEqual(400, $status);
            $this->assertLessThan(500, $status, $verb);
        }
    }

    public function testPruningDropsOldKeysWithTheLedger()
    {
        OldKeys::remember($this->key, 'recent');
        OldKeys::remember($this->key, 'old');
        DB::table(OldKeys::TABLE)->where('digest', hash('sha256', 'old'))->update(['retired_at' => now()->subDays(100)]);

        $this->assertSame(0, Artisan::call('agents:prune-ledger', ['--days' => 90]));

        $this->assertNull(OldKeys::find('old'));
        $this->assertNotNull(OldKeys::find('recent'));
    }

    public function testCallsWithTheKeysOfDreamFactorysOwnPages()
    {
        $docs = \Illuminate\Support\Facades\DB::table('app')->where('name', 'api_docs')->value('id')
            ?? \Illuminate\Support\Facades\DB::table('app')->insertGetId(['name' => 'api_docs', 'api_key' => str_repeat('d', 64), 'type' => 0, 'is_active' => true]);
        $this->insertRow(['app_id' => $this->key->id, 'outcome' => 'ok', 'status_code' => 200]);
        $this->insertRow(['app_id' => $docs, 'outcome' => 'ok', 'status_code' => 200]);
        $this->insertRow(['app_id' => null, 'user_id' => null, 'outcome' => 'refused', 'reason' => 'no_credentials', 'status_code' => 400]);
        $answer = $this->log('counts=true&service=other');
        $this->assertSame([false, true, false], array_column($answer['resource'], 'built_in'));
        $this->assertSame([3, 1], [$answer['meta']['counts']['all']['calls'], $answer['meta']['counts']['all']['sampled_calls']]);
        $summary = array_column($this->log('view=summary&service=other')['resource'], 'built_in', 'app_id');
        $this->assertSame([true, false], [$summary[$docs], $summary[$this->key->id]]);
    }
}
