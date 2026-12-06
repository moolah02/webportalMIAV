<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Category;

class PosTerminal extends Model
{
    use HasFactory;

    protected $fillable = [
        'region',
        'region_id',
        'city',
        'province',
        'terminal_id',
        'client_id',
        'merchant_name',
        'merchant_contact_person',
        'merchant_phone',
        'merchant_email',
        'physical_address',
        'area',
        'business_type',
        'installation_date',
        'terminal_model',
        'serial_number',
        'contract_details',
        'monthly_transaction_target',
        'status',
        'current_status',
        'source',
        'last_service_date',
        'next_service_due',
        'status_info',
        'coordinates',
        // Columns an import carried that have no field of their own. Reference
        // only - a device's state never comes from here.
        'extra_fields',
    ];

    /**
     * Where the device is, as opposed to whether it works.
     *
     * Deliberately NOT in $fillable: it changes only through
     * App\Services\TerminalLifecycle, which moves the device row and its site
     * history together. A mass-assigned update that set it on its own would
     * leave a device marked in stock while still holding an open spell at a
     * site.
     */
    public const LIFECYCLE_LABELS = [
        'deployed' => 'At a site',
        'collected' => 'In stock',
        'retired' => 'Out of service',
    ];

    protected $casts = [
        'installation_date' => 'date',
        'last_service_date' => 'date',
        'next_service_due' => 'date',
        'status_info' => 'array',
        'coordinates' => 'array',
        'extra_fields' => 'array',
    ];

    /**
     * The one definition of whether a terminal is working.
     *
     * Two columns describe it and they disagreed, which is why uptime differed
     * from page to page: `status` is the lifecycle enum set when the record is
     * created, `current_status` is what the last field visit found. The field
     * reading wins where there is one - in this system a terminal's state comes
     * from visits - and the lifecycle value is the fallback for a terminal
     * nobody has been to yet.
     *
     * ContractReportService already read it this way. This is that same rule,
     * written once, so the dashboards stop contradicting each other.
     */
    public const EFFECTIVE_STATUS_SQL = "LOWER(COALESCE(NULLIF(pos_terminals.current_status, ''), pos_terminals.status))";

    public function getEffectiveStatusAttribute(): string
    {
        return strtolower((string) ($this->current_status ?: $this->status));
    }

    /**
     * The state of a device nobody has been to yet.
     *
     * `status` used to default to 'active', so every device loaded from a
     * bank's spreadsheet claimed to be working before a technician had seen
     * it. This value is the absence of a reading, which is the truth about a
     * device the office has only ever had on paper.
     */
    public const STATUS_UNSEEN = 'unseen';

    /** How each status reads on screen; the raw words are for the database. */
    public const STATUS_LABELS = [
        'unseen' => 'Not yet visited',
        'active' => 'Working',
        'offline' => 'Offline',
        'maintenance' => 'Needs attention',
        'faulty' => 'Faulty',
        'decommissioned' => 'Decommissioned',
        // A technician went and the device was not there. This is by far the
        // commonest thing a visit finds, and until now it had nowhere to go:
        // the device kept reading "Not yet visited" to the office, which is
        // the opposite of what happened. It is deliberately NOT 'offline' -
        // offline means present and not transacting.
        'not_found' => 'Not found',
        // Refused at the door, so the visit came away with no reading.
        'no_access' => 'No access',
        // The app has written this since long before any of the above, and
        // nothing ever gave it a label - so 70 devices a technician had found
        // and reported on displayed the raw database word.
        'inactive'  => 'Not working',
        // A device a technician came across on site and registered. It has
        // been seen - somebody stood at it and typed its serial number - but
        // it has not been inspected, so nothing is claimed about whether it
        // works. What it must never say is "Not yet visited", which is how a
        // discovery read until now: the one status it cannot possibly have.
        'discovered' => 'Found on site',
    ];

    /**
     * The label for whatever this device's status currently is.
     *
     * Reads the EFFECTIVE status - the last reading a visit recorded, falling
     * back to the lifecycle column. The two differ, and this used to read only
     * the lifecycle one: `status` has never been written by anything and sits
     * at 'unseen' on all 18,552 rows, so the Devices list called every device
     * "Not yet visited" however many times a technician had been to it. The
     * dashboards had it right all along - they already group by
     * EFFECTIVE_STATUS_SQL - so the list disagreed with the dashboard beside it.
     */
    public function statusLabel(): string
    {
        $status = strtolower((string) ($this->current_status ?: $this->status));

        return self::STATUS_LABELS[$status]
            ?? ($status === '' ? 'Not yet visited' : ucfirst(str_replace('_', ' ', $status)));
    }

    /** The badge colour for the effective status, so every view agrees. */
    public function statusBadgeClass(): string
    {
        return match (strtolower((string) ($this->current_status ?: $this->status))) {
            'active'      => 'badge-green',
            'faulty', 'not_found', 'inactive' => 'badge-red',
            'maintenance', 'no_access' => 'badge-yellow',
            // Seen but not assessed - neither good news nor bad.
            'discovered'  => 'badge-blue',
            // 'offline', 'decommissioned', and a device the office has only
            // ever had on paper, which makes no claim either way.
            default       => 'badge-gray',
        };
    }

    /** True while no field visit has ever recorded a state for this device. */
    public function isUnseen(): bool
    {
        return (string) ($this->current_status ?? '') === ''
            && strtolower((string) ($this->status ?? '')) === self::STATUS_UNSEEN;
    }

    /** Counts/filters terminals by the effective status above. */
    public function scopeEffectiveStatus($query, string|array $status)
    {
        $values      = array_map('strtolower', (array) $status);
        $placeholders = implode(',', array_fill(0, count($values), '?'));

        return $query->whereRaw(self::EFFECTIVE_STATUS_SQL." IN ($placeholders)", $values);
    }

    // Existing Relationships
    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * The assignments this terminal appears in.
     *
     * This is deliberately NOT an Eloquent relation. An assignment carries its
     * terminals in a JSON array column, `job_assignments.pos_terminals`, so
     * there is no `pos_terminal_id` for hasMany to key on - it was guessing a
     * column that has never existed, and every read of it threw "Unknown
     * column job_assignments.pos_terminal_id". On the terminal page that was
     * caught and logged, so the assignment list just looked empty; on
     * GET /api/pos-terminals?my_assignments_only=1 nothing caught it at all.
     *
     * Returns a query builder, so ->with(), ->latest(), ->limit() and ->get()
     * all still read the way they did. It cannot be eager-loaded or used with
     * whereHas - use scopeAssignedTo() for that.
     */
    public function jobAssignments()
    {
        return JobAssignment::query()->whereRaw(self::holdsTerminalSql((int) $this->id));
    }

    /**
     * Terminals that appear in an assignment held by this technician.
     *
     * The whereHas() this replaces could never run: see jobAssignments().
     */
    public function scopeAssignedTo($query, $technicianId, array $statuses = [])
    {
        return $query->whereExists(function ($q) use ($technicianId, $statuses) {
            $q->selectRaw('1')
              ->from('job_assignments')
              ->whereRaw(self::holdsTerminalSql('pos_terminals.id'))
              ->where('job_assignments.technician_id', $technicianId);

            if ($statuses) {
                $q->whereIn('job_assignments.status', $statuses);
            }
        });
    }

    /**
     * SQL that is true when an assignment's JSON terminal list holds this id.
     *
     * The list has been written both ways over the life of the table - [3] and
     * ["3"] - so match both rather than betting on one and silently returning
     * nothing. $idExpr is either an integer cast by the caller or a column
     * name, never user input.
     */
    private static function holdsTerminalSql(string|int $idExpr): string
    {
        return "(JSON_CONTAINS(job_assignments.pos_terminals, CAST($idExpr AS JSON))"
             . " OR JSON_CONTAINS(job_assignments.pos_terminals, JSON_QUOTE(CAST($idExpr AS CHAR))))";
    }

    public function tickets()
    {
        return $this->hasMany(Ticket::class);
    }

    public function regionModel()
    {
        return $this->belongsTo(Region::class, 'region_id');
    }

    public function visits()
    {
        return $this->hasMany(TechnicianVisit::class, 'pos_terminal_id');
    }

    public function latestVisit()
    {
        return $this->hasOne(TechnicianVisit::class, 'pos_terminal_id')->latest('visit_date');
    }

    /** Every site this device has stood at, most recent first. */
    public function siteAssignments()
    {
        return $this->hasMany(TerminalSiteAssignment::class, 'pos_terminal_id')
            ->orderByDesc('started_at');
    }

    /** The site it is at now, if it is at one. */
    public function currentSiteAssignment()
    {
        return $this->hasOne(TerminalSiteAssignment::class, 'pos_terminal_id')
            ->whereNull('ended_at')
            ->latest('started_at');
    }

    /** Where the device is, in words. */
    public function lifecycleLabel(): string
    {
        return self::LIFECYCLE_LABELS[$this->lifecycle_status] ?? 'At a site';
    }

    public function isInStock(): bool
    {
        return $this->lifecycle_status === 'collected';
    }

    public function isRetired(): bool
    {
        return $this->lifecycle_status === 'retired';
    }

    public function technicianTickets()
    {
        return $this->hasMany(Ticket::class, 'pos_terminal_id');
    }

    // NEW: Link to status category
    public function statusCategory()
    {
        return $this->belongsTo(Category::class, 'status', 'slug')
                    ->where('type', Category::TYPE_TERMINAL_STATUS);
    }

    // Existing Scopes
    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeOffline($query)
    {
        return $query->where('status', 'offline');
    }

    public function scopeFaulty($query)
    {
        return $query->whereIn('status', ['faulty', 'maintenance']);
    }

    public function scopeByRegion($query, $region)
    {
        return $query->where('region', $region);
    }

    public function scopeByClient($query, $clientId)
    {
        return $query->where('client_id', $clientId);
    }

    public function scopeByRegionId($query, $regionId)
    {
        return $query->where('region_id', $regionId);
    }

    public function scopeByCurrentStatus($query, $status)
    {
        return $query->where('current_status', $status);
    }

    public function scopeActiveTerminals($query)
    {
        return $query->where('current_status', 'active');
    }

    public function scopeOfflineTerminals($query)
    {
        return $query->where('current_status', 'offline');
    }

    // Updated Helper methods to use categories
    public function isActive()
    {
        return $this->status === 'active';
    }

    public function isFaulty()
    {
        return in_array($this->status, ['faulty', 'maintenance']);
    }

    public function needsService()
    {
        return $this->next_service_due && $this->next_service_due <= now()->addDays(7);
    }

    // NEW: Get status with category styling
    public function getStatusBadgeAttribute()
    {
        $statusCategory = $this->statusCategory;

        if ($statusCategory) {
            return [
                'class' => 'status-badge',
                'style' => "background-color: {$statusCategory->color}15; color: {$statusCategory->color}; border: 1px solid {$statusCategory->color}40;",
                'icon' => $statusCategory->icon,
                'text' => $statusCategory->name
            ];
        }

        // Fallback to old system - always return array format for consistency
        $badges = [
            'active' => ['class' => 'status-active', 'text' => 'Active', 'icon' => ''],
            'offline' => ['class' => 'status-offline', 'text' => 'Offline', 'icon' => ''],
            'maintenance' => ['class' => 'status-pending', 'text' => 'Maintenance', 'icon' => ''],
            'faulty' => ['class' => 'status-offline', 'text' => 'Faulty', 'icon' => ''],
            'decommissioned' => ['class' => 'status-offline', 'text' => 'Decommissioned', 'icon' => ''],
        ];

        return $badges[$this->status] ?? ['class' => 'status-offline', 'text' => ucfirst($this->status), 'icon' => ''];
    }

    public function getLastServiceInfoAttribute()
    {
        if (!$this->last_service_date) {
            return 'Never serviced';
        }

        $daysSince = $this->last_service_date->diffInDays(now());
        return "{$this->last_service_date->format('M d, Y')} ({$daysSince} days ago)";
    }

    public function getCurrentStatusBadgeAttribute()
    {
        // Similar to getStatusBadgeAttribute but for current_status
        $statusCategory = Category::where('type', Category::TYPE_TERMINAL_STATUS)
                                ->where('slug', $this->current_status)
                                ->first();

        if ($statusCategory) {
            return [
                'class' => 'bg-custom',
                'style' => "background-color: {$statusCategory->color};",
                'icon' => $statusCategory->icon,
                'text' => $statusCategory->name
            ];
        }

        // Fallback
        $badges = [
            'active' => 'bg-success',
            'offline' => 'bg-danger',
            'maintenance' => 'bg-warning',
            'faulty' => 'bg-secondary',
            'decommissioned' => 'bg-dark',
        ];

        return $badges[$this->current_status] ?? 'bg-secondary';
    }

    public function isCurrentlyActive()
    {
        return $this->current_status === 'active';
    }

    public function isCurrentlyOffline()
    {
        return in_array($this->current_status, ['offline', 'faulty', 'decommissioned']);
    }

    public function getRegionNameAttribute()
    {
        return $this->regionModel?->name ?? $this->region;
    }

    // NEW: Get available status options from categories
    public static function getStatusOptions()
    {
        return Category::where('type', Category::TYPE_TERMINAL_STATUS)
                      ->where('is_active', true)
                      ->orderBy('sort_order')
                      ->get()
                      ->pluck('name', 'slug');
    }

    // NEW: Get service type options from categories
    public static function getServiceTypeOptions()
    {
        return Category::where('type', Category::TYPE_SERVICE_TYPE)
                      ->where('is_active', true)
                      ->orderBy('sort_order')
                      ->get()
                      ->pluck('name', 'slug');
    }

    public function getLastVisitInfoAttribute()
    {
        $latestVisit = $this->latestVisit;

        if (!$latestVisit) {
            return 'Never visited';
        }

        $daysSince = $latestVisit->visit_date->diffInDays(now());
        return "{$latestVisit->technician->name} - {$daysSince} days ago";
    }
    // app/Models/PosTerminal.php
public function region()
{
    return $this->belongsTo(\App\Models\Region::class, 'region_id');
}

}
