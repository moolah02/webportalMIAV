<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ReportQueryBuilder
{
    // Allowlisted tables and columns (must match actual DB schema)
    private const ALLOWED_TABLES = [
        'pos_terminals' => [
            'id', 'terminal_id', 'client_id', 'merchant_name', 'merchant_contact_person',
            'merchant_phone', 'physical_address', 'region', 'city', 'area', 'business_type',
            'installation_date', 'terminal_model', 'serial_number', 'status', 'last_service_date',
            'created_at', 'updated_at', 'current_status', 'source'
        ],
        'clients' => [
            'id', 'client_code', 'company_name', 'email', 'phone', 'address', 'city', 'region',
            'contract_start_date', 'contract_end_date', 'status', 'priority', 'created_at', 'updated_at'
        ],
        // regions has no is_active column — offering it broke the report with a
        // raw SQL error as soon as it was ticked.
        'regions' => [
            'id', 'name', 'description', 'created_at', 'updated_at'
        ],
        'visits' => [
            'id', 'merchant_id', 'merchant_name', 'employee_id', 'assignment_id', 'completed_at',
            'site_visited', 'non_visit_reason', 'non_activation_reason', 'escalation_owner_name',
            'contact_person', 'phone_number', 'new_contact_person', 'new_phone_number',
            'new_physical_address', 'visit_summary', 'action_points', 'terminal_comments',
            'condition_notes', 'latitude', 'longitude', 'created_at', 'updated_at'
        ],
        'technician_visits' => [
            'id', 'visit_id', 'technician_id', 'pos_terminal_id', 'job_assignment_id',
            'started_at', 'ended_at', 'visit_date', 'terminal_status', 'terminal_status_during_visit', 'terminal_condition',
            'condition_notes', 'issues_found', 'corrective_action', 'visit_summary',
            'outcome', 'serial_snapshot', 'device_type_snapshot',
            'site_visited', 'non_visit_reason', 'non_activation_reason', 'escalation_owner_name',
            'latitude', 'longitude', 'created_at', 'updated_at'
        ],
        'visit_terminals' => [
            'id', 'visit_id', 'terminal_id', 'status', 'state', 'condition', 'serial_number', 'terminal_model',
            'device_type', 'comments', 'created_at', 'updated_at'
        ],
        'tickets' => [
            'id', 'ticket_id', 'technician_id', 'pos_terminal_id', 'client_id', 'visit_id',
            'issue_type', 'priority', 'title', 'description', 'status', 'assigned_to',
            'created_at', 'updated_at', 'resolved_at'
        ],
        'job_assignments' => [
            'id', 'assignment_id', 'technician_id', 'region_id', 'client_id', 'project_id',
            'scheduled_date', 'service_type', 'priority', 'status', 'created_at', 'updated_at'
        ],
        'projects' => [
            'id', 'project_code', 'project_name', 'client_id', 'project_type', 'description',
            'start_date', 'end_date', 'status', 'priority', 'created_by', 'created_at', 'updated_at'
        ],
        // Technician names for visit reports (only non-sensitive columns)
        'employees' => [
            'id', 'employee_number', 'first_name', 'last_name'
        ]
    ];

    // Allowlisted joins (verified against actual DB foreign keys)
    private const ALLOWED_JOINS = [
        'pos_terminals.client_id = clients.id',
        'visit_terminals.visit_id = visits.id',
        'visit_terminals.terminal_id = pos_terminals.id',
        'visits.assignment_id = job_assignments.id',
        'technician_visits.visit_id = visits.id',
        'technician_visits.pos_terminal_id = pos_terminals.id',
        'technician_visits.job_assignment_id = job_assignments.id',
        'tickets.pos_terminal_id = pos_terminals.id',
        'tickets.client_id = clients.id',
        'job_assignments.project_id = projects.id',
        'job_assignments.client_id = clients.id',
        'job_assignments.region_id = regions.id',
        // Technician names (added last so existing auto-join paths are unchanged)
        'technician_visits.technician_id = employees.id',
        'visits.employee_id = employees.id',
        'job_assignments.technician_id = employees.id',
    ];

    /**
     * Fields that are not columns: a fixed SQL expression offered as one field.
     *
     * The office asked for the technician's name on a report the way the
     * Technician Visits page shows it. First and last name were already
     * available, but as two separate fields in their own group, which reads as
     * the name being missing - you have to know to add both.
     *
     * The expression is a constant written here and is never built from
     * anything the user sends. The allow-list that guards every other column
     * is untouched: a key either is in this map or it is not, and the value is
     * never derived from the request. Selectable and filterable; NOT allowed in
     * GROUP BY or ORDER BY, which quote an identifier straight into the SQL and
     * would break on an expression - validateFilterColumn refuses it there.
     */
    private const VIRTUAL_COLUMNS = [
        'employees.technician' => "TRIM(CONCAT_WS(' ', `employees`.`first_name`, `employees`.`last_name`))",
    ];

    // A visit, its terminal row and its report detail row describe the same visit.
    // When a report needs more than one of these tables they are linked to each
    // other through the visit, never separately to the terminal: joined separately,
    // a terminal with three visits repeats every visit's details three times.
    private const VISIT_TABLES = ['technician_visits', 'visit_terminals', 'visits'];

    private const AGGREGATE_FUNCTIONS = ['COUNT', 'SUM', 'AVG', 'MIN', 'MAX'];

    private const ALLOWED_OPERATORS = ['=', '!=', '<', '>', '<=', '>=', 'like', 'not like', 'between_dates', 'in', 'is_not_empty', 'is_empty'];

    public function buildQuery(array $config): array
    {
        $this->validateConfig($config);

        $baseTable = $config['base']['table'];
        $query = DB::table($baseTable);

        // --- Auto-join detection ---
        // Collect all tables referenced in select fields
        $referencedTables = [];
        foreach ($config['select'] as $field) {
            if (strpos($field['expr'], '.') !== false) {
                [$table] = explode('.', $field['expr'], 2);
                $referencedTables[] = $table;
            }
        }
        // Also collect tables referenced in where filters
        foreach ($config['where'] ?? [] as $filter) {
            if (!empty($filter['column']) && strpos($filter['column'], '.') !== false) {
                [$table] = explode('.', $filter['column'], 2);
                $referencedTables[] = $table;
            }
        }
        // The sort column is validated but never adds a join by itself: linking a
        // table only to sort by it would repeat rows (see applySort).
        if (!empty($config['sort_column'])) {
            $this->validateFilterColumn($config['sort_column']);
        }

        // Track joined tables by name to avoid duplicate joins
        $joinedTables = [$baseTable];

        // Apply auto-detected joins first
        foreach ($this->detectRequiredJoins($baseTable, $referencedTables) as $join) {
            if (!in_array($join['join_table'], $joinedTables)) {
                $this->applyJoin($query, $join);
                $joinedTables[] = $join['join_table'];
            }
        }

        // Apply any explicit joins from config (skip duplicates)
        foreach ($config['joins'] ?? [] as $join) {
            if (!isset($join['join_table'])) {
                [$rs] = array_slice(explode(' = ', $join['on'], 2), 1);
                [$join['join_table']] = explode('.', $rs, 2);
            }
            if (!in_array($join['join_table'], $joinedTables)) {
                $this->applyJoin($query, $join);
                $joinedTables[] = $join['join_table'];
            }
        }

        // Build select fields — wrap in DB::raw() so Laravel does NOT re-quote
        // the backtick-quoted strings we generate ourselves.
        $selectFields = [];
        foreach ($config['select'] as $field) {
            $selectFields[] = DB::raw($this->buildSelectField($field));
        }
        $query->select($selectFields);

        // Apply grouping — wrap as DB::raw so column refs aren't re-quoted
        if (!empty($config['group_by'])) {
            $query->groupBy(array_map(fn($g) => DB::raw($this->quoteExpression($g)), $config['group_by']));
        }

        // Apply WHERE filters
        if (!empty($config['where'])) {
            $this->applyWhereFilters($query, $config['where']);
        }

        // Whether the terminal has ever been visited.
        //
        // This is not a where clause and cannot be written as one: it asks
        // whether a row exists in another table, and no comparison operator
        // says that. It is why "terminals nobody has been to yet" could not be
        // asked for at all before.
        if (!empty($config['visit_state'])) {
            $this->applyVisitState($query, $baseTable, $config['visit_state']);
        }

        // Apply HAVING filters (for aggregate conditions on grouped queries)
        if (!empty($config['having'])) {
            $this->applyHavingFilters($query, $config['having']);
        }

        // Apply ordering — wrap as DB::raw so column refs aren't re-quoted
        if (!empty($config['order_by'])) {
            foreach ($config['order_by'] as $order) {
                $query->orderBy(DB::raw($this->quoteExpression($order['expr'])), $order['dir'] ?? 'ASC');
            }
        } elseif (!empty($config['sort']) && empty($config['group_by'])) {
            $this->applySort($query, $config, $baseTable, $joinedTables);
        }

        // Apply limit
        $limit = min($config['limit'] ?? 100, 10000);
        if (!empty($config['download_all']) && $config['download_all']) {
            $limit = null;
        }

        if ($limit) {
            $query->limit($limit);
        }

        return [
            'query' => $query,
            'sql'   => $query->toSql()
        ];
    }

    /**
     * Row order for reports without aggregates.
     *   activity  — most recently added or edited first (a visit report uses the visit table)
     *   date_desc — the chosen date column, newest first
     *   date_asc  — the chosen date column, oldest first
     */
    private function applySort($query, array $config, string $baseTable, array $joinedTables): void
    {
        $sort = $config['sort'];

        if (in_array($sort, ['date_desc', 'date_asc'], true) && !empty($config['sort_column'])) {
            [$sortTable] = explode('.', $config['sort_column'], 2);
            if (in_array($sortTable, $joinedTables, true)) {
                $query->orderBy($config['sort_column'], $sort === 'date_asc' ? 'asc' : 'desc');
                return;
            }
            // That date's table isn't part of the report: newest added or edited first instead.
            $sort = 'activity';
        }

        if ($sort === 'activity') {
            $table = $baseTable;
            if (!in_array($baseTable, self::VISIT_TABLES, true)) {
                foreach (self::VISIT_TABLES as $visitTable) {
                    if (in_array($visitTable, $joinedTables, true)) {
                        $table = $visitTable;
                        break;
                    }
                }
            }
            $columns = self::ALLOWED_TABLES[$table] ?? [];
            if (in_array('updated_at', $columns, true)) {
                $query->orderBy("{$table}.updated_at", 'desc');
            }
            if (in_array('created_at', $columns, true)) {
                $query->orderBy("{$table}.created_at", 'desc');
            }
        }
    }

    // -------------------------------------------------------------------------
    // Auto-join detection via BFS over a graph built from ALLOWED_JOINS
    // -------------------------------------------------------------------------

    private function buildJoinGraph(): array
    {
        $graph = [];
        foreach (self::ALLOWED_JOINS as $condition) {
            [$left, $right] = explode(' = ', $condition, 2);
            [$leftTable]  = explode('.', $left, 2);
            [$rightTable] = explode('.', $right, 2);

            // Bidirectional: either table can be the base
            $graph[$leftTable][$rightTable]  = $condition;
            $graph[$rightTable][$leftTable]  = $condition;
        }
        return $graph;
    }

    /**
     * Restricts a terminal report to those never visited, or those visited.
     *
     * Deliberately an EXISTS against visit_terminals rather than a condition
     * on the join: a report that also shows visit columns is already LEFT
     * JOINed to them, and "no visit row" has to be asked of the table, not of
     * the joined result, or a terminal with three visits answers three times.
     */
    private function applyVisitState($query, string $baseTable, string $state): void
    {
        if ($baseTable !== 'pos_terminals') {
            throw new InvalidArgumentException(
                'The visited filter only makes sense on a POS Terminals report, '
                . 'where each row is one terminal.'
            );
        }

        if (!in_array($state, ['never', 'visited'], true)) {
            throw new InvalidArgumentException('Unknown visited filter: ' . $state);
        }

        $hasAVisit = function ($q) {
            $q->selectRaw('1')
              ->from('visit_terminals')
              ->whereColumn('visit_terminals.terminal_id', 'pos_terminals.id');
        };

        $state === 'never'
            ? $query->whereNotExists($hasAVisit)
            : $query->whereExists($hasAVisit);
    }

    private function detectRequiredJoins(string $baseTable, array $referencedTables): array
    {
        $targets = array_diff(array_unique($referencedTables), [$baseTable]);
        if (empty($targets)) {
            return [];
        }

        $graph = $this->buildJoinGraph();

        // Full BFS to build a parent map (table => parent table, condition)
        $parent    = [$baseTable => null];
        $parentCon = [];
        $queue     = [$baseTable];

        while (!empty($queue)) {
            $current = array_shift($queue);
            foreach ($graph[$current] ?? [] as $neighbor => $condition) {
                if (array_key_exists($neighbor, $parent)) {
                    continue;
                }
                $parent[$neighbor]    = $current;
                $parentCon[$neighbor] = $condition;
                $queue[]              = $neighbor;
            }
        }

        // Verify all targets are reachable
        $missing = array_values(array_filter($targets, fn($t) => !array_key_exists($t, $parent)));
        if (!empty($missing)) {
            throw new InvalidArgumentException(
                'Cannot join tables: ' . implode(', ', $missing) .
                '. No join path from base table "' . $baseTable . '".'
            );
        }

        // For each target trace back to base — collect ONLY needed intermediate nodes
        $collectNeeded = function () use ($targets, $baseTable, &$parent, &$parentCon): array {
            $needed = [];
            foreach ($targets as $target) {
                $node = $target;
                while ($node !== $baseTable) {
                    if (!isset($needed[$node])) {
                        $needed[$node] = $parentCon[$node];
                    }
                    $node = $parent[$node];
                }
            }
            return $needed;
        };
        $neededTables = $collectNeeded();

        // Visit tables: link them through the visit (see VISIT_TABLES).
        $visitTablesInUse = array_values(array_filter(
            self::VISIT_TABLES,
            fn ($t) => $t === $baseTable || isset($neededTables[$t])
        ));
        if (count($visitTablesInUse) > 1) {
            $anchor = $this->visitAnchor($baseTable, $visitTablesInUse, $parent);
            foreach (self::VISIT_TABLES as $visitTable) {
                if ($visitTable === $anchor || $visitTable === $baseTable) {
                    continue;
                }
                $parent[$visitTable]    = $anchor;
                $parentCon[$visitTable] = $this->visitLink($anchor, $visitTable);
            }
            $neededTables = $collectNeeded();
        }

        // Emit join plan in BFS order so each table is joined after its parent
        $joinPlan  = [];
        $scheduled = [$baseTable => true];
        $queue     = [$baseTable];

        while (!empty($queue)) {
            $current = array_shift($queue);
            foreach ($neededTables as $table => $condition) {
                if ($parent[$table] === $current && !isset($scheduled[$table])) {
                    $scheduled[$table] = true;
                    $queue[]           = $table;
                    $joinPlan[]        = [
                        'on'         => $condition,
                        'type'       => 'left',
                        'join_table' => $table,
                    ];
                }
            }
        }

        return $joinPlan;
    }

    /**
     * The visit table the others hang off: the base table if it is one, otherwise
     * the preferred visit table that the report reaches without passing through
     * another visit table (technician_visits, then visit_terminals, then visits).
     */
    private function visitAnchor(string $baseTable, array $visitTablesInUse, array $parent): string
    {
        if (in_array($baseTable, self::VISIT_TABLES, true)) {
            return $baseTable;
        }
        foreach ($visitTablesInUse as $table) {
            $node = $parent[$table] ?? null;
            $viaOtherVisitTable = false;
            while ($node !== null && $node !== $baseTable) {
                if (in_array($node, self::VISIT_TABLES, true)) {
                    $viaOtherVisitTable = true;
                    break;
                }
                $node = $parent[$node] ?? null;
            }
            if (!$viaOtherVisitTable) {
                return $table;
            }
        }
        return $visitTablesInUse[0];
    }

    /** Join condition linking two visit tables on the same visit. */
    private function visitLink(string $from, string $to): string
    {
        $pair = [$from, $to];
        sort($pair);
        return match (implode('|', $pair)) {
            'technician_visits|visits'          => 'technician_visits.visit_id = visits.id',
            'visit_terminals|visits'            => 'visit_terminals.visit_id = visits.id',
            'technician_visits|visit_terminals' => 'technician_visits.visit_id = visit_terminals.visit_id',
        };
    }

    // -------------------------------------------------------------------------
    // WHERE filter handling
    // -------------------------------------------------------------------------

    private function applyWhereFilters($query, array $filters): void
    {
        foreach ($filters as $filter) {
            if (empty($filter['column']) || empty($filter['operator'])) {
                continue;
            }

            $column   = $filter['column'];
            $operator = strtolower($filter['operator']);
            $value    = $filter['value'] ?? null;

            $this->validateFilterColumn($column, true);

            if (!in_array($operator, self::ALLOWED_OPERATORS)) {
                throw new InvalidArgumentException('Invalid filter operator: ' . $operator);
            }

            // A virtual field filters on its expression. The expression is a
            // constant from VIRTUAL_COLUMNS; the VALUE is still bound by the
            // query builder, exactly as it is for a real column.
            if (array_key_exists($column, self::VIRTUAL_COLUMNS)) {
                $column = DB::raw(self::VIRTUAL_COLUMNS[$column]);
            }

            switch ($operator) {
                case 'between_dates':
                    $from = $value['from'] ?? null;
                    $to   = $value['to']   ?? null;
                    if ($from && $to) {
                        $query->whereBetween($column, [$from . ' 00:00:00', $to . ' 23:59:59']);
                    } elseif ($from) {
                        $query->where($column, '>=', $from . ' 00:00:00');
                    } elseif ($to) {
                        $query->where($column, '<=', $to . ' 23:59:59');
                    }
                    break;

                case 'in':
                    if (is_array($value) && !empty($value)) {
                        $query->whereIn($column, $value);
                    }
                    break;

                case 'is_not_empty':
                    $query->whereNotNull($column);
                    $query->where($column, '!=', '');
                    $query->where($column, '!=', '[]');
                    $query->where($column, '!=', 'null');
                    break;

                case 'is_empty':
                    $query->where(function ($emptyQuery) use ($column) {
                        $emptyQuery->whereNull($column)
                            ->orWhere($column, '')
                            ->orWhere($column, '[]')
                            ->orWhere($column, 'null');
                    });
                    break;

                case 'like':
                case 'not like':
                    if ($value !== null && $value !== '') {
                        $query->where($column, $operator, '%' . $value . '%');
                    }
                    break;

                default:
                    if ($value !== null && $value !== '') {
                        $query->where($column, $operator, $value);
                    }
                    break;
            }
        }
    }

    private function applyHavingFilters($query, array $filters): void
    {
        foreach ($filters as $filter) {
            if (empty($filter['column']) || empty($filter['operator'])) {
                continue;
            }
            $column   = $filter['column'];
            $operator = $filter['operator'];
            $value    = $filter['value'] ?? null;

            // Only allow safe operators for HAVING
            $safeOps = ['=', '!=', '<', '>', '<=', '>='];
            if (!in_array($operator, $safeOps)) {
                continue;
            }

            // The column must be an aggregate over an allowed column, e.g. COUNT(*)
            // or SUM(visits.id). Anything else — including extra SQL smuggled after
            // the function name — is rejected, and the expression is rebuilt here
            // rather than passed through, so nothing from the request reaches SQL.
            $query->havingRaw($this->buildAggregateExpression($column) . ' ' . $operator . ' ?', [$value]);
        }
    }

    /**
     * Rebuild "COUNT(*)" / "SUM(table.column)" from its parts after checking both
     * against the allow-lists. The returned string is built here, never taken
     * from the request, so a HAVING clause cannot carry SQL into the query.
     */
    private function buildAggregateExpression(string $expression): string
    {
        if (!preg_match('/^\s*(COUNT|SUM|AVG|MIN|MAX)\s*\(\s*(\*|[A-Za-z0-9_]+\.[A-Za-z0-9_]+)\s*\)\s*$/i', $expression, $parts)) {
            throw new InvalidArgumentException('HAVING column must be an aggregate expression such as COUNT(*) or SUM(table.column): ' . $expression);
        }

        $function = strtoupper($parts[1]);
        $argument = $parts[2];

        if ($argument === '*') {
            return $function . '(*)';
        }

        $this->validateFilterColumn($argument);

        return $function . '(' . $this->quoteExpression($argument) . ')';
    }

    private function validateFilterColumn(string $column, bool $allowVirtual = false): void
    {
        if (array_key_exists($column, self::VIRTUAL_COLUMNS)) {
            if ($allowVirtual) {
                return;
            }
            // GROUP BY and ORDER BY quote their argument as an identifier, so an
            // expression would be emitted as a column name that does not exist.
            throw new InvalidArgumentException(
                'This field can be shown and filtered on, but not grouped or sorted by: ' . $column
            );
        }

        if (strpos($column, '.') === false) {
            throw new InvalidArgumentException('Filter column must include table prefix: ' . $column);
        }

        [$table, $col] = explode('.', $column, 2);

        if (!array_key_exists($table, self::ALLOWED_TABLES)) {
            throw new InvalidArgumentException('Invalid table in filter: ' . $table);
        }

        if (!in_array($col, self::ALLOWED_TABLES[$table])) {
            throw new InvalidArgumentException('Invalid column in filter: ' . $column);
        }
    }

    // -------------------------------------------------------------------------
    // Validation
    // -------------------------------------------------------------------------

    private function validateConfig(array $config): void
    {
        if (!isset($config['base']['table'])) {
            throw new InvalidArgumentException('Base table is required');
        }

        if (!array_key_exists($config['base']['table'], self::ALLOWED_TABLES)) {
            throw new InvalidArgumentException('Invalid base table: ' . $config['base']['table']);
        }

        if (empty($config['select'])) {
            throw new InvalidArgumentException('Select fields are required');
        }

        foreach ($config['select'] as $field) {
            $this->validateSelectField($field);
        }

        if (!empty($config['joins'])) {
            foreach ($config['joins'] as $join) {
                $this->validateJoin($join);
            }
        }

        if (!empty($config['where'])) {
            foreach ($config['where'] as $filter) {
                if (!empty($filter['column'])) {
                    // Virtual fields are filterable; applyWhereFilters resolves
                    // them to their expression. Checked here too, so a bad
                    // column is refused before any query is built.
                    $this->validateFilterColumn($filter['column'], true);
                }
            }
        }

        // Grouping and ordering are quoted straight into the SQL, so they are
        // checked against the allow-list exactly like a filter column.
        if (!empty($config['group_by'])) {
            foreach ($config['group_by'] as $group) {
                $this->validateFilterColumn((string) $group);
            }
        }

        if (!empty($config['order_by'])) {
            foreach ($config['order_by'] as $order) {
                if (!empty($order['expr'])) {
                    $this->validateFilterColumn((string) $order['expr']);
                }
            }
        }
    }

    private function validateSelectField(array $field): void
    {
        // A bare '*' would select every column of the table, including ones kept off the allow-list.
        if ($field['expr'] === '*' && strtoupper((string) ($field['aggregate'] ?? '')) !== 'COUNT') {
            throw new InvalidArgumentException('"*" can only be used with COUNT.');
        }

        if (isset($field['aggregate'])) {
            if (!in_array(strtoupper($field['aggregate']), self::AGGREGATE_FUNCTIONS)) {
                throw new InvalidArgumentException('Invalid aggregate function: ' . $field['aggregate']);
            }
        }

        if (array_key_exists($field['expr'], self::VIRTUAL_COLUMNS)) {
            return;
        }

        if (strpos($field['expr'], '.') !== false) {
            [$table, $column] = explode('.', $field['expr'], 2);

            if (!array_key_exists($table, self::ALLOWED_TABLES)) {
                throw new InvalidArgumentException('Invalid table in select: ' . $table);
            }

            if (!in_array($column, self::ALLOWED_TABLES[$table])) {
                throw new InvalidArgumentException('Invalid column in select: ' . $field['expr']);
            }
        }
    }

    private function validateJoin(array $join): void
    {
        if (!isset($join['on'])) {
            throw new InvalidArgumentException('Join condition is required');
        }

        if (!in_array($join['on'], self::ALLOWED_JOINS)) {
            throw new InvalidArgumentException('Join not allowed: ' . $join['on']);
        }
    }

    // -------------------------------------------------------------------------
    // Query helpers
    // -------------------------------------------------------------------------

    private function applyJoin($query, array $join): void
    {
        $type = $join['type'] ?? 'inner';
        [$leftSide, $rightSide] = explode(' = ', $join['on'], 2);

        // Use the explicitly identified join_table (set by BFS) so we always
        // join the correct table even when the condition has it on the left side.
        $joinTable = $join['join_table'] ?? null;
        if (!$joinTable) {
            [$joinTable] = explode('.', $rightSide, 2);
        }

        switch (strtolower($type)) {
            case 'left':
                $query->leftJoin($joinTable, $leftSide, '=', $rightSide);
                break;
            case 'right':
                $query->rightJoin($joinTable, $leftSide, '=', $rightSide);
                break;
            default:
                $query->join($joinTable, $leftSide, '=', $rightSide);
                break;
        }
    }

    // MySQL JSON columns that store plain text values — must be unwrapped for display
    private const JSON_TEXT_COLUMNS = ['technician_visits.issues_found'];

    private function buildSelectField(array $field): string
    {
        // Backtick-quote table.column so reserved words (condition, status, etc.) never break.
        // COUNT(*) is a special, allowlisted case and must not become COUNT(`*`).
        // A virtual field's SQL is the constant from VIRTUAL_COLUMNS, already
        // quoted there, so it is used as written rather than treated as an
        // identifier to quote.
        $quotedExpr = match (true) {
            array_key_exists($field['expr'], self::VIRTUAL_COLUMNS) => self::VIRTUAL_COLUMNS[$field['expr']],
            $field['expr'] === '*'                                  => '*',
            default                                                 => $this->quoteExpression($field['expr']),
        };

        if (!empty($field['aggregate'])) {
            $expr = strtoupper($field['aggregate']) . '(' . $quotedExpr . ')';
        } else {
            // Unwrap JSON text columns so report shows plain string, not "\"value\""
            $expr = in_array($field['expr'], self::JSON_TEXT_COLUMNS)
                ? 'JSON_UNQUOTE(' . $quotedExpr . ')'
                : $quotedExpr;
        }

        if (isset($field['as'])) {
            $expr .= ' as `' . str_replace('`', '', $field['as']) . '`';
        } elseif (array_key_exists($field['expr'], self::VIRTUAL_COLUMNS)) {
            // Unaliased, the result column would be named after the whole
            // expression - CONCAT_WS and all - and that is what the export
            // header would read.
            [, $name] = explode('.', $field['expr'], 2);
            $expr .= ' as `' . $name . '`';
        }

        return $expr;
    }

    private function quoteExpression(string $expr): string
    {
        // table.column → `table`.`column`. Backticks in the input are stripped:
        // leaving them in would let an identifier close itself and run on.
        if (strpos($expr, '.') !== false) {
            [$table, $column] = explode('.', $expr, 2);
            return '`' . str_replace('`', '', $table) . '`.`' . str_replace('`', '', $column) . '`';
        }
        return '`' . str_replace('`', '', $expr) . '`';
    }

    // -------------------------------------------------------------------------
    // Metadata for the UI
    // -------------------------------------------------------------------------

    public function getAvailableFields(): array
    {
        $fields = [];

        foreach (self::ALLOWED_TABLES as $table => $columns) {
            $tableFields = [];

            foreach ($columns as $column) {
                $type   = $this->getColumnType($column);
                // Business-key columns that look like FKs but are real values users want to see
                $businessKeys = ['terminal_id', 'assignment_id', 'ticket_id', 'client_code', 'project_code'];

                $hidden = !in_array($column, $businessKeys)
                    && (
                        $column === 'id'
                        || str_ends_with($column, '_id')
                        || in_array($column, ['created_by', 'assigned_to', 'merchant_id'])
                    );

                $tableFields[] = [
                    'name'        => $column,
                    'expression'  => "{$table}.{$column}",
                    'type'        => $type,
                    'category'    => $this->getFieldCategory($type),
                    'label'       => $this->humanizeColumnName($column, $table),
                    'description' => $this->getFieldDescription($column, $table),
                    'hidden'      => $hidden,
                ];
            }

            // Virtual fields sit with the table they read from, at the top of
            // it, so the whole name is the first thing offered rather than
            // something you only find by knowing to add two columns.
            foreach (self::VIRTUAL_COLUMNS as $expr => $sql) {
                [$virtualTable, $name] = explode('.', $expr, 2);
                if ($virtualTable !== $table) {
                    continue;
                }
                array_unshift($tableFields, [
                    'name'        => $name,
                    'expression'  => $expr,
                    'type'        => 'string',
                    'category'    => $this->getFieldCategory('string'),
                    'label'       => $this->humanizeColumnName($name, $table),
                    'description' => $this->getFieldDescription($name, $table),
                    'hidden'      => false,
                ]);
            }

            $fields[$table] = [
                'label'  => $this->humanizeTableName($table),
                'fields' => $tableFields,
            ];
        }

        return $fields;
    }

    private function getColumnType(string $column): string
    {
        $dateColumns = [
            'created_at', 'updated_at', 'installation_date', 'last_service_date',
            'contract_start_date', 'contract_end_date', 'scheduled_date',
            'start_date', 'end_date', 'completed_at', 'resolved_at',
            'started_at', 'ended_at', 'visit_date'
        ];

        $numericColumns = ['id', 'client_id', 'region_id', 'employee_id', 'technician_id'];

        $enumColumns = [
            'status', 'current_status', 'deployment_status', 'priority',
            'project_type', 'service_type', 'issue_type', 'source', 'outcome'
        ];

        if (in_array($column, $dateColumns)) {
            return 'date';
        }
        if (in_array($column, $numericColumns)) {
            return 'numeric';
        }
        if (in_array($column, $enumColumns)) {
            return 'enum';
        }

        return 'text';
    }

    private function getFieldCategory(string $type): string
    {
        return $type === 'numeric' ? 'measures' : 'dimensions';
    }

    private function humanizeColumnName(string $column, string $table = ''): string
    {
        $tableColumnLabels = [
            'pos_terminals' => [
                'id'          => 'Terminal Record ID',
                'terminal_id' => 'Terminal Code',
                'client_id'   => 'Client (link)',
                'source'      => 'Terminal Source',
            ],
            'technician_visits' => [
                'id'                => 'Visit Record ID',
                'visit_id'          => 'Visit (link)',
                'technician_id'     => 'Technician (link)',
                // This is the pos_terminals row number, not the device's code.
                // Picked for a report it prints "67095" where the reader expects
                // "TGK80002", so the label has to say so - the code itself is
                // POS Terminals -> Terminal Code.
                'pos_terminal_id'   => 'Terminal (internal id - use Terminal Code)',
                'job_assignment_id' => 'Assignment (link)',
                'serial_snapshot'      => 'Serial No. (at visit)',
                'device_type_snapshot' => 'Model (at visit)',
                'latitude'             => 'GPS Latitude',
                'longitude'            => 'GPS Longitude',
                'site_visited'          => 'Site Visited?',
                'non_visit_reason'      => 'Reason Not Visited',
                'non_activation_reason' => 'Reason Device Not Active',
                'escalation_owner_name' => 'Escalation Owner',
                'visit_date'            => 'Visit Date',
                'terminal_status'              => 'Status on Visit (Working / Not Working / Not Found / Denied Access)',
                'terminal_status_during_visit' => 'Device State (Active / Inactive)',
            ],
            'visit_terminals' => [
                'id'          => 'Visit Terminal Record ID',
                // Despite the name this column holds pos_terminals.id, a row
                // number - the device's own code is POS Terminals -> Terminal Code.
                'terminal_id' => 'Terminal (internal id - use Terminal Code)',
                'visit_id'    => 'Visit (link)',
                'status'      => 'Status on Visit (Working / Not Working / Not Found / Denied Access)',
                'state'       => 'Device State (Active / Inactive)',
                'condition'   => 'Condition (Good / Fair / Bad)',
            ],
            'tickets' => [
                'pos_terminal_id' => 'Terminal (internal id - use Terminal Code)',
                'client_id'       => 'Client (link)',
                'visit_id'        => 'Visit (link)',
                'technician_id'   => 'Technician (link)',
                'assigned_to'     => 'Assigned To (link)',
            ],
            'job_assignments' => [
                'technician_id' => 'Technician (link)',
                'region_id'     => 'Region (link)',
                'client_id'     => 'Client (link)',
                'project_id'    => 'Project (link)',
            ],
            'visits' => [
                'merchant_id'       => 'Merchant (link)',
                'employee_id'       => 'Technician (link)',
                'assignment_id'     => 'Assignment (link)',
                'terminal_comments' => 'Corrective Action',
                'action_points'     => 'Issues Found',
                'site_visited'          => 'Site Visited?',
                'non_visit_reason'      => 'Reason Not Visited',
                'non_activation_reason' => 'Reason Device Not Active',
                'escalation_owner_name' => 'Escalation Owner',
                'condition_notes'       => 'Condition Notes',
                'latitude'              => 'GPS Latitude',
                'longitude'             => 'GPS Longitude',
            ],
            'projects' => [
                'client_id'  => 'Client (link)',
                'created_by' => 'Created By (link)',
            ],
            'employees' => [
                'id'              => 'Technician Record ID',
                'employee_number' => 'Employee No.',
                'technician'      => 'Technician',
                'first_name'      => 'Technician First Name',
                'last_name'       => 'Technician Surname',
            ],
        ];

        if ($table && isset($tableColumnLabels[$table][$column])) {
            return $tableColumnLabels[$table][$column];
        }

        return ucwords(str_replace('_', ' ', $column));
    }

    private function getFieldDescription(string $column, string $table): string
    {
        // Recorded by the technician on the tablet; the same wording on both
        // visit datasets so a report reads the same whichever one it is built on.
        $statusHelp = [
            'terminal_status'              => 'What the technician chose on the visit: Working, Not Working, Not Found, or Denied Access when the client would not let them near the device',
            'terminal_status_during_visit' => 'The same visit reduced for counting: Active, Inactive, or Access Denied where the device could not be checked at all',
        ];

        $visitCapture = [
            'site_visited'          => 'Did the technician reach the site? "1" means yes, "0" means the site was not visited',
            'non_visit_reason'      => 'Why the site was not visited, written by the technician on site',
            'non_activation_reason' => 'Why the device is not active, written by the technician on site',
            'escalation_owner_name' => 'The person this device or issue was escalated to',
        ];

        $descriptions = [
            'pos_terminals' => [
                'terminal_id'        => 'The unique code identifying this terminal (e.g. 77202614)',
                'merchant_name'      => 'Name of the business where the terminal is installed',
                'merchant_contact_person' => 'Main contact person at the merchant',
                'merchant_phone'     => 'Phone number for the merchant',
                'physical_address'   => 'Street address where the terminal is located',
                'region'             => 'Location of the terminal - one of the ten provinces',
                'city'               => 'City where the terminal is located',
                'province'           => 'Province the terminal is in',
                'area'               => 'Area or district within the city',
                'business_type'      => 'Type of business (e.g. Retail, Restaurant)',
                'installation_date'  => 'Date the terminal was first installed',
                'terminal_model'     => 'The make/model of the terminal hardware',
                'serial_number'      => 'Hardware serial number of the terminal',
                'status'             => 'Current operational status (active, offline, etc.)',
                'current_status'     => 'Latest known status of the terminal',
                'last_service_date'  => 'Date of the most recent service visit',
                'source'             => 'Where the terminal came from: office = on the original list, field_discovery = found on site by a technician (extra work)',
            ],
            'technician_visits' => [
                'started_at'                   => 'Date and time the technician arrived at the site',
                'ended_at'                     => 'Date and time the technician left the site',
                'terminal_status_during_visit' => 'STATE — terminal state recorded by the mobile app during the visit (active, inactive, not found, access denied, etc.)',
                'terminal_condition'           => 'Physical condition of the terminal (good, fair, poor, damaged)',
                'issues_found'                 => 'ISSUES FOUND — what the technician found wrong (e.g. "Missing Device", "Not Working", "No issues")',
                'corrective_action'            => 'CORRECTIVE ACTION — the fix or next step taken by the technician (e.g. "Replacement scheduled", "Follow up needed")',
                'visit_summary'                => 'Free-text notes the technician wrote about the visit',
                'condition_notes'              => 'Additional notes about the terminal condition',
                'outcome'                      => 'Outcome of the visit',
                'serial_snapshot'              => 'Serial number recorded on the tablet during the visit',
                'device_type_snapshot'         => 'Terminal model recorded on the tablet during the visit',
                'latitude'                     => 'GPS latitude where the technician recorded the visit (blank if no reading was taken)',
                'longitude'                    => 'GPS longitude where the technician recorded the visit (blank if no reading was taken)',
            ],
            'visits' => [
                'contact_person'       => 'Contact person on record at the time of the visit',
                'new_contact_person'   => 'NEW contact person captured by the technician on this visit',
                'new_phone_number'     => 'NEW phone number captured by the technician on this visit',
                'new_physical_address' => 'NEW physical address captured by the technician on this visit',
                'action_points'        => 'Issues found, as selected on the tablet',
                'terminal_comments'    => 'CORRECTIVE ACTION recorded on the tablet (e.g. "No action needed", "Follow-up needed")',
                'visit_summary'        => 'Free-text notes the technician wrote about the visit',
            ],
            'employees' => [
                'employee_number' => 'Staff number',
                'first_name'      => 'Technician first name',
                'last_name'       => 'Technician surname',
            ],
            'visit_terminals' => [
                'status'         => 'Status of the terminal as recorded during the visit',
                'condition'      => 'Physical condition noted during the visit',
                'serial_number'  => 'Serial number recorded at time of visit',
                'terminal_model' => 'Model of the terminal recorded at time of visit',
                'device_type'    => 'Type of device',
                'comments'       => 'Any additional comments from the technician',
            ],
            'job_assignments' => [
                'assignment_id'  => 'Unique reference code for this job assignment',
                'status'         => 'Current status of the assignment (pending, in progress, completed)',
                'priority'       => 'Priority level assigned to this job',
                'service_type'   => 'Type of service being performed',
                'scheduled_date' => 'Date the job is scheduled for',
            ],
            'tickets' => [
                'ticket_id'   => 'Unique reference number for this support ticket',
                'title'       => 'Short description of the issue',
                'description' => 'Full details of the reported problem',
                'priority'    => 'Urgency level of the ticket',
                'status'      => 'Current status (open, in progress, resolved)',
                'issue_type'  => 'Category of issue reported',
                'resolved_at' => 'Date and time the ticket was closed/resolved',
            ],
            'clients' => [
                'company_name'        => 'Name of the client company',
                'email'               => 'Client contact email address',
                'phone'               => 'Client contact phone number',
                'address'             => 'Client company address',
                'city'                => 'City where the client is based',
                'region'              => 'Region where the client is based',
                'contract_start_date' => 'Date the service contract began',
                'contract_end_date'   => 'Date the service contract expires',
                'status'              => 'Whether the client account is active',
                'priority'            => 'Client priority tier',
            ],
            'projects' => [
                'project_code' => 'Unique reference code for this project',
                'project_name' => 'Name of the project',
                'project_type' => 'Type of project (installation, maintenance, etc.)',
                'description'  => 'Project description and scope',
                'start_date'   => 'Date the project started',
                'end_date'     => 'Date the project is scheduled to end',
                'status'       => 'Current project status',
                'priority'     => 'Project priority level',
            ],
        ];

        // Merged in rather than declared above, where the later 'visits' and
        // 'technician_visits' keys would have overridden them.
        $descriptions['visits'] = ($descriptions['visits'] ?? []) + $visitCapture;
        $descriptions['technician_visits'] = ($descriptions['technician_visits'] ?? []) + $visitCapture + $statusHelp;
        $descriptions['visit_terminals'] = ($descriptions['visit_terminals'] ?? []) + [
            'status' => 'What the technician chose on the visit: Working, Not Working, Not Found, or Denied Access when the client would not let them near the device',
            'state'  => 'Whether the device was live: Active or Inactive, or N/A where it could not be checked — not found, or access denied',
        ];

        return $descriptions[$table][$column] ?? '';
    }

    private function humanizeTableName(string $table): string
    {
        $labels = [
            'pos_terminals'  => 'POS Terminals',
            'clients'        => 'Clients',
            'regions'        => 'Regions',
            'visits'              => 'Visits',
            'technician_visits'   => 'Technician Visits (Detail)',
            'visit_terminals'     => 'Visit Terminals',
            'tickets'        => 'Tickets',
            'job_assignments'=> 'Job Assignments',
            'projects'       => 'Projects',
            'employees'      => 'Technicians',
        ];

        return $labels[$table] ?? ucwords(str_replace('_', ' ', $table));
    }

    public function getFilterOptions(): array
    {
        return [
            'date_ranges' => [
                'today'        => 'Today',
                'last_7_days'  => 'Last 7 Days',
                'last_30_days' => 'Last 30 Days',
                'this_month'   => 'This Month',
                'custom'       => 'Custom Range'
            ],
            'regions' => DB::table('regions')->pluck('name', 'name'),
            // Regions actually recorded on terminals (terminal reports filter on this text column)
            'terminal_regions' => DB::table('pos_terminals')->whereNotNull('region')->where('region', '!=', '')
                ->distinct()->orderBy('region')->pluck('region', 'region'),
            'clients' => DB::table('clients')->where('status', 'active')->pluck('company_name', 'id'),
            'projects' => DB::table('projects')->where('status', 'active')->pluck('project_name', 'id')
        ];
    }
}
