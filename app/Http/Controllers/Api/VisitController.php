<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Visit;
use App\Models\VisitTerminal;
use App\Models\TechnicianVisit;
use App\Models\PosTerminal;
use App\Models\JobAssignment;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Database\Eloquent\SoftDeletes;

class VisitController extends Controller
{
    // GET /api/visit-templates
    public function templates()
    {
        return response()->json([
            'success' => true,
            'data' => [
                // The one findings vocabulary, same as the apps offer and the web
                // accepts (SiteVisitController's 'issues_found' rule). A list that
                // drifts from that rule hands callers options the web then rejects.
                'issues_found' => [
                    'No issues',
                    'Not In Use',
                    'Denied access',
                    'Missing Device',
                    'Technical Issues',
                    'Hardware Fault',
                    'Device relocated',
                    'Merchant Closed',
                    'Merchant Relocated',
                    'Merchant Not Located',
                    'Returned to HQ',
                    'Returned to Bank',
                ],
                'corrective_action' => [
                    'No Action needed',
                    'Follow up needed',
                    'Replacement needed',
                    'Escalate to Merchant HQ',
                ],
            ],
        ]);
    }

    // GET /api/visits/all
    //
    // This used to hand back the 200 most recent visits of the WHOLE COMPANY,
    // with no filter on who was asking. Two things followed from that, and both
    // were reported from the field.
    //
    // A technician saw everybody's work. And - worse - their own work
    // disappeared: the team files around 200 visits a day, so the window was
    // under 24 hours deep. Measured on 2026-12-04 against 873 visits: 734
    // terminals had been visited and the app could only account for 178 of
    // them, so 556 visited terminals (76%) read "Never visited". The technician
    // then filed the visit again, which is where the duplicates came from.
    //
    // So the default is now the caller's own visits, all of them. A tablet
    // never wants anyone else's; the office reads the database through the web
    // portal, not through here. An admin or manager can still ask for one other
    // person (employeeId) or for everything (scope=all).
    public function index(Request $request)
    {
        // NOTE: Do not assume optional columns like `employees.is_active` exist.
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $query = Visit::with(['visitTerminals', 'employee'])
            ->orderByDesc('completed_at');

        // Who the caller is allowed to ask about. Anyone may ask about
        // themselves; only an admin or a manager may ask about someone else.
        $privileged = $user->isAdmin() || $user->isManager();
        $wantsAll   = $privileged && $request->query('scope') === 'all';
        $askedFor   = $request->query('employeeId');

        if (!$wantsAll) {
            $scopeTo = ($privileged && $askedFor !== null && $askedFor !== '')
                ? (int) $askedFor
                : (int) $user->id;
            $query->where('employee_id', $scopeTo);
        }

        // An explicit limit is still honoured - the app asks for none. The
        // ceiling is a guard for this server (914 MB of RAM), not a page size:
        // one person's history is 108 visits at its longest today, so nothing
        // is being cut off. It applies to scope=all too, where the row count is
        // the whole company's and does grow.
        $limit = (int) $request->query('limit', 0);
        $query->limit($limit > 0 ? min($limit, 2000) : 2000);

        $visits = $query->get();

        return response()->json([
            'success' => true,
            'count'   => $visits->count(),
            'data'    => $this->withClientNames($visits),
        ]);
    }

    /**
     * Adds the client each visit was for, and the terminal's real code.
     *
     * The visit list on the tablet shows a client per row and this payload
     * never carried one, so every single row read "Unknown Client". A visit
     * has no client of its own - it reaches one through the terminal it was
     * about - so it is resolved here in one query rather than letting the
     * tablet guess.
     *
     * The same query answers a second question the payload could not. Both
     * `visit_terminals.terminal_id` and the `terminal` JSON blob hold the
     * pos_terminals PRIMARY KEY - a row number like 67095 - and NOT the code
     * the technician, the merchant and the client all know the device by,
     * which is TGK80002 and lives only in pos_terminals.terminal_id. Anything
     * displaying a visit without this lookup can only print the row number,
     * which is what the tablet was doing ("Terminal #67095"). The code is
     * added as `terminal_code`, alongside the id and never in place of it:
     * the id is still what the app uses to open the terminal.
     */
    private function withClientNames($visits)
    {
        $terminalIds = $visits
            ->flatMap(fn ($v) => $v->visitTerminals->pluck('terminal_id'))
            ->filter()
            ->unique();

        $byId = $terminalIds->isEmpty()
            ? collect()
            : DB::table('pos_terminals')
                ->leftJoin('clients', 'clients.id', '=', 'pos_terminals.client_id')
                ->whereIn('pos_terminals.id', $terminalIds)
                ->get([
                    'pos_terminals.id',
                    'pos_terminals.terminal_id as code',
                    'pos_terminals.merchant_name',
                    'clients.company_name',
                ])
                ->keyBy('id');

        return $visits->map(function ($visit) use ($byId) {
            $row = $visit->toArray();

            $name = null;
            $code = null;

            foreach (($row['visit_terminals'] ?? []) as $i => $vt) {
                $t = $byId[(int) ($vt['terminal_id'] ?? 0)] ?? null;

                $row['visit_terminals'][$i]['terminal_code'] = $t->code ?? null;
                $row['visit_terminals'][$i]['merchant_name'] = $t->merchant_name ?? null;

                $name ??= $t->company_name ?? null;
                $code ??= $t->code ?? null;
            }

            // The blob the tablet sent at filing time carries the row number
            // too, and the visit detail screen reads it.
            if (is_array($row['terminal'] ?? null)) {
                $row['terminal']['terminal_code'] = $code;
            }

            $row['terminal_code'] = $code;
            $row['client']        = $name ? ['name' => $name] : null;
            $row['client_name']   = $name;

            return $row;
        });
    }

    // GET /api/visits/mine
    //
    // This method was written correctly - scoped to the caller, no limit - and
    // then never given a route, so for months the app had no choice but to use
    // the unscoped one. It is a thin wrapper over index() now rather than a
    // second copy of the same query: two implementations of "which visits may
    // this person see" is how one of them silently stops matching the other.
    public function myVisits(Request $request)
    {
        // Mine means mine, whoever is asking. An admin cannot widen this one.
        $request->query->remove('scope');
        $request->query->remove('employeeId');

        return $this->index($request);
    }


    // GET /api/assignments/{assignmentId}/visits
    public function indexByAssignment($assignmentId)
    {
        $visits = Visit::where('assignment_id', $assignmentId)
            ->with('visitTerminal')
            ->orderByDesc('completed_at')
            ->get();

        return response()->json([
            'success' => true,
            'count'   => $visits->count(),
            'data'    => $visits,
        ]);
    }

    // POST /api/assignments/{assignmentId}/visits
    public function storeForAssignment(Request $request, $assignmentId)
    {
        // Allow path param to override body if missing
        if (!$request->has('assignment_id')) {
            $request->merge(['assignment_id' => (string) $assignmentId]);
        }
        return $this->store($request);
    }

    // POST /api/visits
    public function store(Request $request)
    {
        // Accept field name aliases from mobile app
        $input = $request->all();
        if (!isset($input['merchant_contact_person']) && isset($input['contact_person'])) {
            $input['merchant_contact_person'] = $input['contact_person'];
        }
        if (!isset($input['merchant_phone']) && isset($input['phone_number'])) {
            $input['merchant_phone'] = $input['phone_number'];
        }
        $request->replace($input);

        $data = $request->validate([
            'merchant_id'              => ['required'],   // string "12" is fine; cast in DB if needed
            'merchant_name'            => ['required','string','max:255'],
            'employee_id'              => ['required','integer','exists:employees,id'],
            // A walk-in visit belongs to no job, and the column is nullable.
            // Requiring it meant a technician could not record anything until
            // an admin had assigned work — which also broke every visit on a
            // freshly loaded system.
            'assignment_id'            => ['sometimes','nullable'], // integer or string from the tablet
            'completed_at'             => ['required','date'],

            'merchant_contact_person'  => ['nullable','string','max:255'],
            'merchant_phone'           => ['nullable','string','max:50'],

            'new_contact_person'       => ['nullable','string','max:255'],
            'new_phone_number'         => ['nullable','string','max:50'],
            'new_physical_address'     => ['nullable','string','max:500'],

            // What the technician found before anything else: was the site visited
            // at all, and if not (or if the device is not live) why.
            'site_visited'             => ['sometimes','nullable','boolean'],
            'non_visit_reason'         => ['nullable','string','max:2000'],
            'non_activation_reason'    => ['nullable','string','max:2000'],
            'escalation_owner_id'      => ['sometimes','nullable','integer','exists:employees,id'],
            'escalation_owner_name'    => ['nullable','string','max:191'],

            'terminal'                        => ['required','array'],
            // Must be a device this system knows: without this a typo or a stale id
            // on a tablet silently files the visit against a device that does not
            // exist, and the row shows up in reports with no merchant behind it.
            'terminal.terminal_id'            => ['required','integer','exists:pos_terminals,id'],
            // A site that was not visited has no device status or condition to report.
            'terminal.status'                 => [Rule::requiredIf(fn () => request()->input('site_visited') !== false), 'nullable','string','max:100'],
            'terminal.state'                  => ['nullable','string','max:50'],
            'terminal.condition'              => [Rule::requiredIf(fn () => request()->input('site_visited') !== false), 'nullable','string','max:100'],
            'terminal.serial_number'          => ['nullable','string','max:191'],
            'terminal.terminal_model'         => ['nullable','string','max:191'],
            'terminal.device_type'            => ['nullable','string','max:191'], // mobile sends the model as device_type

            'visit_summary'            => ['nullable','string'],
            'action_points'            => ['nullable','string'],
            'corrective_action'        => ['nullable','string','max:500'],
            'terminal_comments'        => ['nullable','string','max:500'], // corrective action key sent by mobile
            'condition_notes'          => ['nullable','string','max:2000'], // free-text terminal condition notes
            'evidence'                 => ['nullable','array'],
            'evidence.*'               => ['nullable','string'],
            'signature'                => ['required','string'],
            'other_terminals_found'    => ['nullable','array'],
            'other_terminals_found.*'  => ['nullable'],

            // Where the technician was standing, from the tablet's GPS. The
            // tablet has always sent these; without a rule here validate()
            // dropped them, so every reading was discarded on arrival.
            'coordinates'              => ['sometimes','nullable','array'],
            'coordinates.latitude'     => ['sometimes','nullable','numeric','between:-90,90'],
            'coordinates.longitude'    => ['sometimes','nullable','numeric','between:-180,180'],
        ]);

        return DB::transaction(function () use ($data) {

            // Filing the same visit twice is a retry, not a second visit.
            //
            // 138 duplicate rows were in production on 2026-12-04, from three
            // different causes: a technician pressing Submit again because
            // nothing told them the first one worked (68 pairs under two
            // minutes apart), the offline queue flushing twice and posting
            // every queued record a second time (10 pairs sharing completed_at
            // AND created_at to the second), and a re-entered visit that the
            // app had wrongly shown as never done. None of them can be fixed
            // from the tablet alone, because a response that never arrives is
            // indistinguishable from one that was never processed - only the
            // server knows the row is already there.
            //
            // So the write is idempotent instead. Same technician, same
            // terminal, within half an hour is the rule the web portal already
            // uses to flag repeat submissions (VisitController::
            // repeatSubmissions), and a genuine second visit to one device
            // inside thirty minutes does not happen. The existing visit is
            // returned with 200 so the caller sees success and stops retrying;
            // a client that treated this as a failure would queue it and try
            // again forever.
            $employeeId = auth()->id() ?? $data['employee_id'];
            $terminalPk = (int) $data['terminal']['terminal_id'];
            $completedAt = \Illuminate\Support\Carbon::parse($data['completed_at']);

            $existing = Visit::whereHas(
                'visitTerminals',
                fn ($q) => $q->where('terminal_id', (string) $terminalPk)
            )
                ->where('employee_id', $employeeId)
                ->whereBetween('completed_at', [
                    $completedAt->copy()->subMinutes(30),
                    $completedAt->copy()->addMinutes(30),
                ])
                ->orderByDesc('completed_at')
                ->first();

            if ($existing) {
                Log::info('Duplicate visit suppressed', [
                    'employee_id'      => $employeeId,
                    'terminal_id'      => $terminalPk,
                    'completed_at'     => $completedAt->toDateTimeString(),
                    'existing_visit_id' => $existing->id,
                ]);

                return response()->json([
                    'success'   => true,
                    'message'   => 'This visit was already recorded.',
                    'duplicate' => true,
                    'data'      => $existing->load('visitTerminal'),
                ], 200);
            }

            $visit = Visit::create([
                'merchant_id'            => $data['merchant_id'],
                'merchant_name'          => $data['merchant_name'],
                // The tablet speaks for whoever is signed in on it. Taking the id from
                // the payload let an authenticated technician file a visit under a
                // colleague's name, which the contractual report then attributes to them.
                'employee_id'            => auth()->id() ?? $data['employee_id'],
                'assignment_id'          => $data['assignment_id'] ?? null,
                'completed_at'           => $data['completed_at'],

                'contact_person'         => $data['merchant_contact_person'] ?? null,
                'phone_number'           => $data['merchant_phone'] ?? null,

                'new_contact_person'     => $data['new_contact_person'] ?? null,
                'new_phone_number'       => $data['new_phone_number'] ?? null,
                'new_physical_address'   => $data['new_physical_address'] ?? null,

                'site_visited'           => $data['site_visited'] ?? null,
                'non_visit_reason'       => $data['non_visit_reason'] ?? null,
                // Nobody saw the device on a site that was not reached, so there is
                // no "why is it not active" to record for it.
                'non_activation_reason'  => ($data['site_visited'] ?? null) === false
                    ? null
                    : ($data['non_activation_reason'] ?? null),
                'escalation_owner_id'    => $data['escalation_owner_id'] ?? null,
                'escalation_owner_name'  => $data['escalation_owner_name'] ?? null,

                'visit_summary'          => $data['visit_summary'] ?? null,
                'action_points'          => $data['action_points'] ?? null,
                'terminal_comments'      => $data['terminal_comments'] ?? ($data['corrective_action'] ?? null),
                'condition_notes'        => $data['condition_notes'] ?? null,
                'evidence'               => $data['evidence'] ?? null,
                'signature'              => $data['signature'],
                'other_terminals_found'  => $data['other_terminals_found'] ?? null,

                // store the snapshot exactly as received
                'terminal'               => $data['terminal'],
            ] + self::coordinatesFrom($data));

            // Persist the normalized single terminal row
            $t = $data['terminal'];
            // A site that was not reached has no device status to report, and the
            // column does not accept null, so the fact itself is recorded. Without
            // this the whole visit failed to save with a database error.
            $recordedStatus = trim((string) ($t['status'] ?? '')) !== ''
                ? $t['status']
                : (($data['site_visited'] ?? null) === false ? 'Not Visited' : 'Not Recorded');

            VisitTerminal::create([
                'visit_id'       => $visit->id,
                'terminal_id'    => (string) ($t['terminal_id']), // store as string to be safe
                'status'         => $recordedStatus,
                'state'          => $t['state'] ?? null,
                'condition'      => $t['condition'] ?? null,
                'serial_number'  => $t['serial_number'] ?? null,
                // Mobile sends the model as device_type; keep both columns in sync.
                'terminal_model' => $t['terminal_model'] ?? ($t['device_type'] ?? null),
                'device_type'    => $t['device_type'] ?? ($t['terminal_model'] ?? null),
            ]);

            $visit->load('visitTerminal');

            // Mirror to technician_visits so the report builder has data
            app(\App\Services\TechnicianVisitMirror::class)->sync($visit);

            // Put the reading on the device, so the office sees what the
            // technician found instead of "Not yet visited" forever.
            app(\App\Services\TerminalStatusFromVisit::class)->apply($visit);

            return response()->json([
                'success' => true,
                'message' => 'Visit recorded successfully.',
                'data'    => $visit,
            ], 201);
        });
    }


    // PUT /api/visits/{visit}
    public function update(Request $request, Visit $visit)
    {
        // Accept field name aliases from mobile app
        $input = $request->all();
        if (!isset($input['merchant_contact_person']) && isset($input['contact_person'])) {
            $input['merchant_contact_person'] = $input['contact_person'];
        }
        if (!isset($input['merchant_phone']) && isset($input['phone_number'])) {
            $input['merchant_phone'] = $input['phone_number'];
        }
        $request->replace($input);

        $data = $request->validate([
            'merchant_contact_person'  => ['sometimes','nullable','string','max:255'],
            'merchant_phone'           => ['sometimes','nullable','string','max:50'],

            'new_contact_person'       => ['sometimes','nullable','string','max:255'],
            'new_phone_number'         => ['sometimes','nullable','string','max:50'],
            'new_physical_address'     => ['sometimes','nullable','string','max:500'],

            'terminal'                     => ['sometimes','array'],
            // A site that was not visited reports no condition and no state, so
            // these must accept nothing. Without that, switching a visit to
            // "not visited" was refused with a validation error.
            'terminal.status'              => ['sometimes','nullable','string','max:100'],
            'terminal.state'               => ['sometimes','nullable','string','max:50'],
            'terminal.condition'           => ['sometimes','nullable','string','max:100'],
            'terminal.serial_number'       => ['sometimes','nullable','string','max:191'],
            'terminal.terminal_model'      => ['sometimes','nullable','string','max:191'],
            'terminal.device_type'         => ['sometimes','nullable','string','max:191'], // mobile sends model as device_type

            'site_visited'          => ['sometimes','nullable','boolean'],
            'non_visit_reason'      => ['sometimes','nullable','string','max:2000'],
            'non_activation_reason' => ['sometimes','nullable','string','max:2000'],
            'escalation_owner_id'   => ['sometimes','nullable','integer','exists:employees,id'],
            'escalation_owner_name' => ['sometimes','nullable','string','max:191'],

            'visit_summary'    => ['sometimes','nullable','string'],
            'action_points'    => ['sometimes','nullable','string'],
            'corrective_action'=> ['sometimes','nullable','string','max:500'],
            'terminal_comments'=> ['sometimes','nullable','string','max:500'], // corrective action key sent by mobile
            'condition_notes'  => ['sometimes','nullable','string','max:2000'],
            'evidence'         => ['sometimes','nullable','array'],
            'evidence.*'       => ['nullable','string'],
            'remove_evidence'  => ['sometimes','nullable','array'],   // photo URLs to take off the visit
            'remove_evidence.*'=> ['nullable','string'],
            'evidence_replace' => ['sometimes','boolean'],            // true = the sent list is the complete set
            'signature'        => ['sometimes','nullable','string'],

            'coordinates'              => ['sometimes','nullable','array'],
            'coordinates.latitude'     => ['sometimes','nullable','numeric','between:-90,90'],
            'coordinates.longitude'    => ['sometimes','nullable','numeric','between:-180,180'],
        ]);

        // Mobile sends the corrective action as terminal_comments; accept corrective_action as an alias.
        if (!array_key_exists('terminal_comments', $data) && array_key_exists('corrective_action', $data)) {
            $data['terminal_comments'] = $data['corrective_action'];
        }

        return DB::transaction(function () use ($visit, $data) {

            // Collect only the fields that were explicitly sent
            $visitUpdates = [];
            if (array_key_exists('merchant_contact_person', $data)) {
                $visitUpdates['contact_person'] = $data['merchant_contact_person'];
            }
            if (array_key_exists('merchant_phone', $data)) {
                $visitUpdates['phone_number'] = $data['merchant_phone'];
            }
            foreach (['new_contact_person','new_phone_number','new_physical_address','visit_summary','action_points','terminal_comments','condition_notes','signature','site_visited','non_visit_reason','non_activation_reason','escalation_owner_id','escalation_owner_name'] as $field) {
                if (array_key_exists($field, $data)) {
                    $visitUpdates[$field] = $data[$field];
                }
            }

            // An edit that turns the visit into "site not visited" drops the reason
            // the device was not active: there was no device seen to explain.
            if (($data['site_visited'] ?? null) === false) {
                $visitUpdates['non_activation_reason'] = null;
            }

            // A reading only overwrites what is already on the visit when the edit
            // actually carries one. An edit made indoors, or on a tablet that was
            // refused location, must not erase where the visit was first recorded.
            foreach (self::coordinatesFrom($data) as $field => $value) {
                if ($value !== null) {
                    $visitUpdates[$field] = $value;
                }
            }

            // Photos: an edit ADDS the photos it sends and keeps the ones already on
            // the visit. The tablet's edit screen doesn't load existing photos, so it
            // sent an empty (or new-only) list and wiped them. Photos are removed only
            // when asked explicitly (remove_evidence) or with evidence_replace=true.
            if (array_key_exists('evidence', $data) || !empty($data['remove_evidence'])) {
                $current = is_array($visit->evidence) ? $visit->evidence : [];
                $sent    = array_values(array_filter((array) ($data['evidence'] ?? []), fn ($u) => is_string($u) && $u !== ''));
                $photos  = !empty($data['evidence_replace']) ? $sent : array_merge($current, $sent);
                if (!empty($data['remove_evidence'])) {
                    $photos = array_diff($photos, (array) $data['remove_evidence']);
                }
                $photos = array_values(array_unique($photos));
                if ($photos !== array_values($current)) {
                    $visitUpdates['evidence'] = $photos;
                }
            }
            if (!empty($visitUpdates)) {
                $visit->update($visitUpdates);
            }

            // Update the VisitTerminal record if terminal data provided
            if (!empty($data['terminal'])) {
                $t = $data['terminal'];
                $visitTerminal = $visit->visitTerminal;
                if ($visitTerminal) {
                    $terminalUpdates = [];
                    if (isset($t['status']))                       $terminalUpdates['status']         = $t['status'];
                    if (array_key_exists('state', $t))             $terminalUpdates['state']          = $t['state'];
                    if (isset($t['condition']))                    $terminalUpdates['condition']      = $t['condition'];
                    if (array_key_exists('serial_number', $t))    $terminalUpdates['serial_number']  = $t['serial_number'];
                    // An edit that turns the visit into "site not visited" leaves no
                    // device findings behind: the old status, state and condition
                    // describe a visit that no longer happened.
                    if (($data['site_visited'] ?? null) === false) {
                        $terminalUpdates['status']    = $t['status'] ?: 'Not Visited';
                        $terminalUpdates['state']     = null;
                        $terminalUpdates['condition'] = null;
                    }

                    // Model: mobile sends device_type; accept either and keep both columns in sync.
                    $modelVal = $t['terminal_model'] ?? ($t['device_type'] ?? null);
                    if (array_key_exists('terminal_model', $t) || array_key_exists('device_type', $t)) {
                        $terminalUpdates['terminal_model'] = $modelVal;
                        $terminalUpdates['device_type']    = $modelVal;
                    }
                    if (!empty($terminalUpdates)) {
                        $visitTerminal->update($terminalUpdates);
                    }
                }
                // Keep terminal JSON snapshot in sync
                $visit->update(['terminal' => array_merge($visit->terminal ?? [], $t)]);
            }

            // Rebuild the report copy from the saved visit (also repairs a missing one).
            app(\App\Services\TechnicianVisitMirror::class)->sync($visit->fresh());

            // An edit changes what was found, so the device has to follow.
            app(\App\Services\TerminalStatusFromVisit::class)->apply($visit->fresh());

            $visit->load('visitTerminals');

            return response()->json([
                'success' => true,
                'message' => 'Visit updated successfully.',
                'data'    => $visit,
            ]);
        });
    }

    /**
     * Filter visits based on request parameters
     */
    public function filter(Request $request)
    {
        $query = Visit::with(['visitTerminals', 'employee']);

        // Date range filtering
        if ($request->filled('date_range')) {
            switch ($request->date_range) {
                case 'today':
                    $query->whereDate('completed_at', today());
                    break;
                case 'yesterday':
                    $query->whereDate('completed_at', today()->subDay());
                    break;
                case 'last_7_days':
                    $query->whereDate('completed_at', '>=', today()->subDays(7));
                    break;
                case 'last_30_days':
                    $query->whereDate('completed_at', '>=', today()->subDays(30));
                    break;
                case 'this_month':
                    $query->whereMonth('completed_at', now()->month)
                          ->whereYear('completed_at', now()->year);
                    break;
                case 'custom':
                    if ($request->filled('start_date')) {
                        $query->whereDate('completed_at', '>=', $request->start_date);
                    }
                    if ($request->filled('end_date')) {
                        $query->whereDate('completed_at', '<=', $request->end_date);
                    }
                    break;
            }
        }

        // Technician filter
        if ($request->filled('technician_id')) {
            $query->where('employee_id', $request->technician_id);
        }

        // Region filter (assuming you have a region relationship)
        if ($request->filled('region_id')) {
            $query->whereHas('visitTerminals.posTerminal', function($q) use ($request) {
                $q->where('region_id', $request->region_id);
            });
        }

        // Status filter (you might need to adjust this based on your Visit model)
        if ($request->filled('terminal_status')) {
            $query->where('visit_status', $request->terminal_status);
        }

        // Client filter
        if ($request->filled('client_id')) {
            $query->whereHas('visitTerminals.posTerminal', function($q) use ($request) {
                $q->where('client_id', $request->client_id);
            });
        }

        // Search filter
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('merchant_name', 'like', "%{$search}%")
                  ->orWhere('visit_summary', 'like', "%{$search}%")
                  ->orWhere('id', 'like', "%{$search}%");
            });
        }

        $visits = $query->orderByDesc('completed_at')->get();

        // Calculate stats
        $stats = [
            'today_visits' => Visit::whereDate('completed_at', today())->count(),
            'working_terminals' => $visits->where('visit_status', 'completed')->count(),
            'issues_found' => $visits->where('visit_status', 'issues_found')->count(),
            'not_seen' => $visits->where('visit_status', 'not_completed')->count(),
        ];

        return response()->json([
            'success' => true,
            'visits' => $visits,
            'stats' => $stats,
            'total' => $visits->count()
        ]);
    }

    /**
     * Show a specific visit
     */
    public function show(Visit $visit)
    {
        $visit->load(['visitTerminals', 'employee']);

        $html = view('reports.partials.visit-details', compact('visit'))->render();

        return response()->json([
            'success' => true,
            'html' => $html,
            'visit' => $visit
        ]);
    }

    /**
     * Get photos for a specific visit
     */
    public function getPhotos(Visit $visit)
    {
        // Assuming you store photos in a JSON field or separate table
        $photos = [];

        // If photos are stored as JSON in the visit record
        if ($visit->photos) {
            $photoData = json_decode($visit->photos, true);
            foreach ($photoData as $photo) {
                $photos[] = [
                    'url' => asset('storage/' . $photo['path']),
                    'caption' => $photo['caption'] ?? ''
                ];
            }
        }

        return response()->json([
            'success' => true,
            'photos' => $photos
        ]);
    }

    /**
     * Generate PDF report for a visit
     */
    public function generatePDF(Visit $visit)
    {
        $visit->load(['visitTerminals', 'employee']);

        // You'll need to install a PDF library like barryvdh/laravel-dompdf
        // composer require barryvdh/laravel-dompdf

        $pdf = \PDF::loadView('reports.pdf.visit-report', compact('visit'));

        return $pdf->download("visit-report-{$visit->id}.pdf");
    }

    /**
     * Export filtered visits
     */
    public function export(Request $request)
    {
        // Apply the same filters as the filter method
        $query = Visit::with(['visitTerminals', 'employee']);

        // Copy filtering logic from filter() method here...
        // (Same filtering code as above)

        $visits = $query->orderByDesc('completed_at')->get();

        $filename = 'technician-visits-' . now()->format('Y-m-d-H-i-s') . '.csv';

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"$filename\"",
        ];

        $callback = function() use ($visits) {
            $file = fopen('php://output', 'w');

            // CSV headers
            fputcsv($file, [
                'Visit ID',
                'Date',
                'Technician',
                'Merchant',
                'Terminal Count',
                'Status',
                'Duration',
                'Summary'
            ]);

            // CSV data
            foreach ($visits as $visit) {
                fputcsv($file, [
                    $visit->id,
                    $visit->completed_at->format('Y-m-d H:i:s'),
                    $visit->employee ? $visit->employee->first_name . ' ' . $visit->employee->last_name : 'N/A',
                    $visit->merchant_name,
                    $visit->visitTerminals->count(),
                    $visit->visit_status ?? 'N/A',
                    $visit->duration_minutes ? "{$visit->duration_minutes} minutes" : 'N/A',
                    $visit->visit_summary
                ]);
            }

            fclose($file);
        };

        return Response::stream($callback, 200, $headers);
    }

    /**
     * Store a visit evidence photo on the MIAV server (replaces Firebase Storage).
     *
     * Two modes:
     *  - POST /api/uploads/evidence          -> standalone; returns the URL so the
     *                                           mobile app can include it in evidence[]
     *                                           when it creates/updates the visit.
     *  - POST /api/visits/{visit}/evidence   -> also appends the URL to that visit.
     */
    /**
     * The GPS reading on a visit payload, or nulls when there isn't one.
     *
     * The tablet sends `coordinates: { latitude, longitude }` and falls back to
     * 0.0 for either when the field is empty - a technician who never pressed
     * "Get current location", or whose phone refused. Zero/zero is a real place
     * in the Gulf of Guinea, so storing it would put every such visit three
     * thousand miles off the coast of Africa and make the map useless. A reading
     * is kept only when both halves are present and neither is zero.
     */
    private static function coordinatesFrom(array $data): array
    {
        $lat = $data['coordinates']['latitude']  ?? null;
        $lng = $data['coordinates']['longitude'] ?? null;

        if ($lat === null || $lng === null || $lat === '' || $lng === '') {
            return ['latitude' => null, 'longitude' => null];
        }

        $lat = (float) $lat;
        $lng = (float) $lng;

        // Treat anything within a metre of the origin as "no reading".
        if (abs($lat) < 0.00001 && abs($lng) < 0.00001) {
            return ['latitude' => null, 'longitude' => null];
        }

        return ['latitude' => $lat, 'longitude' => $lng];
    }

    public function uploadEvidence(Request $request, Visit $visit = null)
    {
        $request->validate([
            'photo' => 'required|file|mimes:jpg,jpeg,png,webp,heic|max:12288', // 12MB
        ]);

        $file = $request->file('photo');
        $ext  = strtolower($file->getClientOriginalExtension() ?: 'jpg');
        $name = 'visit_' . ($visit->id ?? 'new') . '_' . now()->format('Ymd_His') . '_'
              . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $ext;

        // storage/app/public/visit_evidence/... served via the /storage symlink
        $path = $file->storeAs('visit_evidence', $name, 'public');

        // storeAs() returns false when the file could not be written - a full disk,
        // or a directory the web server may not write into. Saying "success" here
        // and handing back url('storage/') produced a link to nothing: the photo was
        // lost, and whoever opened it months later got Forbidden with no explanation.
        // Fail loudly instead, so the tablet can keep the photo and try again.
        if ($path === false || $path === '' || ! Storage::disk('public')->exists($path)) {
            Log::error('Visit evidence could not be stored', [
                'visit_id'  => $visit->id ?? null,
                'file_name' => $name,
                'directory' => storage_path('app/public/visit_evidence'),
                'writable'  => is_writable(storage_path('app/public/visit_evidence')),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'The photo could not be saved on the server. Keep it on the tablet and try again.',
            ], 500);
        }

        $url = url('storage/' . $path);

        if ($visit) {
            $evidence   = $visit->evidence ?? [];
            $evidence[] = $url;
            $visit->update(['evidence' => $evidence]);
        }

        return response()->json([
            'success' => true,
            'url'     => $url,
            'path'    => $path,
        ], 201);
    }
}
