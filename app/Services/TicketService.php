<?php

namespace App\Services;

use App\Models\G002M007Item;
use App\Models\G002M015ItemInstance;
use App\Models\G003M006Room;
use App\Models\G004M008Activity;
use App\Models\G008M017Vehicle;
use App\Models\G005M009ItemReservation;
use App\Models\G005M010RoomReservation;
use App\Models\G005M019VehicleReservation;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\TicketTeamMember;
use App\Models\TicketCategory;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TicketService
{
    private const ASSETS = [
        'item' => ['model' => G002M007Item::class, 'module' => 'inventory', 'label' => 'Jenis Barang'],
        'item_instance' => ['model' => G002M015ItemInstance::class, 'module' => 'inventory', 'label' => 'Barang Satuan'],
        'room' => ['model' => G003M006Room::class, 'module' => 'rooms', 'label' => 'Ruangan'],
        'vehicle' => ['model' => G008M017Vehicle::class, 'module' => 'vehicles', 'label' => 'Kendaraan'],
    ];

    private const TRANSITIONS = [
        'open' => ['triaged', 'in_progress', 'cancelled'],
        'triaged' => ['in_progress', 'waiting_requester', 'waiting_parts', 'cancelled'],
        'in_progress' => ['waiting_requester', 'waiting_parts', 'resolved', 'cancelled'],
        'waiting_requester' => ['in_progress', 'cancelled'],
        'waiting_parts' => ['in_progress', 'cancelled'],
        'resolved' => ['closed', 'reopened'],
        'closed' => ['reopened'],
        'reopened' => ['triaged', 'in_progress', 'cancelled'],
        'cancelled' => [],
    ];

    public function __construct(private readonly TicketVisibility $visibility) {}

    public function canCreate(?User $user): bool
    {
        return app(ModuleManager::class)->enabled('tickets')
            && (bool) ($user && $user->is_enabled && ($user->isSarpras() || $user->isFacility() || $user->isAssetManager()));
    }

    /** @return array<string, string> */
    public function assetTypeOptions(): array
    {
        $modules = app(ModuleManager::class);
        if (! $modules->enabled('tickets')) {
            return [];
        }

        return collect(self::ASSETS)
            ->filter(fn (array $definition): bool => $modules->enabled($definition['module']))
            ->map(fn (array $definition): string => $definition['label'])
            ->all();
    }

    public function assetTypeAvailable(string $type): bool
    {
        $module = self::ASSETS[$type]['module'] ?? null;
        $modules = app(ModuleManager::class);

        return $module !== null && $modules->enabled('tickets') && $modules->enabled($module);
    }

    /**
     * Server-side, permission-scoped search. Never preload hundreds of inventory records.
     * Room filters are optional refinements and never grant additional visibility.
     */
    public function searchAssets(string $type, string $search = '', ?int $roomId = null, ?User $user = null): array
    {
        $user ??= auth()->user();
        if (! $user?->is_enabled || mb_strlen($search) > 100 || ! $this->assetTypeAvailable($type)) {
            return [];
        }
        if ($roomId && in_array($type, ['item', 'item_instance'], true) && ! $this->assetTypeAvailable('room')) {
            return [];
        }

        $class = self::ASSETS[$type]['model'];
        $query = $class::query();
        if (! $user->isFacility()) {
            $unitId = $user->isSarpras() ? $user->g001_m001_unit_id : null;
            $managementIds = $user->itemManagements()->pluck('g002_m003_item_management.id');
            $query->where(function ($visible) use ($type, $unitId, $managementIds): void {
                if ($type === 'item_instance') {
                    if ($unitId) {
                        $visible->orWhere('g001_m001_unit_id', $unitId)
                            ->orWhereHas('item', fn ($q) => $q->where('g001_m001_unit_id', $unitId));
                    }
                    if ($managementIds->isNotEmpty()) {
                        $visible->orWhereHas('item', fn ($q) => $q->whereIn('g002_m003_item_management_id', $managementIds));
                    }
                } else {
                    if ($unitId) {
                        $visible->orWhere('g001_m001_unit_id', $unitId);
                    }
                    if ($managementIds->isNotEmpty()) {
                        $visible->orWhereIn('g002_m003_item_management_id', $managementIds);
                    }
                }
                if (! $unitId && $managementIds->isEmpty()) {
                    $visible->whereRaw('1=0');
                }
            });
        }

        if ($roomId && in_array($type, ['item', 'item_instance'], true)) {
            $query->where('g003_m006_room_id', $roomId);
        }

        // Not every inventory table has a code column. Rooms are searched
        // and displayed by name only; vehicles use their license plate.
        $identifierColumn = match ($type) {
            'item', 'item_instance' => 'code',
            'vehicle' => 'license_plate',
            default => null,
        };

        $search = trim($search);
        if ($search !== '') {
            $query->where(function ($q) use ($search, $identifierColumn): void {
                $q->where('name', 'like', '%'.$search.'%');
                if ($identifierColumn !== null) {
                    $q->orWhere($identifierColumn, 'like', '%'.$search.'%');
                }
            });
        }

        return $query->orderBy('name')->limit(25)->get()
            ->mapWithKeys(function ($asset) use ($identifierColumn): array {
                $identifier = $identifierColumn !== null ? $asset->{$identifierColumn} : null;

                return [$asset->id => $asset->name.(filled($identifier) ? ' · '.$identifier : '')];
            })->all();
    }

    /** Kept as a limited compatibility entry point for other callers. */
    public function assetOptions(string $type, ?User $user = null): array
    {
        return $this->searchAssets($type, '', null, $user);
    }

    public function assetOptionLabel(string $type, $id, ?User $user = null): ?string
    {
        $user ??= auth()->user();
        if (! $user?->is_enabled || ! $this->assetTypeAvailable($type)) {
            return null;
        }

        try {
            return $this->resolveAsset($type, $id, $user)['name'] ?? null;
        } catch (ValidationException) {
            return null;
        }
    }

    public function searchRooms(string $search = '', ?User $user = null): array
    {
        $user ??= auth()->user();
        if (! $user?->is_enabled || mb_strlen($search) > 100 || ! $this->assetTypeAvailable('room')) {
            return [];
        }

        $query = G003M006Room::query();
        if (! $user->isFacility()) {
            $unit = $user->isSarpras() ? $user->g001_m001_unit_id : null;
            $managers = $user->itemManagements()->pluck('g002_m003_item_management.id');
            $query->where(function ($q) use ($unit, $managers): void {
                if ($unit) {
                    $q->orWhere('g001_m001_unit_id', $unit);
                }
                if ($managers->isNotEmpty()) {
                    $q->orWhereIn('g002_m003_item_management_id', $managers);
                }
                if (! $unit && $managers->isEmpty()) {
                    $q->whereRaw('1=0');
                }
            });
        }
        if (trim($search) !== '') {
            $query->where('name', 'like', '%'.trim($search).'%');
        }
        return $query->orderBy('name')->limit(25)->pluck('name', 'id')->all();
    }

    public function roomOptionLabel($id, ?User $user = null): ?string
    {
        $user ??= auth()->user();
        if (! $user?->is_enabled || ! is_numeric($id) || ! $this->assetTypeAvailable('room')) {
            return null;
        }

        $room = G003M006Room::query()->find((int) $id);
        if (! $room || (! $user->isFacility()
            && ! $user->belongsToUnit($room->g001_m001_unit_id)
            && ! ($room->g002_m003_item_management_id
                && $user->itemManagements()->whereKey($room->g002_m003_item_management_id)->exists()))) {
            return null;
        }
        return $room->name;
    }

    private function resolveAsset(?string $type, $id, ?User $user): ?array
    {
        if (blank($type) && blank($id)) {
            return null;
        }
        if (! isset(self::ASSETS[$type]) || ! is_numeric($id) || (int) $id < 1) {
            throw ValidationException::withMessages(['asset_id' => 'Jenis atau identitas aset tidak valid.']);
        }

        $definition = self::ASSETS[$type];
        if ($user !== null) {
            // Recheck under the module lock when linking inside a transaction.
            $modules = app(ModuleManager::class);
            $modules->assertEnabled('tickets');
            $modules->assertEnabled($definition['module']);
        }
        // Internal damage reporting supplies no user and must preserve the safety record.
        $class = $definition['model'];
        $asset = $class::query()
            ->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())->find((int) $id);
        if (! $asset) {
            throw ValidationException::withMessages(['asset_id' => 'Aset tidak ditemukan.']);
        }

        $parent = $type === 'item_instance'
            ? $asset->item()->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())->first()
            : $asset;
        $managementId = $parent?->g002_m003_item_management_id;
        $unitId = $parent?->g001_m001_unit_id
            ?? ($type === 'item_instance' ? $asset->g001_m001_unit_id : null);

        if ($user && ! $user->isFacility()
            && ! ($user->belongsToUnit($unitId) || ($managementId
                && $user->itemManagements()->whereKey($managementId)->exists()))) {
            throw ValidationException::withMessages(['asset_id' => 'Aset di luar unit atau kewenangan pelapor.']);
        }

        return ['type' => $type, 'id' => (int) $id,
            'name' => $asset->name, 'management' => $managementId, 'unit' => $unitId];
    }

    private function lockUnchangedAsset(?array $snapshot, User $actor): ?array
    {
        if (! $snapshot) {
            return null;
        }
        $current = $this->resolveAsset($snapshot['type'], $snapshot['id'], $actor);
        if ($current['unit'] !== $snapshot['unit'] || $current['management'] !== $snapshot['management']) {
            throw ValidationException::withMessages(['asset_id' => 'Cakupan aset berubah. Muat ulang sebelum mengaitkan inventaris.']);
        }
        return $current;
    }

    public function open(User $actor, array $data): Ticket
    {
        return $this->createTicket($actor, $data, false);
    }

    public function openOnBehalf(User $actor, User $reporter, array $data, string $reason): Ticket
    {
        $audit = app(HierarchyOverrideService::class);
        $reason = $audit->validateReason($reason);
        if (! $reporter->is_enabled || ! $reporter->isSarpras() || ! $reporter->g001_m001_unit_id) {
            throw ValidationException::withMessages(['reporter' => 'Pilih Sarpras aktif dengan unit yang benar.']);
        }
        $audit->authorize($actor, $reporter, $reporter->g001_m001_unit_id);

        return $this->createTicket($actor, $data, false, $reporter, $reason);
    }

    /**
     * Explicit compatibility entry point for historical V1 integrations only.
     * New interactive reporting must use open(), which enforces V3 categories.
     */
    public function openLegacy(User $actor, array $data): Ticket
    {
        return $this->createTicket($actor, $data, true);
    }

    private function createTicket(
        User $actor, array $data, bool $allowLegacy,
        ?User $reporter = null, ?string $overrideReason = null,
    ): Ticket
    {
        app(ModuleManager::class)->assertEnabled('tickets');
        if ($overrideReason === null && ! $this->canCreate($actor)) {
            throw ValidationException::withMessages(['ticket' => 'Akun tidak berwenang membuat tiket.']);
        }
        $category = TicketCategory::query()->where('is_active', true)->find($data['ticket_category_id'] ?? null);
        if (! $category) {
            throw ValidationException::withMessages(['ticket_category_id' => 'Kategori tiket tidak aktif atau tidak valid.']);
        }
        if (! $allowLegacy && ! $category->reporting_enabled) {
            throw ValidationException::withMessages([
                'ticket_category_id' => 'Kategori ini tidak tersedia untuk laporan baru. Pilih kategori laporan perawatan yang aktif.',
            ]);
        }
        $location = trim((string) ($data['location'] ?? ''));
        if (mb_strlen($location) > 255) {
            throw ValidationException::withMessages(['location' => 'Lokasi maksimal 255 karakter.']);
        }
        $urgency = $data['reported_urgency'] ?? 'normal';
        if (! in_array($urgency, ['normal', 'urgent', 'emergency'], true)) {
            throw ValidationException::withMessages(['reported_urgency' => 'Tingkat urgensi tidak valid.']);
        }
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '' && $location !== '') {
            $title = mb_substr($category->name.' - '.$location, 0, 255);
        }
        $description = trim((string) ($data['description'] ?? ''));
        if (mb_strlen($title) < 5 || mb_strlen($title) > 255 || mb_strlen($description) < 10 || mb_strlen($description) > 10000) {
            throw ValidationException::withMessages(['title' => 'Judul 5–255 karakter dan deskripsi 10–10.000 karakter wajib diisi.']);
        }

        $asset = $this->resolveAsset($data['asset_type'] ?? null, $data['asset_id'] ?? null, $actor);
        $unitId = $reporter?->g001_m001_unit_id ?: ($actor->g001_m001_unit_id ?: ($asset['unit'] ?? null));
        if ($reporter && $asset && $asset['unit'] && (int) $asset['unit'] !== (int) $unitId) {
            throw ValidationException::withMessages([
                'asset_id' => 'Inventaris berbeda unit dengan Sarpras yang diwakili.',
            ]);
        }
        if (! $unitId && $actor->isFacility()) {
            $unitId = $data['g001_m001_unit_id'] ?? null;
        }
        if ($unitId && ! DB::table('g001_m001_units')->where('id', $unitId)->exists()) {
            throw ValidationException::withMessages(['g001_m001_unit_id' => 'Unit tidak valid.']);
        }
        $activity = null;
        if (filled($data['g004_m008_activity_id'] ?? null)) {
            $activity = G004M008Activity::query()->find($data['g004_m008_activity_id']);
            if (! $activity || ! ($actor->isFacility() || $actor->belongsToUnit($activity->g001_m001_unit_id) || $actor->managesActivity($activity))) {
                throw ValidationException::withMessages(['g004_m008_activity_id' => 'Pengajuan di luar kewenangan.']);
            }
        }

        if ($reporter && $activity && (int) $activity->g001_m001_unit_id !== (int) $unitId) {
            throw ValidationException::withMessages(['g004_m008_activity_id' => 'Kegiatan berbeda unit dengan pemohon.']);
        }

        $priority = $actor->isFacility() && in_array(($data['priority'] ?? ''), ['low','normal','high','critical'], true)
            ? $data['priority'] : 'normal';

        $files = $this->validateAttachments($data['files'] ?? [], $actor);

        return DB::transaction(function () use ($actor, $category, $asset, $activity, $title, $description, $priority, $unitId, $location, $urgency, $reporter, $overrideReason, $files, $allowLegacy): Ticket {
            app(ModuleManager::class)->assertEnabled('tickets');
            $category = TicketCategory::query()->lockForUpdate()->findOrFail($category->id);
            if (! $category->is_active || (! $allowLegacy && ! $category->reporting_enabled)) {
                throw ValidationException::withMessages(['ticket_category_id' => 'Kategori laporan tidak lagi tersedia.']);
            }
            $asset = $this->lockUnchangedAsset($asset, $actor);
            $routing = $this->routing($category, $asset['management'] ?? null, $unitId);
            $ticket = new Ticket([

                'number' => 'TKT-'.now()->format('Y').'-'.Str::upper(Str::random(12)),
                'ticket_category_id' => $category->id,
                'reporter_id' => $reporter?->id ?? $actor->id,
                'g001_m001_unit_id' => $unitId,
                'g002_m003_item_management_id' => $routing['management'],
                'g004_m008_activity_id' => $activity?->id,
                'title' => $title,
                'description' => $description,
                'location' => $location ?: null,
                'reported_urgency' => $urgency,
                'priority' => $priority,
                'status' => 'open',
            ]);
            $ticket->forceFill(['workflow_mode' => $category->reporting_enabled
                ? app(ModuleManager::class)->newTicketMode() : null, 'handling_scoped' => $routing['scoped']])->save();
            if ($asset) {
                $ticket->assets()->create(['asset_type' => $asset['type'], 'asset_id' => $asset['id']]);
            }
            if ($routing['scoped']) {
                $this->event($ticket, $actor->id, 'handling_routed', null, (string) $routing['management'],
                    $asset && $asset['management'] ? 'Pengelola aset' : 'Pengelola default kategori');
            }
            $this->event($ticket, $actor->id, $overrideReason !== null
                ? 'created_on_behalf' : 'created', null, 'open', $overrideReason);
            if ($overrideReason !== null) {
                app(HierarchyOverrideService::class)->record(
                    $actor, $reporter, 'ticket', $ticket->id,
                    'open_on_behalf', $overrideReason, null, 'open',
                    ['unit_id' => $unitId],
                );
            }
            if ($category->reporting_enabled) {
                app(TicketMaintenanceService::class)->initialize($ticket);
                if ($routing['workflow']) {
                    app(WorkOrderWorkflowService::class)->snapshot($ticket, $routing['workflow']);
                }
            }
            $this->writeAttachments($ticket, $actor, $files);
            DB::afterCommit(fn () => $this->notifyTeam($ticket));

            return $ticket;
        }, 3);
    }

    /** Existing categories remain opt-in; asset ownership always takes precedence. */
    private function routing(TicketCategory $category, ?int $assetManagement, ?int $unitId): array
    {
        $management = $assetManagement ?: $category->default_management_id;
        $workflow = app(ModuleManager::class)->enabled('work_orders')
            ? app(WorkOrderWorkflowService::class)->current($unitId, $management) : null;

        return [
            'management' => $management,
            'workflow' => $workflow,
            'scoped' => (bool) ($management && ($category->default_management_id || $workflow?->g002_m003_item_management_id)),
        ];
    }

    /** Link a previously unknown inventory asset without changing its availability. */
    public function linkAsset(Ticket $ticket, User $actor, string $type, $id): Ticket
    {
        if (! $this->visibility->canManage($actor, $ticket)) {
            throw ValidationException::withMessages(['asset_id' => 'Tidak berwenang mengaitkan inventaris.']);
        }
        $asset = $this->resolveAsset($type, $id, $actor);
        if ($ticket->g001_m001_unit_id && $asset['unit']
            && $ticket->g001_m001_unit_id !== $asset['unit']) {
            throw ValidationException::withMessages(['asset_id' => 'Inventaris berada di unit yang berbeda.']);
        }
        $record = DB::transaction(function () use ($ticket, $actor, $asset): Ticket {
            $locked = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            app(ModuleManager::class)->assertTicketEnabled($locked);
            if (! $this->visibility->canManage($actor, $locked)
                || in_array($locked->status, ['closed', 'cancelled'], true)
                || $locked->assets()->exists()) {
                throw ValidationException::withMessages(['asset_id' => 'Tiket tidak dapat ditautkan ke aset lain.']);
            }
            app(WorkOrderBacklogService::class)->assertCanLinkAsset($locked);
            $asset = $this->lockUnchangedAsset($asset, $actor);
            if ($locked->handling_scoped && $asset['management']
                && (int) $asset['management'] !== (int) $locked->g002_m003_item_management_id) {
                throw ValidationException::withMessages(['asset_id' => 'Aset dikelola kelompok berbeda dari routing tiket. Buat laporan pada pengelola aset tersebut; alur persetujuan tiket ini tidak boleh berpindah diam-diam.']);
            }
            $locked->assets()->create(['asset_type' => $asset['type'], 'asset_id' => $asset['id']]);
            if (! $locked->g002_m003_item_management_id && $asset['management']) {
                $locked->forceFill(['g002_m003_item_management_id' => $asset['management']])->save();
            }
            if ($locked->maintenance && ! $locked->maintenance->asset_hold_at) {
                $locked->maintenance->forceFill(['asset_hold_at' => now()])->save();
            }
            $this->event($locked, $actor->id, 'asset_linked', null, $asset['type'].':'.$asset['id']);
            app(WorkOrderBacklogService::class)->reconcileAfterChange($locked, $actor, 'Identitas aset terkait berubah.');
            return $locked;
        }, 3);
        $this->notifyTeam($record);
        return $record;
    }

    public function transition(Ticket $ticket, User $actor, string $to, ?string $notes = null): Ticket
    {
        return DB::transaction(function () use ($ticket, $actor, $to, $notes): Ticket {
            $record = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            app(ModuleManager::class)->assertTicketEnabled($record);
            if ($record->maintenance()->exists()) {
                throw ValidationException::withMessages(['status' => 'Gunakan langkah perawatan V3 untuk tiket ini.']);
            }
            if (! $this->visibility->canView($actor, $record)
                || ! in_array($to, self::TRANSITIONS[$record->status] ?? [], true)) {
                throw ValidationException::withMessages(['status' => 'Perubahan status tiket tidak diizinkan.']);
            }

            $isManager = $this->visibility->canManage($actor, $record);
            $isReporter = $record->reporter_id === $actor->id;
            $allowed = $isManager
                ? in_array($to, ['triaged','in_progress','waiting_requester','waiting_parts','resolved','closed','cancelled','reopened'], true)
                : $isReporter && in_array($to, ['closed','reopened'], true);
            if (! $allowed) {
                throw ValidationException::withMessages(['status' => 'Hanya pengelola yang dapat memproses atau pelapor yang dapat memverifikasi penyelesaian.']);
            }

            $from = $record->status;
            $record->forceFill([
                'status' => $to,
                'resolved_at' => $to === 'resolved' ? now() : ($to === 'reopened' ? null : $record->resolved_at),
                'closed_at' => $to === 'closed' ? now() : ($to === 'reopened' ? null : $record->closed_at),
            ])->save();
            $this->event($record, $actor->id, 'status', $from, $to, $notes);

            return $record;
        }, 3);
    }

    public function availableTransitions(Ticket $ticket, User $actor): array
    {
        if (! $this->visibility->canView($actor, $ticket)
            || $ticket->maintenance()->exists()) {
            return [];
        }
        $manager = $this->visibility->canManage($actor, $ticket);
        $reporter = $ticket->reporter_id === $actor->id;
        return collect(self::TRANSITIONS[$ticket->status] ?? [])
            ->filter(fn (string $to): bool => $manager
                ? in_array($to, ['triaged','in_progress','waiting_requester','waiting_parts','resolved','closed','cancelled','reopened'], true)
                : $reporter && in_array($to, ['closed','reopened'], true))
            ->mapWithKeys(fn (string $to): array => [$to => match ($to) {
                'triaged' => 'Ditinjau', 'in_progress' => 'Dikerjakan',
                'waiting_requester' => 'Menunggu Pelapor', 'waiting_parts' => 'Menunggu Suku Cadang',
                'resolved' => 'Selesai Dikerjakan', 'closed' => 'Ditutup',
                'reopened' => 'Dibuka Kembali', 'cancelled' => 'Dibatalkan',
                default => $to,
            }])->all();
    }

    public function assign(Ticket $ticket, User $actor, ?int $userId, ?string $priority = null): Ticket
    {
        return DB::transaction(function () use ($ticket, $actor, $userId, $priority): Ticket {
            $record = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            app(ModuleManager::class)->assertTicketEnabled($record);
            if ($record->maintenance()->exists()) {
                throw ValidationException::withMessages(['assigned_to' => 'Persetujuan dan penugasan ditangani workflow perawatan V3.']);
            }
            if (! $this->visibility->canManage($actor, $record) || in_array($record->status, ['closed','cancelled'], true)) {
                throw ValidationException::withMessages(['assigned_to' => 'Penugasan tidak diizinkan.']);
            }
            if ($userId) {
                $assignee = User::query()->find($userId);
                if (! $assignee || ! TicketTeamMember::qualifiesFor($record, $assignee)) {
                    throw ValidationException::withMessages(['assigned_to' => 'Petugas harus aktif dan berada dalam tim atau pengelola terkait.']);
                }
                // Delegation is limited to one's own descendants unless the
                // actor already manages the asset or belongs to facility.
                if (! $actor->isFacility() && ! $actor->isAssetManager()
                    && ! in_array((int) $userId, TicketTeamMember::descendantsOf($actor), true)) {
                    throw ValidationException::withMessages(['assigned_to' => 'Atasan hanya dapat menugaskan bawahan dalam hierarkinya.']);
                }
            }
            $old = $record->assigned_to;
            $record->assigned_to = $userId;
            if ($priority !== null && $actor->isFacility() && in_array($priority, ['low','normal','high','critical'], true)) {
                $record->priority = $priority;
            }
            $record->save();
            $this->event($record, $actor->id, 'assigned', (string) $old, (string) $userId, $priority);
            if ($userId && (int) $old !== (int) $userId) {
                DB::afterCommit(function () use ($record, $assignee): void {
                    Notification::make()->title('Tiket ditugaskan: '.$record->number)
                        ->body('Buka tiket untuk meninjau tugas Anda.')->info()->sendToDatabase($assignee);
                });
            }
            return $record;
        }, 3);
    }

    public function comment(Ticket $ticket, User $actor, string $body, bool $internal = false, array $paths = []): TicketComment
    {
        $text = trim($body);
        if (mb_strlen($text) < 2 || mb_strlen($text) > 10000
            || ! $this->visibility->canView($actor, $ticket)
            || ($internal && ! $this->visibility->canManage($actor, $ticket))) {
            throw ValidationException::withMessages(['body' => 'Komentar tidak valid atau akses ditolak.']);
        }

        $files = $this->validateAttachments($paths, $actor);

        return DB::transaction(function () use ($ticket, $actor, $text, $internal, $files): TicketComment {
            app(ModuleManager::class)->assertTicketEnabled($ticket);
            $comment = $ticket->comments()->create(['user_id' => $actor->id, 'body' => $text, 'is_internal' => $internal]);
            $this->event($ticket, $actor->id, $internal ? 'internal_note' : 'comment', null, null);
            $this->writeAttachments($ticket, $actor, $files, $comment);

            return $comment;
        });
    }

    /** Files are stored on the private local disk, never on /storage public links. */
    public function attach(Ticket $ticket, User $actor, array $paths, ?TicketComment $comment = null): void
    {
        if (! $this->visibility->canView($actor, $ticket)
            || ($comment && ($comment->ticket_id !== $ticket->id
                || ($comment->is_internal && ! $this->visibility->canManage($actor, $ticket))))) {
            throw ValidationException::withMessages(['files' => 'Lampiran tidak diizinkan.']);
        }

        $files = $this->validateAttachments($paths);

        DB::transaction(function () use ($ticket, $actor, $files, $comment): void {
            app(ModuleManager::class)->assertTicketEnabled($ticket);
            $this->writeAttachments($ticket, $actor, $files, $comment);
        });
    }

    /** @return list<array{path: string, mime: string, size: int}> */
    private function validateAttachments(mixed $paths, ?User $uploader = null): array
    {
        if (! is_array($paths) || count($paths) > 3) {
            throw ValidationException::withMessages(['files' => 'Maksimal tiga lampiran.']);
        }

        $security = app(TicketAttachmentSecurity::class);
        $files = [];
        foreach ($paths as $path) {
            if (! is_string($path)
                || ($uploader && ! str_starts_with($path, $security::uploadDirectory($uploader).'/'))) {
                throw ValidationException::withMessages(['files' => 'Lampiran tidak valid.']);
            }
            $files[] = ['path' => $path, ...$security->inspect($path)];
        }

        return $files;
    }

    /** @param list<array{path: string, mime: string, size: int}> $files */
    private function writeAttachments(Ticket $ticket, User $actor, array $files, ?TicketComment $comment = null): void
    {
        foreach ($files as $file) {
            $ticket->attachments()->create([
                'uploaded_by' => $actor->id,
                'ticket_comment_id' => $comment?->id,
                'disk' => 'local',
                'path' => $file['path'],
                'original_name' => basename($file['path']),
                'mime_type' => $file['mime'],
                'size' => $file['size'],
            ]);
        }
        if ($files !== []) {
            $this->event($ticket, $actor->id, 'attachment', null, (string) count($files));
        }
    }

    private function event(Ticket $ticket, ?int $actorId, string $action, ?string $from, ?string $to, ?string $notes = null): void
    {
        $ticket->events()->create(['actor_id' => $actorId, 'action' => $action, 'from_value' => $from, 'to_value' => $to, 'notes' => $notes]);
    }

    /**
     * One ticket per specific damaged asset + return transaction.
     * Called only after the existing return checklist is recorded.
     */
    public function damagedReturn(string $type, Model $reservation): void
    {
        $assetType = match ($type) {
            'item' => $reservation->item?->isBulk() ? 'item' : 'item_instance',
            'room' => 'room', 'vehicle' => 'vehicle', default => null,
        };
        if (! $assetType) { return; }
        $checks = $reservation->returnChecklists()->where('is_ok', false)->get();
        foreach ($checks as $check) {
            $assetId = match ($type) {
                'item' => $assetType === 'item' ? $reservation->g002_m007_item_id : $check->g002_m015_item_instance_id,
                'room' => $reservation->g003_m006_room_id,
                'vehicle' => $reservation->g008_m017_vehicle_id,
            };
            if (! $assetId) { continue; }

            $sourceKey = "return:{$type}:{$reservation->id}:{$assetId}";
            if (Ticket::query()->where('source_key', $sourceKey)->exists()) { continue; }

            $asset = $this->resolveAsset($assetType, $assetId, null);
            $categorySlug = match ($type) { 'item' => 'damage_item', 'room' => 'damage_room', 'vehicle' => 'vehicle_service' };
            $category = TicketCategory::query()->where('slug', $categorySlug)->first();
            if (! $category) { continue; }
            $routing = $this->routing($category, $asset['management'], $reservation->activity?->g001_m001_unit_id);

            $ticket = new Ticket([
                'number' => 'TKT-'.now()->format('Y').'-'.Str::upper(Str::random(12)),
                'ticket_category_id' => $category->id,
                'reporter_id' => $reservation->activity?->user_id,
                'g001_m001_unit_id' => $reservation->activity?->g001_m001_unit_id,
                'g002_m003_item_management_id' => $routing['management'],
                'g004_m008_activity_id' => $reservation->g004_m008_activity_id,
                'source_key' => $sourceKey,
                'title' => 'Kondisi tidak baik: '.$asset['name'],
                'description' => trim($check->notes ?: 'Ditemukan kondisi tidak baik saat pengembalian aset.'),
                'priority' => 'high',
                'status' => 'open',
            ]);
            $ticket->forceFill(['workflow_mode' => app(ModuleManager::class)->newTicketMode(), 'handling_scoped' => $routing['scoped']])->save();
            $ticket->assets()->create(['asset_type' => $assetType, 'asset_id' => $assetId]);
            $this->event($ticket, auth()->id(), 'created_from_return', null, 'open', $sourceKey);
            if ($routing['scoped']) {
                $this->event($ticket, auth()->id(), 'handling_routed', null, (string) $routing['management'], 'Routing laporan pengembalian aset');
            }

            app(TicketMaintenanceService::class)->initialize($ticket);
            if ($routing['workflow']) {
                app(WorkOrderWorkflowService::class)->snapshot($ticket, $routing['workflow']);
            }
            DB::afterCommit(fn () => $this->notifyTeam($ticket));
        }
    }

    private function notifyTeam(Ticket $ticket): void
    {
        if (! app(ModuleManager::class)->ticketEnabled($ticket)) {
            return;
        }
        $ticket->loadMissing('management');
        $users = $ticket->management?->users()->where('is_enabled', true)->get() ?? collect();
        if ($users->isNotEmpty()) {
            Notification::make()->title('Tiket baru: '.$ticket->number)
                ->body($ticket->title)->warning()->sendToDatabase($users);
        }
    }
}
