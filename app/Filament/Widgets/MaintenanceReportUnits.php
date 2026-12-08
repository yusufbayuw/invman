<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\RingkasanPerawatan;
use App\Models\G001M001Unit;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

class MaintenanceReportUnits extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?string $heading = 'Laporan per Unit';
    protected static ?string $description = 'Maksimal 10 unit pelapor dengan jumlah tiket terbanyak pada periode pilihan, termasuk tiket dibatalkan.';
    protected int|string|array $columnSpan = 'full';
    protected static ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return RingkasanPerawatan::canAccess();
    }

    protected function getData(): array
    {
        $rows = RingkasanPerawatan::reportQuery($this->filters ?? [])
            ->selectRaw('tickets.g001_m001_unit_id as unit_id, COUNT(*) as total')
            ->groupBy('tickets.g001_m001_unit_id')->orderByDesc('total')->orderBy('unit_id')->limit(10)->get();
        $names = G001M001Unit::query()->whereIn('id', $rows->pluck('unit_id')->filter()->all())->pluck('name', 'id');

        return [
            'datasets' => [[
                'label' => 'Jumlah laporan',
                'data' => $rows->map(fn ($row): int => (int) $row->total)->all(),
            ]],
            'labels' => $rows->map(fn ($row): string => $names->get($row->unit_id, 'Tanpa unit'))->all(),
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
