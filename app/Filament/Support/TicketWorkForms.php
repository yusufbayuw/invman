<?php

namespace App\Filament\Support;

use App\Services\TicketAttachmentSecurity;
use Filament\Forms;

final class TicketWorkForms
{
    public const DECISIONS = [
        'repair' => 'Diperbaiki',
        'replace' => 'Rekomendasi penggantian',
        'not_repairable' => 'Tidak dapat diperbaiki',
        'defer' => 'Penanganan ditunda',
    ];

    public static function attachments(string $label): Forms\Components\FileUpload
    {
        return Forms\Components\FileUpload::make('files')->label($label)
            ->multiple()->maxFiles(3)->maxSize(5120)
            ->acceptedFileTypes(['image/jpeg', 'image/png', 'application/pdf'])
            ->disk('local')->visibility('private')
            ->directory(fn (): string => TicketAttachmentSecurity::uploadDirectory(auth()->user()))
            // Persisted previews must go through the ticket attachment controller.
            ->getUploadedFileUsing(static fn (): ?array => null);
    }

    public static function handlingPlan(): array
    {
        return [
            Forms\Components\Select::make('decision')->label('Keputusan')->required()->live()
                ->options(self::DECISIONS)
                ->helperText('Tidak diperbaiki/diganti menempuh konfirmasi pelapor dan pengesahan administratif.'),
            Forms\Components\Select::make('execution_mode')->label('Pelaksana perbaikan')
                ->options([
                    'internal' => 'Teknisi internal',
                    'external' => 'Servis pihak ketiga',
                    'hybrid' => 'Gabungan internal dan pihak ketiga',
                ])->live()
                ->visible(fn (Forms\Get $get): bool => $get('decision') === 'repair')
                ->required(fn (Forms\Get $get): bool => $get('decision') === 'repair'),
            Forms\Components\TextInput::make('vendor_name')->label('Nama penyedia servis')->maxLength(200)
                ->visible(fn (Forms\Get $get): bool => $get('decision') === 'repair'
                    && in_array($get('execution_mode'), ['external', 'hybrid'], true))
                ->required(fn (Forms\Get $get): bool => $get('decision') === 'repair'
                    && in_array($get('execution_mode'), ['external', 'hybrid'], true)),
            Forms\Components\Textarea::make('vendor_scope')->label('Lingkup pekerjaan vendor')
                ->minLength(10)->maxLength(5000)
                ->visible(fn (Forms\Get $get): bool => $get('decision') === 'repair'
                    && in_array($get('execution_mode'), ['external', 'hybrid'], true))
                ->required(fn (Forms\Get $get): bool => $get('decision') === 'repair'
                    && in_array($get('execution_mode'), ['external', 'hybrid'], true)),
            Forms\Components\Textarea::make('reason')->label('Diagnosis dan alasan keputusan')
                ->required()->minLength(10)->maxLength(2000),
        ];
    }

    public static function progress(): array
    {
        return [
            Forms\Components\Hidden::make('execution_version')->required(),
            Forms\Components\Hidden::make('submission_key')->required(),
            Forms\Components\TextInput::make('percent')->label('Progres (%)')->required()->integer()->minValue(0)->maxValue(99),
            Forms\Components\Textarea::make('notes')->label('Pekerjaan yang sudah dilakukan / hambatan')->required()->minLength(5)->maxLength(2000),
        ];
    }

    public static function finishFor(\App\Models\Ticket $ticket): array
    {
        $fields = self::finish();
        if (! $ticket->executionQcEnabled()) {
            return $fields;
        }
        foreach ($fields as $field) {
            if ($field->getName() === 'materials') {
                $field->hidden()->dehydrated(false);
            }
        }

        return [
            Forms\Components\Hidden::make('execution_version')->required()
                ->default(fn () => app(\App\Services\WorkOrderExecutionService::class)->version($ticket)),
            ...$fields,
            Forms\Components\Placeholder::make('material_reconciliation_hint')->label('Pertanggungjawaban material')
                ->content('Catat material terpakai dan kembalikan sisa melalui tab Kebutuhan Material sebelum mengirim hasil. Data diambil dari ledger, bukan diketik ulang.'),
            self::attachments('Bukti hasil pekerjaan (wajib)')
                ->directory(fn () => \App\Services\WorkOrderExecutionService::evidenceDirectory(auth()->user()))
                ->required()->helperText('JPG/PNG/PDF maksimal 5 MB per berkas, maksimal tiga. Gunakan bukti baru pada setiap versi hasil.'),
        ];
    }

    /** Reused by the technician workspace and the existing ticket detail action. */
    public static function finish(): array
    {
        return [
            Forms\Components\Textarea::make('diagnosis')
                ->label('Diagnosis / penyebab masalah')
                ->helperText('Apa penyebab kerusakan yang ditemukan?')
                ->required()->minLength(5)->maxLength(10000)->rows(3),
            Forms\Components\Textarea::make('actions')
                ->label('Pekerjaan yang dilakukan')
                ->helperText('Tuliskan perbaikan dan hasil pemeriksaan. Unggah foto melalui aksi Bukti Foto Kerja.')
                ->required()->minLength(5)->maxLength(10000)->rows(3),
            Forms\Components\Repeater::make('materials')
                ->label('Material / suku cadang (opsional)')
                ->schema([
                    Forms\Components\TextInput::make('name')->label('Nama material')
                        ->required()->maxLength(200),
                    Forms\Components\TextInput::make('quantity')->label('Jumlah')
                        ->numeric()->gt(0)->required(),
                    Forms\Components\TextInput::make('unit')->label('Satuan')
                        ->default('pcs')->required()->maxLength(25),
                ])->columns(3)->maxItems(30)->default([])->addActionLabel('Tambah Material'),
            Forms\Components\Select::make('outcome')
                ->label('Hasil pekerjaan')->required()->native(false)
                ->options([
                    'complete' => 'Selesai Sempurna',
                    'temporary' => 'Perbaikan Sementara',
                    'unrepairable' => 'Tidak Dapat Diperbaiki',
                ])->helperText('Hasil pekerjaan tetap memerlukan verifikasi pelapor dan pengesahan fasilitas.'),
        ];
    }
}
