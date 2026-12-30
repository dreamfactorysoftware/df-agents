<?php

use DreamFactory\Core\Agents\Http\Middleware\AgentKeyTtl;
use DreamFactory\Core\Utility\TestMark;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** When an agent was last active. */
class AgentKeyTtlTest extends \DreamFactory\Core\Testing\TestCase
{
    public function tearDown(): void
    {
        DB::table('agents')->where('name', 'like', 'akt_%')->delete();
        $this->app->forgetInstance('df.agent');
        // database services close their connection when they go, which needs the application
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    private function lastActive(array $headers): ?string
    {
        DB::table('agents')->where('name', 'akt_one')->update(['last_active_at' => null]);
        $request = Request::create('/api/v2/claims/_table/claim');
        $request->headers->add(['X-DreamFactory-API-Key' => 'akt-key'] + $headers);
        $this->assertSame('through', (new AgentKeyTtl())->handle($request, static fn() => 'through'));
        $this->assertSame('akt_one', app('df.agent')->name, 'it is the agent in any case');

        return DB::table('agents')->where('name', 'akt_one')->value('last_active_at');
    }

    public function testADailyTryIsNoActivity()
    {
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        DB::table('agents')->insert(['name' => 'akt_one', 'owner_id' => 1, 'role_id' => 1, 'api_key' => 'akt-key', 'key_ttl_hours' => 4, 'is_active' => true, 'key_issued_at' => now()]);
        $this->assertNotNull($this->lastActive([]));
        $this->assertNotNull($this->lastActive([TestMark::HEADER => '0.zzzzzzz.aaaaaaaaaaaa']), 'only with a mark of this server');
        $this->assertNull($this->lastActive([TestMark::HEADER => TestMark::makeForServer()]));
    }
}
