<?php

namespace App\Filament\Pages;

use App\Filament\Resources\TicketResource;
use App\Filament\Widgets\MaintenanceReportStats;
use App\Filament\Widgets\MaintenanceReportUnits;
use App\Filament\Widgets\MaintenanceOverdueTickets;
use App\Models\G001M001Unit;
use App\Services\DataExchange\ResourceDataExchange;
use App\Services\ModuleManager;
use App\Services\WorkOrderBacklogService;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Form;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Illuminate\Database\Eloquent\Builder;

class RingkasanPerawatan extends BaseDashboard
{
    use HasFiltersForm;

    protected static ?string $navigationLabel = 'Ringkasan Perawatan';
    protected static ?string $title = 'Ringkasan Perawatan';
    protected static ?string $navigationGroup = 'Laporan';
    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';
    protected static ?int $navigationSort = 2;

    public static function getRoutePath(): string
    {
        return '/ringkasan-perawatan';
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return app(ModuleManager::class)->enabled('reports')
            && TicketResource::canViewAny()
            && (bool) ($user && ($user->isFacility() || $user->isSarpras() || $user->isAssetManager()));
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function getSubheading(): ?string
    {
        return 'Lihat kondisi pekerjaan, ketepatan waktu hasil, dan laporan yang perlu perhatian dalam kewenangan Anda.';
    }

    public function filtersForm(Form $form): Form
    {
        return $form->schema([
            Section::make('Periode laporan')
                ->description('Tanggal membatasi tiket yang dilaporkan dalam periode pilihan. Angka aktif, terlambat, dan tindak lanjut RKA menunjukkan kondisi saat ini, termasuk laporan lama. Filter unit berlaku untuk semuanya.')
                ->schema([
                    DatePicker::make('start_date')->label('Dari tanggal')
                        ->default(now()->startOfMonth()->toDateString())->native(false),
                    DatePicker::make('end_date')->label('Sampai tanggal')
                        ->default(now()->endOfMonth()->toDateString())->native(false)->afterOrEqual('start_date'),
                    Select::make('unit_id')->label('Unit pelapor')
                        ->options(fn (): array => auth()->user()?->isFacility()
                            ? G001M001Unit::query()->orderBy('name')->pluck('name', 'id')->all() : [])
                        ->searchable()->preload()
                        ->visible(fn (): bool => auth()->user()?->isFacility() ?? false),
                ])->columns(['default' => 1, 'md' => 3])->collapsible(),
        ]);
    }

    public function getWidgets(): array
    {
        return [MaintenanceReportStats::class, MaintenanceReportUnits::class, MaintenanceOverdueTickets::class];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportReport')->label('Ekspor tiket (periode dipilih)')
                ->icon('heroicon-o-arrow-down-tray')
                ->action(fn () => app(ResourceDataExchange::class)->download(
                    TicketResource::class, query: static::reportQuery($this->filters ?? []),
                )),
            Action::make('backlog')->label('Backlog RKA')
                ->icon('heroicon-o-clipboard-document-list')
                ->visible(fn (): bool => static::canAccess() && BacklogRka::canAccess())
                ->url(fn (): string => BacklogRka::getUrl()),
        ];
    }

    /** All report reads retain the ticket resource's actual visibility scope. */
    public static function reportQuery(array $filters = [], bool $period = true): Builder
    {
        abort_unless(static::canAccess(), 403);

        $data = validator($filters, [
            // Non-native Filament DatePicker exposes datetime strings in page filters.
            'start_date' => 'nullable|date_format:Y-m-d,Y-m-d H:i:s',
            'end_date' => 'nullable|date_format:Y-m-d,Y-m-d H:i:s',
            'unit_id' => 'nullable|integer|min:1',
        ])->validate();

        return TicketResource::getEloquentQuery()->whereHas('maintenance')
            ->when(auth()->user()->isFacility() && filled($data['unit_id'] ?? null),
                fn (Builder $query) => $query->where('tickets.g001_m001_unit_id', $data['unit_id']))
            ->when($period && filled($data['start_date'] ?? null),
                fn (Builder $query) => $query->whereDate('tickets.created_at', '>=', substr($data['start_date'], 0, 10)))
            ->when($period && filled($data['end_date'] ?? null),
                fn (Builder $query) => $query->whereDate('tickets.created_at', '<=', substr($data['end_date'], 0, 10)));
    }

    public static function activeQuery(array $filters = []): Builder
    {
        return static::reportQuery($filters, false)->whereNotIn('tickets.status', ['closed', 'cancelled']);
    }

    public static function overdueQuery(array $filters = []): Builder
    {
        return static::activeQuery($filters)
            ->whereHas('maintenance', fn (Builder $query) => $query
                ->whereNull('work_finished_at')->whereNotNull('resolution_due_at')
                ->where('resolution_due_at', '<', now()));
    }

    public static function summary(array $filters = []): array
    {
        $period = static::reportQuery($filters);
        $finished = (clone $period)->where('tickets.status', '!=', 'cancelled')
            ->whereHas('maintenance', fn (Builder $query) => $query
                ->whereNotNull('work_finished_at')->whereNotNull('resolution_due_at'));
        $result = [
            'reported' => (clone $period)->count(),
            'closed' => (clone $period)->where('tickets.status', 'closed')->count(),
            'active' => static::activeQuery($filters)->count(),
            'overdue' => static::overdueQuery($filters)->count(),
            'sla_measured' => (clone $finished)->count(),
            'sla_on_time' => $finished->whereHas('maintenance', fn (Builder $query) => $query
                ->whereColumn('work_finished_at', '<=', 'resolution_due_at'))->count(),
        ];

        // Backlog has a separate existing visibility policy; a ticket role alone
        // must not grant budget data. This is an all-period active count, not a budget.
        if (BacklogRka::canAccess()) {
            $result['backlog'] = app(WorkOrderBacklogService::class)->query(auth()->user())
                ->whereIn('status', ['open', 'submitted', 'review_required'])
                ->when(auth()->user()->isFacility() && filled($filters['unit_id'] ?? null),
                    fn (Builder $query) => $query->whereHas('ticket', fn (Builder $ticket) => $ticket
                        ->where('g001_m001_unit_id', $filters['unit_id'])))
                ->count();
        }

        return $result;
    }
}
