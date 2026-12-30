<?php

use DreamFactory\Core\Agents\Support\CallOutcome;
use DreamFactory\Core\Agents\Support\ErrorText;
use DreamFactory\Core\Agents\Support\FilterShape;
use DreamFactory\Core\Agents\Support\QueryShape;
use DreamFactory\Core\Agents\Support\Refusal;
use DreamFactory\Core\Agents\Support\Text;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What the request log keeps of a query, a body and an error message: names
 * and operators, never a value.
 */
class RequestLogShapeTest extends \DreamFactory\Core\Testing\TestCase
{
    public static function filters(): array
    {
        return [
            'one comparison'         => ["member_id = 12345", 'member_id = ?'],
            'and, in list'           => ["(member_id = 'A1') and (status in ('open','held'))", 'member_id = ?, status in ?'],
            'word without quotes'    => ['name = Smith', 'name = ?'],
            'two words'              => ['name = Anna Smith', 'name = ?'],
            'quote inside the value' => ["name = 'O'Brien'", '?'],
            'and inside the value'   => ["name = 'Smith and ssn = 900'", 'name = ?'],
            'value first'            => ["'Smith' = name", '?'],
            'not a filter'           => ['Smith', '?'],
            'empty'                  => ['', '?'],
        ];
    }

    #[DataProvider('filters')]
    public function testFilterKeepsNamesAndOperatorsOnly(string $filter, string $shape)
    {
        $this->assertSame($shape, FilterShape::of($filter));
    }

    public function testQueryOptionsAreListedWithoutValues()
    {
        $request = $this->request('GET', '/x?' . http_build_query([
            'fields'  => 'claim_id,amount',
            'filter'  => "member_id = 'M-7781'",
            'order'   => 'amount desc',
            'limit'   => '50',
            'api_key' => 'abcdef',
            'note'    => 'Quillfeather',
        ]));

        $this->assertSame(
            'fields=claim_id,amount; filter=member_id = ?; order=amount desc; limit=50',
            QueryShape::of($request, '_table/claims')
        );
        $this->assertStringContainsString('filter=?', QueryShape::of($request, '_table/claims', false));
        $this->assertNull(QueryShape::of($request, 'orders/17'), 'only table calls have a shape');
    }

    public function testBodyIsCountedNotCopied()
    {
        $body = ['resource' => [['name' => 'Quillfeather'], ['name' => 'Smith'], ['name' => 'Jones']]];

        $this->assertSame('records=3', QueryShape::of($this->request('POST', '/x', $body), '_table/claims'));
    }

    public function testOptionsInTheBodyOfARead()
    {
        $body = ['filter' => "ssn = '900-11-2222'", 'fields' => 'claim_id', 'limit' => 5];
        $this->assertSame('fields=claim_id; filter=ssn = ?; limit=5', QueryShape::of($this->request('GET', '/x', $body), '_table/claims'));
        $this->assertSame('fields=status; filter=ssn = ?; limit=5', QueryShape::of($this->request('GET', '/x?fields=status', $body), '_table/claims'), 'the address comes first');
        $this->assertSame('filter=ssn = ?; records=1', QueryShape::of($this->request('PATCH', '/x', ['resource' => [['status' => 'open']], 'filter' => "ssn = '9'"]), '_table/claims'));
        $this->assertSame('records=1', QueryShape::of($this->request('POST', '/x', ['order' => 'Quillfeather', 'filter' => 'Smith']), '_table/claims'), 'a record');
    }

    public function testCountsAndFieldsOfRelatedRecords()
    {
        $this->assertSame('filter=ssn = ?; count_only=true', QueryShape::of($this->request('GET', '/x?count_only=true&filter=ssn%3D9'), '_table/claims'));
        $this->assertNull(QueryShape::of($this->request('GET', '/x?count_only=false'), '_table/claims') ?: null);
        $this->assertSame(
            'related=claims_by_member_id; claims_by_member_id.fields=claim_id,status; claims_by_member_id.order=paid_at desc',
            QueryShape::of($this->request('GET', '/x?related=claims_by_member_id&claims_by_member_id.fields=claim_id,status&claims_by_member_id.order=paid_at%20desc'), '_table/members')
        );
    }

    public function testShapeFitsItsColumn()
    {
        $fields = implode(',', array_map(fn ($i) => "a_rather_long_column_name_$i", range(1, 200)));
        $shape = QueryShape::of($this->request('GET', "/x?fields=$fields&filter=" . rawurlencode('state = CA')), '_table/claims');

        $this->assertLessThanOrEqual(QueryShape::MAX_LENGTH, mb_strlen($shape));
        $this->assertStringEndsWith('filter=state = ?', $shape);
    }

    public function testRecordIdInThePathIsKeptOnlyWhenItIsTheKey()
    {
        $this->assertSame('_table/claims/17', QueryShape::path($this->request('GET', '/x'), '_table/claims/17'));
        $this->assertSame(
            '_table/claims/' . Text::GAP,
            QueryShape::path($this->request('GET', '/x?id_field=email'), '_table/claims/a@example.com')
        );
    }

    public function testArgumentsOfAToolHaveTheShapeOfATableCall()
    {
        $asked = ['table_name' => 'members', 'fields' => ['id', 'status'], 'filter' => "member_id = 4711 and name = 'Quill'", 'limit' => 5];
        $this->assertSame('fields=id,status; filter=member_id = ?, name = ?; limit=5', QueryShape::ofArguments($asked));
        $this->assertSame('fields=id,status; filter=?; limit=5', QueryShape::ofArguments($asked, false));
        $this->assertSame('records=2', QueryShape::ofArguments(['table_name' => 'members', 'ids' => '1,2']));
        $this->assertSame('records=1', QueryShape::ofArguments(['table_name' => 'members', 'records' => [['name' => 'Quill']]]));
        // Options of other tools can mean something else.
        $this->assertNull(QueryShape::ofArguments(['filter' => 'member_id = 4711']));
        $this->assertStringNotContainsString('Quill', QueryShape::ofArguments(
            ['table_name' => 'members', 'fields' => 'id,Quill Feather', 'filter' => 'Quill Feather', 'order' => ['Quill Feather']]
        ));
    }

    public function testAnAnswerInsideAMessageIsReadForItsMessage()
    {
        $said = 'Permission Error: the role may not do this. DreamFactory said: '
            . '{"error":{"code":401,"context":null,"message":"Access Forbidden.","status_code":401}}';
        $this->assertSame(
            'Permission Error: the role may not do this. DreamFactory said: Access Forbidden.',
            ErrorText::of($said)
        );
        $this->assertStringNotContainsString('Quill', ErrorText::of(
            'Said: {"error":{"message":"Duplicate entry \'Quill\' for key name"}}', ['quill']
        ));
        $this->assertStringNotContainsString('Quill', ErrorText::of('Said: {"error":{"message":"Quill', ['quill']));
    }

    public function testErrorTextLosesStatementQuotedTextAndLongNumbers()
    {
        $gap = Text::GAP;

        $this->assertSame(
            "Duplicate entry $gap for key $gap",
            ErrorText::of("Duplicate entry 'Smith' for key 'name' (Connection: mysql, SQL: insert into t values (Smith))")
        );
        $this->assertSame("Record $gap not found in 12 tables", ErrorText::of('Record 90055 not found in 12 tables'));
        $this->assertNull(ErrorText::of(null));
        $this->assertLessThanOrEqual(300, mb_strlen(ErrorText::of(str_repeat('word ', 200))));
    }

    public function testErrorTextLosesWhatTheRequestCarried()
    {
        $request = $this->request('POST', '/x?filter=' . rawurlencode('city = Boston'), [
            'resource' => [['name' => 'Quill Feather', 'nested' => ['code' => 'zz9']]],
        ]);
        $text = ErrorText::of(
            'No Quill Feather with ZZ9 in Boston, see name',
            ErrorText::valuesOf($request, '_table/claims')
        );

        $this->assertSame(sprintf('No %1$s with %1$s in %1$s, see name', Text::GAP), $text);

        $get = $this->request('GET', '/x');
        $this->assertSame([], ErrorText::valuesOf($get, '_table/claims'), 'a table name is not a value');
        $this->assertSame(['m-7781'], ErrorText::valuesOf($get, '_table/claims/M-7781'));
        $this->assertSame(['jones'], ErrorText::valuesOf($get, 'customers/Jones'));
    }

    public function testOutcomeOfAStatusCode()
    {
        $expected = [200 => 'ok', 302 => 'ok', 400 => 'failed', 401 => 'refused', 403 => 'refused', 404 => 'failed', 429 => 'limited', 500 => 'failed'];
        foreach ($expected as $status => $outcome) {
            $this->assertSame($outcome, CallOutcome::fromStatus($status), (string) $status);
        }
    }

    private function request(string $method, string $uri, ?array $body = null): Request
    {
        return Request::create($uri, $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body ? json_encode($body) : null);
    }

    public function testRefusalNamesServiceAndTable()
    {
        foreach ([
            "This API key's role does not allow GET on claims/_table/members." => ['claims', 'members'],
            'This API key&#039;s role does not allow GET on Claims/_table/members/17.' => ['claims', 'members'],
            "This API key's role does not allow GET on claims/_table/dbo.members." => ['claims', 'dbo.members'],
            "Access forbidden. This API key's role does not allow PATCH on claims/_schema/order lines. An administrator can"
                . ' change the role.' => ['claims', 'order lines'],
            "This API key's role does not allow POST on mailer." => ['mailer', null],
            "GET access to component '_table/members' of service 'claims' is not allowed by this user's role." => ['claims', 'members'],
            "GET access to service 'claims' is not allowed by this user's role." => ['claims', null],
            'Forbidden' => null,
            '' => null,
        ] as $message => $expected) {
            $this->assertSame($expected, Refusal::notCovered($message), $message);
        }
        $this->assertNull(Refusal::notCovered(null));
    }

    public function testAnAggregateIsNamedByFunctionAndColumn(): void
    {
        $shape = fn (string $fields) => QueryShape::of($this->request('GET', '/x?group=state&fields=' . rawurlencode($fields)), '_table/claims');

        $this->assertSame('fields=SUM(amount),COUNT(*),state; group=state', $shape('SUM(amount) AS total, count(*), state'));
        $this->assertSame('fields=COUNT(DISTINCT member_id); group=state', $shape('COUNT(DISTINCT member_id)'));
        $this->assertSame('fields=?,?,?; group=state', $shape("SUM(4711),SUM('Ada'),LEFT(name)"));
    }
}
