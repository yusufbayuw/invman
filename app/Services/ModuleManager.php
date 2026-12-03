<?php

namespace App\Services;

use App\Enums\ReservationStatus;
use App\Models\G005M009ItemReservation;
use App\Models\G005M010RoomReservation;
use App\Models\G005M019VehicleReservation;
use App\Models\RecurringAssetSchedule;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class ModuleManager
{
    public function definitions(): array
    {
        return config('modules', []);
    }

    public function canManage(?User $actor): bool
    {
        return (bool) ($actor?->is_enabled && $actor->hasRole(config('filament-shield.super_admin.name', 'admin')));
    }

    private function key(string $module): string
    {
        if (! array_key_exists($module, $this->definitions())) {
            throw new \InvalidArgumentException('Unknown module: '.$module);
        }

        return $module === 'chat' ? 'chat_enabled' : 'module_'.$module.'_enabled';
    }

    // No process-wide cache: changes must apply to subsequent Livewire and worker requests.
    public function requested(string $module, bool $locked = false): bool
    {
        $key = $this->key($module);

        // Existing migrations can run before the settings table is created.
        if (! Schema::hasTable('application_settings')) {
            return true;
        }
        $query = DB::table('application_settings')->where('key', $key);
        if ($locked) {
            $query->sharedLock();
        }
        return $query->value('value') !== '0';
    }

    public function enabled(string $module, bool $locked = false): bool
    {
        if (! $this->requested($module, $locked)) {
            return false;
        }

        $definition = $this->definitions()[$module];
        $requires = $definition['requires'] ?? [];
        if (isset($definition['parent'])) {
            $requires[] = $definition['parent'];
        }

        foreach ($requires as $dependency) {
            if (! $this->enabled($dependency, $locked)) {
                return false;
            }
        }

        return true;
    }

    public function loanTypeOptions(): array
    {
        return array_filter([
            'item' => 'Barang / Peralatan',
            'room' => 'Ruangan / Tempat',
            'vehicle' => 'Kendaraan',
        ], fn (string $type): bool => $this->loanTypeEnabled($type), ARRAY_FILTER_USE_KEY);
    }

    public function publicLoanTypeVisible(string $type): bool
    {
        return $this->enabled('public_schedule') && $this->loanTypeEnabled($type);
    }

    /** Shared boundary for existing activity-level operations and reads. */
    public function activityEnabled(\App\Models\G004M008Activity $activity, bool $locked = false): bool
    {
        $any = false;
        foreach (['item', 'room', 'vehicle'] as $type) {
            $enabled = $this->enabled('loans_'.$type, $locked);
            $any = $any || $enabled;
            if (! $enabled && $activity->{$type.'_reservation'}()->exists()) {
                return false;
            }
        }

        return $any;
    }

    public function assertActivityEnabled(\App\Models\G004M008Activity $activity): void
    {
        if (! $this->activityEnabled($activity, $this->lockNewOperations())) {
            throw ValidationException::withMessages(['module' => 'Pengajuan memuat modul yang dinonaktifkan.']);
        }
    }

    public function ticketEnabled(Ticket $ticket, bool $locked = false): bool
    {
        return $this->enabled('tickets', $locked)
            && ($this->enabled('work_orders', $locked) || ! $ticket->usesAdvancedWorkflow() || ! $ticket->maintenance()->exists());
    }

    public function assertTicketEnabled(Ticket $ticket): void
    {
        if (! $this->ticketEnabled($ticket, $this->lockNewOperations())) {
            throw ValidationException::withMessages(['module' => 'Modul tiket atau Work Order dinonaktifkan.']);
        }
    }

    public function activityEntryEnabled(string $activityId): bool
    {
        if (! $this->anyLoanTypeEnabled()) {
            return false;
        }
        $activity = \App\Models\G004M008Activity::query()->find($activityId);
        if (! $activity || $activity->status !== ReservationStatus::Draft->value) {
            return false;
        }
        foreach (['item', 'room', 'vehicle'] as $type) {
            if (! $this->loanTypeEnabled($type) && $activity->{$type.'_reservation'}()->exists()) {
                return false;
            }
        }
        return true;
    }

    public function anyLoanTypeEnabled(): bool
    {
        return $this->loanTypeEnabled('item') || $this->loanTypeEnabled('room') || $this->loanTypeEnabled('vehicle');
    }

    public function loanTypeEnabled(string $type): bool
    {
        return $this->enabled(match ($type) {
            'item' => 'loans_item',
            'room' => 'loans_room',
            'vehicle' => 'loans_vehicle',
            default => throw new \InvalidArgumentException('Unknown asset type: '.$type),
        });
    }

    public function newTicketMode(): string
    {
        return $this->enabled('work_orders', $this->lockNewOperations()) ? 'advanced' : 'simple';
    }

    public function assertAdvanced(Ticket $ticket): void
    {
        $this->assertEnabled('work_orders');
        if (! $ticket->usesAdvancedWorkflow()) {
            throw ValidationException::withMessages(['module' => 'Tiket ini menggunakan penanganan sederhana.']);
        }
    }

    /** Serialize new operations with administrator changes, not with other readers. */
    public function lockNewOperations(): bool
    {
        if (DB::transactionLevel() === 0 || ! Schema::hasTable('application_settings')) {
            return false;
        }
        return DB::table('application_settings')->where('key', 'module_settings_lock')->sharedLock()->first() !== null;
    }

    public function assertEnabled(string $module): void
    {
        if (! $this->enabled($module, $this->lockNewOperations())) {
            throw ValidationException::withMessages(['module' => $this->definitions()[$module]['label'].' sedang dinonaktifkan.']);
        }
    }

    public function assertAnyLoanTypeEnabled(): void
    {
        $locked = $this->lockNewOperations();
        foreach (['loans_item', 'loans_room', 'loans_vehicle'] as $module) {
            if ($this->enabled($module, $locked)) {
                return;
            }
        }
        throw ValidationException::withMessages(['module' => 'Tidak ada jenis peminjaman yang aktif.']);
    }

    public function assertLoanType(string $type): void
    {
        $this->assertEnabled('loans_'.$type);
    }

    public function configuration(bool $locked = false): array
    {
        $keys = [];
        foreach (array_keys($this->definitions()) as $module) {
            $keys[$module] = $this->key($module);
        }

        $settings = array_fill_keys(array_keys($keys), true);
        if (! Schema::hasTable('application_settings')) {
            return $settings;
        }

        // Read the whole draft baseline in one query, including the legacy Chat key.
        $query = DB::table('application_settings')->whereIn('key', array_values($keys));
        if ($locked) {
            $query->sharedLock();
        }

        $values = $query->pluck('value', 'key');
        foreach ($keys as $module => $key) {
            $settings[$module] = $values->get($key) !== '0';
        }

        return $settings;
    }

    public function save(User $actor, array $settings, ?array $baseline = null): void
    {
        abort_unless($this->canManage($actor), 403);
        foreach ($settings as $module => $enabled) {
            $this->key($module);
            if (! is_bool($enabled)) {
                throw ValidationException::withMessages(['module' => 'Status modul harus berupa boolean.']);
            }
        }

        DB::transaction(function () use ($actor, $settings, $baseline): void {
            // Serialize administrator changes without changing the existing Chat storage key.
            DB::table('application_settings')->insertOrIgnore(['key' => 'module_settings_lock', 'value' => '1']);
            DB::table('application_settings')->where('key', 'module_settings_lock')->lockForUpdate()->first();
            abort_unless($this->canManage(User::query()->find($actor->id)), 403);

            // Check before any writes or audit entries, while all administrators share this lock.
            if ($baseline !== null && $this->configuration(locked: true) !== $baseline) {
                throw ValidationException::withMessages([
                    'module' => 'Pengaturan modul berubah sejak halaman dibuka. Muat ulang halaman, lalu terapkan kembali perubahan Anda.',
                ]);
            }

            foreach ($settings as $module => $enabled) {
                $previous = $this->requested($module, true);
                if ($previous === $enabled) {
                    continue;
                }

                DB::table('application_settings')->updateOrInsert(['key' => $this->key($module)], ['value' => $enabled ? '1' : '0']);
                DB::table('module_setting_audits')->insert([
                    'actor_id' => $actor->id,
                    'module' => $module,
                    'previous_enabled' => $previous,
                    'enabled' => $enabled,
                    'created_at' => now(),
                ]);
            }
        }, 3);
    }

    public function pending(string $module): int
    {
        $loans = fn (string $model): int => $model::query()->whereIn('status', ReservationStatus::blockingValues())->count();

        return match ($module) {
            'inventory', 'loans_item' => $loans(G005M009ItemReservation::class),
            'rooms', 'loans_room' => $loans(G005M010RoomReservation::class),
            'vehicles', 'loans_vehicle' => $loans(G005M019VehicleReservation::class),
            'loans' => $loans(G005M009ItemReservation::class) + $loans(G005M010RoomReservation::class) + $loans(G005M019VehicleReservation::class),
            'tickets' => Ticket::query()->where(fn ($query) => $query->whereNotIn('status', ['closed', 'cancelled'])
                ->orWhereHas('maintenance', fn ($hold) => $hold->whereNotNull('asset_hold_at')->whereNull('asset_released_at')))->count(),
            'work_orders' => Ticket::query()->whereNotIn('status', ['closed', 'cancelled'])
                ->where(fn ($query) => $query->whereNull('workflow_mode')->orWhere('workflow_mode', 'advanced'))->count(),
            'recurring' => RecurringAssetSchedule::query()->where('is_active', true)
                ->where(fn ($query) => $query->whereNull('valid_until')->orWhereDate('valid_until', '>=', today()))->count(),
            default => 0,
        };
    }

    public function state(string $module): string
    {
        return $this->enabled($module) ? 'active' : 'inactive';
    }
}
