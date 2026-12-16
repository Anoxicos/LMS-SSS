<?php

namespace App\Http\Controllers;

use App\Exports\KpiExport;
use App\Models\Company;
use App\Models\Course;
use App\Services\KpiMetrics;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use Vinkla\Hashids\Facades\Hashids;

class KpiController extends Controller
{
    private const MAX_DAYS = 731;

    public function index(Request $request, KpiMetrics $metrics)
    {
        return Inertia::render('kpis/index', $this->report($request, $metrics));
    }

    public function export(Request $request, KpiMetrics $metrics)
    {
        $report = $this->report($request, $metrics);
        $course = $report['filters']['course'];

        // The sheets set a value binder for the whole process, which would change later imports in a worker.
        $binder = Cell::getValueBinder();

        try {
            return Excel::download(
                new KpiExport($report, $course ? Course::findOrFail($this->decode($course))->title : null),
                "kpis-{$report['filters']['from']}-{$report['filters']['to']}.xlsx"
            );
        } finally {
            Cell::setValueBinder($binder);
        }
    }

    private function report(Request $request, KpiMetrics $metrics): array
    {
        $user = $request->user();
        $isSuperAdmin = $user->hasRole('Super-admin');
        $company = $isSuperAdmin ? null : $user->company;
        // Without a company, the scope of an admin would silently widen to every company.
        abort_unless($isSuperAdmin || ($user->hasRole('Admin') && $company), 403);

        $validated = $request->validate([
            'period' => ['nullable', Rule::in(['30d', '90d', '12m', 'ytd', 'custom'])],
            'from' => ['exclude_unless:period,custom', 'bail', 'required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'to' => ['exclude_unless:period,custom', 'bail', 'required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:today'],
            'company' => $isSuperAdmin ? ['nullable', 'string'] : ['exclude'],
            'course' => ['nullable', 'string'],
        ]);
        $period = $validated['period'] ?? '90d';
        [$from, $to] = $this->dates($period, $validated);

        if ($hashid = $validated['company'] ?? null) {
            $company = Company::findOrFail($this->decode($hashid));
        }
        $hashid = $validated['course'] ?? null;
        $course = $hashid ? Course::findOrFail($this->decode($hashid)) : null;

        $filters = [
            'period' => $period,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'company' => $isSuperAdmin ? $company?->hashid : null,
            'course' => $course?->hashid,
        ];

        $report = $metrics->report($user, $from, $to, $company, $course, $isSuperAdmin);

        return [
            'filters' => $filters + $report['filters'],
            'scope' => ['is_super_admin' => $isSuperAdmin, 'company_name' => $company?->name],
            'export_url' => route('kpis.export', array_filter(
                $period === 'custom' ? $filters : array_diff_key($filters, ['from' => true, 'to' => true])
            )),
        ] + $report;
    }

    /** @return array{Carbon, Carbon} the first and last day, both included */
    private function dates(string $period, array $validated): array
    {
        $today = today();

        if ($period !== 'custom') {
            return [match ($period) {
                '30d' => $today->copy()->subDays(29),
                '90d' => $today->copy()->subDays(89),
                '12m' => $today->copy()->subMonthsNoOverflow(12)->addDay(),
                'ytd' => $today->copy()->startOfYear(),
            }, $today];
        }

        $to = Carbon::parse($validated['to']);
        $earliest = $to->copy()->subDays(self::MAX_DAYS - 1)->toDateString();
        Validator::make($validated, ['from' => "after_or_equal:$earliest"])->validate();

        return [Carbon::parse($validated['from']), $to];
    }

    private function decode(string $hashid): int
    {
        $decoded = Hashids::decode($hashid);
        abort_unless(count($decoded) === 1, 404);

        return (int) $decoded[0];
    }
}
