<?php

namespace App\Filament\Resources\TicketResource\Pages;

use App\Filament\Resources\TicketResource;
use App\Filament\Support\TicketWorkForms;
use App\Models\Ticket;
use App\Models\TicketTeamMember;
use App\Models\User;
use App\Models\WorkOrderApproval;
use App\Services\HierarchyOverrideService;
use App\Services\TicketMaintenanceService;
use App\Services\TicketService;
use App\Services\TicketVisibility;
use App\Services\WorkOrderConsultationService;
use App\Services\WorkOrderEstimateService;
use App\Services\WorkOrderHandlingService;
use App\Services\WorkOrderIntakeService;
use App\Services\WorkOrderMaterialsService;
use App\Services\WorkOrderRevisionService;
use App\Services\WorkOrderWorkflowService;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Model;

class ViewTicket extends ViewRecord
{
    protected static string $resource = TicketResource::class;

    public function getRecord(): Model
    {
        $record = parent::getRecord();

        abort_unless(app(TicketVisibility::class)->canView(auth()->user(), $record), 404);

        return $record;
    }

    public function getTitle(): string
    {
        return $this->getRecord()->title;
    }

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): ?string
    {
        return 'Ringkasan';
    }

    public function getRelationManagers(): array
    {
        $ticket = $this->getRecord();
        $managers = parent::getRelationManagers();
        $visible = [];
        $audit = [];
        foreach ($managers as $key => $manager) {
            $show = match ($manager) {
                \App\Filament\Resources\RelationManagers\TicketVisibleAttachmentsRelationManager::class,
                \App\Filament\Resources\RelationManagers\TicketVisibleCommentsRelationManager::class,
                \App\Filament\Resources\RelationManagers\TicketAssetsRelationManager::class => false,
                \App\Filament\Resources\RelationManagers\TicketWorkOrderMaterialsRelationManager::class => $ticket->workOrderMaterials()->exists()
                    || app(WorkOrderMaterialsService::class)->mayManage($ticket, auth()->user())
                    || app(WorkOrderMaterialsService::class)->mayManage($ticket, auth()->user(), true),
                \App\Filament\Resources\RelationManagers\TicketWorkOrderMaterialOrdersRelationManager::class => $ticket->materialPurchaseOrders()->exists(),
                \App\Filament\Resources\RelationManagers\TicketExecutionResultsRelationManager::class => $ticket->executionResults()->exists(),
                \App\Filament\Resources\RelationManagers\TicketExecutionProgressRelationManager::class => $ticket->executionProgress()->exists(),
                \App\Filament\Resources\RelationManagers\TicketOperationalOverridesRelationManager::class => $ticket->operationalOverrides()->exists(),
                \App\Filament\Resources\RelationManagers\TicketWorkOrderEstimatesRelationManager::class => $ticket->workOrderEstimates()->exists(),
                \App\Filament\Resources\RelationManagers\TicketWorkOrderRevisionsRelationManager::class => $ticket->workOrderRevisions()->exists(),
                \App\Filament\Resources\RelationManagers\TicketWorkOrderApprovalHistoryRelationManager::class => $ticket->workOrderApprovalHistory()->where('status', '!=', 'pending')->exists()
                    || $ticket->workOrderEstimates()->exists(),
                \App\Filament\Resources\RelationManagers\TicketMaintenanceRelationManager::class => TicketResource::hasMaintenanceActivity($ticket),
                default => true,
            };
            if (! $show) {
                continue;
            }
            if (in_array($manager, [
                \App\Filament\Resources\RelationManagers\TicketOperationalOverridesRelationManager::class,
                \App\Filament\Resources\RelationManagers\TicketWorkOrderEstimatesRelationManager::class,
                \App\Filament\Resources\RelationManagers\TicketWorkOrderRevisionsRelationManager::class,
                \App\Filament\Resources\RelationManagers\TicketWorkOrderApprovalHistoryRelationManager::class,
                \App\Filament\Resources\RelationManagers\TicketMaintenanceRelationManager::class,
                \App\Filament\Resources\RelationManagers\TicketEventsRelationManager::class,
            ], true)) {
                $audit[] = $manager;
            } else {
                $visible[$key] = $manager;
            }
        }

        if ($audit !== []) {
            $visible['audit'] = \Filament\Resources\RelationManagers\RelationGroup::make('Audit teknis', $audit);
        }

        return $visible;
    }

    #[\Livewire\Attributes\On('ticket-material-changed')]
    public function refreshMaterialTabs(): void
    {
        $this->getRecord()->refresh();
    }

    public function renderingHasRelationManagers(): void
    {
        if ($this->activeRelationManager !== null && ! array_key_exists($this->activeRelationManager, $this->getRelationManagers())) {
            $this->activeRelationManager = null;
        }
    }

    public function getSubheading(): ?string
    {
        $ticket = $this->getRecord();
        if (! $ticket->maintenance) {
            return null;
        }
        if (in_array($ticket->status, ['closed', 'cancelled'], true)) {
            return 'Penanganan telah ditutup. Lihat riwayat dan rincian laporan di bawah.';
        }

        // Reuse the real page actions and their existing visibility checks;
        // this is guidance, not a second workflow or authorization rule.
        $actions = collect($this->getCachedHeaderActions())
            ->flatMap(fn ($action) => $action instanceof Actions\ActionGroup ? $action->getFlatActions() : [$action])
            ->keyBy(fn (Actions\Action $action) => $action->getName());
        $priorities = [
            'reviseWorkOrderDisposition', 'reviseWorkOrder', 'reworkRejectedWorkOrder',
            'receiveWorkOrder', 'assessWorkOrder', 'handlingPlan', 'recordWorkOrderEstimate',
            'workOrderApproval', 'acknowledgeNoRepair', 'closeWithoutRepair',
            'approveMaintenance', 'acceptMaintenance', 'vendorDispatch', 'vendorResult', 'vendorInspection',
            'verifyExecution', 'verifyMaintenance', 'closeMaintenance',
        ];
        foreach ($priorities as $name) {
            $action = $actions->get($name);
            if (! $action || ! $action->isVisible() || $action->isDisabled()) {
                continue;
            }
            if (($name === 'assessWorkOrder' && $ticket->workOrderAssessments()->exists())
                || ($name === 'handlingPlan' && $ticket->handlingPlan)) {
                continue; // Don't prioritize repeated optional input.
            }

            return 'Tindakan tersedia: '.$action->getLabel().'. Baca rincian tiket sebelum melanjutkan.';
        }

        if ($ticket->budgetBacklogEnabled() && ($backlog = $actions->get('recordRkaBacklog'))
            && $backlog->isVisible() && ! $backlog->isDisabled()) {
            return 'Tindakan tersedia: Periksa RKA & Catat Tindak Lanjut. Periksa dokumen anggaran sebelum mencatat.';
        }

        if ($ticket->usesAdvancedWorkflow() && in_array($ticket->status, ['in_progress', 'waiting_parts'], true)
            && \App\Filament\Resources\RelationManagers\TicketWorkOrderMaterialsRelationManager::canViewForRecord($ticket, static::class)
            && (app(WorkOrderMaterialsService::class)->mayManage($ticket, auth()->user())
                || app(WorkOrderMaterialsService::class)->mayManage($ticket, auth()->user(), true))) {
            return 'Periksa tab Kebutuhan Material dan pembelian yang tersedia. Tindak lanjuti sesuai kewenangan Anda.';
        }

        foreach (['resumeWork', 'finishMaintenance'] as $name) {
            $action = $actions->get($name);
            if ($action && $action->isVisible() && ! $action->isDisabled()) {
                return 'Tindakan tersedia: '.$action->getLabel().'. Baca rincian tiket sebelum melanjutkan.';
            }
        }

        if ($ticket->status === 'open') {
            if ($ticket->workOrderIntake !== null) {
                return 'Laporan telah diterima dan sedang ditinjau. Tunggu penetapan tindakan berikutnya.';
            }

            return 'Laporan telah dikirim. Menunggu penanganan oleh pengelola.';
        }

        return 'Pantau tahap dan riwayat penanganan. Tindakan berikutnya muncul sesuai kewenangan Anda.';
    }

    protected function afterActionCalled(): void
    {
        parent::afterActionCalled();

        // Services update a separately locked model. Refresh this page's model
        // so the same Livewire response renders the new status and next action.
        if ($this->record instanceof Model) {
            $this->record->refresh();
            if (app(TicketVisibility::class)->canView(auth()->user(), $this->record)) {
                $this->cachedHeaderActions = [];
                $this->cacheHeaderActions();
            }
        }
    }
    protected function getHeaderActions(): array
    {
        $actions = [
            Actions\Action::make('comment')
                ->label('Tambah Komentar')->icon('heroicon-o-chat-bubble-left-right')
                ->form([
                    Forms\Components\Textarea::make('body')->label('Komentar')->required()->minLength(2)->maxLength(10000),
                    TicketWorkForms::attachments('Foto/PDF (opsional)'),
                    Forms\Components\Toggle::make('internal')->label('Catatan khusus pengelola')
                        ->visible(fn (): bool => app(TicketVisibility::class)->canManage(auth()->user(), $this->getRecord())),
                ])
                ->action(function (array $data): void {
                    app(TicketService::class)->comment(
                        $this->getRecord(), auth()->user(), $data['body'], (bool) ($data['internal'] ?? false),
                        $data['files'] ?? [],
                    );
                    Notification::make()->title('Komentar ditambahkan')->success()->send();
                }),
            Actions\Action::make('linkAsset')
                ->label('Hubungkan Inventaris')->icon('heroicon-o-link')
                ->visible(fn (): bool => app(TicketVisibility::class)->canManage(auth()->user(), $this->getRecord())
                    && app(TicketService::class)->assetTypeOptions() !== []
                    && ! in_array($this->getRecord()->status, ['closed', 'cancelled'], true)
                    && ! $this->getRecord()->assets()->exists())
                ->form(TicketResource::assetSearchFields())
                ->action(function (array $data): void {
                    app(TicketService::class)->linkAsset(
                        $this->getRecord(), auth()->user(), $data['asset_type'], $data['asset_id'],
                    );
                    Notification::make()->title('Inventaris berhasil dihubungkan')->success()->send();
                }),
            Actions\Action::make('receiveWorkOrder')
                ->label('Terima Laporan Kerusakan')->icon('heroicon-o-inbox-arrow-down')
                ->visible(fn (): bool => app(WorkOrderIntakeService::class)->canReceive($this->getRecord(), auth()->user()))
                ->requiresConfirmation()
                ->modalDescription('Nama Anda akan tercatat sebagai penerima dan penanggung jawab penilaian awal.')
                ->action(function (): void {
                    app(WorkOrderIntakeService::class)->receive($this->getRecord(), auth()->user());
                    Notification::make()->title('Penerimaan laporan tercatat')->success()->send();
                }),
            Actions\Action::make('assessWorkOrder')
                ->label('Catat Penilaian Awal')->icon('heroicon-o-clipboard-document-check')
                ->visible(fn (): bool => app(WorkOrderIntakeService::class)->canAssess($this->getRecord(), auth()->user()))
                ->fillForm(function (): array {
                    $ticket = $this->getRecord();
                    $latest = $ticket->workOrderAssessments()->orderByDesc('version')->first();

                    return ['expected_version' => $latest?->version ?? 0]
                        + ($latest?->only(['priority', 'diagnosis', 'observations', 'estimated_work', 'estimated_cost'])
                            ?? ['priority' => $ticket->priority]);
                })
                ->form([
                    Forms\Components\Hidden::make('expected_version')->required(),
                    Forms\Components\Select::make('priority')->label('Prioritas triase')
                        ->options(WorkOrderIntakeService::PRIORITIES)->required(),
                    Forms\Components\Textarea::make('diagnosis')->label('Diagnosis awal')->required()->minLength(10)->maxLength(10000),
                    Forms\Components\Textarea::make('observations')->label('Temuan pemeriksaan')->maxLength(10000),
                    Forms\Components\Textarea::make('estimated_work')->label('Perkiraan pekerjaan')->maxLength(2000),
                    Forms\Components\TextInput::make('estimated_cost')->label('Perkiraan biaya (Rp)')
                        ->regex('/^(0|[1-9][0-9]{0,11})$/D')->helperText('Rupiah bulat. Kosongkan jika belum diketahui.'),
                ])
                ->action(function (array $data): void {
                    app(WorkOrderIntakeService::class)->assess($this->getRecord(), auth()->user(), (int) $data['expected_version'], $data);
                    Notification::make()->title('Penilaian awal tercatat')->success()->send();
                }),
            Actions\Action::make('requestWorkOrderConsultation')
                ->label('Minta Pendapat Teknis')->icon('heroicon-o-chat-bubble-left-right')
                ->visible(fn (): bool => app(WorkOrderConsultationService::class)->canRequest($this->getRecord(), auth()->user()))
                ->form([
                    Forms\Components\Select::make('participant_id')->label('Pengelola aset dalam unit')->required()->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => app(WorkOrderConsultationService::class)
                            ->eligibleParticipants($this->getRecord(), auth()->user())->where('name', 'like', '%'.$search.'%')
                            ->orderBy('name')->limit(25)->pluck('name', 'id')->all())
                        ->getOptionLabelUsing(fn ($value): ?string => app(WorkOrderConsultationService::class)
                            ->eligibleParticipants($this->getRecord(), auth()->user())->whereKey($value)->value('name')),
                    Forms\Components\Textarea::make('question')->label('Pertanyaan teknis')->required()->minLength(10)->maxLength(2000)
                        ->helperText('Peserta menerima pertanyaan. Sertakan hanya konteks yang diperlukan untuk menjawab.'),
                    Forms\Components\DateTimePicker::make('due_at')->label('Tenggat jawaban')->required()
                        ->format('Y-m-d H:i:s')->seconds(false)->minDate(fn () => now()),
                ])
                ->action(function (array $data): void {
                    app(WorkOrderConsultationService::class)->request(
                        $this->getRecord(), auth()->user(), (int) $data['participant_id'], $data['question'], $data['due_at'],
                    );
                    Notification::make()->title('Permintaan pendapat terkirim')->success()->send();
                }),
            Actions\Action::make('withdrawWorkOrderConsultation')
                ->label('Tarik Permintaan Pendapat')->icon('heroicon-o-x-circle')->color('warning')
                ->visible(fn (): bool => app(WorkOrderConsultationService::class)->canManage($this->getRecord(), auth()->user())
                    && $this->getRecord()->workOrderConsultations()->where('status', 'pending')->exists())
                ->form([
                    Forms\Components\Select::make('consultation_id')->label('Permintaan yang menunggu')->searchable()->required()
                        ->options(fn (): array => $this->getRecord()->workOrderConsultations()->where('status', 'pending')->with('participant')
                            ->get()->mapWithKeys(fn ($row): array => [$row->id => $row->participant->name.' · '.$row->question])->all()),
                    Forms\Components\Textarea::make('reason')->label('Alasan penarikan')->required()->minLength(10)->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    app(WorkOrderConsultationService::class)->withdraw(
                        $this->getRecord(), auth()->user(), (int) $data['consultation_id'], $data['reason'],
                    );
                    Notification::make()->title('Permintaan telah ditarik')->success()->send();
                }),
            Actions\Action::make('handlingPlan')
                ->label('Keputusan Penanganan')->icon('heroicon-o-clipboard-document-list')
                ->visible(fn (): bool => app(WorkOrderHandlingService::class)
                    ->canRecordPlan($this->getRecord(), auth()->user()))
                ->fillForm(fn (): array => [
                    'plan_version' => $this->getRecord()->handlingPlan?->version ?? 0,
                    'decision' => $this->getRecord()->handlingPlan?->decision ?? 'repair',
                    'execution_mode' => $this->getRecord()->handlingPlan?->execution_mode ?? 'internal',
                    'vendor_name' => $this->getRecord()->handlingPlan?->vendor_name,
                    'vendor_scope' => $this->getRecord()->handlingPlan?->vendor_scope,
                    'reason' => $this->getRecord()->handlingPlan?->reason,
                ])
                ->form([
                    Forms\Components\Hidden::make('plan_version')->required(),
                    ...TicketWorkForms::handlingPlan(),
                ])
                ->action(function (array $data): void {
                    app(WorkOrderHandlingService::class)->recordPlan(
                        $this->getRecord(), auth()->user(), $data['decision'],
                        $data['execution_mode'] ?? null, $data['vendor_name'] ?? null,
                        $data['vendor_scope'] ?? null, $data['reason'], (int) $data['plan_version'],
                    );
                    Notification::make()->title('Keputusan penanganan tersimpan')->success()->send();
                }),
            Actions\Action::make('recordRkaBacklog')
                ->label('Periksa RKA & Catat Tindak Lanjut')->icon('heroicon-o-document-currency-dollar')->color('warning')
                ->visible(fn () => app(\App\Services\WorkOrderBacklogService::class)->mayRecord($this->getRecord(), auth()->user()))
                ->fillForm(fn () => app(\App\Services\WorkOrderBacklogService::class)->formData($this->getRecord()))
                ->form(\App\Filament\Support\WorkOrderBacklogForms::review())
                ->modalDescription('Catat hasil pemeriksaan berdasarkan dokumen RKA yang sebenarnya. Usulan bukan persetujuan anggaran atau pengadaan. Penanggung jawab tercatat atas nama Anda.')
                ->action(function (array $data): void {
                    app(\App\Services\WorkOrderBacklogService::class)->record($this->getRecord(), auth()->user(),
                        $data['source_key'], (int) $data['expected_version'], $data);
                    Notification::make()->title('Pemeriksaan anggaran dan usulan tindak lanjut tercatat')->success()->send();
                }),
            Actions\Action::make('acknowledgeNoRepair')
                ->label('Ketahui Keputusan Tidak Diperbaiki')->icon('heroicon-o-information-circle')
                ->color('warning')
                ->visible(fn (): bool => $this->getRecord()->usesAdvancedWorkflow() && $this->getRecord()->status === 'open'
                    && in_array($this->getRecord()->handlingPlan?->decision, WorkOrderHandlingService::NON_REPAIR, true)
                    && ! $this->getRecord()->handlingPlan?->acknowledged_at
                    && $this->getRecord()->reporter_id === auth()->id())
                ->requiresConfirmation()
                ->modalDescription('Ini adalah konfirmasi mengetahui keputusan. Bukan bukti pekerjaan perbaikan telah selesai.')
                ->fillForm(fn (): array => [
                    'plan_version' => $this->getRecord()->handlingPlan?->version,
                    'plan_decision' => TicketWorkForms::DECISIONS[$this->getRecord()->handlingPlan?->decision] ?? null,
                    'plan_reason' => $this->getRecord()->handlingPlan?->reason,
                ])
                ->form([
                    Forms\Components\Hidden::make('plan_version')->required(),
                    Forms\Components\TextInput::make('plan_decision')->label('Keputusan')->disabled()->dehydrated(false),
                    Forms\Components\Textarea::make('plan_reason')->label('Dasar keputusan')->disabled()->dehydrated(false),
                ])
                ->action(fn (array $data) => app(WorkOrderHandlingService::class)
                    ->acknowledgeNoRepair($this->getRecord(), auth()->user(), (int) $data['plan_version'])),
            Actions\Action::make('closeWithoutRepair')
                ->label('Sahkan Penutupan Tanpa Perbaikan')->icon('heroicon-o-shield-check')->color('warning')
                ->visible(fn (): bool => $this->getRecord()->usesAdvancedWorkflow() && $this->getRecord()->status === 'open'
                    && in_array($this->getRecord()->handlingPlan?->decision, WorkOrderHandlingService::NON_REPAIR, true)
                    && $this->getRecord()->handlingPlan?->acknowledged_at !== null
                    && app(WorkOrderWorkflowService::class)->canPerform($this->getRecord(), auth()->user(), 'close')
                    && ! $this->getRecord()->workOrderApprovals()->whereIn('status', ['pending', 'rejected'])->exists())
                ->form([
                    Forms\Components\Textarea::make('notes')->label('Dasar penutupan dan tindak lanjut')
                        ->required()->minLength(10)->maxLength(2000),
                ])
                ->requiresConfirmation()
                ->action(function (array $data, Actions\Action $action): void {
                    $ticket = $this->getRecord();
                    app(WorkOrderHandlingService::class)->closeNoRepair($ticket, auth()->user(), $data['notes']);
                    $this->redirectIfOutsideScope($ticket, $action);
                }),
            Actions\Action::make('vendorDispatch')
                ->label('Serahkan Servis ke Vendor')->icon('heroicon-o-truck')->color('info')
                ->visible(fn (): bool => $this->getRecord()->usesAdvancedWorkflow() && $this->getRecord()->maintenance?->approved_at !== null
                    && in_array($this->getRecord()->handlingPlan?->execution_mode, ['external', 'hybrid'], true)
                    && ! $this->getRecord()->handlingPlan?->vendor_dispatched_at
                    && in_array($this->getRecord()->status, ['triaged', 'in_progress', 'waiting_parts'], true)
                    && app(WorkOrderWorkflowService::class)->canPerform($this->getRecord(), auth()->user(), 'assign'))
                ->form([
                    Forms\Components\TextInput::make('reference')->label('Referensi penyerahan/servis')
                        ->required()->minLength(5)->maxLength(200)
                        ->helperText('Bukti fisik dapat diunggah dalam Percakapan tiket.'),
                ])
                ->action(fn (array $data) => app(WorkOrderHandlingService::class)
                    ->dispatchVendor($this->getRecord(), auth()->user(), $data['reference'])),
            Actions\Action::make('vendorResult')
                ->label('Catat Hasil Servis Vendor')->icon('heroicon-o-document-text')->color('info')
                ->visible(fn (): bool => $this->getRecord()->usesAdvancedWorkflow() && $this->getRecord()->handlingPlan?->vendor_dispatched_at !== null
                    && ! $this->getRecord()->handlingPlan?->vendor_accepted
                    && in_array($this->getRecord()->status, ['triaged', 'in_progress', 'waiting_parts'], true)
                    && app(WorkOrderWorkflowService::class)->canPerform($this->getRecord(), auth()->user(), 'assign'))
                ->form([
                    Forms\Components\Textarea::make('result')->label('Rincian hasil servis')->required()->minLength(10),
                    Forms\Components\Textarea::make('evidence')->label('Referensi bukti/berita acara')
                        ->required()->minLength(5)
                        ->helperText('Lampiran fisik dapat diunggah melalui Percakapan tiket.'),
                ])
                ->action(fn (array $data) => app(WorkOrderHandlingService::class)
                    ->vendorResult($this->getRecord(), auth()->user(), $data['result'], $data['evidence'])),
            Actions\Action::make('vendorInspection')
                ->label('Periksa Hasil Servis Vendor')->icon('heroicon-o-clipboard-document-check')
                ->color('success')
                ->visible(fn (): bool => $this->getRecord()->usesAdvancedWorkflow() && $this->getRecord()->handlingPlan?->vendor_completed_at !== null
                    && ! $this->getRecord()->handlingPlan?->vendor_inspected_at
                    && $this->getRecord()->handlingPlan?->vendor_completed_by !== auth()->id()
                    && in_array($this->getRecord()->status, ['triaged', 'in_progress', 'waiting_parts'], true)
                    && app(WorkOrderWorkflowService::class)->canPerform($this->getRecord(), auth()->user(), 'assign'))
                ->form([
                    Forms\Components\Select::make('accepted')->label('Hasil pemeriksaan')
                        ->options(['yes' => 'Sesuai/diterima', 'no' => 'Tidak sesuai/servis ulang'])->required(),
                    Forms\Components\Textarea::make('notes')->label('Bukti dan catatan pemeriksaan')
                        ->required()->minLength(10)->maxLength(2000),
                ])
                ->action(fn (array $data) => app(WorkOrderHandlingService::class)
                    ->inspectVendor($this->getRecord(), auth()->user(), $data['accepted'] === 'yes', $data['notes'])),
            Actions\Action::make('recordWorkOrderEstimate')
                ->label('Catat Tinjauan & Estimasi')->icon('heroicon-o-calculator')
                ->visible(fn (): bool => $this->getRecord()->usesAdvancedWorkflow() && app(WorkOrderEstimateService::class)->canRecord($this->getRecord(), auth()->user()))
                ->fillForm(fn (): array => [
                    'expected_version' => (int) $this->getRecord()->workOrderEstimates()->max('version'),
                    'materials' => [], 'execution_mode' => 'internal',
                ])
                ->form([
                    Forms\Components\Hidden::make('expected_version')->required(),
                    Forms\Components\Select::make('execution_mode')->label('Pelaksana')->required()->live()
                        ->options(['internal' => 'Tim internal', 'external' => 'Vendor eksternal', 'hybrid' => 'Gabungan internal/vendor']),
                    Forms\Components\TextInput::make('vendor_name')->label('Nama vendor')->maxLength(200)
                        ->required(fn (Forms\Get $get): bool => in_array($get('execution_mode'), ['external', 'hybrid'], true))
                        ->visible(fn (Forms\Get $get): bool => in_array($get('execution_mode'), ['external', 'hybrid'], true)),
                    Forms\Components\Textarea::make('diagnosis')->label('Diagnosis / tinjauan awal')->required()->minLength(5)->maxLength(10000),
                    Forms\Components\Repeater::make('materials')->label('Rencana material')->schema([
                        Forms\Components\TextInput::make('name')->label('Material')->required()->maxLength(200),
                        Forms\Components\TextInput::make('quantity')->label('Jumlah')->numeric()->gt(0)->maxValue(100000)->required(),
                        Forms\Components\TextInput::make('unit')->label('Satuan')->required()->maxLength(25)->default('pcs'),
                    ])->columns(3)->default([])->maxItems(30),
                    Forms\Components\TextInput::make('amount')->label('Total estimasi (Rp)')->required()
                        ->regex('/^(0|[1-9][0-9]{0,11})$/D')->helperText('Rupiah bulat, tanpa titik atau koma.'),
                ])
                ->action(function (array $data): void {
                    $version = (int) $data['expected_version'];
                    unset($data['expected_version']);
                    app(WorkOrderEstimateService::class)->record($this->getRecord(), auth()->user(), $data, $version);
                    $this->getRecord()->refresh();
                    Notification::make()->title('Tinjauan dan estimasi tercatat')->success()->send();
                }),
            Actions\Action::make('overrideWorkOrderEstimate')
                ->label('Override Input Estimasi')->icon('heroicon-o-calculator')->color('warning')
                ->visible(fn (): bool => $this->getRecord()->usesAdvancedWorkflow() && app(WorkOrderEstimateService::class)
                    ->canRecordOverride($this->getRecord(), auth()->user()))
                ->modalDescription('Tinjauan dan estimasi dicatat atas tanggung jawab Anda, termasuk jika Anda pelapor. Semua tindakan ditandai sebagai override.')
                ->fillForm(fn (): array => [
                    'expected_version' => (int) $this->getRecord()->workOrderEstimates()->max('version'),
                    'materials' => [], 'execution_mode' => 'internal',
                ])
                ->form([
                    Forms\Components\Hidden::make('expected_version')->required(),
                    Forms\Components\Select::make('execution_mode')->label('Pelaksana')->required()->live()
                        ->options(['internal' => 'Tim internal', 'external' => 'Vendor eksternal', 'hybrid' => 'Gabungan internal/vendor']),
                    Forms\Components\TextInput::make('vendor_name')->label('Nama vendor')->maxLength(200)
                        ->required(fn (Forms\Get $get): bool => in_array($get('execution_mode'), ['external', 'hybrid'], true))
                        ->visible(fn (Forms\Get $get): bool => in_array($get('execution_mode'), ['external', 'hybrid'], true)),
                    Forms\Components\Textarea::make('diagnosis')->label('Diagnosis / tinjauan awal')
                        ->required()->minLength(5)->maxLength(10000),
                    Forms\Components\Repeater::make('materials')->label('Rencana material')->schema([
                        Forms\Components\TextInput::make('name')->label('Material')->required()->maxLength(200),
                        Forms\Components\TextInput::make('quantity')->label('Jumlah')->numeric()
                            ->gt(0)->maxValue(100000)->required(),
                        Forms\Components\TextInput::make('unit')->label('Satuan')->required()->maxLength(25)->default('pcs'),
                    ])->columns(3)->default([])->maxItems(30),
                    Forms\Components\TextInput::make('amount')->label('Total estimasi (Rp)')->required()
                        ->regex('/^(0|[1-9][0-9]{0,11})$/D'),
                    Forms\Components\Textarea::make('override_reason')->label('Alasan override')
                        ->required()->minLength(10)->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    $version = (int) $data['expected_version'];
                    $reason = $data['override_reason'];
                    unset($data['expected_version'], $data['override_reason']);
                    app(WorkOrderEstimateService::class)->record(
                        $this->getRecord(), auth()->user(), $data, $version, $reason,
                    );
                    $this->getRecord()->refresh();
                    Notification::make()->title('Estimasi override tercatat')->success()->send();
                }),
            Actions\Action::make('workOrderApproval')
                ->label(fn (): string => $this->nextWorkOrderApproval()?->label ?? 'Persetujuan Work Order')->icon('heroicon-o-document-check')->color('warning')
                ->visible(fn (): bool => $this->getRecord()->usesAdvancedWorkflow() && ($step = $this->nextWorkOrderApproval()) !== null
                    && app(WorkOrderWorkflowService::class)->canDecide($step, auth()->user()))
                ->modalHeading(fn (): string => $this->nextWorkOrderApproval()?->label ?? 'Persetujuan Work Order')
                ->fillForm(function (): array {
                    $estimate = app(WorkOrderEstimateService::class)->current($this->getRecord());

                    return ['approval_id' => $this->nextWorkOrderApproval()?->id, 'estimate_id' => $estimate?->id,
                        'estimate_summary' => $estimate ? 'Estimasi #'.$estimate->id.' · '.($estimate->vendor_name ?? 'Tim internal').' · Rp '.$estimate->amount : 'Belum ada estimasi'];
                })
                ->form([
                    Forms\Components\Hidden::make('approval_id')->required(),
                    Forms\Components\Hidden::make('estimate_id'),
                    Forms\Components\Textarea::make('estimate_summary')->label('Estimasi yang diperiksa')->disabled()->dehydrated(false),
                    Forms\Components\Select::make('decision')->label('Keputusan')->options([
                        'approve' => 'Setujui', 'reject' => 'Tolak',
                    ])->required(),
                    Forms\Components\Textarea::make('notes')->label('Catatan / alasan penolakan')->maxLength(2000),
                ])
                ->action(function (array $data, Actions\Action $action): void {
                    $ticket = $this->getRecord();
                    $step = $ticket->workOrderApprovals()->find($data['approval_id']);
                    abort_unless($step, 404);
                    app(WorkOrderWorkflowService::class)
                        ->decide($step, auth()->user(), $data['decision'] === 'approve', $data['notes'] ?? null,
                            filled($data['estimate_id'] ?? null) ? (int) $data['estimate_id'] : null);
                    Notification::make()->title('Keputusan Work Order dicatat')->success()->send();
                    $this->redirectIfOutsideScope($ticket, $action);
                }),
            Actions\Action::make('overrideWorkOrderApproval')
                ->label('Override Persetujuan')->icon('heroicon-o-shield-exclamation')->color('warning')
                ->visible(fn (): bool => $this->getRecord()->usesAdvancedWorkflow() && ($step = $this->nextWorkOrderApproval()) !== null
                    && app(WorkOrderWorkflowService::class)->canOverrideDecide($step, auth()->user()))
                ->modalHeading('Keputusan hierarki menggantikan approver')
                ->modalDescription('Keputusan ini berlaku, termasuk bila penginput dan penyetuju sama. Pelaku asli dan target dicatat permanen.')
                ->fillForm(function (): array {
                    $estimate = app(WorkOrderEstimateService::class)->current($this->getRecord());
                    return ['approval_id' => $this->nextWorkOrderApproval()?->id,
                        'estimate_id' => $estimate?->id,
                        'estimate_summary' => $estimate ? 'Estimasi #'.$estimate->id.' · Rp '.$estimate->amount : 'Belum ada estimasi'];
                })
                ->form([
                    Forms\Components\Hidden::make('approval_id')->required(),
                    Forms\Components\Hidden::make('estimate_id'),
                    Forms\Components\Textarea::make('estimate_summary')->label('Estimasi')->disabled()->dehydrated(false),
                    Forms\Components\Select::make('decision')->label('Keputusan')
                        ->options(['approve' => 'Setujui', 'reject' => 'Tolak'])->required(),
                    Forms\Components\Textarea::make('notes')->label('Catatan keputusan')->maxLength(2000),
                    Forms\Components\Textarea::make('override_reason')->label('Alasan override hierarki')
                        ->required()->minLength(10)->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    $step = $this->getRecord()->workOrderApprovals()->findOrFail($data['approval_id']);
                    app(WorkOrderWorkflowService::class)->decide(
                        $step, auth()->user(), $data['decision'] === 'approve', $data['notes'] ?? null,
                        filled($data['estimate_id'] ?? null) ? (int) $data['estimate_id'] : null,
                        $data['override_reason'],
                    );
                    $this->getRecord()->refresh();
                    Notification::make()->title('Override persetujuan tercatat')->success()->send();
                }),
            Actions\Action::make('reviseWorkOrder')
                ->label('Revisi & Kirim Ulang')->icon('heroicon-o-arrow-path')->color('warning')
                ->visible(fn (): bool => $this->getRecord()->usesAdvancedWorkflow() && app(WorkOrderRevisionService::class)
                    ->canRevise($this->getRecord(), auth()->user(), 'start'))
                ->fillForm(fn (): array => $this->getRecord()->only(['title', 'description', 'location', 'reported_urgency']) + [
                    'rejection_id' => $this->getRecord()->workOrderApprovals()->where('checkpoint', 'start')->where('status', 'rejected')->value('id'),
                ])
                ->form([
                    Forms\Components\Hidden::make('rejection_id')->required(),
                    Forms\Components\TextInput::make('title')->label('Judul')->required()->minLength(5)->maxLength(255),
                    Forms\Components\Textarea::make('description')->label('Laporan yang diperbaiki')->required()->minLength(10)->maxLength(10000),
                    Forms\Components\TextInput::make('location')->label('Lokasi')->required()->maxLength(255),
                    Forms\Components\Select::make('reported_urgency')->label('Urgensi')->required()
                        ->options(['normal' => 'Normal', 'urgent' => 'Mendesak', 'emergency' => 'Darurat']),
                    Forms\Components\Textarea::make('reason')->label('Penjelasan perbaikan')->required()->minLength(10)->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    app(WorkOrderRevisionService::class)->resubmit(
                        $this->getRecord(), auth()->user(), (int) $data['rejection_id'], $data['reason'],
                        array_intersect_key($data, array_flip(['title', 'description', 'location', 'reported_urgency'])),
                    );
                    $this->refreshFormData(['title', 'description', 'location', 'reported_urgency']);
                    $this->getRecord()->refresh();
                    Notification::make()->title('Revisi dikirim untuk persetujuan ulang')->success()->send();
                }),
            Actions\Action::make('reworkRejectedWorkOrder')
                ->label('Perbaiki Hasil yang Ditolak')->icon('heroicon-o-wrench-screwdriver')->color('warning')
                ->visible(fn (): bool => $this->getRecord()->usesAdvancedWorkflow() && app(WorkOrderRevisionService::class)
                    ->canRevise($this->getRecord(), auth()->user(), 'final'))
                ->fillForm(fn (): array => [
                    'rejection_id' => $this->getRecord()->workOrderApprovals()->where('checkpoint', 'final')->where('status', 'rejected')->value('id'),
                ])
                ->modalDescription('Pekerjaan dikembalikan untuk diperbaiki. Hasil baru harus diverifikasi kembali oleh pelapor sebelum pengesahan ulang.')
                ->form([
                    Forms\Components\Hidden::make('rejection_id')->required(),
                    Forms\Components\Textarea::make('reason')->label('Rencana perbaikan')->required()->minLength(10)->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    app(WorkOrderRevisionService::class)->resubmit(
                        $this->getRecord(), auth()->user(), (int) $data['rejection_id'], $data['reason'],
                    );
                    $this->getRecord()->refresh();
                    Notification::make()->title('Pekerjaan dikembalikan untuk perbaikan')->success()->send();
                }),
            Actions\Action::make('reviseWorkOrderDisposition')
                ->label('Revisi Keputusan Penanganan')->icon('heroicon-o-arrow-path')->color('warning')
                ->visible(fn (): bool => $this->dispositionRejection() !== null)
                ->modalDescription('Persetujuan awal dan akhir dimulai ulang. Keputusan tanpa perbaikan harus diketahui kembali oleh pelapor.')
                ->fillForm(function (): array {
                    $rejection = $this->dispositionRejection();
                    $plan = $this->getRecord()->handlingPlan;

                    return [
                        'rejection_id' => $rejection?->id,
                        'rejection_notes' => $rejection?->notes,
                        'decision' => $plan?->decision,
                        'execution_mode' => $plan?->execution_mode ?? 'internal',
                        'reason' => $plan?->reason,
                    ];
                })
                ->form([
                    Forms\Components\Hidden::make('rejection_id')->required(),
                    Forms\Components\Textarea::make('rejection_notes')->label('Alasan penolakan akhir')->disabled()->dehydrated(false),
                    ...TicketWorkForms::handlingPlan(),
                    Forms\Components\Textarea::make('revision_reason')->label('Tanggapan terhadap penolakan')
                        ->required()->minLength(10)->maxLength(2000),
                ])
                ->action(function (array $data, Actions\Action $action): void {
                    $ticket = $this->getRecord();
                    app(WorkOrderRevisionService::class)->reviseDisposition(
                        $ticket, auth()->user(), (int) $data['rejection_id'], $data['decision'],
                        $data['execution_mode'] ?? null, $data['vendor_name'] ?? null, $data['vendor_scope'] ?? null,
                        $data['reason'], $data['revision_reason'],
                    );
                    Notification::make()->title('Revisi keputusan dikirim untuk persetujuan ulang')->success()->send();
                    $this->redirectIfOutsideScope($ticket, $action);
                }),
            Actions\Action::make('reassignWorkOrderApproval')
                ->label('Alihkan Persetujuan')->icon('heroicon-o-arrow-path')->color('gray')
                ->visible(fn (): bool => $this->getRecord()->usesAdvancedWorkflow() && (auth()->user()?->isAdmin() ?? false)
                    && $this->nextWorkOrderApproval() !== null)
                ->fillForm(fn (): array => [
                    'approval_id' => $this->nextWorkOrderApproval()?->id,
                    'expected_candidates' => ($step = $this->nextWorkOrderApproval()) ? app(WorkOrderWorkflowService::class)->candidateFingerprint($step) : null,
                ])
                ->form([
                    Forms\Components\Hidden::make('approval_id')->required(),
                    Forms\Components\Hidden::make('expected_candidates')->required(),
                    Forms\Components\Select::make('replacement_id')->label('Pengganti')
                        ->options(fn (): array => User::query()->where('is_enabled', true)
                            ->where('id', '!=', $this->getRecord()->reporter_id)
                            ->orderBy('name')->pluck('name', 'id')->all())->searchable()->required(),
                    Forms\Components\Textarea::make('reason')->label('Alasan pengalihan')
                        ->required()->minLength(10)->maxLength(2000),
                ])->action(function (array $data): void {
                    $step = $this->getRecord()->workOrderApprovals()->find($data['approval_id']);
                    abort_unless($step, 404);
                    app(WorkOrderWorkflowService::class)->reassign(
                        $step, auth()->user(), User::query()->findOrFail($data['replacement_id']),
                        $data['reason'], $data['expected_candidates'],
                    );
                    Notification::make()->title('Pengalihan persetujuan tercatat')->success()->send();
                }),
            Actions\Action::make('approveMaintenance')
                ->label('Setujui & Tetapkan PIC')->icon('heroicon-o-check-badge')->color('success')
                ->visible(fn (): bool => $this->getRecord()->maintenance !== null
                    && $this->getRecord()->status === 'open'
                    && $this->canAssignAtCurrentStage()
                    && app(WorkOrderWorkflowService::class)->canPerform($this->getRecord(), auth()->user(), 'assign'))
                ->form([
                    Forms\Components\Select::make('technician')->label('Koordinator / teknisi penanggung jawab')
                        ->helperText('Bisa pilih koordinator terlebih dahulu. Setelah disetujui, koordinator dapat mendelegasikan kepada petugas lapangan.')
                        ->options(fn (): array => $this->maintenanceTechnicians())->searchable()->required(),
                    Forms\Components\Select::make('priority')->label('Prioritas SLA')->required()
                        ->options(['low' => 'Rendah', 'normal' => 'Normal', 'high' => 'Tinggi', 'critical' => 'Kritis'])
                        ->default(fn (): string => $this->getRecord()->priority),
                    Forms\Components\Textarea::make('notes')->label('Catatan persetujuan')->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    app(TicketMaintenanceService::class)->approve(
                        $this->getRecord(), auth()->user(), (int) $data['technician'],
                        $data['priority'], $data['notes'] ?? null,
                    );
                    Notification::make()->title('Pekerjaan disetujui dan ditugaskan')->success()->send();
                }),
            Actions\Action::make('delegateMaintenance')
                ->label('Delegasikan ke Tim')->icon('heroicon-o-user-group')->color('info')
                ->visible(fn (): bool => app(TicketMaintenanceService::class)
                    ->canDelegate($this->getRecord(), auth()->user()))
                ->modalHeading('Tugaskan petugas dalam hierarki')
                ->modalDescription('Tiket sudah disetujui. Koordinator hanya dapat memilih anggota aktif di bawahnya; tugas yang sudah diterima tidak boleh dipindahkan tanpa proses koreksi.')
                ->form([
                    Forms\Components\Select::make('technician')->label('Anggota tim')
                        ->options(fn (): array => app(TicketMaintenanceService::class)
                            ->delegationOptions($this->getRecord(), auth()->user()))
                        ->searchable()->required(),
                    Forms\Components\Textarea::make('reason')->label('Instruksi / alasan delegasi')
                        ->required()->minLength(5)->maxLength(2000)
                        ->placeholder('Contoh: Periksa instalasi listrik di lokasi dan dokumentasikan hasil.'),
                ])
                ->action(function (array $data): void {
                    app(TicketMaintenanceService::class)->delegate(
                        $this->getRecord(), auth()->user(), (int) $data['technician'], (string) $data['reason'],
                    );
                    Notification::make()->title('Tugas berhasil didelegasikan')->success()->send();
                }),
            Actions\Action::make('acceptMaintenance')
                ->label('Terima & Mulai Kerja')->icon('heroicon-o-play')->color('primary')
                ->visible(fn (): bool => $this->getRecord()->maintenance !== null
                    && $this->getRecord()->status === 'triaged'
                    && $this->getRecord()->assigned_to === auth()->id())
                ->requiresConfirmation()
                ->action(fn () => app(TicketMaintenanceService::class)
                    ->accept($this->getRecord(), auth()->user())),
            Actions\Action::make('waitParts')
                ->label('Menunggu Material')->icon('heroicon-o-clock')
                ->visible(fn (): bool => $this->getRecord()->maintenance !== null
                    && $this->getRecord()->status === 'in_progress'
                    && $this->getRecord()->assigned_to === auth()->id())
                ->form([Forms\Components\Textarea::make('reason')->label('Alasan')->required()->minLength(3)])
                ->action(fn (array $data) => app(TicketMaintenanceService::class)
                    ->waiting($this->getRecord(), auth()->user(), true, $data['reason'])),
            Actions\Action::make('resumeWork')
                ->label('Lanjutkan Pekerjaan')->icon('heroicon-o-arrow-path')
                ->visible(fn (): bool => $this->getRecord()->maintenance !== null
                    && $this->getRecord()->status === 'waiting_parts'
                    && $this->getRecord()->assigned_to === auth()->id())
                ->form([Forms\Components\Textarea::make('reason')->label('Keterangan')->required()->minLength(3)])
                ->action(fn (array $data) => app(TicketMaintenanceService::class)
                    ->waiting($this->getRecord(), auth()->user(), false, $data['reason'])),
            Actions\Action::make('executionProgress')
                ->label('Catat Progres')->icon('heroicon-o-chart-bar')->color('info')
                ->visible(fn () => app(\App\Services\WorkOrderExecutionService::class)->mayWork($this->getRecord(), auth()->user()))
                ->fillForm(fn () => [
                    'execution_version' => app(\App\Services\WorkOrderExecutionService::class)->version($this->getRecord()),
                    'submission_key' => (string) \Illuminate\Support\Str::uuid(),
                ])
                ->form(TicketWorkForms::progress())
                ->action(function (array $data): void {
                    app(\App\Services\WorkOrderExecutionService::class)->progress($this->getRecord(), auth()->user(),
                        (int) $data['execution_version'], $data['percent'], $data['notes'], $data['submission_key']);
                    Notification::make()->title('Progres tercatat')->success()->send();
                }),
            Actions\Action::make('finishMaintenance')
                ->label('Catat Hasil Perbaikan')->icon('heroicon-o-wrench-screwdriver')
                ->visible(fn (): bool => $this->getRecord()->maintenance !== null
                    && ($this->getRecord()->status === 'in_progress'
                        || ($this->getRecord()->executionQcEnabled() && $this->getRecord()->status === 'waiting_parts'))
                    && $this->getRecord()->assigned_to === auth()->id())
                ->form(fn () => TicketWorkForms::finishFor($this->getRecord()))
                ->action(function (array $data): void {
                    app(TicketMaintenanceService::class)->finish(
                        $this->getRecord(), auth()->user(), $data['diagnosis'],
                        $data['actions'], $data['materials'] ?? [], $data['outcome'],
                        expectedExecutionVersion: isset($data['execution_version']) ? (int) $data['execution_version'] : null,
                        evidencePaths: $data['files'] ?? [],
                    );
                    Notification::make()->title($this->getRecord()->executionQcEnabled()
                        ? 'Hasil menunggu QC staf' : 'Hasil pekerjaan menunggu verifikasi pelapor')->success()->send();
                }),
            Actions\Action::make('verifyExecution')
                ->label(fn () => $this->getRecord()->reporter_id === auth()->id() ? 'Verifikasi Hasil V4' : 'QC Hasil Perbaikan')
                ->icon('heroicon-o-clipboard-document-check')->color('success')
                ->visible(fn () => $this->getRecord()->executionQcEnabled()
                    && app(\App\Services\WorkOrderExecutionService::class)->canReview($this->getRecord(), auth()->user()))
                ->fillForm(function (): array {
                    $result = $this->getRecord()->currentExecutionResult()->firstOrFail();
                    return [
                        'result_id' => $result->id,
                        'stage' => app(\App\Services\WorkOrderExecutionService::class)->stage($result),
                        'result_summary' => 'Versi '.$result->version.' · '.$result->outcome."\n".$result->diagnosis."\n".$result->actions,
                    ];
                })
                ->modalDescription('Periksa hasil fisik dan bukti versi aktif pada tab Hasil Pekerjaan/Lampiran. Penolakan mengembalikan pekerjaan kepada PIC.')
                ->form([
                    Forms\Components\Hidden::make('result_id')->required(),
                    Forms\Components\Hidden::make('stage')->required(),
                    Forms\Components\Textarea::make('result_summary')->label('Hasil versi yang diperiksa')->disabled()->dehydrated(false)->rows(6),
                    Forms\Components\Radio::make('decision')->label('Keputusan')->options([
                        'accepted' => 'Hasil sesuai', 'rejected' => 'Kembalikan untuk perbaikan',
                    ])->required(),
                    Forms\Components\Textarea::make('notes')->label('Catatan pemeriksaan fisik / alasan revisi')->required()->minLength(5)->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    if (! in_array($data['stage'], ['staff', 'reporter'], true)) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['stage' => 'Tahap QC tidak valid.']);
                    }
                    app(\App\Services\WorkOrderExecutionService::class)->decide($this->getRecord(), auth()->user(),
                        (int) $data['result_id'], $data['stage'], $data['decision'] === 'accepted', $data['notes']);
                    Notification::make()->title('Pemeriksaan hasil tercatat')->success()->send();
                }),
            Actions\Action::make('verifyMaintenance')
                ->label('Verifikasi Hasil')->icon('heroicon-o-clipboard-document-check')->color('success')
                ->visible(fn (): bool => ! $this->getRecord()->executionQcEnabled() && $this->getRecord()->maintenance !== null
                    && $this->getRecord()->status === 'resolved'
                    && ! $this->getRecord()->maintenance->verified_at
                    && $this->getRecord()->reporter_id === auth()->id())
                ->form([
                    Forms\Components\Select::make('accepted')->label('Hasil pemeriksaan')->required()
                        ->options(['yes' => 'Sudah Baik', 'no' => 'Masih Bermasalah']),
                    Forms\Components\Textarea::make('notes')->label('Catatan / alasan jika menolak'),
                ])
                ->action(fn (array $data) => app(TicketMaintenanceService::class)
                    ->verify($this->getRecord(), auth()->user(),
                        $data['accepted'] === 'yes', $data['notes'] ?? null)),
            Actions\Action::make('closeMaintenance')
                ->label('Sahkan Penyelesaian')->icon('heroicon-o-check-circle')->color('success')
                ->visible(fn (): bool => $this->getRecord()->maintenance !== null
                    && $this->getRecord()->status === 'resolved'
                    && $this->getRecord()->maintenance->verified_at !== null
                    && (! $this->getRecord()->executionQcEnabled() || $this->getRecord()->maintenance->execution_acknowledged_at !== null)
                    && app(WorkOrderWorkflowService::class)->canPerform($this->getRecord(), auth()->user(), 'close')
                    && ! $this->getRecord()->workOrderApprovals()->where('checkpoint', 'final')->whereIn('status', ['pending', 'rejected'])->exists())
                ->form([
                    Forms\Components\Toggle::make('safe')
                        ->label('Sudah dinyatakan layak pakai setelah pemeriksaan fisik')
                        ->helperText('Hanya untuk hasil perbaikan sempurna. Jika tidak dipilih, aset tetap ditahan.')
                        ->default(false),
                    Forms\Components\Textarea::make('notes')->label('Catatan pengesahan'),
                ])
                ->action(function (array $data, Actions\Action $action): void {
                    $ticket = $this->getRecord();
                    app(TicketMaintenanceService::class)->close($ticket, auth()->user(), (bool) $data['safe'], $data['notes'] ?? null);
                    $this->redirectIfOutsideScope($ticket, $action);
                }),
            Actions\Action::make('overrideApproveMaintenance')
                ->label('Override Penugasan')->icon('heroicon-o-shield-check')->color('warning')
                ->visible(fn (): bool => $this->getRecord()->maintenance !== null
                    && $this->getRecord()->status === 'open'
                    && $this->canAssignAtCurrentStage()
                    && $this->canOverrideSuperior())
                ->form([
                    Forms\Components\Select::make('technician')->label('Petugas yang ditugaskan')
                        ->options(fn (): array => $this->maintenanceTechnicians())->searchable()->required(),
                    Forms\Components\Select::make('priority')->label('Prioritas')
                        ->options(['low' => 'Rendah', 'normal' => 'Normal', 'high' => 'Tinggi', 'critical' => 'Kritis'])
                        ->default(fn (): string => $this->getRecord()->priority)->required(),
                    Forms\Components\Textarea::make('notes')->label('Instruksi penugasan')->maxLength(2000),
                    Forms\Components\Textarea::make('override_reason')->label('Alasan override')
                        ->required()->minLength(10)->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    app(TicketMaintenanceService::class)->approve($this->getRecord(), auth()->user(),
                        (int) $data['technician'], $data['priority'], $data['notes'] ?? null, $data['override_reason']);
                    Notification::make()->title('Penugasan override tercatat')->success()->send();
                }),
            Actions\Action::make('overrideAcceptMaintenance')
                ->label('Terima Tugas atas Nama Petugas')->icon('heroicon-o-user-plus')->color('warning')
                ->visible(fn (): bool => $this->getRecord()->maintenance !== null
                    && $this->getRecord()->status === 'triaged'
                    && $this->canOverrideAssigned())
                ->form([
                    Forms\Components\Textarea::make('override_reason')->label('Alasan menerima tugas mewakili petugas')
                        ->required()->minLength(10)->maxLength(2000),
                ])
                ->action(fn (array $data) => app(TicketMaintenanceService::class)
                    ->accept($this->getRecord(), auth()->user(), $data['override_reason'])),
            Actions\Action::make('overrideFinishMaintenance')
                ->label('Input Hasil atas Nama Petugas')->icon('heroicon-o-clipboard-document-list')->color('warning')
                ->visible(fn (): bool => ! $this->getRecord()->executionQcEnabled() && $this->getRecord()->maintenance !== null
                    && $this->getRecord()->status === 'in_progress'
                    && $this->canOverrideAssigned())
                ->form([
                    ...TicketWorkForms::finish(),
                    Forms\Components\Textarea::make('override_reason')->label('Alasan pengisian oleh atasan')
                        ->required()->minLength(10)->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    app(TicketMaintenanceService::class)->finish($this->getRecord(), auth()->user(),
                        $data['diagnosis'], $data['actions'], $data['materials'] ?? [], $data['outcome'],
                        $data['override_reason']);
                    Notification::make()->title('Hasil atas nama petugas tercatat')->success()->send();
                }),
            Actions\Action::make('overrideVerifyMaintenance')
                ->label('Override Verifikasi Pelapor')->icon('heroicon-o-check-badge')->color('warning')
                ->visible(fn (): bool => ! $this->getRecord()->executionQcEnabled() && $this->getRecord()->maintenance !== null
                    && $this->getRecord()->status === 'resolved'
                    && ! $this->getRecord()->maintenance->verified_at
                    && $this->canOverrideReporter())
                ->modalDescription('Verifikasi ini dilakukan oleh akun Anda, bukan oleh pelapor asli.')
                ->form([
                    Forms\Components\Select::make('accepted')->label('Hasil')->required()
                        ->options(['yes' => 'Terima', 'no' => 'Kembalikan ke teknisi']),
                    Forms\Components\Textarea::make('notes')->label('Catatan verifikasi')->maxLength(2000),
                    Forms\Components\Textarea::make('override_reason')->label('Alasan override')
                        ->required()->minLength(10)->maxLength(2000),
                ])
                ->action(fn (array $data) => app(TicketMaintenanceService::class)
                    ->verify($this->getRecord(), auth()->user(), $data['accepted'] === 'yes',
                        $data['notes'] ?? null, $data['override_reason'])),
            Actions\Action::make('overrideCloseMaintenance')
                ->label('Override Pengesahan Akhir')->icon('heroicon-o-lock-closed')->color('warning')
                ->visible(fn (): bool => $this->getRecord()->maintenance !== null
                    && $this->getRecord()->status === 'resolved'
                    && $this->getRecord()->maintenance->verified_at !== null
                    && (! $this->getRecord()->executionQcEnabled() || $this->getRecord()->maintenance->execution_acknowledged_at !== null)
                    && app(WorkOrderWorkflowService::class)->checkpointReady($this->getRecord(), 'final')
                    && $this->canOverrideSuperior())
                ->form([
                    Forms\Components\Toggle::make('safe')->label('Aset terverifikasi fisik aman digunakan')
                        ->helperText('Jangan aktifkan tanpa pemeriksaan fisik. Default tidak melepas blokir aset.')
                        ->default(false),
                    Forms\Components\Textarea::make('notes')->label('Catatan pengesahan')->maxLength(2000),
                    Forms\Components\Textarea::make('override_reason')->label('Alasan override')
                        ->required()->minLength(10)->maxLength(2000),
                ])
                ->action(fn (array $data) => app(TicketMaintenanceService::class)->close(
                    $this->getRecord(), auth()->user(), (bool) ($data['safe'] ?? false),
                    $data['notes'] ?? null, $data['override_reason'],
                )),
            Actions\Action::make('cancelMaintenance')
                ->label('Batalkan Pengajuan')->icon('heroicon-o-x-circle')->color('danger')
                ->visible(fn (): bool => $this->getRecord()->maintenance !== null
                    && in_array($this->getRecord()->status, ['open', 'triaged'], true)
                    && (auth()->user()?->isFacility() ?? false))
                ->form([Forms\Components\Textarea::make('notes')->label('Alasan pembatalan')->required()->minLength(5)])
                ->action(fn (array $data) => app(TicketMaintenanceService::class)
                    ->cancel($this->getRecord(), auth()->user(), $data['notes'])),
            Actions\Action::make('maintenancePdf')
                ->label(fn (): string => TicketResource::hasMaintenanceActivity($this->getRecord()) ? 'Lihat Form Perawatan' : 'Lihat Bukti Laporan')
                ->icon('heroicon-o-document-text')->color('gray')
                ->visible(fn (): bool => $this->getRecord()->maintenance !== null)
                ->url(fn () => route('tickets.maintenance.pdf', [
                    'ticket' => $this->getRecord()->id, 'preview' => 1,
                ])),
            Actions\Action::make('assign')
                ->label('Tugaskan')->icon('heroicon-o-user-plus')
                ->visible(fn (): bool => $this->getRecord()->maintenance === null
                    && app(TicketVisibility::class)->canManage(auth()->user(), $this->getRecord()))
                ->form([
                    Forms\Components\Select::make('user_id')->label('Petugas')
                        ->options(fn (): array => $this->assigneeOptions())->searchable()->nullable(),
                    Forms\Components\Select::make('priority')->label('Prioritas')
                        ->options(['low' => 'Rendah', 'normal' => 'Normal', 'high' => 'Tinggi', 'critical' => 'Kritis'])
                        ->visible(fn (): bool => auth()->user()->isFacility()),
                ])
                ->action(function (array $data): void {
                    app(TicketService::class)->assign(
                        $this->getRecord(), auth()->user(), $data['user_id'] ?? null, $data['priority'] ?? null,
                    );
                    Notification::make()->title('Penugasan diperbarui')->success()->send();
                }),
            Actions\Action::make('status')
                ->label('Proses Status')->icon('heroicon-o-arrow-path')
                ->visible(fn (): bool => $this->getRecord()->maintenance === null)
                ->form([
                    Forms\Components\Select::make('to')->label('Status baru')->required()
                        ->options(fn (): array => $this->availableTransitions()),
                    Forms\Components\Textarea::make('notes')->label('Catatan perubahan')->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    app(TicketService::class)->transition($this->getRecord(), auth()->user(), $data['to'], $data['notes'] ?? null);
                    Notification::make()->title('Status diperbarui')->success()->send();
                }),
        ];

        $main = [];
        $other = [];
        $ticket = $this->getRecord();
        $workflow = app(WorkOrderWorkflowService::class);
        $intake = app(WorkOrderIntakeService::class);
        $initialInputAvailable = $intake->canReceive($ticket, auth()->user())
            || (! $ticket->workOrderAssessments()->exists() && $intake->canAssess($ticket, auth()->user()));
        foreach ($actions as $action) {
            $name = $action->getName();
            $action->extraAttributes(['data-wo-action' => $name], merge: true);
            $secondary = str_starts_with($name, 'override')
                || in_array($name, ['cancelMaintenance', 'reassignWorkOrderApproval', 'linkAsset',
                    'requestWorkOrderConsultation', 'withdrawWorkOrderConsultation'], true)
                || ($name === 'recordWorkOrderEstimate' && ! app(WorkOrderEstimateService::class)->requiredByPendingStep($ticket))
                || ($initialInputAvailable && ! $workflow->requiresInitialAssessment($ticket)
                    && in_array($name, ['handlingPlan', 'recordWorkOrderEstimate', 'approveMaintenance', 'workOrderApproval'], true));
            if ($secondary) {
                $other[] = $action;
            } else {
                $main[] = $action;
            }
        }

        if ($other !== []) {
            $main[] = Actions\ActionGroup::make($other)->label('Lainnya')->button()
                ->color('gray')->icon('heroicon-o-ellipsis-horizontal');
        }

        return $main;
    }

    private function canAssignAtCurrentStage(): bool
    {
        $ticket = $this->getRecord();

        return (! $ticket->handlingPlan || $ticket->handlingPlan->decision === 'repair')
            && app(WorkOrderWorkflowService::class)->checkpointReady($ticket, 'start');
    }

    private function canOverrideSuperior(): bool
    {
        $ticket = $this->getRecord();
        return auth()->user() !== null && app(HierarchyOverrideService::class)->can(
            auth()->user(), null, $ticket->g001_m001_unit_id, $ticket->g002_m003_item_management_id,
        );
    }

    private function canOverrideAssigned(): bool
    {
        $ticket = $this->getRecord();
        $actor = auth()->user();
        $subject = User::query()->find($ticket->assigned_to);
        return $actor !== null && $subject !== null
            && app(HierarchyOverrideService::class)->can(
                $actor, $subject, $ticket->g001_m001_unit_id, $ticket->g002_m003_item_management_id,
            );
    }

    private function canOverrideReporter(): bool
    {
        $ticket = $this->getRecord();
        $actor = auth()->user();
        $subject = User::query()->find($ticket->reporter_id);
        return $actor !== null && app(HierarchyOverrideService::class)->can(
            $actor, $subject, $ticket->g001_m001_unit_id, $ticket->g002_m003_item_management_id,
        );
    }

    private function nextWorkOrderApproval(): ?WorkOrderApproval
    {
        return $this->getRecord()->workOrderApprovals()->where('status', 'pending')
            ->orderBy('sequence')->first();
    }

    private function dispositionRejection(): ?WorkOrderApproval
    {
        return app(WorkOrderRevisionService::class)->dispositionRejection($this->getRecord(), auth()->user());
    }

    private function redirectIfOutsideScope(Ticket $ticket, Actions\Action $action): void
    {
        // The completed step can remove the actor's last reason to view the record.
        if (! app(TicketVisibility::class)->canView(auth()->user(), $ticket)) {
            $this->redirect(TicketResource::getUrl('index'));
            $action->halt();
        }
    }

    private function maintenanceTechnicians(): array
    {
        $ticket = $this->getRecord();
        $management = $ticket->management?->users()->pluck('users.id') ?? collect();
        $facilities = User::query()->whereHas('roles', fn ($roles) => $roles
            ->where('guard_name', 'web')
            ->whereIn('name', [config('role.fasilitas'), config('role.admin'), 'super_admin']))->pluck('id');
        $members = TicketTeamMember::query()->where('is_active', true)->pluck('user_id');
        $ids = $management->merge($facilities)->merge($members)->unique()
            ->reject(fn ($id) => (int) $id === (int) $ticket->reporter_id);

        return User::query()->whereKey($ids)->where('is_enabled', true)->orderBy('name')
            ->get()->filter(fn ($user): bool => TicketTeamMember::qualifiesFor($ticket, $user))
            ->mapWithKeys(function ($user): array {
                $member = $user->ticketTeamMember;
                $suffix = $member
                    ? ' · '.($member->position === 'lead' ? 'Koordinator' : 'Teknisi')
                        .' / '.($member->team_type === 'field' ? 'Lapangan' : 'Pendukung')
                    : ' · Pengelola';

                return [$user->id => $user->name.$suffix];
            })->all();
    }

    private function assigneeOptions(): array
    {
        $ticket = $this->getRecord();
        $actor = auth()->user();
        if (! $actor) {
            return [];
        }
        $ids = $actor->isFacility()
            ? TicketTeamMember::query()->where('is_active', true)->pluck('user_id')
            : collect(TicketTeamMember::descendantsOf($actor));
        if ($actor->isFacility() || $actor->isAssetManager()) {
            $ids = $ids->merge($ticket->management?->users()->pluck('users.id') ?? collect());
        }

        return User::query()->whereKey($ids->unique()->all())->where('is_enabled', true)
            ->orderBy('name')->get()->filter(fn ($user): bool => TicketTeamMember::qualifiesFor($ticket, $user))
            ->pluck('name', 'id')->all();
    }

    private function availableTransitions(): array
    {
        return app(TicketService::class)->availableTransitions($this->getRecord(), auth()->user());
    }
}

