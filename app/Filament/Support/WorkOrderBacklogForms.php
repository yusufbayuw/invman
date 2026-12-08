<?php

namespace App\Filament\Support;

use App\Services\WorkOrderBacklogService;
use Filament\Forms;

final class WorkOrderBacklogForms
{
    public static function review(): array
    {
        return [
            Forms\Components\Hidden::make('source_key')->required(),
            Forms\Components\Hidden::make('expected_version')->required(),
            Forms\Components\Section::make('Pemeriksaan anggaran (manual)')->schema([
                Forms\Components\TextInput::make('budget_year')->label('Tahun anggaran yang diperiksa')->required()->integer()
                    ->minValue(fn () => now()->year)->maxValue(fn () => now()->year + 10),
                Forms\Components\Select::make('availability')->label('Ketersediaan anggaran')
                    ->options(WorkOrderBacklogService::AVAILABILITY)->required()->live(),
                Forms\Components\TextInput::make('estimate_idr')->label('Estimasi biaya (Rp)')
                    ->regex('/^[1-9][0-9]{0,11}$/D')
                    ->required(fn (Forms\Get $get) => $get('availability') !== 'unknown')
                    ->helperText('Kosong jika belum ada estimasi; jangan mengarang nominal.'),
                Forms\Components\TextInput::make('available_idr')->label('Dana terkonfirmasi tersedia (Rp)')
                    ->regex('/^(0|[1-9][0-9]{0,11})$/D')
                    ->visible(fn (Forms\Get $get) => $get('availability') !== 'unknown')
                    ->required(fn (Forms\Get $get) => $get('availability') !== 'unknown')
                    ->dehydrated(fn (Forms\Get $get) => $get('availability') !== 'unknown'),
                Forms\Components\TextInput::make('reference')->label('Kode RKA / referensi pemeriksaan')
                    ->maxLength(255)->required(fn (Forms\Get $get) => $get('availability') !== 'unknown')
                    ->columnSpanFull(),
                Forms\Components\Textarea::make('budget_notes')->label('Dasar pemeriksaan / alasan belum terkonfirmasi')
                    ->required()->minLength(10)->maxLength(2000)->columnSpanFull(),
            ])->columns(2),
            Forms\Components\Section::make('Usulan tindak lanjut')->schema([
                Forms\Components\TextInput::make('target_year')->label('Tahun usulan RKA')->required()->integer()
                    ->minValue(fn () => now()->year)->maxValue(fn () => now()->year + 10),
                Forms\Components\Select::make('risk')->label('Risiko jika tidak ditangani')->options(WorkOrderBacklogService::RISKS)->required(),
                Forms\Components\DatePicker::make('due_on')->label('Batas tinjauan tindak lanjut')
                    ->format('Y-m-d')->minDate(fn () => today())->required(),
                Forms\Components\Textarea::make('recommendation')->label('Rekomendasi dan langkah berikutnya')->required()
                    ->minLength(10)->maxLength(5000)->columnSpanFull(),
                Forms\Components\Placeholder::make('owner_hint')->label('Penanggung jawab')->content(fn () => auth()->user()?->name ?? '-'),
            ])->columns(2),
        ];
    }

    public static function transition(string $action): array
    {
        return [
            Forms\Components\Hidden::make('expected_version')->required(),
            ...($action === 'carry' ? [
                Forms\Components\TextInput::make('target_year')->label('Tahun usulan berikutnya')->required()->integer()
                    ->minValue(fn () => now()->year)->maxValue(fn () => now()->year + 10),
                Forms\Components\DatePicker::make('due_on')->label('Batas tinjauan baru')
                    ->format('Y-m-d')->minDate(fn () => today())->required(),
            ] : []),
            ...(in_array($action, ['submit', 'withdraw', 'complete'], true) ? [
                Forms\Components\TextInput::make('reference')->label(match ($action) {
                    'submit' => 'Referensi pengajuan RKA sebenarnya',
                    'withdraw' => 'Referensi penarikan / rekonsiliasi eksternal',
                    'complete' => 'Referensi bukti tindak lanjut selesai',
                })->required()->minLength(3)->maxLength(255),
            ] : []),
            Forms\Components\Textarea::make('notes')->label('Catatan dan alasan')->required()->minLength(10)->maxLength(2000),
        ];
    }
}
