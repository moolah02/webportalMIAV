<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\PosTerminal;
use App\Models\Client;
use App\Models\Employee;
use App\Models\JobAssignment;
use App\Models\Ticket;
use App\Models\Asset;
use App\Models\AssetRequest;
use App\Models\Visit;

use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    /**
     * Get dashboard data for authenticated user
     */
    public function index(Request $request)
    {
        $user = $request->user();

        // Update last login
        $user->updateLastLogin();

        return $this->getTechnicianDashboard($user);
    }



    /**
     * Get technician-specific dashboard
     */
    /**
     * How many distinct terminals this technician worked between two moments.
     *
     * Distinct terminals rather than visit rows, because the duplicates
     * already in the database would otherwise read about 14% high - 120 of the
     * 874 rows in production on 2026-12-04 were the same person filing the
     * same terminal on the same day more than once. The write path refuses
     * those now; this keeps the history honest too.
     */
    private function terminalsDoneBy($employeeId, $from, $to): int
    {
        return Visit::query()
            ->where('visits.employee_id', $employeeId)
            ->whereBetween('visits.completed_at', [$from, $to])
            ->join('visit_terminals', 'visit_terminals.visit_id', '=', 'visits.id')
            ->distinct()
            ->count('visit_terminals.terminal_id');
    }

   private function getTechnicianDashboard($user)
{
    // What this technician has actually done.
    //
    // Every one of these counted JobAssignment rows, and job_assignments is
    // empty - all 874 visits in production are walk-ins with assignment_id
    // NULL. So the first screen a technician saw after signing in told them
    // they had completed nothing this week, while Nicole had filed 45 visits.
    // Assigned work still gets counted where it exists, below; the headline
    // figures are the visits, because the visits are the work.
    $myJobs = [
        // Open assigned work, if the office is using assignments at all.
        'assigned' => JobAssignment::where('technician_id', $user->id)
                                  ->where('status', 'assigned')
                                  ->count(),
        'in_progress' => JobAssignment::where('technician_id', $user->id)
                                     ->where('status', 'in_progress')
                                     ->count(),
        'completed_today' => $this->terminalsDoneBy(
            $user->id, today()->startOfDay(), today()->endOfDay()
        ),
        'completed_this_week' => $this->terminalsDoneBy(
            $user->id, now()->startOfWeek(), now()->endOfWeek()
        ),
        // The visits themselves, as opposed to the distinct terminals counted
        // above. The two differ whenever a technician goes back to the same
        // device twice in a week, and the tablet shows both figures under
        // different words - so each is counted here rather than one being
        // shown under the other's label.
        'visits_this_week' => Visit::where('employee_id', $user->id)
            ->whereBetween('completed_at', [now()->startOfWeek(), now()->endOfWeek()])
            ->count(),
    ];

    // Upcoming assignments
    $upcomingJobs = JobAssignment::where('technician_id', $user->id)
                               ->whereIn('status', ['assigned', 'in_progress'])
                               ->with(['client:id,company_name', 'region:id,name'])
                               ->orderBy('scheduled_date')
                               ->limit(5)
                               ->get()
                               ->map(function($job) {
                                   return [
                                       'id' => $job->id,
                                       'assignment_id' => $job->assignment_id,
                                       'client_name' => $job->client->company_name ?? 'Unknown',
                                       'region' => $job->region->name ?? $job->region,
                                       'scheduled_date' => $job->scheduled_date,
                                       'status' => $job->status,
                                       'priority' => $job->priority,
                                       'terminal_count' => count($job->pos_terminals ?? []),
                                       'is_overdue' => $job->scheduled_date < now()->toDateString(),
                                   ];
                               });

    // --- Recent visits/completions (from visits + visit_terminals) ---
    $recentVisitRows = Visit::where('employee_id', $user->id)
        ->with('visitTerminals')                // relation on Visit model
        ->orderByDesc('completed_at')
        ->limit(5)
        ->get();

    // Collect all referenced POS terminal PKs to enrich with merchant/client info
    $allPtIds = $recentVisitRows->flatMap(fn($v) => $v->visitTerminals->pluck('terminal_id'))
        ->filter()
        ->unique()
        ->values();

    $posTerminalsById = collect();
    $clientsById = collect();

    if ($allPtIds->isNotEmpty()) {
        $posTerminals = PosTerminal::query()
            ->select(['id','terminal_id','merchant_name','client_id'])
            ->whereIn('id', $allPtIds)
            ->get();

        $posTerminalsById = $posTerminals->keyBy('id');

        $clientIds = $posTerminals->pluck('client_id')->filter()->unique()->values();
        if ($clientIds->isNotEmpty()) {
            $clientsById = Client::query()
                ->select(['id','company_name'])
                ->whereIn('id', $clientIds)
                ->get()
                ->keyBy('id');
        }
    }

    $recentVisits = $recentVisitRows->map(function ($visit) use ($posTerminalsById, $clientsById) {
        // Build terminal entries (merge visit_terminal row with POS terminal meta)
        $terminals = $visit->visitTerminals->map(function ($vt) use ($posTerminalsById) {
            $pt = $posTerminalsById->get($vt->terminal_id);
            return [
                'visit_terminal_id' => $vt->id,
                'terminal_pk'       => $vt->terminal_id,                 // FK to pos_terminals.id
                'terminal_id'       => $pt->terminal_id ?? null,         // human-facing TID
                'merchant_name'     => $pt->merchant_name ?? null,
                'status'            => $vt->status,
                'condition'         => $vt->condition,
                'serial_number'     => $vt->serial_number,
                'device_type'       => $vt->device_type,
                'comments'          => $vt->comments,
            ];
        })->values();

        // Try to derive a client name from any included POS terminal
        $clientName = null;
        foreach ($visit->visitTerminals as $vt) {
            $pt = $posTerminalsById->get($vt->terminal_id);
            if ($pt && $pt->client_id && isset($clientsById[$pt->client_id])) {
                $clientName = $clientsById[$pt->client_id]->company_name;
                break;
            }
        }

        return [
            'id'              => $visit->id,
            'assignment_id'   => $visit->assignment_id,
            'merchant_name'   => $visit->merchant_name, // header field from visits
            'client_name'     => $clientName ?? 'Unknown',
            'completed_at'    => optional($visit->completed_at)->toIso8601String(),
            'total_terminals' => $terminals->count(),
            'terminals'       => $terminals,
        ];
    });

    return response()->json([
        'success' => true,
        'data' => [
            'user_type' => 'technician',
            'my_jobs' => $myJobs,
            'upcoming_assignments' => $upcomingJobs,
            'territories' => JobAssignment::where('technician_id', $user->id)
                                          ->with('region:id,name')
                                          ->get()
                                          ->pluck('region.name')
                                          ->filter()
                                          ->unique()
                                          ->values(),
            'recent_visits' => $recentVisits,
            'performance' => [
                // Was JobAssignment again, so it read 0 for everyone.
                'jobs_this_month' => $this->terminalsDoneBy(
                    $user->id, now()->startOfMonth(), now()->endOfMonth()
                ),
                'avg_completion_time' => $this->getAvgCompletionTime($user->id),
                // customer_rating used to be the constant 4.5 with a TODO
                // beside it. Nothing in this system collects a rating, so the
                // tablet was showing every technician a score that had been
                // typed into the source. It is gone rather than invented; the
                // app treats a missing key as "no rating".
            ]
        ]
    ]);
}


    /**
     * Get system-wide statistics (for API consumers)
     */
    public function getStats(Request $request)
    {
        $stats = [
            'terminals' => [
                'total' => PosTerminal::count(),
                'active' => PosTerminal::where('status', 'active')->count(),
                'offline' => PosTerminal::where('status', 'offline')->count(),
                'faulty' => PosTerminal::whereIn('status', ['faulty', 'maintenance'])->count(),
            ],
            'clients' => [
                'total' => Client::where('status', 'active')->count(),
                'new_this_month' => Client::whereMonth('created_at', now()->month)->count(),
            ],
            'jobs' => [
                'total' => JobAssignment::count(),
                'pending' => JobAssignment::where('status', 'assigned')->count(),
                'completed_today' => JobAssignment::where('status', 'completed')
                                                 ->whereDate('actual_end_time', today())
                                                 ->count(),
            ],
            'tickets' => [
                'open' => Ticket::where('status', 'open')->count(),
                'critical' => Ticket::where('priority', 'critical')->count(),
            ],
            'employees' => [
                'total' => Employee::where('status', 'active')->count(),
                'technicians' => Employee::fieldTechnicians()->active()->count(),
            ]
        ];

        return response()->json([
            'success' => true,
            'data' => $stats
        ]);
    }

    /**
     * Get recent activity for dashboard
     */
    private function getRecentActivity()
    {
        $activities = collect();

        // Recent job completions
        $recentJobs = JobAssignment::where('status', 'completed')
                                  ->with(['technician:id,first_name,last_name', 'client:id,company_name'])
                                  ->latest('actual_end_time')
                                  ->limit(5)
                                  ->get();

        foreach ($recentJobs as $job) {
            $activities->push([
                'type' => 'job_completed',
                'title' => 'Job Completed',
                'description' => "{$job->technician->first_name} {$job->technician->last_name} completed job for {$job->client->company_name}",
                'time' => $job->actual_end_time->diffForHumans(),
                'icon' => '',
                'color' => '#4caf50'
            ]);
        }

        // Recent terminals added
        $recentTerminals = PosTerminal::with('client:id,company_name')
                                    ->latest()
                                    ->limit(3)
                                    ->get();

        foreach ($recentTerminals as $terminal) {
            $activities->push([
                'type' => 'terminal_added',
                'title' => 'New Terminal',
                'description' => "Terminal {$terminal->terminal_id} added for {$terminal->client->company_name}",
                'time' => $terminal->created_at->diffForHumans(),
                'icon' => '',
                'color' => '#2196f3'
            ]);
        }

        // Recent tickets resolved
        $recentTickets = Ticket::where('status', 'resolved')
                              ->latest('resolved_at')
                              ->limit(3)
                              ->get();

        foreach ($recentTickets as $ticket) {
            $activities->push([
                'type' => 'ticket_resolved',
                'title' => 'Ticket Resolved',
                'description' => "Ticket {$ticket->ticket_id} resolved",
                'time' => $ticket->resolved_at->diffForHumans(),
                'icon' => '',
                'color' => '#4caf50'
            ]);
        }

        return $activities->sortByDesc('time')->take(10)->values();
    }

    /**
     * Get regional performance data
     */
    private function getRegionalPerformance()
    {
        // Effective status, so the app's regional uptime matches the portal's
        // - see PosTerminal::EFFECTIVE_STATUS_SQL.
        // Alias is not `status`: that name would bind GROUP BY to the column.
        $regional = PosTerminal::select('region')
                              ->selectRaw(PosTerminal::EFFECTIVE_STATUS_SQL.' as effective_status')
                              ->selectRaw('count(*) as count')
                              ->whereNotNull('region')
                              ->groupBy('region', 'effective_status')
                              ->get()
                              ->groupBy('region')
                              ->map(function($regionTerminals, $region) {
                                  $total = $regionTerminals->sum('count');
                                  $active = $regionTerminals->where('effective_status', 'active')->sum('count');
                                  $issues = $regionTerminals->whereIn('effective_status', ['offline', 'faulty', 'maintenance'])->sum('count');

                                  return [
                                      'region' => $region,
                                      'total_terminals' => $total,
                                      'active_terminals' => $active,
                                      'issues' => $issues,
                                      'uptime_percentage' => $total > 0 ? round(($active / $total) * 100, 1) : 0,
                                  ];
                              })
                              ->values();

        return $regional;
    }

    /**
     * Get system alerts
     */
    private function getSystemAlerts()
    {
        $alerts = collect();

        // Critical tickets
        $criticalTickets = Ticket::where('priority', 'critical')
                                ->whereIn('status', ['open', 'in_progress'])
                                ->count();
        if ($criticalTickets > 0) {
            $alerts->push([
                'type' => 'critical',
                'message' => "{$criticalTickets} critical tickets need immediate attention",
                'icon' => ''
            ]);
        }

        // Faulty terminals
        $faultyTerminals = PosTerminal::where('status', 'faulty')->count();
        if ($faultyTerminals > 0) {
            $alerts->push([
                'type' => 'warning',
                'message' => "{$faultyTerminals} terminals are faulty",
                'icon' => ''
            ]);
        }

        // Overdue jobs
        $overdueJobs = JobAssignment::where('status', 'assigned')
                                   ->where('scheduled_date', '<', now())
                                   ->count();
        if ($overdueJobs > 0) {
            $alerts->push([
                'type' => 'warning',
                'message' => "{$overdueJobs} jobs are overdue",
                'icon' => ''
            ]);
        }

        // Low stock assets
        $lowStockAssets = Asset::whereColumn('stock_quantity', '<=', 'min_stock_level')
                              ->where('stock_quantity', '>', 0)
                              ->count();
        if ($lowStockAssets > 0) {
            $alerts->push([
                'type' => 'info',
                'message' => "{$lowStockAssets} assets are low in stock",
                'icon' => ''
            ]);
        }

        return $alerts;
    }

    /**
     * Get average completion time for technician
     */
    private function getAvgCompletionTime($technicianId)
    {
        $avgHours = JobAssignment::where('technician_id', $technicianId)
                                ->where('status', 'completed')
                                ->whereNotNull('actual_start_time')
                                ->whereNotNull('actual_end_time')
                                ->selectRaw('AVG(TIMESTAMPDIFF(HOUR, actual_start_time, actual_end_time)) as avg_hours')
                                ->value('avg_hours');

        // This used to return 4 when there was no data, with "default to 4
        // hours" beside it - and since job_assignments is empty, that constant
        // is what every technician has always been shown. Null means unknown,
        // and unknown is the truth here.
        return $avgHours === null ? null : round((float) $avgHours, 1);
    }
}
