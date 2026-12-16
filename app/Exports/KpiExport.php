<?php

namespace App\Exports;

use App\Exports\Sheets\KpiSheet;
use Illuminate\Support\Arr;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class KpiExport implements WithMultipleSheets
{
    private const PERIODS = [
        '30d' => 'Last 30 days',
        '90d' => 'Last 90 days',
        '12m' => 'Last 12 months',
        'ytd' => 'Year to date',
        'custom' => 'Custom',
    ];

    private const FIGURES = [
        'assigned' => 'Assigned training',
        'completions' => 'Completions',
        'on_time_rate' => 'On-time rate (%)',
        'on_time_denominator' => 'Deadlines passed',
        'pass_rate' => 'Exam pass rate (%)',
        'pass_denominator' => 'Exams with a result',
        'overdue' => 'Overdue today',
    ];

    /** @param array $report the props of the KPI page */
    public function __construct(private array $report, private ?string $course)
    {
    }

    public function sheets(): array
    {
        $isSuperAdmin = $this->report['scope']['is_super_admin'];

        return [
            $this->summary(),
            // With one company selected, the summary already covers it.
            ...($isSuperAdmin && !$this->report['filters']['company'] ? [$this->table('Companies', 'Company', 'name', $this->report['companies'])] : []),
            $this->table('Courses', 'Course', 'title', $this->report['courses']),
        ];
    }

    private function summary(): KpiSheet
    {
        $filters = $this->report['filters'];
        $kpis = $this->report['kpis'];
        $rows = [
            ['Period', self::PERIODS[$filters['period']]],
            ['From', $filters['from']],
            ['To', $filters['to']],
            ['Compared with', "{$filters['previous_from']} to {$filters['previous_to']}"],
            ['Company', $this->report['scope']['company_name'] ?? 'All companies'],
            ['Course', $this->course ?? 'All courses'],
            ['Today', today()->toDateString()],
            [],
            ['KPI', 'Value', 'Numerator', 'Denominator', 'Previous value', 'Definition'],
        ];

        foreach ([
            ['on_time_rate', 'On-time rate (%)', 'Training whose deadline passed in the period, percent completed on or before the last day.'],
            ['completions', 'Completions', 'Training completed in the period.'],
            ['hours', 'Training hours', 'Sum of the course durations of those completions.'],
            ['pass_rate', 'Exam pass rate (%)', 'Final exams submitted in the period with a result, percent passed.'],
            ['pass_rate.first_attempt', 'First-attempt pass rate (%)', 'The same, counting only the first exam with a result for each training.'],
            ['approval_days', 'Approval time (days)', 'Median days from request to decision, for requests approved or rejected in the period.'],
        ] as [$key, $label, $definition]) {
            $kpi = Arr::get($kpis, $key);
            $rows[] = [$label, $kpi['value'], $kpi['numerator'] ?? null, $kpi['denominator'] ?? null, $kpi['previous']['value'] ?? null, $definition];
        }

        return new KpiSheet('Summary', [
            ...$rows,
            ['Overdue today', $kpis['overdue_now']['value'], $kpis['overdue_now']['value'], $kpis['overdue_now']['open'], null,
                'Unfinished training past its deadline today, out of all unfinished training with a deadline. Not tied to the period.'],
            ['Expired qualifications', $kpis['renewals_now']['expired'], null, null, null,
                'Completed training whose validity has ended and that was not taken again. Not tied to the period.'],
            ['Qualifications expiring within 90 days', $kpis['renewals_now']['expiring_90'], null, null, null,
                'Completed training whose validity ends in the next 90 days and that was not taken again. Not tied to the period.'],
        ], 9);
    }

    private function table(string $sheet, string $heading, string $name, iterable $items): KpiSheet
    {
        $rows = [[$heading, ...array_values(self::FIGURES)]];
        foreach ($items as $item) {
            $rows[] = [$item[$name], ...array_map(fn ($key) => $item[$key], array_keys(self::FIGURES))];
        }

        return new KpiSheet($sheet, $rows, 1);
    }
}
