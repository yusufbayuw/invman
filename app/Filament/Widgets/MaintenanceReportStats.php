<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\BacklogRka;
use App\Filament\Pages\RingkasanPerawatan;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class MaintenanceReportStats extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    protected int|string|array $columnSpan = 'full';
    protected static bool $isLazy = false;
    protected static ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return RingkasanPerawatan::canAccess();
    }

    protected function getStats(): array
    {
        $data = RingkasanPerawatan::summary($this->filters ?? []);
        $stats = [
            Stat::make('Laporan Masuk', $data['reported'])->description('Tiket perawatan pada periode pilihan'),
            Stat::make('Ditutup', $data['closed'])->description('Dari laporan periode pilihan; termasuk tanpa perbaikan')->color('success'),
            Stat::make('Tiket Aktif', $data['active'])->description('Seluruh periode, termasuk menunggu QC')->color('info'),
            Stat::make('Pekerjaan Terlambat', $data['overdue'])->description('Seluruh periode; hasil belum dicatat dan tenggat terlewati')
                ->color($data['overdue'] > 0 ? 'danger' : 'success'),
            Stat::make('Hasil Tepat Waktu', $data['sla_measured'] > 0
                ? number_format(100 * $data['sla_on_time'] / $data['sla_measured'], 0, ',', '.').'%' : 'Belum ada data')
                ->description($data['sla_on_time'].' dari '.$data['sla_measured'].' tiket dengan tenggat dan hasil tercatat'),
        ];

        if (array_key_exists('backlog', $data)) {
            $stats[] = Stat::make('Tindak Lanjut RKA', $data['backlog'])
                ->description('Terbuka, diajukan, atau perlu rekonsiliasi; bukan anggaran disetujui')
                ->url(BacklogRka::getUrl())->color('warning');
        }

        return $stats;
    }
}
