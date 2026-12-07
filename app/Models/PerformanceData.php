<?php

namespace App\Models;

use App\Models\Scopes\ForYearTrait;
use App\Models\Scopes\InstansiScope;
use App\Models\Scopes\RecentScope;
use App\Models\Scopes\SearchScope;
use App\Models\Scopes\WithStatusScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * PerformanceData Model
 *
 * Represents actual performance data submissions.
 * Tracks real performance values, submission status, and validation information.
 */
class PerformanceData extends Model
{
    use ForYearTrait, RecentScope, SearchScope, WithStatusScope;
    use HasFactory, HasUuids, SoftDeletes;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'performance_data';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<string>
     */
    protected $fillable = [
        'performance_indicator_id',
        'instansi_id',
        'period',
        'actual_value',
        'notes',
        'status',
        'data_quality',
        'data_source',
        'collection_method',
        'collected_at',
        'validation_notes',
        'submitted_at',
        'validated_at',
        'metadata',
        // Audit actors are NOT NULL on the table but were listed in $guarded,
        // which Laravel ignores once $fillable is non-empty, so no caller could
        // ever satisfy them. They are stamped server-side in booted() below.
        'submitted_by',
        'validated_by',
        'created_by',
        'updated_by',
    ];

    // Protected fields - set automatically
    protected $guarded = [
        'id',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'instansi_id' => 'string',
        'submitted_by' => 'string',
        'validated_by' => 'string',
        'created_by' => 'string',
        'updated_by' => 'string',
        'actual_value' => 'decimal:2',
        'collected_at' => 'datetime',
        'validated_at' => 'datetime',
        'submitted_at' => 'datetime',
        'metadata' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    /**
     * Get the performance indicator that owns the performance data.
     */
    public function performanceIndicator()
    {
        return $this->belongsTo(PerformanceIndicator::class);
    }

    /**
     * Alias for performanceIndicator relationship (for consistency)
     */
    public function indicator()
    {
        return $this->performanceIndicator();
    }

    /**
     * Get the instansi that owns the performance data.
     */
    public function instansi()
    {
        return $this->belongsTo(Instansi::class);
    }

    /**
     * Get the user who submitted the performance data.
     */
    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * Get the user who validated the performance data.
     */
    public function validator()
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    /**
     * Get the user who created the performance data.
     */
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get the user who last updated the performance data.
     */
    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Get the evidence documents for the performance data.
     */
    public function evidenceDocuments()
    {
        return $this->hasMany(EvidenceDocument::class);
    }

    /**
     * Get the assessment for the performance data.
     */
    public function assessment()
    {
        return $this->hasOne(Assessment::class);
    }

    /**
     * Scope to get performance data for a specific period.
     */
    public function scopeForPeriod($query, string $period)
    {
        return $query->where('period', $period);
    }

    /**
     * Scope to get performance data by status.
     */
    public function scopeByStatus($query, string $status)
    {
        return $query->where('status', $status);
    }

    /**
     * Scope to get performance data for a specific instansi.
     */
    public function scopeForInstansi($query, int $instansiId)
    {
        return $query->where('instansi_id', $instansiId);
    }

    /**
     * Scope to get performance data for a specific indicator.
     */
    public function scopeForIndicator($query, int $indicatorId)
    {
        return $query->where('performance_indicator_id', $indicatorId);
    }

    /**
     * Scope to get submitted performance data.
     */
    public function scopeSubmitted($query)
    {
        return $query->where('status', 'submitted');
    }

    /**
     * Scope to get validated performance data.
     */
    public function scopeValidated($query)
    {
        return $query->where('status', 'validated');
    }

    /**
     * Check if the performance data is submitted.
     */
    public function isSubmitted()
    {
        return $this->status === 'submitted';
    }

    /**
     * Check if the performance data is validated.
     */
    public function isValidated()
    {
        return $this->status === 'validated';
    }

    /**
     * Check if the performance data has been assessed.
     */
    public function isAssessed()
    {
        return $this->assessment !== null;
    }

    /**
     * CONTEXT.md "Status Dapat Edit": only draft and rejected records are
     * writable; submitted, validated, and approved data are read-only for
     * every actor.
     */
    public function isEditable(): bool
    {
        return in_array($this->status, ['draft', 'rejected'], true);
    }

    /**
     * RISK-001: the creator or submitter may pull a submitted record back
     * before validation. Controllers check this outside Gate as well,
     * because Gate::before lets Super Admin skip the policy.
     */
    public function canBeWithdrawnBy(User $user): bool
    {
        return $this->status === 'submitted'
            && ($this->created_by === $user->id || $this->submitted_by === $user->id);
    }

    /**
     * Compare-and-set on `submitted`, so a validation that lands between
     * the authorization check and this write keeps its outcome.
     * submitted_at and submitted_by keep the last submission; the next
     * submit() overwrites them.
     */
    public function withdraw(): bool
    {
        // Only the tenant scope is dropped: SoftDeletes must keep a trashed
        // row out of the compare-and-set.
        $affected = static::withoutGlobalScope(InstansiScope::class)
            ->whereKey($this->getKey())
            ->where('status', 'submitted')
            ->update(['status' => 'draft', 'updated_by' => auth()->id()]);

        if ($affected === 1) {
            $this->status = 'draft';
        }

        return $affected === 1;
    }

    /**
     * Get the target for this performance data.
     */
    public function getTarget()
    {
        if (! $this->performanceIndicator) {
            return null;
        }

        $year = substr($this->period, 0, 4);

        return $this->performanceIndicator->getTargetForYear((int) $year);
    }

    /**
     * Calculate the achievement percentage against target.
     */
    public function calculateAchievement()
    {
        $target = $this->getTarget();
        if (! $target || empty($target->target_value)) {
            return null;
        }

        return $target->getAchievementPercentage($this->actual_value);
    }

    /**
     * Get the performance status based on target achievement.
     */
    public function getPerformanceStatus()
    {
        $target = $this->getTarget();
        if (! $target) {
            return 'no_target';
        }

        return $target->getTargetStatus($this->actual_value);
    }

    /**
     * Get the formatted actual value with unit.
     */
    public function getFormattedActualValueAttribute()
    {
        $unit = $this->performanceIndicator?->measurement_unit ?? '';

        return number_format($this->actual_value, 2).
            ($unit ? ' '.$unit : '');
    }

    /**
     * Submit the performance data.
     */
    public function submit()
    {
        $this->update([
            'status' => 'submitted',
            'submitted_at' => now(),
            'submitted_by' => auth()->id(),
        ]);
    }

    /**
     * Validate the performance data.
     */
    public function validate($notes = null)
    {
        $this->update([
            'status' => 'validated',
            'validation_notes' => $notes,
            'validated_at' => now(),
            'validated_by' => auth()->id(),
        ]);
    }

    /**
     * Reject the performance data.
     */
    public function reject($notes = null)
    {
        $this->update([
            'status' => 'rejected',
            'validation_notes' => $notes,
            'validated_at' => now(),
            'validated_by' => auth()->id(),
        ]);
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new InstansiScope);

        // SECURITY: the tenant and the audit actors are server-owned. The
        // indicator is the tenant of record (so a forged instansi_id can never
        // park a row in another instansi), and the NOT NULL actor columns are
        // stamped from the session instead of trusting the caller.
        static::creating(function (self $data) {
            $indicatorId = $data->performance_indicator_id;

            if (is_string($indicatorId)) {
                $data->instansi_id = PerformanceIndicator::withoutGlobalScope(InstansiScope::class)
                    ->whereKey($indicatorId)
                    ->value('instansi_id');
            }

            $actor = auth()->id();
            $data->submitted_by ??= $actor;
            $data->created_by ??= $actor;
            $data->updated_by ??= $actor;
        });

        static::updating(function (self $data) {
            $data->updated_by = auth()->id();
        });
    }
}
