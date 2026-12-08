<?php

namespace App\Models;

use App\Enums\ReservationStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

class G004M008Activity extends Model
{
    // An activity can be in use while some sibling needs still await a decision.
    public const PENDING_HOLD_STATUSES = [ReservationStatus::Submitted->value, ReservationStatus::CheckedOut->value];

    /** Explicit, audited mass-assignment allowlist. */
    protected $fillable = [
        'user_id',
        'g001_m001_unit_id',
        'related_activity_id',
        'name',
        'description',
        'notes',
        'start_time',
        'end_time',
        'attachment',
        'status',
        'hold_expires_at',
        'hold_strategy',
        'expired_at',
        'cancelled_at',
    ];

    use HasUuids;

    protected $casts = [
        'start_time' => 'datetime',
        'end_time' => 'datetime',
        'cancelled_at' => 'datetime',
        'hold_expires_at' => 'datetime',
        'expired_at' => 'datetime',
    ];

    public function save(array $options = [])
    {
        return \Illuminate\Support\Facades\DB::transaction(fn () => parent::save($options), 3);
    }

    protected static function booted(): void
    {
        static::creating(function (self $activity): void {
            app(\App\Services\ModuleManager::class)->assertAnyLoanTypeEnabled();
            if (! $activity->loan_event_id) {
                // Also covers legacy Filament resource creation and seed/imports.
                // The event remains valid after an individual request is cancelled.
                $parentEventId = $activity->related_activity_id
                    ? self::query()->whereKey($activity->related_activity_id)->value('loan_event_id')
                    : null;
                $event = $parentEventId ?: LoanEvent::query()->create([
                    'g001_m001_unit_id' => $activity->g001_m001_unit_id,
                    'created_by' => $activity->user_id,
                    'name' => $activity->name ?: 'Kegiatan tanpa nama',
                    'description' => $activity->description,
                    'start_time' => $activity->start_time,
                    'end_time' => $activity->end_time,
                ])->id;
                $activity->loan_event_id = $event;
            }

            $status = $activity->status ?: \App\Enums\ReservationStatus::Submitted->value;

            if ($status === \App\Enums\ReservationStatus::Submitted->value && ! $activity->hold_expires_at) {
                $settings = app(\App\Services\LoanSettings::class);
                // A legacy database may still be running its pre-upgrade migration probe.
                // Do not write a new column before the migration has added it.
                if (\Illuminate\Support\Facades\Schema::hasColumn($activity->getTable(), 'hold_strategy')) {
                    $activity->hold_strategy ??= $settings->holdStrategy();
                }
                $activity->hold_expires_at = $settings->expiresAt($activity->start_time);
            }
        });

        static::updating(function (self $activity): void {
            if ($activity->getOriginal('status') === 'draft'
                && $activity->isDirty('status') && $activity->status === 'submitted') {
                $modules = app(\App\Services\ModuleManager::class);
                $modules->assertAnyLoanTypeEnabled();
                foreach (['item', 'room', 'vehicle'] as $type) {
                    if ($activity->{$type.'_reservation'}()->exists()) {
                        $modules->assertLoanType($type);
                    }
                }
            }
        });

        static::deleting(function (self $activity): void {
            if ($activity->status !== \App\Enums\ReservationStatus::Draft->value) {
                throw ValidationException::withMessages([
                    'activity' => 'Pengajuan yang sudah dikirim tidak boleh dihapus. Gunakan pembatalan agar histori tetap utuh.',
                ]);
            }
        });
    }

    public function operationalOverrides(): HasMany
    {
        return $this->hasMany(OperationalOverride::class, 'entity_id', 'id')
            ->where('entity_type', 'loan')->orderBy('id');
    }

    /** Independent master event, shared by any number of loan requests. */
    public function loanEvent(): BelongsTo
    {
        return $this->belongsTo(LoanEvent::class, 'loan_event_id');
    }

    /** Canonical activity shared by related, independently processed requests. */
    public function groupParent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'related_activity_id');
    }

    /** Independent requests referring back to this canonical activity. */
    public function linkedRequests(): HasMany
    {
        return $this->hasMany(self::class, 'related_activity_id');
    }

    /** Presentation-only scopes; preserve original links for lifecycle and audit. */
    public function visibleGroupParent(): BelongsTo
    {
        $relation = $this->groupParent();
        app(\App\Services\LoanVisibility::class)->activities($relation->getQuery(), auth()->user());

        return $relation;
    }

    public function visibleLinkedRequests(): HasMany
    {
        $relation = $this->linkedRequests();
        app(\App\Services\LoanVisibility::class)->activities($relation->getQuery(), auth()->user());

        return $relation;
    }

    public function groupRootId(): string
    {
        return $this->related_activity_id ?: $this->getKey();
    }

    public function item_reservation(): HasMany
    {
        return $this->hasMany(G005M009ItemReservation::class, 'g004_m008_activity_id');
    }

    public function room_reservation(): HasMany
    {
        return $this->hasMany(G005M010RoomReservation::class, 'g004_m008_activity_id');
    }

    public function vehicle_reservation(): HasMany
    {
        return $this->hasMany(G005M019VehicleReservation::class, 'g004_m008_activity_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(G001M001Unit::class, 'g001_m001_unit_id');
    }

    public function return_checklist(): HasOne
    {
        return $this->hasOne(LoanRequestChecklist::class, 'g004_m008_activity_id')
            ->where('stage', 'return');
    }

    public function review(): HasOne
    {
        return $this->hasOne(LoanRequestReview::class, 'g004_m008_activity_id');
    }

    public function item_reviews(): HasMany
    {
        return $this->hasMany(G006M011ItemReview::class, 'g004_m008_activity_id');
    }

    public function room_reviews(): HasMany
    {
        return $this->hasMany(G006M012RoomReview::class, 'g004_m008_activity_id');
    }

    public function vehicle_reviews(): HasMany
    {
        return $this->hasMany(G006M020VehicleReview::class, 'g004_m008_activity_id');
    }
}
