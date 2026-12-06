<?php

namespace Tests\Unit;

use App\Services\CoverageReportService as S;
use PHPUnit\Framework\TestCase;

class CoverageReportServiceTest extends TestCase
{
    private function visit(array $attrs = []): object
    {
        return (object) ($attrs + [
            'pos_terminal_id'              => 1,
            'source'                       => 'office',
            'terminal_status'              => 'Working',
            'terminal_status_during_visit' => 'active',
            'issues_found'                 => null,
            'corrective_action'            => null,
        ]);
    }

    public function test_items_split_a_json_encoded_comma_list(): void
    {
        $this->assertSame(
            ['Merchant Not Located', 'Merchant Closed'],
            S::items('"Merchant Not Located, Merchant Closed"')
        );
    }

    public function test_items_handle_plain_text_arrays_empties_and_repeats(): void
    {
        $this->assertSame(['Resolved', 'Collected'], S::items('Resolved, Collected'));
        $this->assertSame(['A', 'B'], S::items('["A","B"]'));
        $this->assertSame(['Missing Device'], S::items('"Missing Device, missing device"'));
        $this->assertSame([], S::items(null));
        $this->assertSame([], S::items(''));
        $this->assertSame([], S::items('null'));
    }

    public function test_an_issue_other_than_no_issues_counts_as_raised(): void
    {
        $this->assertFalse(S::hasIssue([]));
        $this->assertFalse(S::hasIssue(['No issues']));
        $this->assertTrue(S::hasIssue(['No issues', 'Not In Use']));
    }

    public function test_corrective_actions_are_grouped(): void
    {
        $this->assertSame('Not recorded', S::classifyAction([]));
        $this->assertSame('Addressed', S::classifyAction(['Resolved']));
        $this->assertSame('Addressed', S::classifyAction(['Resolved', 'Replaced']));
        $this->assertSame('Outstanding', S::classifyAction(['Collected', 'Follow-up needed', 'Replaced']));
        $this->assertSame('Outstanding', S::classifyAction(['Replacement needed']));
        $this->assertSame('Outstanding', S::classifyAction(['to collect device']));
        $this->assertSame('No action required', S::classifyAction(['No action needed']));
        $this->assertSame('Other', S::classifyAction(['Something new']));
    }

    public function test_only_the_latest_visit_of_a_terminal_is_kept(): void
    {
        $latest = S::latestPerTerminal([
            $this->visit(['pos_terminal_id' => 1, 'terminal_status' => 'Not Found']),
            $this->visit(['pos_terminal_id' => 2, 'terminal_status' => 'Working']),
            $this->visit(['pos_terminal_id' => 1, 'terminal_status' => 'Working']),
            $this->visit(['pos_terminal_id' => null]),
        ]);

        $this->assertCount(2, $latest);
        $this->assertSame('Working', $latest[1]->terminal_status);
    }

    public function test_outcome_counts_each_status_once_and_leaves_out_unknown(): void
    {
        $table = S::outcomeTable([
            $this->visit(['terminal_status' => 'Working']),
            $this->visit(['terminal_status' => 'Not Found']),
            $this->visit(['terminal_status' => 'Not Found']),
            $this->visit(['terminal_status' => 'Denied Access']),
            $this->visit(['terminal_status' => 'Not Visited']),
        ]);

        $this->assertSame(['Status', 'Terminals', '% of visited'], $table['columns']);
        $this->assertSame(
            ['Working' => 1, 'Not Working' => 0, 'Not Found' => 2, 'Denied Access' => 1],
            array_column($table['rows'], 'Terminals', 'Status')
        );
        $this->assertSame(50.0, $table['rows'][2]['% of visited']);
        $this->assertStringContainsString('1 terminal(s) left out', $table['note']);
    }

    public function test_active_report_notes_how_many_are_not_active(): void
    {
        $table = S::activeTable([
            $this->visit(['terminal_status_during_visit' => 'active']),
            $this->visit(['terminal_status_during_visit' => 'inactive']),
            $this->visit(['terminal_status_during_visit' => 'not_found']),
            $this->visit(['terminal_status_during_visit' => 'access_denied']),
        ]);

        $this->assertSame(
            ['Active' => 1, 'Inactive' => 1, 'Not Found' => 1, 'Denied Access' => 1],
            array_column($table['rows'], 'Terminals', 'Status')
        );
        $this->assertStringContainsString('Not active (Inactive + Not Found): 2.', $table['note']);
    }

    public function test_issues_are_counted_one_by_one_including_no_issues(): void
    {
        $table = S::issuesTable([
            $this->visit(['issues_found' => '"Merchant Not Located, Merchant Closed"']),
            $this->visit(['issues_found' => '"Merchant Not Located"']),
            $this->visit(['issues_found' => '"No issues"']),
            $this->visit(['issues_found' => null]),
        ]);

        $this->assertSame(
            ['Merchant Not Located' => 2, 'Merchant Closed' => 1, 'No issues' => 1],
            array_column($table['rows'], 'Terminals', 'Issue')
        );
        $this->assertSame('1 terminal(s) have no issue recorded.', $table['note']);
    }

    public function test_actions_are_counted_with_a_not_recorded_row(): void
    {
        $table = S::actionsTable([
            $this->visit(['corrective_action' => 'Resolved']),
            $this->visit(['corrective_action' => 'Resolved, Follow-up needed']),
            $this->visit(['corrective_action' => null]),
        ]);

        $this->assertSame(
            ['Resolved' => 2, 'Follow-up needed' => 1, 'Not recorded' => 1],
            array_column($table['rows'], 'Terminals', 'Corrective action')
        );
    }

    public function test_attended_to_is_addressed_over_issues_raised(): void
    {
        $table = S::attendedTable([
            $this->visit(['issues_found' => '"Hardware Fault"', 'corrective_action' => 'Resolved']),
            $this->visit(['issues_found' => '"Hardware Fault, Missing Device"', 'corrective_action' => 'Collected, Follow-up needed']),
            $this->visit(['issues_found' => '"Merchant Closed"', 'corrective_action' => null]),
            $this->visit(['issues_found' => '"No issues"', 'corrective_action' => 'No action needed']),
            $this->visit(['issues_found' => '"Not In Use"', 'corrective_action' => 'No action needed']),
        ]);

        $this->assertSame(
            ['Addressed' => 1, 'Outstanding' => 1, 'No action required' => 1, 'Not recorded' => 1],
            array_column($table['rows'], 'Terminals', 'Status')
        );
        $this->assertSame(25.0, $table['rows'][0]['% of issues raised']);
        $this->assertStringContainsString('Attended to: 25% (1 of 4', $table['note']);
    }

    public function test_percent_is_one_decimal_and_safe_on_zero(): void
    {
        $this->assertSame(5.1, S::pct(937, 18543));
        $this->assertNull(S::pct(0, 0));
    }
}
