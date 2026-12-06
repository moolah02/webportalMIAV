<?php

namespace App\Http\Controllers;

use App\Models\PosTerminal;
use App\Models\Client;
use App\Models\Region;
use App\Models\ImportMapping;
use App\Models\Category;
use App\Models\JobAssignment;
use App\Models\VisitTerminal;
use App\Support\TerminalLocation;
use App\Support\MediaUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Auth;  // ← Add this
use Illuminate\Pagination\LengthAwarePaginator;  // ← Add this
use Illuminate\Support\Facades\DB;
use App\Models\ActivityLog;
use App\Models\Visit;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;


class PosTerminalController extends Controller
{
    public function create()
    {
        $clients = Client::orderBy('company_name')->get();
        $regions = Region::orderBy('name')->pluck('name');

        // Get options - handle if Category model doesn't exist
        $statusOptions = collect(['active', 'offline', 'faulty', 'maintenance']);
        $serviceTypes = collect(['maintenance', 'installation', 'repair']);

        try {
            if (class_exists('App\Models\Category')) {
                $statusOptions = Category::getTerminalStatuses();
                $serviceTypes = Category::getServiceTypes();
            }
        } catch (\Exception $e) {
            Log::warning('Category model not available: ' . $e->getMessage());
        }

        return view('pos-terminals.create', compact(
            'clients',
            'regions',
            'statusOptions',
            'serviceTypes'
        ));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'terminal_id' => 'required|string|unique:pos_terminals,terminal_id',
            'client_id' => 'required|exists:clients,id',
            'merchant_name' => 'required|string',
            'merchant_contact_person' => 'nullable|string',
            'merchant_phone' => 'nullable|string',
            'merchant_email' => 'nullable|email',
            'physical_address' => 'nullable|string',
            'region' => 'nullable|string',
            'city' => 'nullable|string',
            'business_type' => 'nullable|string',
            'terminal_model' => 'nullable|string',
            'serial_number' => 'nullable|string',
            'installation_date' => 'nullable|date',
            'contract_details' => 'nullable|string',
        ]);

        // Terminal status is owned by field visits (mobile app) — the web must
        // never set or default it. Ignore any status sent from the web form.
        unset($validated['status'], $validated['current_status']);

        // Region and province are one idea with two column names, so the form
        // asks for it once (the Region dropdown) and the other is kept in step
        // here. Also resolves the region_id the job-assignment screens read.
        TerminalLocation::pair($validated);

        PosTerminal::create($validated);

        return redirect()->route('pos-terminals.index')
                         ->with('success', 'POS Terminal created successfully.');
    }

    public function show(PosTerminal $posTerminal)
    {
        // Load only existing relationships - remove problematic ones for now
        $posTerminal->load(['client']);

        // Try to load other relationships if they exist, but don't fail if they don't
        try {
            if (method_exists($posTerminal, 'regionModel')) {
                $posTerminal->load(['regionModel']);
            }
        } catch (\Exception $e) {
            Log::warning('Could not load regionModel: ' . $e->getMessage());
        }

        // jobAssignments() is a query, not a relation - it cannot be eager
        // loaded. See PosTerminal::jobAssignments(). Nothing in this view reads
        // it, so there is nothing to load here.

        try {
            if (method_exists($posTerminal, 'tickets')) {
                $posTerminal->load(['tickets']);
            }
        } catch (\Exception $e) {
            Log::warning('Could not load tickets: ' . $e->getMessage());
        }

        // Get related categories for display - handle if Category model doesn't exist
        $statusCategories = collect(['active', 'offline', 'faulty', 'maintenance']);
        $serviceTypes = collect(['maintenance', 'installation', 'repair']);

        try {
            if (class_exists('App\Models\Category')) {
                $statusCategories = Category::getTerminalStatuses();
                $serviceTypes = Category::getServiceTypes();
            }
        } catch (\Exception $e) {
            Log::warning('Category model not available: ' . $e->getMessage());
        }

        return view('pos-terminals.show', compact(
            'posTerminal',
            'statusCategories',
            'serviceTypes'
        ));
    }
// In PosTerminalController.php, update the getFilteredStats method:

public function getFilteredStats(Request $request)
{
    $query = PosTerminal::query();

    // Apply same filters as index method - ADD proper table prefixes
    if ($request->filled('search')) {
        $search = $request->search;
        $query->where(function($q) use ($search) {
            $q->where('pos_terminals.terminal_id', 'like', "%{$search}%")
              ->orWhere('pos_terminals.merchant_name', 'like', "%{$search}%")
              ->orWhere('pos_terminals.merchant_contact_person', 'like', "%{$search}%");
        });
    }

    if ($request->filled('client')) {
        $query->where('pos_terminals.client_id', $request->client);
    }

    if ($request->filled('status')) {
        // Filter on the EFFECTIVE status, which is what the rows now display.
        // Filtering on `status` alone returned every device for "Not yet
        // visited" and nothing for any other choice, because nothing writes
        // that column.
        $query->effectiveStatus($request->status);
    }

    if ($request->filled('region')) {
        $query->where('pos_terminals.region', $request->region);
    }

    if ($request->filled('city')) {
        $query->where('pos_terminals.city', $request->city);
    }

    $stats = $this->calculateFilteredStats($query);
    $chartData = $this->generateChartData($query->get());

    return response()->json([
        'success' => true,
        'stats' => $stats,
        'chartData' => $chartData
    ]);
}
    public function edit(PosTerminal $posTerminal)
    {
        $clients = Client::orderBy('company_name')->get();
        $regions = Region::orderBy('name')->pluck('name');

        // Get options - handle if Category model doesn't exist
        $statusOptions = collect(['active', 'offline', 'faulty', 'maintenance']);
        $serviceTypes = collect(['maintenance', 'installation', 'repair']);

        try {
            if (class_exists('App\Models\Category')) {
                $statusOptions = Category::getTerminalStatuses();
                $serviceTypes = Category::getServiceTypes();
            }
        } catch (\Exception $e) {
            Log::warning('Category model not available: ' . $e->getMessage());
        }

        return view('pos-terminals.edit', compact(
            'posTerminal',
            'clients',
            'regions',
            'statusOptions',
            'serviceTypes'
        ));
    }

    public function update(Request $request, PosTerminal $posTerminal)
    {
        $validated = $request->validate([
            'terminal_id' => 'required|string|unique:pos_terminals,terminal_id,' . $posTerminal->id,
            'client_id' => 'required|exists:clients,id',
            'merchant_name' => 'required|string',
            'merchant_contact_person' => 'nullable|string',
            'merchant_phone' => 'nullable|string',
            'merchant_email' => 'nullable|email',
            'physical_address' => 'nullable|string',
            'region' => 'nullable|string',
            'city' => 'nullable|string',
            'business_type' => 'nullable|string',
            'terminal_model' => 'nullable|string',
            'serial_number' => 'nullable|string',
            'installation_date' => 'nullable|date',
            'last_service_date' => 'nullable|date',
            'next_service_due' => 'nullable|date',
            'contract_details' => 'nullable|string',
        ]);

        // Terminal status is owned by field visits (mobile app) — the web must
        // never change it. Ignore any status sent from the web form.
        unset($validated['status'], $validated['current_status']);

        // Region and province are one idea with two column names - see store().
        TerminalLocation::pair($validated);

        $posTerminal->update($validated);

        return redirect()->route('pos-terminals.show', $posTerminal)
                         ->with('success', 'POS Terminal updated successfully.');
    }

    public function updateStatus(Request $request, PosTerminal $posTerminal)
    {
        $request->validate([
            'status' => 'required|string'
        ]);

        $posTerminal->update([
            'status' => $request->status,
            'current_status' => $request->status,
        ]);

        return back()->with('success', 'Terminal status updated successfully.');
    }

    public function destroy(PosTerminal $posTerminal)
    {
        $posTerminal->delete();

        return redirect()->route('pos-terminals.index')
                         ->with('success', 'POS Terminal deleted successfully.');
    }

    /**
     * Delete a column mapping
     */
    public function deleteColumnMapping(ImportMapping $mapping)
    {
        try {
            $mapping->delete();
            return redirect()->back()->with('success', 'Column mapping deleted successfully!');
        } catch (\Exception $e) {
            Log::error('Error deleting column mapping: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Error deleting column mapping: ' . $e->getMessage());
        }
    }

    /**
     * Toggle column mapping active status
     */
    public function toggleColumnMapping(ImportMapping $mapping)
    {
        try {
            $mapping->update(['is_active' => !$mapping->is_active]);
            $status = $mapping->is_active ? 'activated' : 'deactivated';
            return redirect()->back()->with('success', "Column mapping {$status} successfully!");
        } catch (\Exception $e) {
            Log::error('Error toggling column mapping: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Error updating column mapping: ' . $e->getMessage());
        }
    }

    /**
     * Get column mapping data for AJAX requests
     */
    public function getColumnMapping(ImportMapping $mapping)
    {
        try {
            return response()->json([
                'success' => true,
                'mapping' => $mapping
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error loading column mapping: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Export terminals to CSV
     */
    public function export(Request $request)
{
    try {
        // Terminal Inventory hides field discoveries (they have their own tab
        // and their own export), so the export must hide them too — otherwise
        // the file holds more devices than the screen it came from.
        $query = PosTerminal::with('client')
            ->where(function ($q) {
                $q->where('source', '!=', 'field_discovery')->orWhereNull('source');
            });

        // Apply same filters as index (qualified columns to avoid ambiguity)
        if ($request->filled('search')) {
            $search = $request->string('search');
            $query->where(function ($q) use ($search) {
                $q->where('pos_terminals.terminal_id', 'like', "%{$search}%")
                  ->orWhere('pos_terminals.merchant_name', 'like', "%{$search}%")
                  ->orWhere('pos_terminals.merchant_contact_person', 'like', "%{$search}%");
            });
        }

        if ($request->filled('client')) {
            $query->where('pos_terminals.client_id', $request->integer('client'));
        }

        if ($request->filled('status')) {
            $query->where('pos_terminals.status', $request->string('status'));
        }

        if ($request->filled('region')) {
            $query->where('pos_terminals.region', $request->string('region'));
        }

        if ($request->filled('city')) {
            $query->where('pos_terminals.city', $request->string('city'));
        }

        $filename = 'pos_terminals_export_' . now()->format('Y-m-d_H-i-s') . '.csv';

        return response()->streamDownload(function () use ($query) {
            $handle = fopen('php://output', 'w');

            // (Optional) BOM for Excel compatibility
            fwrite($handle, "\xEF\xBB\xBF");

            // CSV headers
            fputcsv($handle, [
                'Terminal ID',
                'Client',
                'Merchant Name',
                'Contact Person',
                'Phone',
                'Email',
                'Address',
                'City',
                'Location',
                'Business Type',
                'Terminal Model',
                'Serial Number',
                'Status',
                'Installation Date',
                'Last Service Date',
                'Next Service Due',
                'Contract Details',
            ]);

            // Stream in chunks to avoid memory issues
            $query->orderBy('pos_terminals.id')
                  ->chunk(1000, function ($rows) use ($handle) {
                      foreach ($rows as $terminal) {
                          fputcsv($handle, [
                              $terminal->terminal_id,
                              optional($terminal->client)->company_name,
                              $terminal->merchant_name,
                              $terminal->merchant_contact_person,
                              $terminal->merchant_phone,
                              $terminal->merchant_email,
                              $terminal->physical_address,
                              $terminal->city,
                              $terminal->region,
                              $terminal->business_type,
                              $terminal->terminal_model,
                              $terminal->serial_number,
                              $terminal->status,
                              (string) $terminal->installation_date,
                              (string) $terminal->last_service_date,
                              (string) $terminal->next_service_due,
                              $terminal->contract_details,
                          ]);
                      }
                  });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    } catch (\Throwable $e) {
        Log::error('Export error: ' . $e->getMessage());
        return back()->with('error', 'Export failed: ' . $e->getMessage());
    }
}


    public function showImport()
    {
        $clients = Client::orderBy('company_name')->get();

        // Get available column mappings
        $mappings = collect(); // Empty collection for now
        try {
            if (class_exists('App\Models\ImportMapping')) {
                $mappings = ImportMapping::where('is_active', true)->get();
            }
        } catch (\Exception $e) {
            Log::warning('ImportMapping model not available: ' . $e->getMessage());
        }

        return view('pos-terminals.import', compact('clients', 'mappings'));
    }

    /**
     * Show column mapping management page
     */
    public function showColumnMapping()
    {
        $clients = Client::orderBy('company_name')->get();

        $mappings = collect(); // Empty collection for now
        try {
            if (class_exists('App\Models\ImportMapping')) {
                $mappings = ImportMapping::with('client')->where('is_active', true)->get();
            }
        } catch (\Exception $e) {
            Log::warning('ImportMapping model not available: ' . $e->getMessage());
        }

        return view('pos-terminals.column-mapping', compact('clients', 'mappings'));
    }

    /**
     * Store new column mapping
     */
    // In PosTerminalController.php, update the storeColumnMapping method:

public function storeColumnMapping(Request $request)
{
    $validated = $request->validate([
        'mapping_name' => 'required|string|unique:import_mappings,mapping_name',
        'client_id' => 'nullable|exists:clients,id',
        'description' => 'nullable|string',
        'column_mappings' => 'required|array',
        'column_mappings.*' => 'nullable|integer|min:0|max:50'
    ]);

    // Fix the auth()->id() error:
    $validated['created_by'] = Auth::check() ? Auth::user()->id : null;
    $validated['is_active'] = true;

    try {
        if (class_exists('App\Models\ImportMapping')) {
            ImportMapping::create($validated);
            return redirect()->back()->with('success', 'Column mapping saved successfully!');
        } else {
            return redirect()->back()->with('error', 'ImportMapping model not available. Please create the model first.');
        }
    } catch (\Exception $e) {
        Log::error('Error saving column mapping: ' . $e->getMessage());
        return redirect()->back()->with('error', 'Error saving column mapping: ' . $e->getMessage());
    }
}


    /**
     * Field-discovered terminals with the Field Discoveries tab's filters:
     * search, and the date found (picked in Harare time; stored in UTC).
     */
    private function discoveryQuery(Request $request)
    {
        $query = PosTerminal::with(['client'])->where('source', 'field_discovery');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('pos_terminals.terminal_id', 'like', "%{$search}%")
                  ->orWhere('pos_terminals.merchant_name', 'like', "%{$search}%")
                  ->orWhere('pos_terminals.serial_number', 'like', "%{$search}%");
            });
        }

        foreach (['found_from' => 'startOfDay', 'found_to' => 'endOfDay'] as $field => $edge) {
            if (!$request->filled($field)) {
                continue;
            }
            try {
                $moment = Carbon::parse($request->input($field), 'Africa/Harare')->$edge()->utc();
                $query->where('pos_terminals.created_at', $field === 'found_from' ? '>=' : '<=', $moment);
            } catch (\Throwable $e) {
                // Ignore a malformed date rather than failing the page
            }
        }

        return $query;
    }

    /**
     * Who found each discovered terminal and on which visit.
     * terminal id => ['found_by' => name|null, 'note' => text|null,
     *                 'visit' => ['id', 'merchant', 'date']|null, 'visits' => int]
     */
    private function discoveryDetails($terminals): array
    {
        $ids = collect($terminals)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (!$ids) {
            return [];
        }

        // The tablet logs "Terminal X registered on-site by <name> — <note>" when it registers one.
        $logs = ActivityLog::with('employee:id,first_name,last_name')
            ->where('model_type', 'PosTerminal')->where('action', 'created')->whereIn('model_id', $ids)
            ->orderBy('id')->get()->unique('model_id')->keyBy('model_id');

        // The visit that lists the terminal under "other terminals found" is the visit it was found on.
        $foundOn = [];
        $visits = Visit::whereNotNull('other_terminals_found')
            ->whereRaw('JSON_LENGTH(other_terminals_found) > 0')
            ->orderBy('id')
            ->get(['id', 'other_terminals_found']);
        foreach ($visits as $v) {
            foreach ((array) $v->other_terminals_found as $entry) {
                $tid = is_array($entry) ? ($entry['id'] ?? null) : $entry;
                if (is_numeric($tid) && in_array((int) $tid, $ids, true) && !isset($foundOn[(int) $tid])) {
                    $foundOn[(int) $tid] = $v->id;
                }
            }
        }

        $visitCounts = DB::table('visit_terminals')->whereIn('terminal_id', $ids)
            ->select('terminal_id', DB::raw('count(*) as c'))->groupBy('terminal_id')->pluck('c', 'terminal_id');

        // A terminal nobody listed as found falls back to its own latest visit.
        $ownLatest = DB::table('visit_terminals')->whereIn('terminal_id', $ids)
            ->select('terminal_id', DB::raw('MAX(visit_id) as visit_id'))->groupBy('terminal_id')->pluck('visit_id', 'terminal_id');

        $visitFor = [];
        foreach ($ids as $id) {
            $visitFor[$id] = $foundOn[$id] ?? ($ownLatest[$id] ?? null);
        }
        $loaded = Visit::with('employee:id,first_name,last_name')
            ->whereIn('id', array_values(array_unique(array_filter($visitFor))))
            ->get()->keyBy('id');

        $out = [];
        foreach ($ids as $id) {
            $log  = $logs->get($id);
            $name = $log && $log->employee ? trim($log->employee->first_name . ' ' . $log->employee->last_name) : null;
            if (!$name && $log && preg_match('/registered on-site by (.+?)(?: — |$)/u', $log->description, $m)) {
                $name = $m[1];
            }
            $note  = $log && str_contains($log->description, ' — ') ? trim(explode(' — ', $log->description, 2)[1]) : null;
            $visit = isset($visitFor[$id]) ? $loaded->get($visitFor[$id]) : null;

            $out[$id] = [
                'found_by' => $name,
                'note'     => $note,
                'visit'    => $visit ? [
                    'id'             => $visit->id,
                    'merchant'       => $visit->merchant_name,
                    'date'           => $visit->completed_at,
                    'employee'       => optional($visit->employee)->full_name,
                    'assignment_id'  => $visit->assignment_id,
                    'summary'        => $visit->visit_summary,
                    'action_points'  => $visit->action_points,
                    // Only photos that reached the server count, as on the Technician Visits page.
                    'evidence_count' => count(array_filter(
                        is_array($visit->evidence) ? $visit->evidence : [],
                        fn ($u) => is_string($u) && MediaUrl::isViewable($u)
                    )),
                    'completed'      => $visit->completed_at !== null,
                ] : null,
                'visits'   => (int) ($visitCounts[$id] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * Discovered Terminals report (PDF or CSV) — the terminals on the Field
     * Discoveries tab, with the same search and dates, plus who found each one.
     */
    public function exportDiscoveries(Request $request)
    {
        $format    = $request->input('format') === 'csv' ? 'csv' : 'pdf';
        $terminals = $this->discoveryQuery($request)->orderByDesc('created_at')->get();
        $info      = $this->discoveryDetails($terminals);
        $tz        = 'Africa/Harare';

        $rows = $terminals->map(function ($t) use ($info, $tz) {
            $d     = $info[$t->id] ?? [];
            $visit = $d['visit'] ?? null;
            return [
                'found_on'   => $t->created_at ? $t->created_at->copy()->timezone($tz)->format('d M Y, H:i') : '',
                'found_by'   => $d['found_by'] ?? '',
                'terminal'   => $t->terminal_id,
                'merchant'   => $t->merchant_name,
                'client'     => optional($t->client)->company_name,
                'business'   => $t->business_type,
                'contact'    => $t->merchant_contact_person,
                'phone'      => $t->merchant_phone,
                'address'    => $t->physical_address,
                'city'       => $t->city,
                'region'     => $t->region,
                'model'      => $t->terminal_model,
                'serial'     => $t->serial_number,
                'status'     => $t->current_status ?: $t->status,
                'found_visit'=> $visit ? 'Visit #' . $visit['id'] . ($visit['merchant'] ? ' · ' . $visit['merchant'] : '') : '',
                'note'       => $d['note'] ?? '',
                'visits'     => $d['visits'] ?? 0,
                'visit_id'   => $visit['id'] ?? '',
                'visit_date' => !empty($visit['date']) ? $visit['date']->format('d M Y, H:i') : '',
                'employee'   => $visit['employee'] ?? ($d['found_by'] ?? ''),
                'assignment' => $visit['assignment_id'] ?? '',
                'visit_status' => $visit ? (($visit['completed'] ?? false) ? 'Completed' : 'Pending') : '',
                'summary'    => $visit['summary'] ?? '',
                'issues'     => $visit['action_points'] ?? '',
                'evidence'   => $visit['evidence_count'] ?? 0,
            ];
        });

        $period = 'All dates';
        if ($request->filled('found_from') || $request->filled('found_to')) {
            $fmt    = fn ($v) => $v ? Carbon::parse($v)->format('j M Y') : '…';
            $period = 'Found ' . $fmt($request->input('found_from')) . ' to ' . $fmt($request->input('found_to'));
        }
        $filename = 'discovered-terminals_' . now($tz)->format('Y-m-d');

        if ($format === 'csv') {
            return response()->streamDownload(function () use ($rows) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF"); // Excel reads UTF-8
                fputcsv($out, ['Found On', 'Found By', 'Terminal ID', 'Merchant', 'Client', 'Business Type', 'Contact Person', 'Phone',
                               'Address', 'City', 'Region', 'Model', 'Serial Number', 'Status', 'Found During', 'Technician Note', 'Visits Since',
                               'Visit ID', 'Visit Date', 'Employee', 'Assignment', 'Visit Status', 'Visit Summary', 'Issues / Action Points', 'Evidence']);
                foreach ($rows as $r) {
                    fputcsv($out, array_values($r));
                }
                fclose($out);
            }, $filename . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $byTechnician = $rows->groupBy(fn ($r) => $r['found_by'] ?: 'Not recorded')->map->count()->sortDesc();

        return Pdf::loadView('pos-terminals.discoveries-pdf', [
            'rows'         => $rows,
            'period'       => $period,
            'search'       => $request->input('search'),
            'byTechnician' => $byTechnician,
            'generatedAt'  => now($tz)->format('j M Y, H:i'),
            'filename'     => $filename,
        ])->setPaper('a4', 'landscape')->download($filename . '.pdf');
    }

    public function index(Request $request)
    {
        // Count field-discovered terminals for the tab badge (always, regardless of active tab)
        $fieldDiscoveryCount = PosTerminal::where('source', 'field_discovery')->count();

        // Devices collected from a site and waiting to go out again, for the
        // In Stock tab badge.
        $stockCount = PosTerminal::where('lifecycle_status', 'collected')->count();

        // Field discoveries tab — show only terminals found by technicians on-site
        if ($request->get('tab') === 'discoveries') {
            $discoveries   = $this->discoveryQuery($request)->orderByDesc('created_at')->paginate(20);
            $discoveryInfo = $this->discoveryDetails($discoveries->getCollection());

            $clients      = Client::orderBy('company_name')->get();
            $regions      = Region::orderBy('name')->pluck('name');
            $cities       = PosTerminal::distinct()->pluck('city')->filter()->sort();
            $statusOptions = ['active' => 'Active', 'offline' => 'Offline', 'faulty' => 'Faulty', 'maintenance' => 'Maintenance'];
            $mappings     = collect();
            $terminals    = $discoveries; // satisfies compact; view uses $discoveries directly
            $stats        = $this->calculateFilteredStats(PosTerminal::query()->where(function ($q) {
                $q->where('source', '!=', 'field_discovery')->orWhereNull('source');
            }));

            return view('pos-terminals.index', compact(
                'discoveries', 'discoveryInfo', 'terminals', 'clients', 'regions', 'cities',
                'statusOptions', 'mappings', 'stats', 'fieldDiscoveryCount', 'stockCount'
            ));
        }

        // Default — Terminal Inventory (exclude field discoveries)
        $query = PosTerminal::with(['client'])
            ->where(function ($q) {
                $q->where('source', '!=', 'field_discovery')->orWhereNull('source');
            });

        // Apply filters with proper column qualification
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('pos_terminals.terminal_id', 'like', "%{$search}%")
                  ->orWhere('pos_terminals.merchant_name', 'like', "%{$search}%")
                  ->orWhere('pos_terminals.merchant_contact_person', 'like', "%{$search}%");
            });
        }

        if ($request->filled('client')) {
            $query->where('pos_terminals.client_id', $request->client);
        }

        if ($request->filled('status')) {
            // Filter on the EFFECTIVE status, which is what the rows display.
            //
            // This used to test `pos_terminals.status` against a list of four
            // words, and so never filtered anything: three of the four are
            // values that column has never held, and any choice outside the
            // list - "Not yet visited" among them - was dropped without a
            // word, leaving the page showing every device as though no filter
            // had been applied.
            $allowed = array_keys(PosTerminal::STATUS_LABELS);
            if (in_array($request->status, $allowed, true)) {
                $query->effectiveStatus($request->status);
            }
        }

        if ($request->filled('region')) {
            $query->where('pos_terminals.region', $request->region);
        }

        if ($request->filled('city')) {
            $query->where('pos_terminals.city', $request->city);
        }

        $stats     = $this->calculateFilteredStats(clone $query);
        $terminals = $query->paginate(20);

        $clients      = Client::orderBy('company_name')->get();
        $regions      = Region::orderBy('name')->pluck('name');
        $cities       = PosTerminal::distinct()->pluck('city')->filter()->sort();
        $statusOptions = ['active' => 'Active', 'offline' => 'Offline', 'faulty' => 'Faulty', 'maintenance' => 'Maintenance'];
        $discoveries  = collect(); // empty for default tab

        $mappings = collect();
        try {
            if (class_exists('App\Models\ImportMapping')) {
                $mappings = ImportMapping::where('is_active', true)->get();
            }
        } catch (\Exception $e) {
            Log::warning('ImportMapping model not available: ' . $e->getMessage());
        }

        if ($request->ajax() || $request->has('ajax')) {
            return $this->handleAjaxRequest($request, clone $query, $stats);
        }

        return view('pos-terminals.index', compact(
            'terminals', 'discoveries', 'clients', 'regions', 'cities',
            'statusOptions', 'mappings', 'stats', 'fieldDiscoveryCount', 'stockCount'
        ));
    }

    /**
     * Handle AJAX requests for filtered data
     */
    private function handleAjaxRequest(Request $request, $query, $stats)
    {
        try {
            // Get filtered terminals for charts
            $terminals = $query->get();

            // Generate chart data
            $chartData = $this->generateChartData($terminals);

            // Generate table HTML
            $tableHtml = $this->generateTableHtml($terminals, $request);

            return response()->json([
                'success' => true,
                'stats' => $stats,
                'chartData' => $chartData,
                'tableHtml' => $tableHtml
            ]);

        } catch (\Exception $e) {
            Log::error('AJAX request error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error loading filtered data'
            ], 500);
        }
    }

    /**
     * Generate chart data from filtered terminals
     */
    private function generateChartData($terminals)
    {
        // Status distribution
        $statusCounts = $terminals->countBy('status');

        // Location distribution (top 10)
        $locationCounts = $terminals->countBy(function($terminal) {
            return $terminal->region ?: 'No Region';
        })->sortDesc()->take(10);

        return [
            'status' => [
                'active' => $statusCounts['active'] ?? 0,
                'offline' => $statusCounts['offline'] ?? 0,
                'faulty' => ($statusCounts['faulty'] ?? 0) + ($statusCounts['maintenance'] ?? 0)
            ],
            'locations' => [
                'labels' => $locationCounts->keys()->toArray(),
                'data' => $locationCounts->values()->toArray()
            ]
        ];
    }

    /**
     * Generate table HTML for filtered results
     */
    private function generateTableHtml($terminals, Request $request)
    {
        // Paginate the terminals
        $currentPage = $request->get('page', 1);
        $perPage = 20;
        $paginatedTerminals = new \Illuminate\Pagination\LengthAwarePaginator(
            $terminals->forPage($currentPage, $perPage),
            $terminals->count(),
            $perPage,
            $currentPage,
            [
                'path' => $request->url(),
                'pageName' => 'page',
            ]
        );
        $paginatedTerminals->appends($request->query());

        return view('pos-terminals.partials.table', ['terminals' => $paginatedTerminals])->render();
    }

    /**
     * Get filtered statistics endpoint
     */


    public function createTicket(Request $request, PosTerminal $posTerminal)
    {
        $validated = $request->validate([
            'priority' => 'required|in:low,medium,high,critical',
            'issue_type' => 'required|string',
            'description' => 'required|string',
            'reported_by' => 'nullable|string',
            'contact_number' => 'nullable|string'
        ]);

        // Create ticket logic here
        // $ticket = $posTerminal->tickets()->create($validated);

        return response()->json(['success' => true, 'message' => 'Ticket created successfully']);
    }

    public function scheduleService(Request $request, PosTerminal $posTerminal)
    {
        $validated = $request->validate([
            'service_type' => 'required|string',
            'scheduled_date' => 'required|date|after:today',
            'scheduled_time' => 'required',
            'technician_id' => 'nullable|exists:users,id',
            'notes' => 'nullable|string'
        ]);

        if ($request->update_next_service) {
            $posTerminal->update([
                'next_service_due' => $validated['scheduled_date']
            ]);
        }

        // Create service appointment logic

        return response()->json(['success' => true, 'message' => 'Service scheduled successfully']);
    }

    public function addNote(Request $request, PosTerminal $posTerminal)
    {
        $validated = $request->validate([
            'note_type' => 'required|string',
            'notes' => 'required|string',
            'is_important' => 'boolean'
        ]);

        // Add note logic here

        return response()->json(['success' => true, 'message' => 'Note added successfully']);
    }

    public function getStatistics(PosTerminal $posTerminal)
    {
        // job_assignments has no pos_terminal_id column — terminals are stored in
        // the pos_terminals JSON array (ids may be saved as ints or strings).
        // service_reports has no link to terminals either; field-visit records
        // (visit_terminals) are what serve as this terminal's service reports.
        $id = $posTerminal->id;

        $totalJobs = rescue(fn () => JobAssignment::query()
            ->where(function ($q) use ($id) {
                $q->whereJsonContains('pos_terminals', $id)
                  ->orWhereJsonContains('pos_terminals', (string) $id);
            })->count(), 0, false);

        $serviceReports = rescue(fn () => VisitTerminal::where('terminal_id', $id)->count(), 0, false);

        $openTickets = rescue(fn () => $posTerminal->tickets()->where('status', 'open')->count(), 0, false);

        return response()->json([
            'total_jobs' => $totalJobs,
            'service_reports' => $serviceReports,
            'open_tickets' => $openTickets,
            'days_since_service' => $posTerminal->last_service_date
                ? $posTerminal->last_service_date->diffInDays(now())
                : null
        ]);
    }

    /**
     * Calculate statistics for filtered results - COMPLETE FIX
     */
    private function calculateFilteredStats($baseQuery)
    {
        // Basic status counts - FIX: Qualify ALL column names
        $totalTerminals = $baseQuery->count();
        $activeTerminals = (clone $baseQuery)->where('pos_terminals.status', 'active')->count();
        $offlineTerminals = (clone $baseQuery)->where('pos_terminals.status', 'offline')->count();
        $faultyTerminals = (clone $baseQuery)->whereIn('pos_terminals.status', ['faulty', 'maintenance'])->count();

        // Service-related statistics
        $recentlyServiced = (clone $baseQuery)
            ->whereNotNull('pos_terminals.last_service_date')
            ->where('pos_terminals.last_service_date', '>=', now()->subDays(30))
            ->count();

        $serviceDue = (clone $baseQuery)
            ->where(function($query) {
                $query->whereNull('pos_terminals.last_service_date')
                      ->orWhere('pos_terminals.last_service_date', '<=', now()->subDays(60));
            })
            ->count();

        // More granular service data
        $overdueService = (clone $baseQuery)
            ->where(function($query) {
                $query->whereNull('pos_terminals.last_service_date')
                      ->orWhere('pos_terminals.last_service_date', '<=', now()->subDays(90));
            })
            ->count();

        $neverServiced = (clone $baseQuery)
            ->whereNull('pos_terminals.last_service_date')
            ->count();

        // Installation statistics
        $recentInstallations = (clone $baseQuery)
            ->whereNotNull('pos_terminals.installation_date')
            ->where('pos_terminals.installation_date', '>=', now()->subDays(30))
            ->count();

        // Model distribution for alternative chart - FIX: Column qualification
        $modelDistribution = (clone $baseQuery)
            ->selectRaw('COALESCE(pos_terminals.terminal_model, "Unknown") as model, COUNT(*) as count')
            ->groupBy('pos_terminals.terminal_model')
            ->orderByDesc('count')
            ->limit(6)
            ->pluck('count', 'model')
            ->toArray();

        // Client distribution for alternative chart - FIX: No ambiguous columns
        $clientDistribution = [];
        try {
            $clientDistribution = (clone $baseQuery)
                ->join('clients', 'pos_terminals.client_id', '=', 'clients.id')
                ->selectRaw('clients.company_name, COUNT(pos_terminals.id) as count')
                ->groupBy('clients.id', 'clients.company_name')
                ->orderByDesc('count')
                ->limit(7)
                ->pluck('count', 'company_name')
                ->toArray();
        } catch (\Exception $e) {
            Log::warning('Error calculating client distribution: ' . $e->getMessage());
            // Fallback to simple client count
            $clientDistribution = ['Client Data' => $totalTerminals];
        }

        return [
            // Basic stats (for the 4 cards)
            'total_terminals' => $totalTerminals,
            'active_terminals' => $activeTerminals,
            'offline_terminals' => $offlineTerminals,
            'faulty_terminals' => $faultyTerminals,

            // Service timeline stats (for the new chart)
            'recently_serviced' => $recentlyServiced,
            'service_due' => $serviceDue,
            'overdue_service' => $overdueService,
            'never_serviced' => $neverServiced,

            // Additional useful stats
            'recent_installations' => $recentInstallations,
            'uptime_percentage' => $totalTerminals > 0 ? round(($activeTerminals / $totalTerminals) * 100, 1) : 0,

            // Chart data arrays
            'model_distribution' => $modelDistribution,
            'client_distribution' => $clientDistribution,
        ];
    }

    /**
     * Get chart data for AJAX requests
     */
    public function getChartData(Request $request)
    {
        try {
            $query = PosTerminal::query();

            // Apply same filters as index method with column qualification
            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function($q) use ($search) {
                    $q->where('pos_terminals.terminal_id', 'like', "%{$search}%")
                      ->orWhere('pos_terminals.merchant_name', 'like', "%{$search}%")
                      ->orWhere('pos_terminals.merchant_contact_person', 'like', "%{$search}%");
                });
            }

            if ($request->filled('client')) {
                $query->where('pos_terminals.client_id', $request->client);
            }

            if ($request->filled('status')) {
                $validStatuses = ['active', 'offline', 'faulty', 'maintenance'];
                if (in_array($request->status, $validStatuses)) {
                    $query->where('pos_terminals.status', $request->status);
                }
            }

            if ($request->filled('region')) {
                $query->where('pos_terminals.region', $request->region);
            }

            if ($request->filled('city')) {
                $query->where('pos_terminals.city', $request->city);
            }

            $stats = $this->calculateFilteredStats(clone $query);

            return response()->json([
                'success' => true,
                'stats' => $stats,
                'chartData' => [
                    'stats' => $stats,
                    'serviceDue' => [
                        'recentlyServiced' => $stats['recently_serviced'],
                        'serviceDueSoon' => max(0, $stats['service_due'] - $stats['overdue_service']),
                        'overdueService' => $stats['overdue_service'],
                        'neverServiced' => $stats['never_serviced']
                    ],
                    'clientDistribution' => $stats['client_distribution'],
                    'modelDistribution' => $stats['model_distribution']
                ]
            ]);

        } catch (\Exception $e) {
            Log::error('Chart data error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error loading chart data: ' . $e->getMessage()
            ], 500);
        }
    }
}
