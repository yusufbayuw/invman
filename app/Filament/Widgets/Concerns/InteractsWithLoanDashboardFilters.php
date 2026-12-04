<?php

namespace App\Filament\Widgets\Concerns;

use App\Models\G004M008Activity;
use App\Services\LoanVisibility;
use Illuminate\Database\Eloquent\Builder;

trait InteractsWithLoanDashboardFilters
{
    public static function canView(): bool
    {
        return app(\App\Services\ModuleManager::class)->enabled('reports') && app(\App\Services\ModuleManager::class)->anyLoanTypeEnabled();
    }

    protected function loanQuery(): Builder
    {
        $startDate = $this->filters['start_date'] ?? null;
        $endDate = $this->filters['end_date'] ?? null;
        $status = $this->filters['status'] ?? null;
        $unitId = auth()->user()?->isSarpras()
            ? auth()->user()->g001_m001_unit_id
            : ($this->filters['unit_id'] ?? null);

        return app(LoanVisibility::class)->activities(G004M008Activity::query(), auth()->user())
            ->when(! static::canView(), fn (Builder $query): Builder => $query->whereRaw('1 = 0'))
            ->when($unitId, fn (Builder $query, $unitId): Builder => $query->where('g001_m001_unit_id', $unitId))
            ->when($status, fn (Builder $query, $status): Builder => $query->where('status', $status))
            ->when($startDate, fn (Builder $query, $date): Builder => $query->whereDate('end_time', '>=', $date))
            ->when($endDate, fn (Builder $query, $date): Builder => $query->whereDate('start_time', '<=', $date));
    }
}
