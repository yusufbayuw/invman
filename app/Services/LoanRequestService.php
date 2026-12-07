<?php

namespace App\Services;

use App\Enums\ReservationStatus;
use App\Models\G002M007Item;
use App\Models\G002M015ItemInstance;
use App\Models\G003M006Room;
use App\Models\G004M008Activity;
use App\Models\G005M009ItemReservation;
use App\Models\G005M010RoomReservation;
use App\Models\G005M019VehicleReservation;
use App\Models\G008M017Vehicle;
use App\Models\LoanHandoverReceipt;
use App\Models\LoanRequestChecklist;
use App\Models\LoanReservationChecklist;
use App\Models\LoanReservationCorrection;
use App\Models\LoanReservationStatusHistory;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoanRequestService
{
    public function __construct(
        private readonly LoanAvailabilityService $availability,
        private readonly LoanNotificationService $notifications,
        private readonly ItemReservationAllocationService $itemAllocations,
    ) {}

    /**
     * Facility/supervisor may file in their OWN login while the unit employee stays
     * the responsible borrower. Never overwrite employee identity with the actor.
     */
    public function saveDraftOnBehalf(
        User $actor, User $borrower, array $data, string $reason,
        ?G004M008Activity $draft = null, bool $validateAvailability = false,
    ): G004M008Activity {
        $audit = app(HierarchyOverrideService::class);
        $reason = $audit->validateReason($reason);
        if (! $borrower->isSarpras() || ! $borrower->g001_m001_unit_id
            || ($draft && ($draft->user_id !== $borrower->id
                || $draft->g001_m001_unit_id !== $borrower->g001_m001_unit_id))) {
            throw ValidationException::withMessages([
                'borrower' => 'Pilih Sarpras aktif pada unit yang benar; draf tidak boleh dialihkan ke akun lain.',
            ]);
        }
        return DB::transaction(function () use ($audit, $actor, $borrower, $data, $reason, $draft, $validateAvailability): G004M008Activity {
            $audit->authorize($actor, $borrower, $borrower->g001_m001_unit_id);
            $record = $this->saveDraft($borrower, $data, $draft, $validateAvailability);
            $audit->record($actor, $borrower, 'loan', $record->id, 'save_draft_on_behalf',
                $reason, $draft ? 'draft' : null, 'draft', ['unit_id' => $borrower->g001_m001_unit_id]);
            return $record;
        }, 3);
    }

    public function submitDraftOnBehalf(User $actor, User $borrower, G004M008Activity $draft, string $reason): G004M008Activity
    {
        $audit = app(HierarchyOverrideService::class);
        $reason = $audit->validateReason($reason);
        return DB::transaction(function () use ($audit, $actor, $borrower, $draft, $reason): G004M008Activity {
            $locked = G004M008Activity::query()->lockForUpdate()->findOrFail($draft->id);
            if ($locked->user_id !== $borrower->id || $locked->g001_m001_unit_id !== $borrower->g001_m001_unit_id) {
                throw ValidationException::withMessages(['borrower' => 'Pemilik draf berbeda dari Sarpras yang dipilih.']);
            }
            $audit->authorize($actor, $borrower, $locked->g001_m001_unit_id);
            $result = $this->submitDraft($borrower, $locked);
            $audit->record($actor, $borrower, 'loan', $locked->id, 'submit_on_behalf',
                $reason, 'draft', 'submitted', ['unit_id' => $locked->g001_m001_unit_id]);
            return $result;
        }, 3);
    }

    public function submitOnBehalf(User $actor, User $borrower, array $data, string $reason): G004M008Activity
    {
        return DB::transaction(function () use ($actor, $borrower, $data, $reason): G004M008Activity {
            $draft = $this->saveDraftOnBehalf($actor, $borrower, $data, $reason, validateAvailability: true);
            return $this->submitDraftOnBehalf($actor, $borrower, $draft, $reason);
        }, 3);
    }

    public function submit(User $user, array $data): G004M008Activity
    {
        $draft = $this->saveDraft($user, $data, validateAvailability: true);

        return $this->submitDraft($user, $draft);
    }

    public function saveDraft(
        User $user,
        array $data,
        ?G004M008Activity $activity = null,
        bool $validateAvailability = false,
    ): G004M008Activity {
        $modules = app(ModuleManager::class);
        $modules->assertEnabled('loans');
        foreach ($data['needs'] ?? [] as $need) {
            if (in_array($need['type'] ?? null, ['item', 'room', 'vehicle'], true)) {
                $modules->assertLoanType($need['type']);
            }
        }
        if (! $user->g001_m001_unit_id) {
            throw ValidationException::withMessages([
                'data.requester' => 'Akun Anda belum terhubung ke unit. Hubungi admin sebelum mengajukan peminjaman.',
            ]);
        }

        $start = Carbon::parse($data['start_time']);
        $end = Carbon::parse($data['end_time']);

        if ($start->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages([
                'data.start_time' => 'Waktu mulai harus berada di masa mendatang.',
            ]);
        }

        if (! $end->greaterThan($start)) {
            throw ValidationException::withMessages([
                'data.end_time' => 'Waktu selesai harus setelah waktu mulai.',
            ]);
        }

        $this->validateDistinctNeeds($data['needs'] ?? []);
        if ($activity && (! $user->belongsToUnit($activity->g001_m001_unit_id) || $activity->status !== ReservationStatus::Draft->value)) {
            throw ValidationException::withMessages(['status' => 'Hanya draf milik unit Anda yang dapat diubah.']);
        }

        // Never accept a cross-unit or nested activity reference, even from a
        // forged Livewire payload or a direct service invocation.
        $relatedActivity = filled($data['related_activity_id'] ?? null)
            ? app(LoanActivityGrouping::class)->resolve($user, $data['related_activity_id'])
            : null;
        $event = filled($data['loan_event_id'] ?? null)
            ? app(LoanEventService::class)->resolve($user, $data['loan_event_id'])
            : null;
        if ($relatedActivity && $event && $relatedActivity->loan_event_id !== $event->id) {
            throw ValidationException::withMessages([
                'data.loan_event_id' => 'Referensi kegiatan tidak konsisten.',
            ]);
        }

        $eventId = $event?->id ?: $relatedActivity?->loan_event_id ?: $activity?->loan_event_id;

        return DB::transaction(function () use ($user, $data, $start, $end, $activity, $validateAvailability, $relatedActivity, $eventId) {
            $modules = app(ModuleManager::class);
            $modules->assertEnabled('loans');
            foreach ($data['needs'] ?? [] as $need) {
                if (in_array($need['type'] ?? null, ['item', 'room', 'vehicle'], true)) {
                    $modules->assertLoanType($need['type']);
                }
            }
            $attributes = [
                'user_id' => $user->id,
                'g001_m001_unit_id' => $user->g001_m001_unit_id,
                'name' => $data['name'],
                'description' => $data['description'],
                'notes' => $data['notes'] ?? null,
                'start_time' => $start,
                'end_time' => $end,
                'attachment' => $data['attachment'] ?? null,
                'status' => ReservationStatus::Draft->value,
                'hold_expires_at' => null,
            ];

            if ($relatedActivity) {
                // Recheck after acquiring the module settings lock: a previously
                // selected legacy root may have been disabled before submission.
                $modules->assertActivityEnabled($relatedActivity);
                $attributes['related_activity_id'] = $relatedActivity->getKey();
            }

            if ($activity) {
                // A stale or direct service call must not delete disabled needs
                // by replacing the old draft with a payload of enabled types.
                $activity = G004M008Activity::query()->lockForUpdate()->findOrFail($activity->getKey());
                if (! $user->belongsToUnit($activity->g001_m001_unit_id) || $activity->status !== ReservationStatus::Draft->value) {
                    throw ValidationException::withMessages(['status' => 'Hanya draf milik unit Anda yang dapat diubah.']);
                }
                $modules->assertActivityEnabled($activity);
                if ($eventId) {
                    $activity->forceFill(['loan_event_id' => $eventId]);
                }
                $activity->fill($attributes)->save();
                $activity->item_reservation()->delete();
                $activity->room_reservation()->delete();
                $activity->vehicle_reservation()->delete();
            } else {
                $activity = new G004M008Activity($attributes);
                // Do not put loan_event_id in the public Eloquent fillable list.
                if ($eventId) {
                    $activity->loan_event_id = $eventId;
                }
                $activity->save();
            }

            foreach (array_values($data['needs'] ?? []) as $index => $need) {
                match ($need['type'] ?? null) {
                    'item' => $this->createItemReservation($activity, $need, $index, $start, $end, ReservationStatus::Draft, $validateAvailability),
                    'room' => $this->createRoomReservation($activity, $need, $index, $start, $end, ReservationStatus::Draft, $validateAvailability),
                    'vehicle' => $this->createVehicleReservation($activity, $need, $index, $start, $end, ReservationStatus::Draft, $validateAvailability),
                    default => throw ValidationException::withMessages([
                        "data.needs.{$index}.type" => 'Pilih jenis kebutuhan yang valid.',
                    ]),
                };
            }

            return $activity->fresh([
                'item_reservation.item',
                'room_reservation.room',
                'vehicle_reservation.vehicle',
            ]);
        }, 3);
    }

    public function submitDraft(User $user, G004M008Activity $activity): G004M008Activity
    {
        // Acquire locks and recheck availability in ONE transaction. Drafts do not
        // reserve assets, so a pre-transaction availability check is insufficient.
        DB::transaction(function () use ($user, $activity): void {
            $locked = G004M008Activity::query()->lockForUpdate()->findOrFail($activity->getKey());
            if (! $user->belongsToUnit($locked->g001_m001_unit_id)
                || $locked->status !== ReservationStatus::Draft->value) {
                throw ValidationException::withMessages(['status' => 'Hanya draf milik unit Anda yang dapat diajukan.']);
            }

            // A draft may sit in the browser/database past its intended start.
            // Validate against the clock again under the activity lock, not
            // only when the draft was originally created.
            if (! $locked->start_time || $locked->start_time->lessThanOrEqualTo(now())) {
                throw ValidationException::withMessages([
                    'data.start_time' => 'Waktu mulai sudah lewat. Perbarui jadwal draf sebelum mengajukan.',
                ]);
            }

            if (! $locked->end_time || ! $locked->end_time->greaterThan($locked->start_time)) {
                throw ValidationException::withMessages([
                    'data.end_time' => 'Waktu selesai harus setelah waktu mulai.',
                ]);
            }

            // Lock asset rows in a stable order across concurrent submissions.
            // Concurrent requests for any of the same assets now serialize.
            // Read child IDs without locking first: locking a draft reservation
            // before its asset reverses saveDraft/availability lock order. The
            // activity lock above prevents edits while this set is acquired.
            foreach ([
                [G002M007Item::class, $locked->item_reservation()->pluck('g002_m007_item_id')],
                [G003M006Room::class, $locked->room_reservation()->pluck('g003_m006_room_id')],
                [G008M017Vehicle::class, $locked->vehicle_reservation()->pluck('g008_m017_vehicle_id')],
            ] as [$modelClass, $ids]) {
                $ids = $ids->filter()->unique()->sort()->values()->all();
                if ($ids !== []) {
                    $modelClass::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
                }
            }

            $locked->load(['item_reservation.item', 'room_reservation.room', 'vehicle_reservation.vehicle']);
            $modules = app(ModuleManager::class);
            $modules->assertEnabled('loans');
            foreach (['item', 'room', 'vehicle'] as $type) {
                if ($locked->{$type.'_reservation'}->isNotEmpty()) {
                    $modules->assertLoanType($type);
                }
            }
            $this->validateDraftAvailability($locked);

            $locked->update([
                'status' => ReservationStatus::Submitted->value,
                'hold_expires_at' => $this->holdExpiresAt($locked->start_time),
                'hold_strategy' => app(LoanSettings::class)->holdStrategy(),
            ]);
            $this->transitionReservations($locked, [ReservationStatus::Draft], ReservationStatus::Submitted, $user);
        }, 3);

        $fresh = $activity->fresh();
        $this->notifications->submitted($fresh);

        return $fresh;
    }

    public function cancel(G004M008Activity $activity): void
    {
        $user = auth()->user();

        DB::transaction(function () use ($activity, $user): void {
            $locked = G004M008Activity::query()->lockForUpdate()->findOrFail($activity->getKey());
            if (! $user?->belongsToUnit($locked->g001_m001_unit_id)) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya pemohon dari unit terkait yang dapat membatalkan pengajuan.',
                ]);
            }
            if ($locked->status !== ReservationStatus::Submitted->value) {
                throw ValidationException::withMessages([
                    'status' => 'Pengajuan hanya dapat dibatalkan selama masih menunggu persetujuan.',
                ]);
            }
            app(ModuleManager::class)->assertActivityEnabled($locked);

            $this->transitionReservations($locked, [
                ReservationStatus::Draft,
                ReservationStatus::Submitted,
                ReservationStatus::Approved,
                ReservationStatus::PartiallyApproved,
            ], ReservationStatus::Cancelled, $user);
            $this->syncStatus($locked, notify: false);
            $locked->update([
                'status' => $locked->status === ReservationStatus::Submitted->value
                    ? ReservationStatus::Cancelled->value
                    : $locked->status,
                'cancelled_at' => now(),
            ]);
        }, 3);

        $fresh = $activity->fresh();
        $status = ReservationStatus::from($fresh->status);
        $this->notifications->statusChanged($fresh, ReservationStatus::Submitted, $status);
    }

    public function requestReturn(G004M008Activity $activity, ?array $checklistData = null): void
    {
        $user = auth()->user();

        DB::transaction(function () use ($activity, $checklistData, $user): void {
            $activity = G004M008Activity::query()->lockForUpdate()->findOrFail($activity->getKey());
            if (! $user?->belongsToUnit($activity->g001_m001_unit_id)) {
                throw ValidationException::withMessages(['status' => 'Hanya unit pemohon yang dapat mengajukan pengembalian.']);
            }
            if ($checklistData === null) {
                throw ValidationException::withMessages([
                    'checklist' => 'Checklist kondisi aset wajib diisi sebelum mengajukan pengembalian.',
                ]);
            }
            $this->validateChecklistCondition($checklistData);
            app(ModuleManager::class)->assertActivityEnabled($activity);

            $changed = 0;
            foreach ([
                'item' => $activity->item_reservation()->where('status', ReservationStatus::CheckedOut->value)->get(),
                'room' => $activity->room_reservation()->where('status', ReservationStatus::CheckedOut->value)->get(),
                'vehicle' => $activity->vehicle_reservation()->where('status', ReservationStatus::CheckedOut->value)->get(),
            ] as $type => $reservations) {
                foreach ($reservations as $reservation) {
                    $this->requestReservationReturn($type, $reservation->getKey(), $checklistData);
                    $changed++;
                }
            }

            if ($changed === 0) {
                throw ValidationException::withMessages(['status' => 'Tidak ada kebutuhan yang sedang dipakai untuk diajukan pengembaliannya.']);
            }

            LoanRequestChecklist::query()->updateOrCreate(
                ['g004_m008_activity_id' => $activity->id, 'stage' => 'return'],
                [
                    'user_id' => $user->id,
                    'is_ok' => (bool) ($checklistData['is_ok'] ?? false),
                    'notes' => $checklistData['notes'] ?? null,
                    'photo' => $checklistData['photo'] ?? null,
                ],
            );
        }, 3);
    }

    /**
     * Records a return that is received directly by the assigned asset manager.
     *
     * This is the operational fallback for loans that are still checked out when
     * the borrower returns the asset without first submitting a return request.
     */
    public function completeManagedReturn(string $type, string $reservationId, array $checklistData): void
    {
        $modelClass = $this->reservationModelClass($type);
        $activity = DB::transaction(function () use ($checklistData, $modelClass, $reservationId, $type): G004M008Activity {
            app(ModuleManager::class)->assertLoanType($type);
            $reservation = $this->lockReservationForReturn($modelClass, $reservationId);

            if (! auth()->user()?->managesReservation($reservation)) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya user yang ditetapkan pada Pengelola Barang aset ini yang dapat menerima pengembalian.',
                ]);
            }

            if ($reservation->status !== ReservationStatus::CheckedOut->value) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya kebutuhan yang sedang dipakai yang dapat dicatat kembali oleh pengelola.',
                ]);
            }

            $this->storeReservationChecklists($type, $reservation, $checklistData);
            $receipt = $this->pendingReturnReceipt($type, $reservation);
            $receipt->forceFill([
                'initiated_by' => auth()->id(),
                'manager_confirmed_by' => auth()->id(),
                'manager_confirmed_at' => now(),
                'return_odometer' => $this->validatedReturnOdometer($type, $reservation, $checklistData),
                'proof_path' => $checklistData['proof_path'] ?? $checklistData['photo'] ?? null,
                'notes' => $checklistData['receipt_notes'] ?? $checklistData['notes'] ?? null,
            ])->save();

            $previous = $reservation->status;
            $reservation->forceFill([
                'status' => ReservationStatus::ReturnRequested->value,
                'status_changed_by' => auth()->id(),
                'status_changed_at' => now(),
            ])->saveQuietly();
            $this->createStatusHistory($reservation, $previous, ReservationStatus::ReturnRequested->value, auth()->id(), 'Pengembalian fisik dicatat oleh pengelola; menunggu konfirmasi peminjam.');
            $this->syncStatus($reservation->activity->fresh(), notify: false);

            return $reservation->activity->fresh();
        }, 3);

        $this->notifications->returnConfirmationRequired($activity, forBorrower: true);
    }

    public function requestReservationReturn(string $type, string $reservationId, array $checklistData): void
    {
        $modelClass = $this->reservationModelClass($type);
        $activity = DB::transaction(function () use ($checklistData, $modelClass, $reservationId, $type): G004M008Activity {
            app(ModuleManager::class)->assertLoanType($type);
            $reservation = $this->lockReservationForReturn($modelClass, $reservationId);
            $user = auth()->user();

            if (! $user?->belongsToUnit($reservation->activity?->g001_m001_unit_id)) {
                throw ValidationException::withMessages(['status' => 'Hanya unit pemohon yang dapat mengajukan pengembalian.']);
            }

            if ($reservation->status !== ReservationStatus::CheckedOut->value) {
                throw ValidationException::withMessages(['status' => 'Pengembalian hanya dapat diajukan saat kebutuhan sedang dipakai.']);
            }

            $this->storeReservationChecklists($type, $reservation, $checklistData);
            $receipt = $this->pendingReturnReceipt($type, $reservation);
            $receipt->forceFill([
                'initiated_by' => $user->id,
                'borrower_confirmed_by' => $user->id,
                'borrower_confirmed_at' => now(),
                'return_odometer' => $this->validatedReturnOdometer($type, $reservation, $checklistData),
                'proof_path' => $checklistData['proof_path'] ?? $checklistData['photo'] ?? null,
                'notes' => $checklistData['receipt_notes'] ?? $checklistData['notes'] ?? null,
            ])->save();

            $reservation->update(['status' => ReservationStatus::ReturnRequested->value]);
            $this->syncStatus($reservation->activity->fresh(), notify: false);

            return $reservation->activity->fresh();
        }, 3);

        $this->notifications->returnConfirmationRequired($activity, forBorrower: false);
    }

    /**
     * Audited single-actor return completion. An empty borrower confirmation must
     * STAY empty: override is not impersonation. Existing physical checklist and
     * allocation/safety validation still run through processReservation().
     */
    public function confirmReturnOverride(
        string $type, string $reservationId, User $actor, string $reason,
    ): void {
        $audit = app(HierarchyOverrideService::class);
        $reason = $audit->validateReason($reason);
        $modelClass = $this->reservationModelClass($type);
        DB::transaction(function () use ($audit, $modelClass, $reservationId, $type, $actor, $reason): void {
            app(ModuleManager::class)->assertLoanType($type);
            $record = $this->lockReservationForReturn($modelClass, $reservationId);
            $receipt = $record->returnReceipt()->lockForUpdate()->first();
            if ($record->status !== ReservationStatus::ReturnRequested->value || ! $receipt
                || ! $record->returnChecklists()->exists()) {
                throw ValidationException::withMessages([
                    'receipt' => 'Override pengembalian memerlukan pengajuan kembali, berita acara, dan checklist kondisi fisik.',
                ]);
            }
            $borrower = User::query()->find($record->activity?->user_id);
            $audit->authorize($actor, $borrower, $record->activity?->g001_m001_unit_id);
            if (! $actor->managesReservation($record)) {
                throw ValidationException::withMessages([
                    'receipt' => 'Pengguna harus memiliki kewenangan pengelolaan reservasi untuk override pengembalian.',
                ]);
            }
            $receipt->forceFill([
                'manager_confirmed_by' => $receipt->manager_confirmed_by ?: $actor->id,
                'manager_confirmed_at' => $receipt->manager_confirmed_at ?: now(),
                'fallback_reason' => $reason,
                'completed_at' => now(),
            ])->save();
            $this->processReservation($type, $record->id, ReservationStatus::Returned);
            $audit->record($actor, $borrower, 'loan', $record->activity->id, 'return_receipt_override',
                $reason, 'return_requested', 'returned',
                ['reservation_type' => $type, 'reservation_id' => $record->id,
                    'borrower_confirmed' => (bool) $receipt->borrower_confirmed_at]);
        }, 3);
    }

    public function confirmReturn(string $type, string $reservationId): void
    {
        $modelClass = $this->reservationModelClass($type);

        DB::transaction(function () use ($modelClass, $reservationId, $type): void {
            app(ModuleManager::class)->assertLoanType($type);
            $reservation = $this->lockReservationForReturn($modelClass, $reservationId);
            $receipt = $reservation->returnReceipt()->lockForUpdate()->first();
            $user = auth()->user();

            if ($reservation->status !== ReservationStatus::ReturnRequested->value || ! $receipt) {
                throw ValidationException::withMessages(['status' => 'Tidak ada serah-terima pengembalian yang menunggu konfirmasi.']);
            }

            if (! $receipt->manager_confirmed_at
                && $user?->managesReservation($reservation)
                && $receipt->borrower_confirmed_by !== $user->id) {
                $receipt->forceFill(['manager_confirmed_by' => $user->id, 'manager_confirmed_at' => now()]);
            } elseif (! $receipt->borrower_confirmed_at
                && $user?->belongsToUnit($reservation->activity?->g001_m001_unit_id)
                && $receipt->manager_confirmed_by !== $user->id) {
                $receipt->forceFill(['borrower_confirmed_by' => $user->id, 'borrower_confirmed_at' => now()]);
            } else {
                throw ValidationException::withMessages(['status' => 'Konfirmasi harus dilakukan oleh pihak lain yang belum mengonfirmasi.']);
            }

            if ($receipt->borrower_confirmed_at && $receipt->manager_confirmed_at) {
                $receipt->completed_at = now();
            }
            $receipt->save();

            if ($receipt->completed_at) {
                $this->processReservation($type, $reservationId, ReservationStatus::Returned);
            }
        }, 3);
    }

    public function canConfirmReturn(Model $reservation, ?User $user = null): bool
    {
        if (! app(ModuleManager::class)->loanTypeEnabled($reservation->loanReservationType())) {
            return false;
        }

        $user ??= auth()->user();
        $receipt = $reservation->returnReceipt;

        return $reservation->status === ReservationStatus::ReturnRequested->value
            && $receipt
            && ((! $receipt->manager_confirmed_at
                && $user?->managesReservation($reservation)
                && $receipt->borrower_confirmed_by !== $user->id)
                || (! $receipt->borrower_confirmed_at
                    && $user?->belongsToUnit($reservation->activity?->g001_m001_unit_id)
                    && $receipt->manager_confirmed_by !== $user->id));
    }

    public function canDecideReservation(Model $reservation, ?User $user = null): bool
    {
        if (! app(ModuleManager::class)->loanTypeEnabled($reservation->loanReservationType())) {
            return false;
        }

        $user ??= auth()->user();

        return $reservation->status === ReservationStatus::Submitted->value
            && (! $reservation->activity?->hold_expires_at || $reservation->activity->hold_expires_at->isFuture())
            && ($user?->managesReservation($reservation) ?? false);
    }

    public function canCheckoutReservation(Model $reservation, ?User $user = null): bool
    {
        if (! app(ModuleManager::class)->loanTypeEnabled($reservation->loanReservationType())) {
            return false;
        }

        $user ??= auth()->user();

        return $reservation->status === ReservationStatus::Approved->value
            && ($user?->managesReservation($reservation) ?? false);
    }

    public function canRecordManagedReturn(Model $reservation, ?User $user = null): bool
    {
        if (! app(ModuleManager::class)->loanTypeEnabled($reservation->loanReservationType())) {
            return false;
        }

        $user ??= auth()->user();

        return $reservation->status === ReservationStatus::CheckedOut->value
            && ($user?->managesReservation($reservation) ?? false);
    }

    public function canRequestReservationReturn(Model $reservation, ?User $user = null): bool
    {
        if (! app(ModuleManager::class)->loanTypeEnabled($reservation->loanReservationType())) {
            return false;
        }

        $user ??= auth()->user();

        return $reservation->status === ReservationStatus::CheckedOut->value
            && ($user?->belongsToUnit($reservation->activity?->g001_m001_unit_id) ?? false);
    }

    /** @return list<string> */
    public function availableQuickActions(Model $reservation, ?User $user = null): array
    {
        if (! app(ModuleManager::class)->loanTypeEnabled($reservation->loanReservationType())) {
            return [];
        }

        $user ??= auth()->user();

        if (! $user) {
            return [];
        }

        if ($this->canConfirmReturn($reservation, $user)) {
            return ['confirmReturn'];
        }

        if ($this->canDecideReservation($reservation, $user)) {
            return ['approve', 'reject'];
        }

        if ($this->canCheckoutReservation($reservation, $user)) {
            return ['checkout'];
        }

        return array_values(array_filter([
            $this->canRecordManagedReturn($reservation, $user) ? 'recordReturn' : null,
            $this->canRequestReservationReturn($reservation, $user) ? 'requestReturn' : null,
        ]));
    }

    public function processReservation(
        string $type,
        string $reservationId,
        ReservationStatus $status,
        ?string $rejectionReason = null,
        array $assignment = [],
    ): void {
        $modelClass = match ($type) {
            'item' => G005M009ItemReservation::class,
            'room' => G005M010RoomReservation::class,
            'vehicle' => G005M019VehicleReservation::class,
            default => throw ValidationException::withMessages(['status' => 'Jenis kebutuhan tidak valid.']),
        };

        $activityId = $modelClass::query()
            ->whereKey($reservationId)
            ->value('g004_m008_activity_id');

        $name = DB::transaction(function () use ($activityId, $assignment, $modelClass, $rejectionReason, $reservationId, $status, $type): string {
            app(ModuleManager::class)->assertLoanType($type);
            $activity = $activityId ? G004M008Activity::query()->lockForUpdate()->findOrFail($activityId) : null;

            $asset = null;
            if (in_array($status, [ReservationStatus::Approved, ReservationStatus::CheckedOut], true)) {
                // Serialize decisions and handovers using the same physical asset.
                $assetKey = match ($type) {
                    'item' => 'g002_m007_item_id',
                    'room' => 'g003_m006_room_id',
                    'vehicle' => 'g008_m017_vehicle_id',
                };
                $assetClass = match ($type) {
                    'item' => G002M007Item::class,
                    'room' => G003M006Room::class,
                    'vehicle' => G008M017Vehicle::class,
                };
                $assetId = $modelClass::query()->whereKey($reservationId)->value($assetKey);
                if ($assetId) {
                    $asset = $assetClass::query()->whereKey($assetId)->lockForUpdate()->firstOrFail();
                }
            }

            $reservation = $modelClass::query()->lockForUpdate()->findOrFail($reservationId);

            if ($reservation->g004_m008_activity_id !== $activityId) {
                throw ValidationException::withMessages([
                    'status' => 'Data pengajuan berubah saat diproses. Muat ulang halaman dan coba kembali.',
                ]);
            }
            $reservation->setRelation('activity', $activity);

            if (isset($assetKey)) {
                if (! $asset || (int) $reservation->{$assetKey} !== (int) $asset->getKey()) {
                    throw ValidationException::withMessages(['status' => 'Aset reservasi berubah atau tidak tersedia.']);
                }
                $reservation->setRelation($type, $asset);
            }

            $borrowerCompletingCheckout = $status === ReservationStatus::CheckedOut
                && auth()->user()?->belongsToUnit($reservation->activity?->g001_m001_unit_id)
                && $reservation->outboundReceipt?->completed_at
                && $reservation->outboundReceipt?->borrower_confirmed_by === auth()->id()
                && $reservation->outboundReceipt?->manager_confirmed_by !== auth()->id();

            $borrowerCompletingReturn = $status === ReservationStatus::Returned
                && auth()->user()?->belongsToUnit($reservation->activity?->g001_m001_unit_id)
                && $reservation->returnReceipt?->completed_at;

            if (! auth()->user()?->managesReservation($reservation) && ! $borrowerCompletingReturn && ! $borrowerCompletingCheckout) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya user yang ditetapkan pada Pengelola Barang aset ini yang dapat memproses peminjaman.',
                ]);
            }

            if ($status === ReservationStatus::CheckedOut
                && ! $reservation->outboundReceipt
                && ! config('loans.allow_legacy_direct_checkout', false)) {
                throw ValidationException::withMessages([
                    'status' => 'Serah-terima wajib menggunakan konfirmasi dua pihak atau Penyerahan Khusus dengan alasan yang tercatat.',
                ]);
            }

            if ($status === ReservationStatus::CheckedOut
                && $reservation->outboundReceipt
                && ! $reservation->outboundReceipt->completed_at) {
                throw ValidationException::withMessages([
                    'status' => 'Serah-terima awal belum dikonfirmasi oleh peminjam.',
                ]);
            }

            // A previously approved reservation must not bypass a newly raised
            // maintenance safety hold at the moment of actual handover.
            if (in_array($status, [ReservationStatus::Approved, ReservationStatus::CheckedOut], true)) {
                $safety = app(TicketAssetSafetyService::class);
                $blocked = match (true) {
                    $reservation instanceof G005M009ItemReservation => $safety->isBlocked('item', (int) $reservation->g002_m007_item_id),
                    $reservation instanceof G005M010RoomReservation => $safety->isBlocked('room', (int) $reservation->g003_m006_room_id),
                    $reservation instanceof G005M019VehicleReservation => $safety->isBlocked('vehicle', (int) $reservation->g008_m017_vehicle_id),
                    default => false,
                };
                if ($blocked) {
                    throw ValidationException::withMessages([
                        'status' => 'Aset sedang ditahan karena laporan kerusakan. Serah-terima/persetujuan diblokir.',
                    ]);
                }
            }

            if ($status === ReservationStatus::Approved) {
                $this->assertDecisionAllowed($reservation);
                $this->assertApprovalAvailability($reservation);
            } elseif ($status === ReservationStatus::CheckedOut) {
                $this->assertPhysicalHandoverAvailability($type, $asset, $reservation);
            }

            if ($reservation instanceof G005M019VehicleReservation
                && in_array($status, [ReservationStatus::Approved, ReservationStatus::CheckedOut], true)) {
                $vehicle = $reservation->vehicle;
                $driverId = array_key_exists('driver_id', $assignment)
                    ? (filled($assignment['driver_id']) ? (int) $assignment['driver_id'] : null)
                    : ($reservation->g008_m018_driver_id ?: $vehicle?->default_driver_id);
                $assistantId = array_key_exists('assistant_id', $assignment)
                    ? (filled($assignment['assistant_id']) ? (int) $assignment['assistant_id'] : null)
                    : $reservation->vehicle_assistant_id;

                app(VehicleAssignmentService::class)->assign(
                    $reservation,
                    $driverId ? (int) $driverId : null,
                    $assistantId ? (int) $assistantId : null,
                    $status === ReservationStatus::Approved
                        ? 'Penugasan pada persetujuan reservasi'
                        : 'Validasi personel sebelum pemberangkatan',
                    auth()->user(),
                );
            }

            $reservation->status = $status->value;

            if ($reservation instanceof G005M009ItemReservation && $status === ReservationStatus::CheckedOut) {
                $this->itemAllocations->allocate($reservation);
            }

            if ($status === ReservationStatus::Rejected) {
                $reservation->rejection_reason = $rejectionReason;
            }

            if ($status === ReservationStatus::Returned) {
                $reservation->returned_at = now();
            }

            $reservation->save();

            if ($status === ReservationStatus::CheckedOut && ! $reservation->outboundReceipt()->exists()) {
                // Programmatic/legacy clients may still call processReservation directly.
                // Explicitly mark this as an unverified historical compatibility path,
                // never impersonate a borrower or fabricate a condition checklist.
                LoanHandoverReceipt::query()->create([
                    'receipt_number' => 'OUT-'.now()->format('Ymd').'-'.Str::upper(Str::random(8)),
                    'reservation_type' => $type,
                    'reservation_id' => $reservationId,
                    'g004_m008_activity_id' => $reservation->g004_m008_activity_id,
                    'direction' => 'checkout',
                    'initiated_by' => auth()->id(),
                    'manager_confirmed_by' => auth()->id(),
                    'manager_confirmed_at' => now(),
                    'fallback_reason' => 'Jalur kompatibilitas legacy tanpa konfirmasi peminjam; perlu verifikasi manual.',
                    'completed_at' => now(),
                ]);
            }

            if ($status === ReservationStatus::Returned) {
                if ($reservation instanceof G005M009ItemReservation && $reservation->item?->isBulk()) {
                    // A failed bulk inspection blocks future loans until maintenance resolves it.
                    if (! (bool) $reservation->returnChecklists()->value('is_ok')) {
                        $reservation->item->update(['is_borrowable' => false, 'status' => 'perlu_perbaikan']);
                    }
                } elseif ($reservation instanceof G005M009ItemReservation) {
                    $conditions = $reservation->returnChecklists()
                        ->pluck('is_ok', 'g002_m015_item_instance_id')
                        ->map(fn ($condition): bool => (bool) $condition)
                        ->all();
                    $this->itemAllocations->releaseByInstance($reservation, $conditions);
                } elseif (! (bool) $reservation->returnChecklists()->value('is_ok')) {
                    $asset = match (true) {
                        $reservation instanceof G005M010RoomReservation => $reservation->room,
                        $reservation instanceof G005M019VehicleReservation => $reservation->vehicle,
                    };

                    $asset?->update([
                        'is_borrowable' => false,
                        'status' => 'perlu_perbaikan',
                    ]);
                }

                // Ticketing is a separate workflow: a damaged asset remains blocked
                // until physical checks authorize its return to inventory.
                app(TicketService::class)->damagedReturn($type, $reservation);
            }

            return match ($type) {
                'item' => $reservation->item?->name ?? 'barang',
                'room' => $reservation->room?->name ?? 'ruangan',
                'vehicle' => $reservation->vehicle?->name ?? 'kendaraan',
            };
        }, 3);

        $this->notifications->sendStatusToast($status, $name);
    }

    public function syncStatus(G004M008Activity $activity, bool $notify = true): void
    {
        if (in_array($activity->status, [
            ReservationStatus::Draft->value,
            ReservationStatus::Cancelled->value,
            ReservationStatus::Expired->value,
        ], true)) {
            return;
        }

        $statuses = collect()
            ->concat($activity->item_reservation()->pluck('status'))
            ->concat($activity->room_reservation()->pluck('status'))
            ->concat($activity->vehicle_reservation()->pluck('status'))
            ->filter();

        if ($statuses->isEmpty()) {
            return;
        }

        $hasPending = $statuses->contains(ReservationStatus::Submitted->value)
            || $statuses->contains(ReservationStatus::Draft->value);
        $hasFulfilledNeed = $statuses->contains(ReservationStatus::Approved->value)
            || $statuses->contains(ReservationStatus::Returned->value);
        $hasUnavailableNeed = $statuses->contains(fn (string $value): bool => in_array($value, [
            ReservationStatus::Rejected->value,
            ReservationStatus::Cancelled->value,
            ReservationStatus::Expired->value,
        ], true));

        $status = match (true) {
            $statuses->contains(ReservationStatus::CheckedOut->value) => ReservationStatus::CheckedOut,
            $hasPending => ReservationStatus::Submitted,
            $statuses->contains(ReservationStatus::ReturnRequested->value) => ReservationStatus::ReturnRequested,
            $hasFulfilledNeed && $hasUnavailableNeed => ReservationStatus::PartiallyApproved,
            $statuses->every(fn (string $value): bool => $value === ReservationStatus::Returned->value) => ReservationStatus::Returned,
            $statuses->contains(ReservationStatus::Approved->value) => ReservationStatus::Approved,
            $statuses->every(fn (string $value): bool => $value === ReservationStatus::Rejected->value) => ReservationStatus::Rejected,
            $statuses->every(fn (string $value): bool => $value === ReservationStatus::Expired->value) => ReservationStatus::Expired,
            default => ReservationStatus::Cancelled,
        };

        $previousStatus = ReservationStatus::tryFrom($activity->status) ?? ReservationStatus::Submitted;

        if ($previousStatus === $status) {
            return;
        }

        $activity->updateQuietly(['status' => $status->value]);
        if ($notify) {
            $this->notifications->statusChanged($activity->fresh(), $previousStatus, $status);
        }
    }

    public function expireStaleHolds(): int
    {
        if (! app(ModuleManager::class)->anyLoanTypeEnabled()) {
            return 0;
        }
        $expired = 0;

        G004M008Activity::query()
            ->whereIn('status', G004M008Activity::PENDING_HOLD_STATUSES)
            ->whereNotNull('hold_expires_at')
            ->where('hold_expires_at', '<=', now())
            ->where(function (Builder $query): void {
                foreach (['item_reservation', 'room_reservation', 'vehicle_reservation'] as $relation) {
                    $query->orWhereHas($relation, fn (Builder $needs) => $needs->whereIn('status', [
                        ReservationStatus::Draft->value,
                        ReservationStatus::Submitted->value,
                    ]));
                }
            })
            ->orderBy('id')
            ->chunkById(100, function ($activities) use (&$expired): void {
                foreach ($activities as $activity) {
                    if ($this->expirePendingHold($activity)) {
                        $expired++;
                    }
                }
            });

        return $expired;
    }

    public function notifyOverdueLoans(): int
    {
        $notified = 0;

        foreach (['item', 'room', 'vehicle'] as $type) {
            if (! app(ModuleManager::class)->loanTypeEnabled($type)) {
                continue;
            }
            $modelClass = $this->reservationModelClass($type);
            $modelClass::query()
                ->whereIn('status', [ReservationStatus::CheckedOut->value, ReservationStatus::ReturnRequested->value])
                ->where('end_time', '<', now())
                ->where(function ($query): void {
                    $query->whereNull('overdue_notified_at')
                        ->orWhere('overdue_notified_at', '<=', now()->subDay());
                })
                ->with(['activity.user'])
                ->chunkById(100, function ($reservations) use (&$notified, $type): void {
                    foreach ($reservations as $reservation) {
                        $this->notifications->overdue($type, $reservation);
                        $reservation->forceFill(['overdue_notified_at' => now()])->saveQuietly();
                        $notified++;
                    }
                });
        }

        return $notified;
    }

    public function correctReservationStatus(string $type, string $reservationId, string $targetStatus, string $reason): void
    {
        $user = auth()->user();
        if (! $user?->is_enabled || ! $user->isAdmin()) {
            throw ValidationException::withMessages(['status' => 'Hanya admin yang dapat membuat koreksi administratif.']);
        }

        if ($targetStatus !== ReservationStatus::CheckedOut->value) {
            throw ValidationException::withMessages(['status' => 'Koreksi saat ini hanya dapat membuka kembali peminjaman ke status Sedang Dipakai.']);
        }

        $modelClass = $this->reservationModelClass($type);
        DB::transaction(function () use ($modelClass, $reason, $reservationId, $targetStatus, $type, $user): void {
            app(ModuleManager::class)->assertLoanType($type);
            $reservation = $modelClass::query()->with('activity')->lockForUpdate()->findOrFail($reservationId);
            $from = $reservation->status;

            // Completed or physically documented returns need a new compensating
            // custody cycle. Reusing their receipt/checklists would overwrite evidence
            // and can seize instances already issued on a subsequent loan.
            if ($from === ReservationStatus::Returned->value
                || $reservation->returnReceipt()->exists()
                || $reservation->returnChecklists()->exists()) {
                throw ValidationException::withMessages([
                    'status' => 'Pengembalian dengan bukti fisik tidak dapat dibuka kembali. Buat pengajuan baru; bukti lama tetap tersimpan.',
                ]);
            }
            if (mb_strlen(trim($reason)) < 10 || mb_strlen(trim($reason)) > 2000) {
                throw ValidationException::withMessages(['reason' => 'Alasan koreksi wajib 10–2000 karakter.']);
            }

            if (! in_array($from, [ReservationStatus::ReturnRequested->value, ReservationStatus::Returned->value], true)) {
                throw ValidationException::withMessages(['status' => 'Hanya proses pengembalian yang dapat dibuka kembali.']);
            }

            LoanReservationCorrection::query()->create([
                'reservation_type' => $type,
                'reservation_id' => $reservation->getKey(),
                'g004_m008_activity_id' => $reservation->g004_m008_activity_id,
                'field' => 'status',
                'old_value' => $from,
                'new_value' => $targetStatus,
                'reason' => $reason,
                'corrected_by' => $user->id,
            ]);

            $reservation->forceFill([
                'status' => $targetStatus,
                'returned_at' => null,
                'status_changed_by' => $user->id,
                'status_changed_at' => now(),
            ])->saveQuietly();
            $this->createStatusHistory($reservation, $from, $targetStatus, $user->id, '[KOREKSI ADMIN] '.$reason);

            if ($reservation instanceof G005M009ItemReservation) {
                $instanceIds = $reservation->item_reservation_detail()->pluck('g002_m015_item_instance_id');
                G002M015ItemInstance::query()->whereKey($instanceIds)->orderBy('id')->lockForUpdate()->get()
                    ->each(fn (G002M015ItemInstance $instance) => $instance->update([
                        'status' => ReservationStatus::CheckedOut->value,
                        'is_available' => false,
                    ]));
            }

            $this->syncStatus($reservation->activity->fresh(), notify: false);
        }, 3);
    }

    public function expirePendingHold(G004M008Activity $activity): bool
    {
        $previousStatus = ReservationStatus::tryFrom($activity->status) ?? ReservationStatus::Submitted;
        $changed = DB::transaction(function () use ($activity): bool {
            $locked = G004M008Activity::query()->lockForUpdate()->find($activity->getKey());

            if (! $locked
                || ! app(ModuleManager::class)->activityEnabled($locked, app(ModuleManager::class)->lockNewOperations())
                || ! in_array($locked->status, G004M008Activity::PENDING_HOLD_STATUSES, true)
                || ! $locked->hold_expires_at
                || $locked->hold_expires_at->isFuture()) {
                return false;
            }

            $affected = $this->transitionReservations(
                $locked,
                [ReservationStatus::Draft, ReservationStatus::Submitted],
                ReservationStatus::Expired,
            );

            if ($affected < 1) {
                return false;
            }

            $locked->updateQuietly(['expired_at' => now()]);
            $this->syncStatus($locked, notify: false);

            return true;
        }, 3);

        if ($changed) {
            $fresh = $activity->fresh();
            $newStatus = ReservationStatus::tryFrom($fresh->status) ?? ReservationStatus::Expired;
            $this->notifications->holdExpired($fresh, $previousStatus, $newStatus);
        }

        return $changed;
    }

    public function assertDecisionAllowed(Model $reservation): void
    {
        if ($reservation->getOriginal('status') !== ReservationStatus::Submitted->value) {
            throw ValidationException::withMessages([
                'status' => 'Hanya kebutuhan yang masih menunggu persetujuan yang dapat diputuskan.',
            ]);
        }

        $activity = $reservation->activity;

        if (! $activity || ($activity->hold_expires_at && $activity->hold_expires_at->lessThanOrEqualTo(now()))) {
            throw ValidationException::withMessages([
                'status' => 'Masa tahan pengajuan telah berakhir. Muat ulang halaman untuk melihat status terbaru.',
            ]);
        }
    }

    /**
     * Ensures reservation status changes follow the role-based loan workflow.
     *
     * Pemohon submits/cancels/requests a return. The assigned asset manager
     * decides, hands over, and confirms the return of each requested need.
     */
    public function assertReservationTransitionAllowed(Model $reservation): void
    {
        if (! $reservation->isDirty('status')) {
            return;
        }
        app(ModuleManager::class)->assertLoanType($reservation->loanReservationType());

        $from = ReservationStatus::tryFrom($reservation->getOriginal('status'));
        $to = ReservationStatus::tryFrom($reservation->status);

        if (! $from || ! $to || $from === $to) {
            return;
        }

        $user = auth()->user();

        if ($to === ReservationStatus::ReturnRequested) {
            $managerInitiated = $reservation->returnReceipt?->manager_confirmed_at
                && ! $reservation->returnReceipt?->borrower_confirmed_at;

            if (! $user?->belongsToUnit($reservation->activity?->g001_m001_unit_id)
                && ! ($managerInitiated && $user?->managesReservation($reservation))) {
                throw ValidationException::withMessages(['status' => 'Hanya unit pemohon yang dapat mengajukan pengembalian.']);
            }

            $this->assertTransition($from, ReservationStatus::CheckedOut, 'Pengembalian hanya dapat diajukan saat kebutuhan sedang dipakai.');

            return;
        }

        $borrowerCompletingCheckout = $to === ReservationStatus::CheckedOut
            && $reservation->outboundReceipt?->completed_at
            && $reservation->outboundReceipt?->borrower_confirmed_by === $user?->id
            && $reservation->outboundReceipt?->manager_confirmed_by !== $user?->id
            && $user?->belongsToUnit($reservation->activity?->g001_m001_unit_id);

        $borrowerCompletingReturn = $to === ReservationStatus::Returned
            && $reservation->returnReceipt?->completed_at
            && $user?->belongsToUnit($reservation->activity?->g001_m001_unit_id);

        if (! $user?->managesReservation($reservation) && ! $borrowerCompletingReturn && ! $borrowerCompletingCheckout) {
            throw ValidationException::withMessages([
                'status' => 'Hanya user yang ditetapkan pada Pengelola Barang aset ini yang dapat memproses status peminjaman.',
            ]);
        }

        match ($to) {
            ReservationStatus::Approved,
            ReservationStatus::Rejected => $this->assertDecisionAllowed($reservation),
            ReservationStatus::CheckedOut => $this->assertTransition(
                $from,
                ReservationStatus::Approved,
                'Kebutuhan hanya dapat diserahkan setelah disetujui.',
            ),
            ReservationStatus::Returned => $this->assertReturnTransition($reservation, $from),
            default => throw ValidationException::withMessages([
                'status' => 'Perubahan status ini tidak dapat dilakukan secara manual.',
            ]),
        };

        if (in_array($to, [ReservationStatus::Approved, ReservationStatus::Rejected], true)) {
            if ($to === ReservationStatus::Rejected && blank($reservation->rejection_reason)) {
                throw ValidationException::withMessages([
                    'rejection_reason' => 'Alasan penolakan wajib diisi.',
                ]);
            }

            $reservation->decision_by = $user->id;
            $reservation->decision_at = now();

            if ($to === ReservationStatus::Approved) {
                $reservation->rejection_reason = null;
            }
        }

        $reservation->status_changed_by = $user->id;
        $reservation->status_changed_at = now();
    }

    private function assertReturnTransition(Model $reservation, ReservationStatus $from): void
    {
        if (! in_array($from, [ReservationStatus::CheckedOut, ReservationStatus::ReturnRequested], true)) {
            throw ValidationException::withMessages([
                'status' => 'Kebutuhan hanya dapat dikembalikan saat sedang dipakai atau menunggu konfirmasi pengembalian.',
            ]);
        }

        if (! $reservation->returnChecklists()->exists()) {
            throw ValidationException::withMessages([
                'checklist' => 'Checklist kondisi aset wajib diisi sebelum pengembalian dikonfirmasi.',
            ]);
        }

        $receipt = $reservation->returnReceipt;
        if (! $receipt?->manager_confirmed_at || ! $receipt?->completed_at
            || (! $receipt->borrower_confirmed_at && blank($receipt->fallback_reason))) {
            throw ValidationException::withMessages([
                'receipt' => 'Serah-terima wajib dikonfirmasi oleh peminjam dan pengelola.',
            ]);
        }
    }

    public function recordStatusHistory(Model $reservation): void
    {
        if (! $reservation->wasChanged('status')) {
            return;
        }

        $type = match (true) {
            $reservation instanceof G005M009ItemReservation => 'item',
            $reservation instanceof G005M010RoomReservation => 'room',
            $reservation instanceof G005M019VehicleReservation => 'vehicle',
            default => null,
        };

        if (! $type) {
            return;
        }

        $this->createStatusHistory(
            $reservation,
            $reservation->getOriginal('status'),
            $reservation->status,
            $reservation->status_changed_by,
            $reservation->status === ReservationStatus::Rejected->value ? $reservation->rejection_reason : null,
        );
    }

    private function createStatusHistory(
        Model $reservation,
        ?string $from,
        string $to,
        ?int $changedBy = null,
        ?string $notes = null,
    ): void {
        $type = match (true) {
            $reservation instanceof G005M009ItemReservation => 'item',
            $reservation instanceof G005M010RoomReservation => 'room',
            $reservation instanceof G005M019VehicleReservation => 'vehicle',
            default => null,
        };

        if (! $type) {
            return;
        }

        LoanReservationStatusHistory::query()->create([
            'reservation_type' => $type,
            'reservation_id' => $reservation->getKey(),
            'g004_m008_activity_id' => $reservation->g004_m008_activity_id,
            'from_status' => $from,
            'to_status' => $to,
            'changed_by' => $changedBy,
            'notes' => $notes,
        ]);
    }

    /** @param array<int, ReservationStatus> $from */
    private function transitionReservations(
        G004M008Activity $activity,
        array $from,
        ReservationStatus $to,
        ?User $user = null,
    ): int {
        $fromValues = collect($from)->map(fn (ReservationStatus $status): string => $status->value);
        $changed = 0;

        foreach (['item_reservation', 'room_reservation', 'vehicle_reservation'] as $relation) {
            foreach ($activity->{$relation}()->whereIn('status', $fromValues)->lockForUpdate()->get() as $reservation) {
                $previous = $reservation->status;
                $reservation->forceFill([
                    'status' => $to->value,
                    'status_changed_by' => $user?->id,
                    'status_changed_at' => now(),
                ])->saveQuietly();
                $this->createStatusHistory($reservation, $previous, $to->value, $user?->id);
                $changed++;
            }
        }

        return $changed;
    }

    private function assertTransition(
        ReservationStatus $from,
        ReservationStatus $expectedFrom,
        string $message,
    ): void {
        if ($from !== $expectedFrom) {
            throw ValidationException::withMessages(['status' => $message]);
        }
    }

    private function createItemReservation(
        G004M008Activity $activity,
        array $need,
        int $index,
        Carbon $start,
        Carbon $end,
        ReservationStatus $status,
        bool $validateAvailability = true,
    ): void {
        $itemId = (int) ($need['item_id'] ?? 0);
        $quantity = (int) ($need['quantity'] ?? 0);
        $item = G002M007Item::query()->lockForUpdate()->find($itemId);

        if (! $item || ! $item->is_borrowable || $quantity < 1) {
            throw ValidationException::withMessages([
                "data.needs.{$index}.item_id" => 'Barang tidak valid atau tidak dapat dipinjam.',
            ]);
        }

        $available = $this->availability->availableItemQuantity($itemId, $start, $end);

        if ($validateAvailability && $quantity > $available) {
            throw ValidationException::withMessages([
                "data.needs.{$index}.quantity" => "Stok {$item->name} yang tersedia pada jadwal ini hanya {$available}.",
            ]);
        }

        G005M009ItemReservation::query()->create([
            'g004_m008_activity_id' => $activity->id,
            'g002_m007_item_id' => $itemId,
            'quantity' => $quantity,
            'start_time' => $start,
            'end_time' => $end,
            'status' => $status->value,
        ]);
    }

    private function createRoomReservation(
        G004M008Activity $activity,
        array $need,
        int $index,
        Carbon $start,
        Carbon $end,
        ReservationStatus $status,
        bool $validateAvailability = true,
    ): void {
        $roomId = (int) ($need['room_id'] ?? 0);
        $room = G003M006Room::query()->lockForUpdate()->find($roomId);

        if (! $room || ! $room->is_borrowable || ($validateAvailability && ! $this->availability->roomIsAvailable($roomId, $start, $end))) {
            throw ValidationException::withMessages([
                "data.needs.{$index}.room_id" => 'Ruangan / tempat tidak tersedia pada jadwal yang dipilih.',
            ]);
        }

        G005M010RoomReservation::query()->create([
            'g004_m008_activity_id' => $activity->id,
            'g003_m006_room_id' => $roomId,
            'start_time' => $start,
            'end_time' => $end,
            'status' => $status->value,
        ]);
    }

    private function validateDistinctNeeds(array $needs): void
    {
        $fields = [
            'item' => 'item_id',
            'room' => 'room_id',
            'vehicle' => 'vehicle_id',
        ];
        $selected = [];

        foreach (array_values($needs) as $index => $need) {
            $type = $need['type'] ?? null;
            $field = $fields[$type] ?? null;
            $id = $field ? ($need[$field] ?? null) : null;

            if (! $field || blank($id)) {
                continue;
            }

            $key = $type.':'.(int) $id;

            if (isset($selected[$key])) {
                throw ValidationException::withMessages([
                    "data.needs.{$index}.{$field}" => 'Pilihan ini sudah ditambahkan pada baris sebelumnya.',
                ]);
            }

            $selected[$key] = true;
        }
    }

    private function createVehicleReservation(
        G004M008Activity $activity,
        array $need,
        int $index,
        Carbon $start,
        Carbon $end,
        ReservationStatus $status,
        bool $validateAvailability = true,
    ): void {
        $vehicleId = (int) ($need['vehicle_id'] ?? 0);
        $vehicle = G008M017Vehicle::query()->lockForUpdate()->find($vehicleId);

        if (! $vehicle || ! $vehicle->is_borrowable || ($validateAvailability && ! $this->availability->vehicleIsAvailable($vehicleId, $start, $end))) {
            throw ValidationException::withMessages([
                "data.needs.{$index}.vehicle_id" => 'Kendaraan tidak tersedia pada jadwal yang dipilih.',
            ]);
        }

        G005M019VehicleReservation::query()->create([
            'g004_m008_activity_id' => $activity->id,
            'g008_m017_vehicle_id' => $vehicleId,
            'g008_m018_driver_id' => null,
            'start_time' => $start,
            'end_time' => $end,
            'status' => $status->value,
        ]);
    }

    private function holdExpiresAt(Carbon $start): Carbon
    {
        return app(LoanSettings::class)->expiresAt($start);
    }

    private function assertApprovalAvailability(Model $reservation): void
    {
        $start = $reservation->start_time;
        $end = $reservation->end_time;
        if (! $start || ! $end || ! $end->greaterThan($start)) {
            throw ValidationException::withMessages(['status' => 'Jadwal reservasi tidak valid untuk persetujuan.']);
        }

        $id = $reservation->getKey();
        if ($reservation instanceof G005M009ItemReservation) {
            if ($this->availability->availableItemQuantity($reservation->g002_m007_item_id, $start, $end, locking: true, exceptReservationId: $id) < $reservation->quantity) {
                throw ValidationException::withMessages(['status' => 'Stok barang sudah tidak mencukupi. Pengajuan tidak disetujui; pilih jadwal lain.']);
            }
        } elseif ($reservation instanceof G005M010RoomReservation) {
            if (! $this->availability->roomIsAvailable($reservation->g003_m006_room_id, $start, $end, locking: true, exceptReservationId: $id)) {
                throw ValidationException::withMessages(['status' => 'Ruangan tidak lagi tersedia pada jadwal tersebut.']);
            }
        } elseif ($reservation instanceof G005M019VehicleReservation) {
            if (! $this->availability->vehicleIsAvailable($reservation->g008_m017_vehicle_id, $start, $end, locking: true, exceptReservationId: $id)) {
                throw ValidationException::withMessages(['status' => 'Kendaraan tidak lagi tersedia pada jadwal tersebut.']);
            }
        }
    }

    private function assertPhysicalHandoverAvailability(string $type, Model $asset, Model $reservation): void
    {
        if (! $asset->is_borrowable) {
            throw ValidationException::withMessages(['status' => 'Aset ini tidak lagi dapat dipinjam.']);
        }

        // The allocator checks physical availability for individually tracked items.
        if ($asset instanceof G002M007Item && ! $asset->isBulk()) {
            return;
        }

        $outstanding = $asset->{$type.'_reservation'}()
            ->whereKeyNot($reservation->getKey())
            ->whereIn('status', [ReservationStatus::CheckedOut->value, ReservationStatus::ReturnRequested->value])
            ->lockForUpdate();

        $unavailable = $asset instanceof G002M007Item
            ? $outstanding->pluck('quantity')->sum() + (int) $reservation->quantity > (int) $asset->quantity
            : $outstanding->first(['id']) !== null;

        if ($unavailable) {
            throw ValidationException::withMessages(['status' => 'Aset masih dipakai atau pengembaliannya belum dikonfirmasi.']);
        }
    }

    private function validateDraftAvailability(G004M008Activity $activity): void
    {
        foreach ($activity->item_reservation as $reservation) {
            if ($this->availability->availableItemQuantity($reservation->g002_m007_item_id, $activity->start_time, $activity->end_time, locking: true) < $reservation->quantity) {
                throw ValidationException::withMessages(['status' => "Stok {$reservation->item?->name} tidak lagi mencukupi untuk jadwal ini."]);
            }
        }

        foreach ($activity->room_reservation as $reservation) {
            if (! $this->availability->roomIsAvailable($reservation->g003_m006_room_id, $activity->start_time, $activity->end_time, locking: true)) {
                throw ValidationException::withMessages(['status' => "{$reservation->room?->name} tidak lagi tersedia untuk jadwal ini."]);
            }
        }

        foreach ($activity->vehicle_reservation as $reservation) {
            if (! $this->availability->vehicleIsAvailable($reservation->g008_m017_vehicle_id, $activity->start_time, $activity->end_time, locking: true)) {
                throw ValidationException::withMessages(['status' => "{$reservation->vehicle?->name} tidak lagi tersedia untuk jadwal ini."]);
            }
        }
    }

    /** @return class-string<Model> */
    private function reservationModelClass(string $type): string
    {
        return match ($type) {
            'item' => G005M009ItemReservation::class,
            'room' => G005M010RoomReservation::class,
            'vehicle' => G005M019VehicleReservation::class,
            default => throw ValidationException::withMessages(['status' => 'Jenis kebutuhan tidak valid.']),
        };
    }

    /** @param class-string<Model> $modelClass */
    private function lockReservationForReturn(string $modelClass, string $id): Model
    {
        $activityId = $modelClass::query()->whereKey($id)->value('g004_m008_activity_id');
        $activity = $activityId ? G004M008Activity::query()->lockForUpdate()->findOrFail($activityId) : null;
        $reservation = $modelClass::query()->lockForUpdate()->findOrFail($id);
        if ($reservation->g004_m008_activity_id !== $activityId) {
            throw ValidationException::withMessages(['status' => 'Data pengajuan berubah. Muat ulang halaman dan coba kembali.']);
        }

        return $reservation->setRelation('activity', $activity);
    }

    private function validatedReturnOdometer(string $type, Model $reservation, array $data): ?int
    {
        $value = $data['return_odometer'] ?? null;
        if ($type !== 'vehicle' || blank($value)) {
            return null;
        }
        $initial = $reservation->outboundReceipt?->checkout_odometer;
        if (! ctype_digit((string) $value) || strlen((string) $value) > 12
            || ($initial !== null && (int) $value < (int) $initial)) {
            throw ValidationException::withMessages([
                'data.return_odometer' => 'Kilometer akhir harus bilangan bulat tidak negatif dan tidak lebih kecil dari kilometer awal.',
            ]);
        }
        return (int) $value;
    }

    private function pendingReturnReceipt(string $type, Model $reservation): LoanHandoverReceipt
    {
        return LoanHandoverReceipt::query()->firstOrCreate([
            'reservation_type' => $type,
            'reservation_id' => $reservation->getKey(),
            'direction' => 'return',
            'completed_at' => null,
        ], [
            'receipt_number' => 'RTN-'.now()->format('Ymd').'-'.Str::upper(Str::random(8)),
            'g004_m008_activity_id' => $reservation->g004_m008_activity_id,
            'initiated_by' => auth()->id(),
        ]);
    }

    private function storeReservationChecklists(string $type, Model $reservation, array $data): void
    {
        if ($type !== 'item') {
            $this->validateChecklistCondition($data);
            LoanReservationChecklist::query()->updateOrCreate([
                'reservation_type' => $type,
                'reservation_id' => $reservation->getKey(),
                'g002_m015_item_instance_id' => null,
            ], [
                'g004_m008_activity_id' => $reservation->g004_m008_activity_id,
                'checked_by' => auth()->id(),
                'is_ok' => (bool) ($data['is_ok'] ?? false),
                'notes' => $data['notes'] ?? null,
                'photo' => $data['photo'] ?? null,
                'checked_at' => now(),
            ]);

            return;
        }

        /** @var G005M009ItemReservation $reservation */
        if ($reservation->item?->isBulk()) {
            if ($reservation->item_reservation_detail()->exists()) {
                throw ValidationException::withMessages(['checklist' => 'Alokasi individual tidak boleh ada pada stok bulk.']);
            }
            $this->validateChecklistCondition($data);
            LoanReservationChecklist::query()->updateOrCreate([
                'reservation_type' => $type,
                'reservation_id' => $reservation->getKey(),
                'g002_m015_item_instance_id' => null,
            ], [
                'g004_m008_activity_id' => $reservation->g004_m008_activity_id,
                'checked_by' => auth()->id(),
                'is_ok' => (bool) ($data['is_ok'] ?? false),
                'notes' => $data['notes'] ?? null,
                'photo' => $data['photo'] ?? null,
                'checked_at' => now(),
            ]);
            return;
        }
        $details = $reservation->item_reservation_detail()->with('item_instance')->get();
        if ($details->isEmpty()) {
            throw ValidationException::withMessages([
                'checklist' => 'Barang satuan belum dialokasikan sehingga checklist pengembalian belum dapat diisi.',
            ]);
        }

        $submitted = collect($data['instances'] ?? []);
        if ($submitted->isEmpty()) {
            $this->validateChecklistCondition($data);
            $submitted = $details->map(fn ($detail): array => [
                'item_instance_id' => $detail->g002_m015_item_instance_id,
                'is_ok' => (bool) ($data['is_ok'] ?? false),
                'notes' => $data['notes'] ?? null,
                'photo' => $data['photo'] ?? null,
            ]);
        }

        $allocatedIds = $details->pluck('g002_m015_item_instance_id')->map(fn ($id): int => (int) $id)->sort()->values();
        $submittedIds = $submitted->pluck('item_instance_id')->map(fn ($id): int => (int) $id)->sort()->values();
        if ($allocatedIds->all() !== $submittedIds->all()) {
            throw ValidationException::withMessages([
                'checklist' => 'Checklist wajib diisi tepat satu kali untuk setiap barang satuan yang dialokasikan.',
            ]);
        }

        foreach ($submitted as $index => $instanceData) {
            $this->validateChecklistCondition($instanceData, "instances.{$index}");
            LoanReservationChecklist::query()->updateOrCreate([
                'reservation_type' => $type,
                'reservation_id' => $reservation->getKey(),
                'g002_m015_item_instance_id' => (int) $instanceData['item_instance_id'],
            ], [
                'g004_m008_activity_id' => $reservation->g004_m008_activity_id,
                'checked_by' => auth()->id(),
                'is_ok' => (bool) ($instanceData['is_ok'] ?? false),
                'notes' => $instanceData['notes'] ?? null,
                'photo' => $instanceData['photo'] ?? null,
                'checked_at' => now(),
            ]);
        }
    }

    private function validateChecklistCondition(array $data, string $prefix = 'checklist'): void
    {
        if (! (bool) ($data['is_ok'] ?? false) && blank($data['notes'] ?? null)) {
            throw ValidationException::withMessages([
                "{$prefix}.notes" => 'Catatan kerusakan atau masalah wajib diisi jika kondisi aset tidak baik.',
            ]);
        }
    }
}
