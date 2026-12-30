<?php

namespace DreamFactory\Core\Agents\Support;

use DreamFactory\Core\Agents\Http\Middleware\ActivityLedger;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What counts as a read of personal data, for every number that is given about it: the filters of
 * system/request_log, and the previews and reports of data masking.
 *
 * A read is a call that was answered (outcome ok) and was no call of the admin interface, whether
 * somebody tried something there or a page read it for itself. It is a read of a column when its answer
 * held that column, masked or as it is: noted with the call when it was answered (PersonalFields), not
 * worked out from what the call asked for. An answer without records held nothing.
 */
final class Reads
{
    /** Kinds of answers besides those of PersonalFields. */
    public const ANY = 'any';
    public const NONE = 'none';
    /** Records were answered, and it was not noted what they held. */
    public const NOT_KNOWN = 'not_known';

    /** Lists of this length may lack a name: what was kept before, and what is kept now. */
    private const FULL = [20, PersonalFields::MAX_NAMES];

    /** Different lists of names looked at for one column; databases take about 2000 values in a statement. */
    private const MOST = 600;

    /** @return string[] */
    public static function kinds(): array
    {
        return [...PersonalFields::kinds(), self::ANY, self::NONE, self::NOT_KNOWN];
    }

    /** Whether calls note what their answers held: the migrations have run. */
    public static function available(): bool
    {
        return ActivityLedger::hasDetails();
    }

    /** Only answered calls that are not the admin interface's own. */
    public static function counted(Builder $query): Builder
    {
        RequestLogReport::withoutConsole($query);

        return $query->whereRaw(CallOutcome::sql(CallOutcome::OK));
    }

    /** Only calls whose answer held this kind of personal data, of whatever column. */
    public static function ofKind(Builder $query, string $kind): Builder
    {
        return $kind === self::NOT_KNOWN ? self::notNoted($query) : $query->whereIn('personal', PersonalFields::valuesWith($kind));
    }

    /**
     * Only calls whose answer held one column: of the table that was called, or of this table as related
     * records of another one of the same service. NOT_KNOWN: calls to the table where that was not noted.
     *
     * Works from the lists of names the calls in $query have, so set all other conditions first.
     */
    public static function ofColumn(Builder $query, string $service, string $table, string $column, string $kind = self::ANY): Builder
    {
        $query->where('service_name', strtolower($service));
        $lists = (clone $query)->whereIn('personal', PersonalFields::valuesWith(self::ANY))
            ->when(
                $kind === self::NOT_KNOWN,
                fn (Builder $q) => $q->where('table_name', $table),
                fn (Builder $q) => $q->where(function (Builder $named) use ($column): void {
                    // Only narrows down, held() decides: databases differ in the signs LIKE gives a meaning, and in
                    // the letters lower() knows.
                    $name = mb_strtolower(substr(PersonalFields::write([$column]), 2, -1));
                    $like = '%' . preg_replace(['/[^\x00-\x7F]+/u', '/[^a-z0-9%"]/'], ['%', '_'], str_replace('%', '_', $name)) . '%';
                    foreach (PersonalFields::kinds() as $list) {
                        $named->orWhereRaw("lower({$list}_fields) like ?", [$like]);
                    }
                })
            )
            ->select(['table_name', 'masked_fields', 'real_fields'])->distinct()->limit(self::MOST)->get();
        $tables = [$table => true];
        $found = [];
        foreach ($lists as $row) {
            $ofTable = strcasecmp((string) $row->table_name, $table) === 0;
            if ($ofTable) {
                $tables[$row->table_name] = true;
            }
            $held = self::held($row, $table, $column);
            $wanted = match ($kind) {
                PersonalFields::MASKED, PersonalFields::REAL => $held[$kind],
                self::ANY => $held[PersonalFields::MASKED] || $held[PersonalFields::REAL],
                default => $ofTable && $held['unsure'],
            };
            if ($wanted) {
                $found[] = $row;
            }
        }

        return $query->where(function (Builder $any) use ($kind, $tables, $found): void {
            $any->whereRaw('1 = 0');
            if ($kind === self::NOT_KNOWN) {
                $any->orWhere(fn (Builder $q) => self::notNoted($q->whereIn('table_name', array_map('strval', array_keys($tables)))));
            }
            foreach (collect($found)->groupBy('table_name') as $name => $rows) {
                foreach ($rows->groupBy('masked_fields') as $masked => $same) {
                    $any->orWhere(fn (Builder $q) => $q->where('table_name', (string) $name)
                        ->where('masked_fields', (string) $masked)->whereIn('real_fields', $same->pluck('real_fields')->all()));
                }
            }
        });
    }

    /**
     * How one call's answer held a column. `unsure`: a list is full, and the name may have been left out.
     *
     * @param object $row table_name, masked_fields and real_fields of the ledger
     * @return array{masked: bool, real: bool, unsure: bool}
     */
    public static function held(object $row, string $table, string $column): array
    {
        $direct = strcasecmp((string) $row->table_name, $table) === 0;
        $relation = mb_strtolower($table) . '_by_';
        $column = mb_strtolower($column);
        $held = [];
        $full = false;
        foreach (PersonalFields::kinds() as $kind) {
            $names = PersonalFields::readAll($row->{$kind . '_fields'}) ?? [];
            $full = $full || in_array(count($names), self::FULL, true);
            $held[$kind] = false;
            foreach ($names as $name) {
                $name = mb_strtolower($name);
                // "ssn", or "members_by_member_id.ssn" for related records, also of related records.
                $held[$kind] = $held[$kind] || ($direct && $name === $column)
                    || preg_match('/(?:^|\.)' . preg_quote($relation, '/') . '[^.]*\.' . preg_quote($column, '/') . '$/u', $name) === 1;
            }
        }

        return $held + ['unsure' => $direct && $full && !$held[PersonalFields::MASKED] && !$held[PersonalFields::REAL]];
    }

    /** The time from which calls say what their answer held; null when none does. */
    public static function notedSince(): ?string
    {
        if (!self::available()) {
            return null;
        }
        $first = null;
        // One value at a time: each has its place in an index.
        foreach (PersonalFields::valuesWith(self::ANY) + [3 => 0] as $value) {
            $row = DB::table(ActivityLedger::TABLE)->where('personal', $value)->orderBy('id')->first(['id', 'occurred_at']);
            if ($row !== null && ($first === null || $row->id < $first->id)) {
                $first = $row;
            }
        }

        return $first?->occurred_at;
    }

    /** Calls that read records, or ran a routine, and do not say what the answer held. */
    private static function notNoted(Builder $query): Builder
    {
        return $query->whereNull('personal')->where(fn (Builder $q) => $q
            ->whereRaw("verb = 'GET' and resource like '!_table/%' escape '!'")
            ->orWhereRaw("resource like '!_proc/%' escape '!'")
            ->orWhereRaw("resource like '!_func/%' escape '!'"));
    }
}
