<?php

namespace App\Filament\Actions;

use App\Filament\Resources\RelationManagers\ResourceRelationManager;
use App\Services\DataExchange\ResourceDataExchange;
use App\Services\DataExchange\XlsxDataFile;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Export the existing authorized table, not a new unrestricted model query. */
final class ScopedTableExport
{
    public static function action(): Action
    {
        return Action::make('exportScopedTable')
            ->label('Ekspor Excel (.xlsx)')
            ->icon('heroicon-o-arrow-down-tray')
            ->authorize(fn ($livewire): bool => self::allowed($livewire))
            ->action(fn ($livewire) => self::download($livewire));
    }

    private static function allowed(object $livewire): bool
    {
        if (! auth()->user()?->is_enabled) {
            return false;
        }
        if ($livewire instanceof RelationManager) {
            $owner = $livewire->getOwnerRecord()->fresh();

            return $owner !== null && $livewire::canViewForRecord($owner, $livewire->getPageClass());
        }

        return method_exists($livewire, 'canAccess') && $livewire::canAccess();
    }

    public static function download(object $livewire): StreamedResponse
    {
        abort_unless(self::allowed($livewire), 403);
        $query = $livewire->getFilteredSortedTableQuery();
        if ($livewire instanceof ResourceRelationManager) {
            // The resource exporter intersects the related query with its scope
            // and checks the related record's own policy.
            return app(ResourceDataExchange::class)->download($livewire::relatedResource(), query: $query);
        }

        // Export only columns already readable on this page. Do not infer raw
        // model fields, include hidden state, storage paths, or secrets.
        $columns = array_values(array_filter($livewire->getTable()->getVisibleColumns(),
            fn ($column): bool => $column instanceof TextColumn
                && ! preg_match('/password|token|secret|signature|(?:^|[._])(?:path|disk|hash|sha256)(?:$|[._])|candidate_user_ids/i', $column->getName())));
        abort_if($columns === [], 403);
        $headers = array_map(fn (TextColumn $column): string => (string) $column->getLabel(), $columns);
        $rows = (function () use ($query, $columns): \Generator {
            foreach ($query->lazy(200) as $record) {
                // Owner and per-row table scopes are the same ones used for display.
                yield array_map(function (TextColumn $column) use ($record) {
                    $column = (clone $column)->record($record)->limit(null)->words(null);
                    if (! $column->isVisible()) {
                        return null;
                    }
                    $state = $column->getState();
                    if ($state === null || $state === []) {
                        return null;
                    }
                    $format = static function ($value) use ($column) {
                        $value = $column->formatState($value);
                        if ($value instanceof Htmlable) {
                            return html_entity_decode(strip_tags($value->toHtml()), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        }
                        if ($value instanceof \BackedEnum) {
                            return $value->value;
                        }

                        return is_scalar($value) || $value === null ? $value : (string) $value;
                    };

                    return is_array($state) ? implode('; ', array_map($format, $state)) : $format($state);
                }, $columns);
            }
        })();

        return app(XlsxDataFile::class)->download(Str::kebab(class_basename($livewire)).'.xlsx', $headers, $rows);
    }
}
