<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The ready-made coverage reports in the Report Builder: expected against
 * visited terminals, what the visits found, and what was done about it.
 *
 * Every figure counts a terminal once, on its latest visit inside the chosen
 * dates. Read-only.
 */
class CoverageReportService
{
    public const KINDS = [
        'coverage' => 'Coverage summary',
        'outcome'  => 'Device outcome',
        'active'   => 'Active and inactive',
        'issues'   => 'Issues found',
        'actions'  => 'Corrective actions',
        'attended' => 'Issues addressed',
    ];

    private const DISCOVERED  = 'field_discovery';
    private const ADDRESSED   = ['resolved', 'collected', 'replaced'];
    private const OUTSTANDING = ['follow-up needed', 'replacement needed', 'to collect device'];
    private const NO_ISSUES   = 'no issues';

    /**
     * @param  array{client_id?: ?int, region?: ?string, terminal_source?: ?string, date_from?: ?string, date_to?: ?string}  $filters
     * @return array{title: string, columns: list<string>, rows: list<array<string, mixed>>, note: ?string}
     */
    public function run(string $kind, array $filters): array
    {
        if (! isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Unknown report: ' . $kind);
        }

        $f = $this->normalise($filters);

        $report = $kind === 'coverage'
            ? $this->coverage($f)
            : $this->fromVisits($kind, $this->latestVisits($f));

        return ['title' => self::KINDS[$kind]] + $report;
    }

    // ------------------------------------------------------------- loading

    private function normalise(array $f): array
    {
        $source = $f['terminal_source'] ?? null;
        $region = isset($f['region']) ? trim((string) $f['region']) : '';

        return [
            'client_id'       => ! empty($f['client_id']) ? (int) $f['client_id'] : null,
            'region'          => $region !== '' ? $region : null,
            'terminal_source' => in_array($source, ['office', 'field_discovery'], true) ? $source : null,
            'date_from'       => $f['date_from'] ?? null,
            'date_to'         => $f['date_to'] ?? null,
        ];
    }

    private function coverage(array $f): array
    {
        $expected = DB::table('pos_terminals')
            ->when($f['client_id'], fn ($q, $v) => $q->where('pos_terminals.client_id', $v))
            ->when($f['region'], fn ($q, $v) => $q->where('pos_terminals.region', $v))
            ->where(fn ($w) => $w->whereNull('pos_terminals.source')->orWhere('pos_terminals.source', '!=', self::DISCOVERED))
            ->count();

        // Discovered terminals carry no region, so a region filter would hide every one of them.
        $discovered = DB::table('pos_terminals')
            ->when($f['client_id'], fn ($q, $v) => $q->where('pos_terminals.client_id', $v))
            ->where('pos_terminals.source', self::DISCOVERED)
            ->count();

        $latest = $this->latestVisits($f, discoveredIgnoresRegion: true, useSourceFilter: false);

        $visitedDiscovered = 0;
        foreach ($latest as $visit) {
            if (($visit->source ?? null) === self::DISCOVERED) {
                $visitedDiscovered++;
            }
        }
        $visitedOffice = count($latest) - $visitedDiscovered;
        $notYet        = max(0, $expected - $visitedOffice);

        $rows = [
            ['Measure' => 'Expected to cover (original list)', 'Terminals' => $expected, '% of expected' => null],
            ['Measure' => 'Discovered on site', 'Terminals' => $discovered, '% of expected' => null],
            ['Measure' => 'Visited, original list', 'Terminals' => $visitedOffice, '% of expected' => self::pct($visitedOffice, $expected)],
            ['Measure' => 'Visited, discovered on site', 'Terminals' => $visitedDiscovered, '% of expected' => null],
            ['Measure' => 'Visited in total', 'Terminals' => $visitedOffice + $visitedDiscovered, '% of expected' => null],
            ['Measure' => 'Not yet visited (original list)', 'Terminals' => $notYet, '% of expected' => self::pct($notYet, $expected)],
        ];

        $note = $f['region']
            ? 'Discovered terminals have no region recorded, so they are counted whichever region is chosen.'
            : null;

        return ['columns' => ['Measure', 'Terminals', '% of expected'], 'rows' => $rows, 'note' => $note];
    }

    /** Latest visit per terminal, keyed by terminal id. */
    private function latestVisits(array $f, bool $discoveredIgnoresRegion = false, bool $useSourceFilter = true): array
    {
        $query = DB::table('technician_visits as tv')
            ->join('pos_terminals as pt', 'pt.id', '=', 'tv.pos_terminal_id')
            ->when($f['client_id'], fn ($q, $v) => $q->where('pt.client_id', $v))
            ->when($f['region'], function ($q, $region) use ($discoveredIgnoresRegion) {
                $q->where(function ($w) use ($region, $discoveredIgnoresRegion) {
                    $w->where('pt.region', $region);
                    if ($discoveredIgnoresRegion) {
                        $w->orWhere('pt.source', self::DISCOVERED);
                    }
                });
            })
            ->when($useSourceFilter && $f['terminal_source'] === 'field_discovery', fn ($q) => $q->where('pt.source', self::DISCOVERED))
            ->when($useSourceFilter && $f['terminal_source'] === 'office', fn ($q) => $q->where(
                fn ($w) => $w->whereNull('pt.source')->orWhere('pt.source', '!=', self::DISCOVERED)
            ))
            ->when($f['date_from'], fn ($q, $d) => $q->where('tv.visit_date', '>=', $d . ' 00:00:00'))
            ->when($f['date_to'], fn ($q, $d) => $q->where('tv.visit_date', '<=', $d . ' 23:59:59'))
            ->orderBy('tv.visit_date')
            ->orderBy('tv.id')
            ->select(
                'tv.id', 'tv.pos_terminal_id', 'pt.source', 'tv.terminal_status',
                'tv.terminal_status_during_visit', 'tv.issues_found', 'tv.corrective_action'
            );

        return self::latestPerTerminal($query->cursor());
    }

    private function fromVisits(string $kind, array $latest): array
    {
        return match ($kind) {
            'outcome'  => self::outcomeTable($latest),
            'active'   => self::activeTable($latest),
            'issues'   => self::issuesTable($latest),
            'actions'  => self::actionsTable($latest),
            'attended' => self::attendedTable($latest),
        };
    }

    // --------------------------------------------------------- pure logic

    /** Rows must arrive oldest first: the last one seen for a terminal wins. */
    public static function latestPerTerminal(iterable $rows): array
    {
        $latest = [];
        foreach ($rows as $row) {
            $id = $row->pos_terminal_id ?? null;
            if ($id !== null) {
                $latest[$id] = $row;
            }
        }

        return $latest;
    }

    /**
     * The separate choices held in an issue or corrective-action column.
     * They are stored as one comma-joined text, JSON-encoded for issues.
     *
     * @return list<string>
     */
    public static function items(mixed $raw): array
    {
        if ($raw === null) {
            return [];
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '' || strtolower($trimmed) === 'null') {
                return [];
            }
            if ($trimmed[0] === '"' || $trimmed[0] === '[') {
                $decoded = json_decode($trimmed, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $raw = $decoded;
                }
            }
        }

        if ($raw === null) {
            return [];
        }

        $text  = is_array($raw) ? implode(',', array_map('strval', $raw)) : (string) $raw;
        $items = [];
        foreach (explode(',', $text) as $part) {
            $part = trim($part);
            if ($part !== '' && ! in_array(mb_strtolower($part), array_map('mb_strtolower', $items), true)) {
                $items[] = $part;
            }
        }

        return $items;
    }

    /** True when at least one item is something other than "No issues". */
    public static function hasIssue(array $issues): bool
    {
        foreach ($issues as $issue) {
            if (mb_strtolower($issue) !== self::NO_ISSUES) {
                return true;
            }
        }

        return false;
    }

    /** Where a visit's corrective actions leave the issue. */
    public static function classifyAction(array $actions): string
    {
        if (! $actions) {
            return 'Not recorded';
        }

        $lower = array_map('mb_strtolower', $actions);

        if (array_intersect($lower, self::OUTSTANDING)) {
            return 'Outstanding';
        }
        if (array_intersect($lower, self::ADDRESSED)) {
            return 'Addressed';
        }
        if (array_diff($lower, ['no action needed']) === []) {
            return 'No action required';
        }

        return 'Other';
    }

    public static function pct(int $part, int $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }

    public static function outcomeLabel(?string $raw): ?string
    {
        return match (self::key($raw)) {
            'working'                                                => 'Working',
            'not working'                                            => 'Not Working',
            'not found', 'missing'                                   => 'Not Found',
            'denied access', 'access denied', 'denied', 'no access'  => 'Denied Access',
            default                                                  => null,
        };
    }

    public static function stateLabel(?string $raw): ?string
    {
        return match (self::key($raw)) {
            'active'                         => 'Active',
            'inactive'                       => 'Inactive',
            'not found'                      => 'Not Found',
            'access denied', 'denied access' => 'Denied Access',
            'relocated'                      => 'Relocated',
            'replaced'                       => 'Replaced',
            default                          => null,
        };
    }

    public static function outcomeTable(array $latest): array
    {
        $counts  = ['Working' => 0, 'Not Working' => 0, 'Not Found' => 0, 'Denied Access' => 0];
        $skipped = 0;

        foreach ($latest as $visit) {
            $label = self::outcomeLabel($visit->terminal_status ?? null);
            $label === null ? $skipped++ : $counts[$label]++;
        }

        return self::table('Status', 'Terminals', $counts, '% of visited', self::skippedNote($skipped));
    }

    public static function activeTable(array $latest): array
    {
        $counts  = ['Active' => 0, 'Inactive' => 0, 'Not Found' => 0, 'Denied Access' => 0, 'Relocated' => 0, 'Replaced' => 0];
        $skipped = 0;

        foreach ($latest as $visit) {
            $label = self::stateLabel($visit->terminal_status_during_visit ?? null);
            $label === null ? $skipped++ : $counts[$label]++;
        }

        $notActive = $counts['Inactive'] + $counts['Not Found'];
        foreach (['Relocated', 'Replaced'] as $optional) {
            if ($counts[$optional] === 0) {
                unset($counts[$optional]);
            }
        }

        $note = 'Not active (Inactive + Not Found): ' . $notActive . '.';
        if ($skippedNote = self::skippedNote($skipped)) {
            $note .= ' ' . $skippedNote;
        }

        return self::table('Status', 'Terminals', $counts, '% of visited', $note);
    }

    public static function issuesTable(array $latest): array
    {
        $none = 0;
        $lists = [];
        foreach ($latest as $visit) {
            $items = self::items($visit->issues_found ?? null);
            $items ? $lists[] = $items : $none++;
        }

        return self::table(
            'Issue', 'Terminals', self::tally($lists), null,
            $none ? $none . ' terminal(s) have no issue recorded.' : null
        );
    }

    public static function actionsTable(array $latest): array
    {
        $lists = [];
        foreach ($latest as $visit) {
            $lists[] = self::items($visit->corrective_action ?? null) ?: ['Not recorded'];
        }

        return self::table('Corrective action', 'Terminals', self::tally($lists), null, null);
    }

    public static function attendedTable(array $latest): array
    {
        $counts = ['Addressed' => 0, 'Outstanding' => 0, 'No action required' => 0, 'Other' => 0, 'Not recorded' => 0];
        $raised = 0;

        foreach ($latest as $visit) {
            if (! self::hasIssue(self::items($visit->issues_found ?? null))) {
                continue;
            }
            $raised++;
            $counts[self::classifyAction(self::items($visit->corrective_action ?? null))]++;
        }

        if ($counts['Other'] === 0) {
            unset($counts['Other']);
        }

        $note = $raised > 0
            ? 'Attended to: ' . self::pct($counts['Addressed'], $raised) . '% (' . $counts['Addressed']
                . ' of ' . $raised . ' terminals with an issue were addressed).'
            : 'No terminals with an issue were raised in this selection.';

        return self::table('Status', 'Terminals', $counts, '% of issues raised', $note);
    }

    // ------------------------------------------------------------ helpers

    private static function key(?string $raw): string
    {
        return trim((string) preg_replace('/[\s_\-]+/', ' ', mb_strtolower((string) $raw)));
    }

    private static function skippedNote(int $skipped): ?string
    {
        return $skipped > 0 ? $skipped . ' terminal(s) left out: no status recorded or not visited.' : null;
    }

    /**
     * Counts per item over lists of items, one count per list at most.
     * Items differing only by case are one item, shown as first seen.
     *
     * @param  list<list<string>>  $lists
     * @return array<string, int>
     */
    private static function tally(array $lists): array
    {
        $display = [];
        $counts  = [];
        foreach ($lists as $items) {
            foreach ($items as $item) {
                $key           = mb_strtolower($item);
                $display[$key] ??= $item;
                $counts[$key]    = ($counts[$key] ?? 0) + 1;
            }
        }

        $byLabel = [];
        foreach ($counts as $key => $n) {
            $byLabel[$display[$key]] = $n;
        }

        $copy = $byLabel;
        uksort($byLabel, fn ($a, $b) => $copy[$b] <=> $copy[$a] ?: strcasecmp($a, $b));

        return $byLabel;
    }

    /**
     * @param  array<string, int>  $counts
     */
    private static function table(string $labelCol, string $countCol, array $counts, ?string $pctCol, ?string $note): array
    {
        $total   = array_sum($counts);
        $columns = $pctCol === null ? [$labelCol, $countCol] : [$labelCol, $countCol, $pctCol];

        $rows = [];
        foreach ($counts as $label => $n) {
            $row = [$labelCol => (string) $label, $countCol => $n];
            if ($pctCol !== null) {
                $row[$pctCol] = self::pct($n, $total);
            }
            $rows[] = $row;
        }

        return ['columns' => $columns, 'rows' => $rows, 'note' => $note];
    }
}
