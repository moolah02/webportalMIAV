<?php

namespace Tests\Unit;

use App\Services\ReportQueryBuilder;
use InvalidArgumentException;
use Tests\TestCase;

class ReportQueryBuilderTest extends TestCase
{
    private function builder(): ReportQueryBuilder
    {
        return app(ReportQueryBuilder::class);
    }

    public function test_counts_terminals_per_model_for_one_client(): void
    {
        $sql = $this->builder()->buildQuery([
            'base'     => ['table' => 'pos_terminals'],
            'select'   => [
                ['expr' => 'pos_terminals.terminal_model', 'as' => 'Terminal Model'],
                ['expr' => '*', 'as' => 'Number of records', 'aggregate' => 'COUNT'],
            ],
            'group_by' => ['pos_terminals.terminal_model'],
            'where'    => [['column' => 'pos_terminals.client_id', 'operator' => '=', 'value' => 5]],
        ])['sql'];

        $this->assertStringContainsString('COUNT(*) as `Number of records`', $sql);
        $this->assertMatchesRegularExpression('/group by .*terminal_model/i', $sql);
        $this->assertStringContainsString('client_id', $sql);
    }

    public function test_bare_star_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder()->buildQuery([
            'base'   => ['table' => 'employees'],
            'select' => [['expr' => '*', 'as' => 'Everything']],
        ]);
    }

    public function test_star_is_only_allowed_with_count(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder()->buildQuery([
            'base'   => ['table' => 'pos_terminals'],
            'select' => [['expr' => '*', 'as' => 'Total', 'aggregate' => 'SUM']],
        ]);
    }

    public function test_empty_and_not_empty_filters_build(): void
    {
        $notEmpty = $this->builder()->buildQuery([
            'base'   => ['table' => 'technician_visits'],
            'select' => [['expr' => 'technician_visits.issues_found', 'as' => 'Issues']],
            'where'  => [['column' => 'technician_visits.issues_found', 'operator' => 'is_not_empty', 'value' => null]],
        ])['query']->toSql();

        $empty = $this->builder()->buildQuery([
            'base'   => ['table' => 'technician_visits'],
            'select' => [['expr' => 'technician_visits.issues_found', 'as' => 'Issues']],
            'where'  => [['column' => 'technician_visits.issues_found', 'operator' => 'is_empty', 'value' => null]],
        ])['query']->toSql();

        $this->assertStringContainsString('is not null', $notEmpty);
        $this->assertStringContainsString('is null', $empty);
    }

    public function test_filter_on_a_column_outside_the_allow_list_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder()->buildQuery([
            'base'   => ['table' => 'pos_terminals'],
            'select' => [['expr' => 'pos_terminals.terminal_id', 'as' => 'Code']],
            'where'  => [['column' => 'employees.password', 'operator' => '=', 'value' => 'x']],
        ]);
    }
}
