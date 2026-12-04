<?php

namespace App\Services;

use App\Models\JobAssignment;
use App\Models\PosTerminal;
use App\Models\TechnicianVisit;
use App\Models\Visit;
use Illuminate\Support\Facades\Log;

/**
 * Keeps technician_visits (the report builder's "Technician Visits (Detail)"
 * table) in sync with visits recorded by the mobile app.
 *
 * The saved Visit is the source of truth; the mirror row is upserted by
 * visit_id, so running it again after an edit (or from the backfill command)
 * repairs rows that are missing or stale.
 *
 * Values are normalised to the column enums. The mobile app sends things like
 * state "ACTIVE" / "N/A", status "Not Found", condition "Bad" — an unmapped
 * value previously made MySQL reject the whole insert, so the visit silently
 * never reached the reports.
 */
class TechnicianVisitMirror
{
    private const STATUS_ENUM    = ['active', 'inactive', 'not_found', 'relocated', 'replaced', 'access_denied'];
    private const CONDITION_ENUM = ['good', 'fair', 'poor', 'damaged'];

    private const STATUS_ALIASES = [
        'working'     => 'active',
        'not_working' => 'inactive',
        'missing'     => 'not_found',
        'notfound'    => 'not_found',
        // The tablet offers "Denied Access" when the client would not let the
        // technician near the device.
        'denied_access' => 'access_denied',
        'denied'        => 'access_denied',
        'no_access'     => 'access_denied',
    ];

    private const CONDITION_ALIASES = [
        'bad' => 'poor',
    ];

    /**
     * Create or update the mirror row. Returns 'created', 'updated',
     * 'skipped' or 'failed'. Never throws — the visit itself is already saved.
     *
     * Only visits recorded through the mobile API (which always creates a
     * VisitTerminal row) are mirrored; web manual visits write their own
     * technician_visits row in SiteVisitController and are skipped.
     */
    public function sync(Visit $visit): string
    {
        try {
            $visit->loadMissing('visitTerminal');
            $vt = $visit->visitTerminal;
            if (!$vt) {
                return 'skipped';
            }

            $t = $visit->terminal ?? [];

            $posTerminal = $this->resolvePosTerminal($vt->terminal_id ?? ($t['terminal_id'] ?? null));

            $jobAssignmentId = null;
            if (!empty($visit->assignment_id)) {
                $ja = JobAssignment::find((int) $visit->assignment_id)
                    ?? JobAssignment::where('assignment_id', (string) $visit->assignment_id)->first();
                $jobAssignmentId = $ja?->id;
            }

            // Prefer the terminal state (ACTIVE/INACTIVE); fall back to the visit
            // status (Working / Not Working / Not Found / Denied Access) when
            // state is N/A or empty.
            $state = $this->normalise($t['state'] ?? null, self::STATUS_ENUM, self::STATUS_ALIASES)
                ?? $this->normalise($vt->status ?? ($t['status'] ?? null), self::STATUS_ENUM, self::STATUS_ALIASES);

            // What the technician actually chose - Working / Not Working /
            // Not Found / Denied Access - kept as written. Reports were only
            // ever offered the normalised state (active / inactive), so the
            // status itself could not be reported on.
            $recordedStatus = $vt->status ?? ($t['status'] ?? null);

            $condition = $this->normalise($vt->condition ?? ($t['condition'] ?? null), self::CONDITION_ENUM, self::CONDITION_ALIASES);

            $model = $vt->terminal_model ?? $vt->device_type ?? ($t['device_type'] ?? ($t['terminal_model'] ?? null));

            $signature = self::signatureUrl($visit->signature);

            // What the visit actually found. This used to be the constant
            // 'completed' for every visit, which made any report of outcomes
            // say nothing. Values come from the enum the column already
            // defines — 'partial' meaning the device was found with a fault.
            $outcome = match ($state) {
                'not_found' => 'terminal_not_found',
                'relocated' => 'terminal_relocated',
                'inactive' => 'partial',
                // Refused at the door: the visit happened but came away with
                // no reading. 'could_not_access_site' is the enum's existing
                // word for that, and the one the Outcome filter already offers
                // as "No Access".
                'access_denied' => 'could_not_access_site',
                'active', 'replaced' => 'completed',
                default => null,
            };

            $row = TechnicianVisit::updateOrCreate(
                ['visit_id' => (string) $visit->id],
                [
                    'technician_id'                => $visit->employee_id,
                    'pos_terminal_id'              => $posTerminal?->id,
                    'client_id'                    => $posTerminal?->client_id,
                    'job_assignment_id'            => $jobAssignmentId,
                    'merchant_id_snapshot'         => $visit->merchant_id,
                    // Reports group and filter by visit_date (visits this month, trends, productivity).
                    'visit_date'                   => $visit->completed_at ?? $visit->created_at,
                    'started_at'                   => $visit->completed_at,
                    'ended_at'                     => $visit->completed_at,
                    'status'                       => 'closed',
                    'outcome'                      => $visit->site_visited === false ? 'could_not_access_site' : $outcome,
                    // Recorded by the technician on the tablet.
                    'site_visited'                 => $visit->site_visited,
                    'non_visit_reason'             => $visit->non_visit_reason,
                    'non_activation_reason'        => $visit->non_activation_reason,
                    'escalation_owner_id'          => $visit->escalation_owner_id,
                    'escalation_owner_name'        => $visit->escalation_owner_name,
                    'terminal_status'              => $recordedStatus,
                    'terminal_status_during_visit' => $state,
                    'terminal_condition'           => $condition,
                    'issues_found'                 => $visit->action_points,
                    // Mobile sends the corrective action as terminal_comments.
                    'corrective_action'            => $visit->terminal_comments,
                    'visit_summary'                => $visit->visit_summary,
                    'condition_notes'              => $visit->condition_notes,
                    'other_terminals_found'        => $visit->other_terminals_found ?: null,
                    'serial_snapshot'              => $vt->serial_number ?? ($t['serial_number'] ?? null),
                    'device_type_snapshot'         => $model,
                    // Where the technician was standing. These columns existed from
                    // the start but nothing ever filled them, because the visit
                    // itself was not keeping the reading the tablet sent.
                    'latitude'                     => $visit->latitude,
                    'longitude'                    => $visit->longitude,
                    // The merchant's sign-off, for the clause 10 reports. These
                    // two columns have existed since technician_visits was
                    // created and nothing has ever written to them, because the
                    // tablet sent the word "signature" instead of a signature.
                    // Only a real one is mirrored - see signatureUrl().
                    'merchant_signature_path'      => $signature,
                    'merchant_sign_off_name'       => $signature === null
                        ? null
                        : ($visit->contact_person ?: null),
                ]
            );

            return $row->wasRecentlyCreated ? 'created' : 'updated';
        } catch (\Throwable $e) {
            Log::error('Failed to sync visit to technician_visits', [
                'visit_id' => $visit->id,
                'error'    => $e->getMessage(),
            ]);
            return 'failed';
        }
    }

    /**
     * A signature, or null if what arrived is not one.
     *
     * Every visit filed before 2026-12-04 carries the literal string
     * "signature" in this column - the tablet hard-coded it and the API
     * validated it as `required|string`, which a placeholder satisfies. A real
     * one is now a URL to an uploaded PNG. Anything that is not a URL is the
     * old placeholder and must not be mirrored, or the reports would show
     * every historical visit as signed off.
     */
    private static function signatureUrl($value): ?string
    {
        $value = trim((string) $value);
        if ($value === '' || ! preg_match('#^https?://#i', $value)) {
            return null;
        }

        // merchant_signature_path is a varchar(255).
        return mb_strlen($value) > 255 ? null : $value;
    }

    private function resolvePosTerminal($terminalId): ?PosTerminal
    {
        if ($terminalId === null || $terminalId === '') {
            return null;
        }
        // Mobile sends pos_terminals.id; older payloads may carry the terminal code.
        return PosTerminal::find((int) $terminalId)
            ?? PosTerminal::where('terminal_id', (string) $terminalId)->first();
    }

    private function normalise($value, array $allowed, array $aliases): ?string
    {
        if ($value === null) {
            return null;
        }
        $key = str_replace([' ', '-'], '_', strtolower(trim((string) $value)));
        $key = $aliases[$key] ?? $key;
        return in_array($key, $allowed, true) ? $key : null;
    }
}
