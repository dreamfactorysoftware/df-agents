<?php

use DreamFactory\Core\Agents\Support\TraceLink;
use PHPUnit\Framework\TestCase;

/**
 * Data calls and the MCP tool calls that made them are found through the trace
 * id both carry, as the different system databases return it.
 */
class TraceLinkTest extends TestCase
{
    private function toolCall(int $id, ?string $traceId, string $time = '2026-01-01 10:00:00'): object
    {
        return (object) ['id' => $id, 'request_id' => $traceId, 'created_at' => $time];
    }

    public function testIdsAreTheSameWhateverTheirCaseAndPadding()
    {
        $link = new TraceLink([
            $this->toolCall(1, 'RVTRACE-0001'),
            $this->toolCall(2, str_pad('my-trace-1', 36)),
            $this->toolCall(3, '1766690000124'),
            $this->toolCall(4, null),
        ]);
        $id = fn (?string $traceId) => $link->toolCall($traceId, '2026-01-01 09:59:59')?->id;

        $this->assertSame(1, $id('rvtrace-0001'));
        $this->assertSame(2, $id('my-trace-1'));
        $this->assertSame(3, $id('1766690000124'));
        // A database that compares numbers finds these for 1766690000124.
        $this->assertNull($id('1766690000124-b'));
        $this->assertNull($id('1766690000124.0'));
        $this->assertNull($id(null));
        $this->assertNull($id(''));
    }

    public function testDataCallBelongsToTheToolCallThatEndedAfterIt()
    {
        $link = new TraceLink([
            $this->toolCall(1, 'one-for-all', '2026-01-01 10:00:00'),
            $this->toolCall(2, 'one-for-all', '2026-01-01 10:05:00'),
        ]);

        $this->assertSame(1, $link->toolCall('one-for-all', '2026-01-01 09:59:00')->id);
        $this->assertSame(1, $link->toolCall('one-for-all', '2026-01-01 10:00:00')->id);
        $this->assertSame(2, $link->toolCall('one-for-all', '2026-01-01 10:00:01')->id);
        $this->assertSame(2, $link->toolCall('one-for-all', '2026-01-01 10:06:00')->id, 'logged a moment late');
    }

    public function testIdIsShownAsItWasSent()
    {
        $this->assertSame('My-Trace-1', TraceLink::id('My-Trace-1      '));
        $this->assertNull(TraceLink::id(str_repeat(' ', 36)));
        $this->assertNull(TraceLink::id(null));
    }
}
