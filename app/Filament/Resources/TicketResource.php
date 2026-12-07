<?php

namespace App\Filament\Resources;

use App\Filament\Resources\TicketResource\Pages;
use App\Filament\Support\TicketWorkForms;
use App\Models\Ticket;
use App\Models\TicketTeamMember;
use App\Models\TicketCategory;
use App\Models\User;
use App\Models\WorkOrderConsultation;
use App\Services\TicketService;
use App\Services\TicketVisibility;
use App\Services\WorkOrderConsultationService;
use App\Services\WorkOrderIntakeService;
use App\Services\WorkOrderWorkflowService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use App\Filament\Support\ModuleResource as Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class TicketResource extends Resource
{
    protected static string $moduleKey = 'tickets';
    protected static bool $moduleHistory = true;

    protected static ?string $model = Ticket::class;
    protected static ?string $navigationGroup = 'Laporan & Perbaikan';
    protected static ?string $navigationLabel = 'Laporan Kerusakan';
    protected static ?string $modelLabel = 'Tiket';
    protected static ?string $navigationIcon = 'heroicon-o-ticket';
    protected static ?string $slug = 'tiket';
    protected static ?int $navigationSort = 1;
    protected static ?string $recordTitleAttribute = 'number';

    public static function shouldRegisterNavigation(): bool
    {
        return static::moduleEnabled() && static::canViewAny();
    }

    public static function canViewAny(): bool
    {
        $user = auth()->user();
        if (! $user?->is_enabled || ! static::moduleEnabled()) {
            return false;
        }

        return $user->isSarpras() || $user->isFacility() || $user->isAssetManager()
            || $user->ticketTeamMember()->where('is_active', true)->exists()
            || (app(\App\Services\ModuleManager::class)->enabled('work_orders') && $user->workOrderAssignments()
                ->where('is_active', true)->whereHas('jobTitle', fn ($query) => $query->where('is_active', true))->exists())
            || app(\App\Services\WorkOrderWorkflowService::class)
                ->scopeEligibleCandidates(\App\Models\WorkOrderApproval::query(), $user)->exists();
    }

    public static function canCreate(): bool { return app(TicketService::class)->canCreate(auth()->user()); }
    public static function canView(Model $record): bool
    {
        return static::moduleEnabled() && $record instanceof Ticket && app(TicketVisibility::class)->canView(auth()->user(), $record);
    }
    public static function canEdit(Model $record): bool { return false; }
    public static function canDelete(Model $record): bool { return false; }
    public static function canDeleteAny(): bool { return false; }

    public static function getEloquentQuery(): Builder
    {
        return app(TicketVisibility::class)->query(auth()->user());
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['number', 'title'];
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return static::getEloquentQuery();
    }

    /** Seven reporting categories; legacy ticket categories remain valid in stored history. */
    public static function reportingCategoryOptions(): array
    {
        return TicketCategory::query()->where('is_active', true)->where('reporting_enabled', true)
            ->orderBy('id')->pluck('name', 'id')->all();
    }

    private static function requestedAssetType(): ?string
    {
        $type = request()->query('asset_type');

        return is_string($type) && app(TicketService::class)->assetTypeAvailable($type) ? $type : null;
    }

    public static function assetSearchFields(): array
    {
        return [
            Forms\Components\Select::make('asset_type')->label('Jenis inventaris')
                ->options(fn (): array => app(TicketService::class)->assetTypeOptions())
                ->default(fn (): ?string => static::requestedAssetType())
                ->live()->required()
                ->afterStateUpdated(function (Forms\Set $set): void {
                    $set('asset_id', null);
                    $set('room_filter', null);
                }),
            Forms\Components\Select::make('room_filter')->label('Saring berdasarkan ruangan (opsional)')
                ->searchable()->getSearchResultsUsing(fn (string $search): array => app(TicketService::class)->searchRooms($search))
                ->getOptionLabelUsing(fn ($value): ?string => app(TicketService::class)->roomOptionLabel($value))
                ->visible(fn (Forms\Get $get): bool => app(TicketService::class)->assetTypeAvailable('room')
                    && in_array($get('asset_type'), ['item', 'item_instance'], true))
                ->afterStateUpdated(fn (Forms\Set $set) => $set('asset_id', null))
                ->live()->dehydrated(false),
            Forms\Components\Select::make('asset_id')->label('Cari nama atau kode inventaris')
                ->searchable()
                ->getSearchResultsUsing(fn (string $search, Forms\Get $get): array =>
                    app(TicketService::class)->searchAssets(
                        (string) $get('asset_type'), $search,
                        app(TicketService::class)->assetTypeAvailable('room') && $get('room_filter')
                            ? (int) $get('room_filter') : null,
                    ))
                ->getOptionLabelUsing(fn ($value, Forms\Get $get): ?string =>
                    app(TicketService::class)->assetOptionLabel((string) $get('asset_type'), $value))
                ->default(fn () => static::requestedAssetType() !== null && is_numeric(request()->query('asset_id'))
                    ? request()->query('asset_id') : null)
                ->helperText('Pilihan awal mengikuti izin Anda. Ketik nama atau kode untuk mencari inventaris lainnya.')
                ->required(),
        ];
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Lapor Kerusakan')
                ->description('Nama, unit, tanggal dan nomor tiket terisi otomatis. Tidak perlu mengetahui kode inventaris.')
                ->schema([
                    Forms\Components\Select::make('on_behalf_of')
                        ->label('Laporkan atas nama pegawai Sarpras')
                        ->getSearchResultsUsing(fn (string $search): array => User::query()
                                ->role(config('role.sarpras'))
                                ->where('is_enabled', true)->whereNotNull('g001_m001_unit_id')
                                ->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')
                                    ->orWhere('username', 'like', '%'.$search.'%'))
                                ->with('unit')->orderBy('name')->limit(50)->get()
                                ->mapWithKeys(fn (User $user): array => [
                                    $user->id => $user->name.' · '.($user->unit?->name ?? '-'),
                                ])->all())
                            ->getOptionLabelUsing(function ($value): ?string {
                                $user = User::query()->role(config('role.sarpras'))
                                    ->where('is_enabled', true)->with('unit')->find($value);
                                return $user ? $user->name.' · '.($user->unit?->name ?? '-') : null;
                            })
                        ->searchable()->live()->nullable()
                        ->visible(fn (): bool => auth()->user()?->isFacility() ?? false)
                        ->helperText('Opsional: jika dipilih, nama pelapor tetap pegawai tersebut dan Anda tercatat sebagai penginput.'),
                    Forms\Components\Textarea::make('override_reason')
                        ->label('Alasan input atas nama pegawai')
                        ->required(fn (Forms\Get $get): bool => filled($get('on_behalf_of')))
                        ->visible(fn (Forms\Get $get): bool => (auth()->user()?->isFacility() ?? false)
                            && filled($get('on_behalf_of')))
                        ->minLength(10)->maxLength(2000),
                    Forms\Components\Select::make('ticket_category_id')->label('Apa yang rusak?')
                        ->options(fn (): array => static::reportingCategoryOptions())
                        ->default(fn () => request()->query('asset_type') === 'room'
                            ? TicketCategory::query()->where('slug', 'maintenance_building')->value('id') : null)
                        ->required()->native(false),
                    Forms\Components\TextInput::make('location')->label('Lokasi kerusakan')
                        ->placeholder('Contoh: Gedung B, ruang rapat lantai 2')
                        ->default(fn () => mb_substr((string) request()->query('location'), 0, 255))
                        ->required()->maxLength(255),
                    Forms\Components\Textarea::make('description')->label('Apa masalahnya?')
                        ->placeholder('Jelaskan kondisi dan dampaknya secara singkat')
                        ->required()->minLength(10)->maxLength(10000)->rows(3)->columnSpanFull(),
                    Forms\Components\Radio::make('reported_urgency')->label('Seberapa mendesak?')
                        ->options([
                            'normal' => 'Biasa — tidak mengganggu kegiatan utama',
                            'urgent' => 'Penting — perlu segera ditangani',
                            'emergency' => 'Darurat — berbahaya atau mengganggu operasional utama',
                        ])->default('normal')->required()->columnSpanFull(),
                    Forms\Components\Toggle::make('link_asset')
                        ->label('Saya mengetahui barang/ruangan yang terdaftar di inventaris')
                        ->helperText('Opsional. Jika tidak tahu, laporkan saja; pengelola dapat mengaitkannya nanti.')
                        ->visible(fn (): bool => app(TicketService::class)->assetTypeOptions() !== [])
                        ->default(fn (): bool => static::requestedAssetType() !== null && request()->has('asset_id'))
                        ->live()->columnSpanFull(),
                    Forms\Components\Group::make(static::assetSearchFields())
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('link_asset'))
                        ->dehydrated(fn (Forms\Get $get): bool => (bool) $get('link_asset'))
                        ->columns(2)->columnSpanFull(),
                    Forms\Components\Hidden::make('title'),
                    TicketWorkForms::attachments('Foto kerusakan (opsional)')
                        ->columnSpanFull(),
                ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        $table->headerActions(\App\Filament\Actions\ResourceDataActions::make(static::class));

        return $table->columns([
            Tables\Columns\TextColumn::make('number')->label('Tiket')->searchable()->copyable(),
            Tables\Columns\TextColumn::make('title')->label('Masalah')->searchable()->limit(55)->wrap(),
            Tables\Columns\TextColumn::make('category.name')->label('Kategori'),
            Tables\Columns\TextColumn::make('location')->label('Lokasi')->limit(40)->toggleable(),
            Tables\Columns\TextColumn::make('status')->label('Status')->badge(),
            Tables\Columns\TextColumn::make('priority')->label('Prioritas')->badge()
                ->color(fn (string $state): string => match ($state) {
                    'critical' => 'danger', 'high' => 'warning', default => 'gray',
                }),
            Tables\Columns\TextColumn::make('reporter.name')->label('Pelapor')->toggleable(),
            Tables\Columns\TextColumn::make('management.name')->label('Pengelola')->placeholder('-')->toggleable(),
            Tables\Columns\TextColumn::make('assignee.name')->label('Petugas')->placeholder('-'),
            Tables\Columns\TextColumn::make('maintenance.response_due_at')->label('Respons SLA')
                ->dateTime('d M Y H:i')->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('maintenance.resolution_due_at')->label('Selesai SLA')
                ->dateTime('d M Y H:i')->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('created_at')->label('Dilaporkan')->dateTime('d M Y H:i')->sortable(),
        ])
        ->filters([
            Tables\Filters\SelectFilter::make('status')->options([
                'open'=>'Open', 'triaged'=>'Triaged', 'in_progress'=>'In Progress',
                'waiting_requester'=>'Menunggu Pelapor', 'waiting_parts'=>'Menunggu Suku Cadang',
                'resolved'=>'Resolved', 'closed'=>'Closed', 'reopened'=>'Reopened', 'cancelled'=>'Dibatalkan',
            ]),
            Tables\Filters\SelectFilter::make('ticket_category_id')->label('Kategori')
                ->relationship('category','name'),
        ])
        ->defaultSort('created_at','desc')
        ->actions(\App\Filament\Actions\TicketTableActions::make())
        ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make('Tiket')->schema([
                Infolists\Components\TextEntry::make('number')->label('Nomor')->copyable(),
                Infolists\Components\TextEntry::make('status')->label('Status')->badge(),
                Infolists\Components\TextEntry::make('priority')->label('Prioritas')->badge(),
                Infolists\Components\TextEntry::make('category.name')->label('Kategori'),
                Infolists\Components\TextEntry::make('title')->label('Judul')->columnSpanFull(),
                Infolists\Components\TextEntry::make('description')->label('Laporan')->columnSpanFull(),
                Infolists\Components\TextEntry::make('location')->label('Lokasi')->placeholder('-'),
                Infolists\Components\TextEntry::make('reported_urgency')->label('Urgensi pelapor')->badge()->placeholder('-'),
                Infolists\Components\TextEntry::make('reporter.name')->label('Pelapor'),
                Infolists\Components\TextEntry::make('unit.name')->label('Unit')->placeholder('-'),
                Infolists\Components\TextEntry::make('management.name')->label('Pengelola')->placeholder('-'),
                Infolists\Components\TextEntry::make('assignee.name')->label('Petugas')->placeholder('-'),
                Infolists\Components\TextEntry::make('activity.name')->label('Pengajuan terkait')->placeholder('-'),
                Infolists\Components\TextEntry::make('created_at')->dateTime('d M Y H:i')->label('Dibuat'),
            ])->columns(2),
            Infolists\Components\Section::make('Penanganan tiket')
                ->description('Lihat petugas penanggung jawab dan tahap pekerjaan saat ini. Hanya penugasan yang disetujui yang dapat dilanjutkan.')
                ->schema([
                    Infolists\Components\TextEntry::make('assignee.name')->label('Ditugaskan kepada')->placeholder('Belum ada petugas'),
                    Infolists\Components\TextEntry::make('status')->label('Tahap saat ini')->badge(),
                    Infolists\Components\TextEntry::make('maintenance.approver.name')->label('Disetujui oleh')->placeholder('Menunggu persetujuan'),
                    Infolists\Components\TextEntry::make('maintenance.accepted_at')->label('Diterima petugas')->dateTime('d M Y H:i')->placeholder('Belum diterima'),
                ])->columns(2),
            Infolists\Components\Section::make('Penanganan dan Hasil Perbaikan')
                ->visible(fn ($record): bool => $record->maintenance !== null)
                ->schema([
                    Infolists\Components\TextEntry::make('maintenance.approver.name')->label('Disetujui oleh')->placeholder('Belum'),
                    Infolists\Components\TextEntry::make('maintenance.approved_at')->label('Waktu persetujuan')->dateTime()->placeholder('-'),
                    Infolists\Components\TextEntry::make('maintenance.technician.name')->label('Diterima teknisi')->placeholder('Belum'),
                    Infolists\Components\TextEntry::make('maintenance.accepted_at')->label('Diterima pada')->dateTime()->placeholder('-'),
                    Infolists\Components\TextEntry::make('maintenance.response_due_at')->label('Deadline respons')->dateTime(),
                    Infolists\Components\TextEntry::make('maintenance.resolution_due_at')->label('Deadline perbaikan')->dateTime(),
                    Infolists\Components\TextEntry::make('maintenance.diagnosis')->label('Analisis masalah')->placeholder('-')->columnSpanFull(),
                    Infolists\Components\TextEntry::make('maintenance.repair_actions')->label('Tindakan perbaikan')->placeholder('-')->columnSpanFull(),
                    Infolists\Components\TextEntry::make('maintenance.outcome')->label('Hasil pekerjaan')->badge()->placeholder('Belum'),
                    Infolists\Components\TextEntry::make('maintenance.work_finished_at')->label('Pekerjaan selesai pada')->dateTime()->placeholder('-'),
                    Infolists\Components\RepeatableEntry::make('maintenance.materials')->label('Material / Sparepart')->schema([
                        Infolists\Components\TextEntry::make('name')->label('Material'),
                        Infolists\Components\TextEntry::make('quantity')->label('Jumlah'),
                        Infolists\Components\TextEntry::make('unit')->label('Satuan'),
                    ])->columns(3)->columnSpanFull(),
                    Infolists\Components\TextEntry::make('maintenance.verifier.name')->label('Diverifikasi oleh')->placeholder('-'),
                    Infolists\Components\TextEntry::make('maintenance.verified_at')->label('Verifikasi pada')->dateTime()->placeholder('-'),
                    Infolists\Components\TextEntry::make('maintenance.finalApprover.name')->label('Disahkan oleh')->placeholder('-'),
                    Infolists\Components\TextEntry::make('maintenance.final_approved_at')->label('Pengesahan akhir')->dateTime()->placeholder('-'),
                    Infolists\Components\TextEntry::make('maintenance.asset_released_at')->label('Dinyatakan layak pakai')->dateTime()->placeholder('Belum'),
                ])->columns(2)->collapsible(),
            Infolists\Components\Section::make('Tindak Lanjut RKA')
                ->visible(fn (Ticket $record) => $record->budgetBacklogEnabled()
                    && (app(\App\Services\WorkOrderBacklogService::class)->source($record) !== null
                        || $record->workOrderBacklogs()->exists()))
                ->schema([
                    Infolists\Components\TextEntry::make('rka_followup')->hiddenLabel()
                        ->state(fn (Ticket $record) => $record->workOrderBacklogs()->whereIn('status', ['open', 'submitted', 'review_required'])->exists()
                            ? 'Tindak lanjut dicatat terpisah dari status tiket. Petugas berwenang dapat membuka menu Backlog RKA.'
                            : 'Periksa kebutuhan tindak lanjut dan anggaran; penutupan tanpa kelayakan tidak berarti masalah terselesaikan.')
                        ->columnSpanFull(),
                ]),
            Infolists\Components\Section::make('Pelaksanaan dan QC V4')
                ->visible(fn (Ticket $record) => $record->executionQcEnabled())
                ->schema([
                    Infolists\Components\TextEntry::make('execution_summary')->label('Tahap pelaksanaan')
                        ->state(fn (Ticket $record) => app(\App\Services\WorkOrderExecutionService::class)->summary($record))->columnSpanFull(),
                    Infolists\Components\TextEntry::make('maintenance.execution_acknowledged_at')->label('Diketahui Supervisor & Manajer')
                        ->dateTime()->placeholder('Belum lengkap'),
                ]),
            Infolists\Components\Section::make('Penerimaan & Penilaian Awal')
                ->visible(fn (Ticket $record): bool => $record->usesAdvancedWorkflow() && $record->maintenance !== null)
                ->schema([
                    Infolists\Components\TextEntry::make('intake_configuration')->hiddenLabel()
                        ->state('Jabatan penanggung jawab belum ditetapkan pada versi alur tiket ini.')
                        ->visible(fn (Ticket $record): bool => $record->status === 'open' && ! $record->workOrderIntake
                            && ! app(WorkOrderWorkflowService::class)->configuredDispositionAuthority($record))
                        ->columnSpanFull(),
                    Infolists\Components\TextEntry::make('workOrderIntake.receiver.name')->label('Diterima oleh')->placeholder('Belum diterima'),
                    Infolists\Components\TextEntry::make('workOrderIntake.received_at')->label('Diterima pada')->dateTime()->placeholder('-'),
                    Infolists\Components\RepeatableEntry::make('workOrderAssessments')->label('Riwayat penilaian')
                        ->visible(fn (Ticket $record): bool => $record->workOrderIntake !== null)
                        ->schema([
                            Infolists\Components\TextEntry::make('version')->label('Versi'),
                            Infolists\Components\TextEntry::make('recorder.name')->label('Dicatat oleh'),
                            Infolists\Components\TextEntry::make('recorded_at')->label('Waktu')->dateTime(),
                            Infolists\Components\TextEntry::make('priority')->label('Prioritas triase')->badge()
                                ->formatStateUsing(fn (string $state): string => WorkOrderIntakeService::PRIORITIES[$state]),
                            Infolists\Components\TextEntry::make('estimated_cost')->label('Perkiraan biaya (Rp)')->placeholder('Belum diketahui'),
                            Infolists\Components\TextEntry::make('estimated_work')->label('Perkiraan pekerjaan')->placeholder('-'),
                            Infolists\Components\TextEntry::make('diagnosis')->label('Diagnosis')->columnSpanFull(),
                            Infolists\Components\TextEntry::make('observations')->label('Temuan pemeriksaan')->placeholder('-')->columnSpanFull(),
                        ])->columns(3)->columnSpanFull(),
                ])->columns(2)->collapsible(),
            Infolists\Components\Section::make('Pendapat Teknis')
                ->visible(fn (Ticket $record): bool => app(WorkOrderConsultationService::class)->canManage($record, auth()->user())
                    && $record->workOrderConsultations()->exists())
                ->schema([
                    Infolists\Components\RepeatableEntry::make('workOrderConsultations')->hiddenLabel()->schema([
                        Infolists\Components\TextEntry::make('participant.name')->label('Peserta'),
                        Infolists\Components\TextEntry::make('due_at')->label('Tenggat')->dateTime(),
                        Infolists\Components\TextEntry::make('status')->label('Status')->badge()
                            ->formatStateUsing(fn (string $state): string => WorkOrderConsultation::STATUS_LABELS[$state]),
                        Infolists\Components\TextEntry::make('question')->label('Pertanyaan')->columnSpanFull(),
                        Infolists\Components\TextEntry::make('responded_at')->label('Dijawab pada')->dateTime()->placeholder('-'),
                        Infolists\Components\TextEntry::make('answer')->label('Jawaban')->placeholder('-')->columnSpanFull(),
                        Infolists\Components\TextEntry::make('evidence_reference')->label('Referensi bukti')->placeholder('-')->columnSpanFull(),
                        Infolists\Components\TextEntry::make('withdrawal_reason')->label('Alasan ditarik')->placeholder('-')->columnSpanFull(),
                    ])->columns(3),
                ])->collapsible(),
            Infolists\Components\Section::make('Keputusan Penanganan')
                ->visible(fn ($record): bool => $record->handlingPlan !== null)
                ->description('Keputusan administratif terpisah dari hasil kerja teknisi; penggantian bukan hasil pekerjaan.')
                ->schema([
                    Infolists\Components\TextEntry::make('handlingPlan.decision')->label('Keputusan')->badge()
                        ->formatStateUsing(fn (?string $state): string => match ($state) {
                            'repair' => 'Diperbaiki', 'replace' => 'Diganti',
                            'not_repairable' => 'Tidak dapat diperbaiki', 'defer' => 'Ditunda', default => $state ?? '-',
                        }),
                    Infolists\Components\TextEntry::make('handlingPlan.execution_mode')->label('Pelaksanaan')->placeholder('-')
                        ->formatStateUsing(fn (?string $state): string => match ($state) {
                            'internal' => 'Internal', 'external' => 'Servis pihak ketiga',
                            'hybrid' => 'Internal dan pihak ketiga', default => '-',
                        }),
                    Infolists\Components\TextEntry::make('handlingPlan.vendor_name')->label('Vendor')->placeholder('-'),
                    Infolists\Components\TextEntry::make('handlingPlan.vendor_scope')->label('Lingkup servis')->placeholder('-'),
                    Infolists\Components\TextEntry::make('handlingPlan.version')->label('Versi keputusan')->placeholder('-'),
                    Infolists\Components\TextEntry::make('handlingPlan.reason')->label('Dasar keputusan')->columnSpanFull(),
                    Infolists\Components\TextEntry::make('handlingPlan.acknowledged_at')->label('Diketahui pelapor')->dateTime()->placeholder('-'),
                    Infolists\Components\TextEntry::make('handlingPlan.vendor_reference')->label('Dokumen penyerahan vendor')->placeholder('-'),
                    Infolists\Components\TextEntry::make('handlingPlan.vendor_completed_at')->label('Hasil servis diserahkan')->dateTime()->placeholder('-'),
                    Infolists\Components\TextEntry::make('handlingPlan.vendor_inspection_notes')->label('Pemeriksaan servis')->placeholder('-')->columnSpanFull(),
                    Infolists\Components\TextEntry::make('handlingPlan.vendor_accepted')->label('Hasil sesuai')
                        ->formatStateUsing(fn ($state): string => $state === null ? 'Belum diperiksa' : ($state ? 'Ya' : 'Tidak')),
                ])->columns(2)->collapsible(),
            Infolists\Components\Section::make('Tinjauan & Estimasi Biaya')
                ->visible(fn ($record): bool => $record->workOrderEstimates()->exists())
                ->schema([
                    Infolists\Components\RepeatableEntry::make('workOrderEstimates')->hiddenLabel()->schema([
                        Infolists\Components\TextEntry::make('version')->label('Versi estimasi'),
                        Infolists\Components\TextEntry::make('revision')->label('Revisi laporan'),
                        Infolists\Components\TextEntry::make('execution_mode')->label('Pelaksana')
                            ->formatStateUsing(fn (string $state): string => match ($state) {
                                'external' => 'Vendor eksternal', 'hybrid' => 'Gabungan internal/vendor',
                                default => 'Tim internal',
                            }),
                        Infolists\Components\TextEntry::make('vendor_name')->label('Vendor')->placeholder('-'),
                        Infolists\Components\TextEntry::make('amount')->label('Estimasi (Rp)'),
                        Infolists\Components\TextEntry::make('diagnosis')->label('Tinjauan awal')->columnSpanFull(),
                    ])->columns(3),
                ])->collapsible(),
            Infolists\Components\Section::make('Persetujuan & Riwayat Revisi')
                ->visible(fn ($record): bool => $record->workOrderApprovalHistory()->exists())
                ->schema([
                    Infolists\Components\RepeatableEntry::make('workOrderApprovalHistory')->label('Seluruh keputusan')->schema([
                        Infolists\Components\TextEntry::make('revision')->label('Revisi'),
                        Infolists\Components\TextEntry::make('estimate_id')->label('ID estimasi disetujui')->placeholder('-'),
                        Infolists\Components\TextEntry::make('label')->label('Tahap'),
                        Infolists\Components\TextEntry::make('status')->label('Keputusan')->badge()
                            ->formatStateUsing(fn (string $state): string => ['pending'=>'Menunggu', 'approved'=>'Disetujui', 'rejected'=>'Ditolak'][$state] ?? $state),
                        Infolists\Components\TextEntry::make('decisionMaker.name')->label('Oleh')->placeholder('-'),
                        Infolists\Components\TextEntry::make('decided_at')->label('Waktu')->dateTime()->placeholder('-'),
                        Infolists\Components\TextEntry::make('superseded_at')->label('Digantikan revisi')->dateTime()->placeholder('Aktif'),
                        Infolists\Components\TextEntry::make('notes')->label('Catatan / alasan')->columnSpanFull(),
                    ])->columns(3),
                    Infolists\Components\RepeatableEntry::make('workOrderRevisions')->label('Pengiriman ulang')->schema([
                        Infolists\Components\TextEntry::make('revision')->label('Revisi'),
                        Infolists\Components\TextEntry::make('target')->label('Bagian yang direvisi')
                            ->state(fn ($record): string => $record->target === 'plan' ? 'Rencana penanganan'
                                : ($record->checkpoint === 'start' ? 'Laporan' : 'Hasil pekerjaan')),
                        Infolists\Components\TextEntry::make('actor.name')->label('Dikirim oleh'),
                        Infolists\Components\TextEntry::make('created_at')->label('Waktu')->dateTime(),
                        Infolists\Components\TextEntry::make('reason')->label('Penjelasan perbaikan')->columnSpanFull(),
                    ])->columns(3),
                ])->collapsible(),
            Infolists\Components\Section::make('Aset terkait')->schema([
                Infolists\Components\RepeatableEntry::make('visibleAssets')->hiddenLabel()->schema([
                    Infolists\Components\TextEntry::make('asset_type')->label('Jenis'),
                    Infolists\Components\TextEntry::make('asset_name')->label('Nama aset'),
                ])->columns(2),
            ])->visible(fn (Ticket $record): bool => $record->visibleAssets()->exists())->collapsible(),
            Infolists\Components\Section::make('Percakapan')->schema([
                Infolists\Components\RepeatableEntry::make('visibleComments')
                    ->label('Komentar')->schema([
                        Infolists\Components\TextEntry::make('author.name')->label('Penulis'),
                        Infolists\Components\TextEntry::make('created_at')->dateTime('d M Y H:i')->label('Waktu'),
                        Infolists\Components\TextEntry::make('body')->label('Isi')->columnSpanFull(),
                        Infolists\Components\IconEntry::make('is_internal')->label('Internal')->boolean(),
                        // Native Filament entries render each upload beside the comment
                        // to which it belongs. No public storage URL or custom JS.
                        Infolists\Components\RepeatableEntry::make('attachments')
                            ->label('Foto / dokumen komentar')
                            ->schema([
                                Infolists\Components\ImageEntry::make('image_url')
                                    ->label('Foto')->height(120)->square()
                                    ->url(fn (\App\Models\TicketAttachment $record): string => $record->preview_url)
                                    ->openUrlInNewTab()
                                    ->visible(fn (Infolists\Components\ImageEntry $component): bool => filled($component->getState())),
                                Infolists\Components\TextEntry::make('original_name')
                                    ->label('Lampiran')
                                    ->url(fn (\App\Models\TicketAttachment $record): ?string => $record->mime_type === 'application/pdf'
                                        ? null : $record->preview_url)
                                    ->openUrlInNewTab()
                                    ->suffixAction(static::previewPdfAttachmentAction()),
                                Infolists\Components\TextEntry::make('download_url')
                                    ->label('Unduh')
                                    ->formatStateUsing(fn (): string => 'Unduh file')
                                    ->url(fn (\App\Models\TicketAttachment $record): string => $record->download_url)
                                    ->openUrlInNewTab(),
                            ])->columns(3)->columnSpanFull(),
                    ])->columns(2),
            ])->collapsible(),
            Infolists\Components\Section::make('Semua Lampiran')
                ->description('Lampiran awal dan lampiran komentar. Foto/PDF dibuka privat; gunakan tautan unduh bila ingin menyimpan file.')
                ->schema([
                    Infolists\Components\RepeatableEntry::make('visibleAttachments')->hiddenLabel()->schema([
                        Infolists\Components\TextEntry::make('original_name')->label('Lampiran')
                            ->url(fn (\App\Models\TicketAttachment $record): ?string => $record->mime_type === 'application/pdf'
                                ? null : $record->preview_url)
                            ->openUrlInNewTab()
                            ->suffixAction(static::previewPdfAttachmentAction()),
                        Infolists\Components\TextEntry::make('download_url')->label('Unduh')
                            ->formatStateUsing(fn (): string => 'Unduh file')
                            ->url(fn (\App\Models\TicketAttachment $record): string => $record->download_url)
                            ->openUrlInNewTab(),
                        Infolists\Components\TextEntry::make('created_at')->dateTime('d M Y H:i')->label('Diunggah'),
                    ])->columns(3),
                ])->collapsed(),
            Infolists\Components\Section::make('Audit Override Hierarki')->schema([
                Infolists\Components\RepeatableEntry::make('operationalOverrides')->hiddenLabel()->schema([
                    Infolists\Components\TextEntry::make('action')->label('Tindakan'),
                    Infolists\Components\TextEntry::make('actor.name')->label('Dilakukan oleh'),
                    Infolists\Components\TextEntry::make('subject.name')->label('Mewakili')->placeholder('-'),
                    Infolists\Components\TextEntry::make('reason')->label('Alasan')->columnSpanFull(),
                    Infolists\Components\TextEntry::make('from_status')->label('Dari')->placeholder('-'),
                    Infolists\Components\TextEntry::make('to_status')->label('Ke')->placeholder('-'),
                    Infolists\Components\TextEntry::make('created_at')->label('Waktu')->dateTime('d M Y H:i'),
                ])->columns(3),
            ])->visible(fn ($record): bool => auth()->user()?->isFacility() ?? false)
                ->collapsed(),
            Infolists\Components\Section::make('Audit perubahan')->schema([
                Infolists\Components\RepeatableEntry::make('events')->hiddenLabel()->schema([
                    Infolists\Components\TextEntry::make('action')->label('Aksi'),
                    Infolists\Components\TextEntry::make('actor.name')->label('Aktor')->placeholder('-'),
                    Infolists\Components\TextEntry::make('from_value')->label('Dari')->placeholder('-'),
                    Infolists\Components\TextEntry::make('to_value')->label('Ke')->placeholder('-'),
                    Infolists\Components\TextEntry::make('created_at')->dateTime('d M Y H:i')->label('Waktu'),
                ])->columns(3),
            ])->collapsed(),
        ]);
    }

    private static function previewPdfAttachmentAction(): Infolists\Components\Actions\Action
    {
        return Infolists\Components\Actions\Action::make('previewPdf')
            ->label('Lihat PDF')
            ->icon('heroicon-o-eye')
            ->visible(fn (\App\Models\TicketAttachment $record): bool => $record->mime_type === 'application/pdf')
            ->modalHeading(fn (\App\Models\TicketAttachment $record): string => 'Pratinjau '.$record->original_name)
            ->modalWidth('7xl')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Tutup')
            ->modalContent(fn (\App\Models\TicketAttachment $record) => view('filament.components.pdf-preview-modal', [
                'title' => 'Lampiran '.$record->original_name,
                'previewUrl' => $record->preview_url,
                'downloadUrl' => $record->download_url,
            ]));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTickets::route('/'),
            'create' => Pages\CreateTicket::route('/create'),
            'view' => Pages\ViewTicket::route('/{record}'),
        ];
    }
    public static function getRelations(): array
    {
        return [
            \App\Filament\Resources\RelationManagers\TicketOperationalOverridesRelationManager::class,
            \App\Filament\Resources\RelationManagers\TicketWorkOrderEstimatesRelationManager::class,
            \App\Filament\Resources\RelationManagers\TicketWorkOrderMaterialsRelationManager::class,
            \App\Filament\Resources\RelationManagers\TicketWorkOrderMaterialOrdersRelationManager::class,
            \App\Filament\Resources\RelationManagers\TicketExecutionResultsRelationManager::class,
            \App\Filament\Resources\RelationManagers\TicketExecutionProgressRelationManager::class,
            \App\Filament\Resources\RelationManagers\TicketWorkOrderRevisionsRelationManager::class,
            \App\Filament\Resources\RelationManagers\TicketWorkOrderApprovalHistoryRelationManager::class,
            \App\Filament\Resources\RelationManagers\TicketEventsRelationManager::class,
            \App\Filament\Resources\RelationManagers\TicketVisibleAttachmentsRelationManager::class,
            \App\Filament\Resources\RelationManagers\TicketVisibleCommentsRelationManager::class,
            \App\Filament\Resources\RelationManagers\TicketAssetsRelationManager::class,\App\Filament\Resources\RelationManagers\TicketMaintenanceRelationManager::class];
    }
}
