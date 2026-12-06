<?php

namespace App\Services;

use App\Models\PosTerminal;
use App\Models\Visit;
use Illuminate\Support\Facades\Log;

/**
 * Puts what a visit found onto the device it was about.
 *
 * Before this, nothing did. `pos_terminals.status` sat at 'unseen' on all
 * 18,552 rows - the import set it and no code path ever moved it - so the
 * Devices list described every device as "Not yet visited" no matter how many
 * technicians had stood in front of it. The tablet did PATCH the terminal, but
 * it only sent a status when the technician had actually inspected the device
 * and chosen ACTIVE or INACTIVE. The commonest outcome by far, "Not Found"
 * (697 of 959 visits), sent nothing at all, which is why a device somebody had
 * driven to and searched for still read as though no one had been.
 *
 * The reading is written to `current_status`, not `status`:
 *
 *  - `status` is an enum of five lifecycle words plus 'unseen'. It has no
 *    slot for "not found" or "denied access" and would need a schema change
 *    on a live table to get one.
 *  - `current_status` is a varchar that already holds the last reading, and
 *    PosTerminal::EFFECTIVE_STATUS_SQL already prefers it over `status`.
 *    Every dashboard in the portal has been reading it that way all along.
 *
 * So the lifecycle column keeps meaning what it means, and the field reading
 * goes where the rest of the portal already looks for it.
 */
class TerminalStatusFromVisit
{
    /**
     * What each thing a technician can report means for the device.
     *
     * 'Not Visited' is absent deliberately: the technician never got there, so
     * the device's last known state is still the truth and must not be
     * overwritten with a non-reading.
     */
    private const FROM_STATUS = [
        'working'       => 'active',
        // The technician's own word, kept. Not 'faulty': that asserts a
        // diagnosis nobody made, and the app has been writing 'inactive' into
        // this column for working-but-not-active devices all along, so using
        // anything else would rewrite 70 existing readings for no reason.
        'not working'   => 'inactive',
        'not found'     => 'not_found',
        'denied access' => 'no_access',
        // Older vocabularies that are still in the table.
        'active'        => 'active',
        'inactive'      => 'inactive',
        'found'         => 'active',
        'missing'       => 'not_found',
        'no access'     => 'no_access',
    ];

    /** The state the technician set, which wins over the visit status. */
    private const FROM_STATE = [
        'active'   => 'active',
        'inactive' => 'inactive',
    ];

    /**
     * Returns the status written, or null when the visit says nothing usable.
     *
     * Never throws: the visit is already saved and must not be lost over this.
     */
    public function apply(Visit $visit): ?string
    {
        try {
            $visit->loadMissing('visitTerminal');
            $vt = $visit->visitTerminal;
            if (!$vt || !$vt->terminal_id) {
                return null;
            }

            $status = $this->readingFor($vt->state, $vt->status);
            if ($status === null) {
                return null;
            }

            // A visit that never reached the site is not a reading about the
            // device, whatever else it carries.
            if ($visit->site_visited === false || $visit->site_visited === 0) {
                $status = 'no_access';
            }

            $terminal = PosTerminal::find((int) $vt->terminal_id);
            if (!$terminal) {
                return null;
            }

            // Only the newest visit may speak for the device. Visits arrive
            // late - a tablet that was offline all day syncs in the evening -
            // and without this an old reading would overwrite a newer one.
            //
            // last_service_date is the column that exists and that the tablet
            // already stamps on each visit. (`last_visit_date` appears in the
            // API's validation rules but is not a column at all, so writing to
            // it throws "Unknown column" and, inside this method's catch, would
            // have quietly discarded every status this class exists to set.)
            // It is a DATE, so the comparison is by day, which is all that is
            // needed to stop a stale visit winning.
            $when = $visit->completed_at ?? $visit->created_at;
            $seen = $this->asDate($terminal->last_service_date);
            if ($seen && $when && $seen->startOfDay()->greaterThan(
                    \Illuminate\Support\Carbon::parse($when)->startOfDay())) {
                return null;
            }

            $terminal->current_status    = $status;
            $terminal->last_service_date = $when;
            $terminal->save();

            return $status;
        } catch (\Throwable $e) {
            Log::error('Could not put a visit reading on its terminal', [
                'visit_id' => $visit->id,
                'error'    => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * The device's state as this visit found it.
     *
     * The state the technician set (ACTIVE / INACTIVE) is the more deliberate
     * answer and is preferred; the visit status is read when state is "N/A",
     * which is what a device that could not be inspected records.
     */
    public function readingFor(?string $state, ?string $status): ?string
    {
        $s = strtolower(trim((string) $state));
        if (isset(self::FROM_STATE[$s])) {
            return self::FROM_STATE[$s];
        }

        return self::FROM_STATUS[strtolower(trim((string) $status))] ?? null;
    }

    /** A date, or null - whatever the column happens to hold. */
    private function asDate($value): ?\Illuminate\Support\Carbon
    {
        if ($value instanceof \DateTimeInterface) {
            return \Illuminate\Support\Carbon::instance($value);
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return \Illuminate\Support\Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
