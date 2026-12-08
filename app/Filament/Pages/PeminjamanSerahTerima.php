<?php

namespace App\Filament\Pages;

use App\Enums\ReservationStatus;
use App\Models\G005M009ItemReservation;
use App\Services\LoanHandoverQrService;
use App\Services\LoanCheckoutService;
use App\Services\LoanRequestService;
use Filament\Actions;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Model;

class PeminjamanSerahTerima extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-qr-code';

    protected static ?string $navigationGroup = 'Peminjaman';

    protected static ?string $navigationLabel = 'Serah Terima QR';

    protected static ?string $title = 'Serah Terima dan Pengembalian';

    protected static bool $shouldRegisterNavigation = false;

    protected static string $view = 'filament.pages.peminjaman-serah-terima';

    public string $type = '';

    public string $reservationId = '';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return app(\App\Services\ModuleManager::class)->anyLoanTypeEnabled() && (bool) ($user && ($user->isFacility() || $user->isSarpras() || $user->isAssetManager()));
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->type = is_string(request()->query('type')) ? request()->query('type') : '';
        $this->reservationId = is_string(request()->query('reservation')) ? request()->query('reservation') : '';

        $reservation = $this->reservation();
        $this->form->fill($this->initialCheckoutOrReturn($reservation));
    }

    private function reservation(): Model
    {
        $qr = app(LoanHandoverQrService::class);
        $reservation = $qr->resolve($this->type, $this->reservationId);

        abort_unless($qr->canView(auth()->user(), $reservation), 404);

        return $reservation;
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Pemeriksaan Awal saat Penyerahan')
                ->description('Pengelola mencatat kondisi sebelum aset dipinjam. Peminjam mengonfirmasi penerimaan melalui QR.')
                ->schema($this->checkoutFields())
                ->visible(fn (): bool => $this->canBeginCheckout())
                ->columns(2),
            Forms\Components\Section::make('Kondisi saat pengembalian')
                ->description('Periksa kondisi fisik; informasi ini tersimpan dalam histori serah-terima.')
                ->schema($this->returnFields())
                ->visible(fn (): bool => $this->canBeginReturn())
                ->columns(2),
        ])->statePath('data');
    }

    /** @return array<int, Forms\Components\Component> */
    private function returnFields(): array
    {
        $common = [
            Forms\Components\FileUpload::make('proof_path')
                ->label('Bukti serah-terima (opsional)')
                ->disk('local')->visibility('private')->directory('loan-return-receipts')
                ->maxSize(5120),
            Forms\Components\Textarea::make('receipt_notes')
                ->label('Catatan serah-terima')
                ->columnSpanFull(),
        ];

        if ($this->type === 'item' && ! ($this->reservation() instanceof G005M009ItemReservation && $this->reservation()->item?->isBulk())) {
            return [
                Forms\Components\Repeater::make('instances')
                    ->label('Kondisi setiap barang satuan')
                    ->schema([
                        Forms\Components\Hidden::make('item_instance_id'),
                        Forms\Components\TextInput::make('instance_label')
                            ->label('Kode / nama')->disabled()->dehydrated(false),
                        Forms\Components\Toggle::make('is_ok')
                            ->label('Kondisi baik')->default(true)->live(),
                        Forms\Components\Textarea::make('notes')
                            ->label('Catatan kondisi')
                            ->required(fn (Forms\Get $get): bool => ! $get('is_ok')),
                        Forms\Components\FileUpload::make('photo')
                            ->label('Foto kondisi')->image()
                            ->disk('local')->visibility('private')->directory('loan-return-checklists')->maxSize(5120),
                    ])
                    ->addable(false)->deletable(false)->reorderable(false)
                    ->columns(2)->columnSpanFull(),
                ...$common,
            ];
        }

        return [
            Forms\Components\Toggle::make('is_ok')
                ->label('Aset dalam kondisi baik')->default(true)->live(),
            Forms\Components\Textarea::make('notes')
                ->label('Catatan kondisi')
                ->required(fn (Forms\Get $get): bool => ! $get('is_ok')),
            Forms\Components\FileUpload::make('photo')
                ->label('Foto kondisi')->image()
                ->disk('local')->visibility('private')->directory('loan-return-checklists')->maxSize(5120),
            ...($this->type === 'vehicle' ? [
                Forms\Components\TextInput::make('return_odometer')
                    ->label('Kilometer akhir (opsional)')->integer()->minValue(0),
            ] : []),
            ...$common,
        ];
    }

    /** @return array<int, Forms\Components\Component> */
    private function checkoutFields(): array
    {
        $common = [
            Forms\Components\FileUpload::make('proof_path')
                ->label('Bukti kondisi/serah-terima (opsional)')
                ->disk('local')->visibility('private')->directory('loan-checkout-receipts')->maxSize(5120),
            Forms\Components\Textarea::make('receipt_notes')
                ->label('Catatan penyerahan awal')->maxLength(2000)->columnSpanFull(),
        ];

        if ($this->type === 'item' && ! ($this->reservation() instanceof G005M009ItemReservation && $this->reservation()->item?->isBulk())) {
            return [
                Forms\Components\Repeater::make('instances')
                    ->label('Kondisi setiap barang satuan')
                    ->schema([
                        Forms\Components\Hidden::make('item_instance_id'),
                        Forms\Components\TextInput::make('instance_label')
                            ->label('Kode / nama')->disabled()->dehydrated(false),
                        Forms\Components\Toggle::make('is_ok')
                            ->label('Kondisi baik')->default(true)->live(),
                        Forms\Components\Textarea::make('notes')
                            ->label('Catatan kondisi')
                            ->required(fn (Forms\Get $get): bool => ! $get('is_ok')),
                        Forms\Components\FileUpload::make('photo')
                            ->label('Foto kondisi')->image()
                            ->disk('local')->visibility('private')->directory('loan-checkout-checklists')->maxSize(5120),
                    ])
                    ->addable(false)->deletable(false)->reorderable(false)
                    ->columns(2)->columnSpanFull(),
                ...$common,
            ];
        }

        return [
            Forms\Components\Toggle::make('is_ok')
                ->label('Aset dalam kondisi baik')->default(true)->live(),
            Forms\Components\Textarea::make('notes')
                ->label('Catatan kondisi awal')
                ->required(fn (Forms\Get $get): bool => ! $get('is_ok')),
            Forms\Components\FileUpload::make('photo')
                ->label('Foto kondisi awal')->image()
                ->disk('local')->visibility('private')->directory('loan-checkout-checklists')->maxSize(5120),
            ...($this->type === 'vehicle' ? [
                Forms\Components\TextInput::make('checkout_odometer')
                    ->label('Kilometer awal (opsional)')
                    ->integer()->minValue(0),
            ] : []),
            ...$common,
        ];
    }

    private function initialCheckoutOrReturn(Model $reservation): array
    {
        if ($reservation->status === ReservationStatus::Approved->value) {
            return $reservation instanceof G005M009ItemReservation
                ? ['instances' => app(LoanCheckoutService::class)->instanceOptions($reservation)]
                : ['is_ok' => true];
        }

        return $this->initialChecklist($reservation);
    }

    private function canBeginCheckout(): bool
    {
        $reservation = $this->reservation();

        return $reservation->status === ReservationStatus::Approved->value
            && auth()->user()?->managesReservation($reservation)
            && ! $reservation->outboundReceipt()->exists();
    }

    public function submitCheckout(): void
    {
        abort_unless($this->canBeginCheckout(), 403);

        app(LoanCheckoutService::class)->begin(
            $this->type, $this->reservationId, $this->form->getState(),
        );

        Notification::make()
            ->title('Kondisi awal dicatat; menunggu peminjam menerima')
            ->success()->send();
    }

    /** @return array<string, mixed> */
    private function initialChecklist(Model $reservation): array
    {
        if (! $reservation instanceof G005M009ItemReservation || $reservation->item?->isBulk()) {
            return ['is_ok' => true];
        }

        return ['instances' => $reservation->item_reservation_detail()
            ->with('item_instance')->get()->map(fn ($detail): array => [
                'item_instance_id' => $detail->g002_m015_item_instance_id,
                'instance_label' => $detail->item_instance?->code ?: ($detail->item_instance?->name ?? '#'.$detail->g002_m015_item_instance_id),
                'is_ok' => true,
            ])->all()];
    }

    private function canBeginReturn(): bool
    {
        $reservation = $this->reservation();
        $service = app(LoanRequestService::class);

        return $service->canRecordManagedReturn($reservation) || $service->canRequestReservationReturn($reservation);
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('confirmReturn')
                ->label('Konfirmasi Pengembalian')
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->visible(fn (): bool => $this->canConfirmReturn())
                ->requiresConfirmation()
                ->modalDescription('Pastikan kondisi fisik dan bukti pengembalian telah diperiksa. Konfirmasi memerlukan pihak kedua.')
                ->action(function (): void {
                    $reservation = $this->reservation();
                    app(LoanRequestService::class)->confirmReturn($this->type, (string) $reservation->getKey());
                    Notification::make()->title('Pengembalian berhasil dikonfirmasi')->success()->send();
                }),
            Actions\Action::make('downloadHandoverPdf')
                ->label('Lihat Bukti PDF')
                ->icon('heroicon-o-eye')
                ->color('gray')
                ->modalHeading('Pratinjau Bukti Serah-Terima')
                ->modalWidth('7xl')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Tutup')
                ->modalContent(fn () => view('filament.components.pdf-preview-modal', [
                    'title' => 'Bukti Serah-Terima',
                    'previewUrl' => route('loans.handover.pdf', [
                        'type' => $this->type,
                        'reservation' => $this->reservation()->getKey(),
                        'preview' => 1,
                    ]),
                    'downloadUrl' => route('loans.handover.pdf', [
                        'type' => $this->type,
                        'reservation' => $this->reservation()->getKey(),
                    ]),
                ])),
            Actions\Action::make('confirmCheckout')
                ->label('Konfirmasi Penerimaan')
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->visible(fn (): bool => app(LoanCheckoutService::class)
                    ->canConfirm($this->reservation()))
                ->requiresConfirmation()
                ->modalDescription('Saya telah menerima dan memeriksa aset sesuai kondisi awal yang dicatat pengelola.')
                ->action(function (): void {
                    app(LoanCheckoutService::class)->confirm($this->type, $this->reservationId);
                    Notification::make()->title('Aset telah diterima; status Sedang Dipakai')->success()->send();
                    $this->form->fill($this->initialCheckoutOrReturn($this->reservation()));
                }),
            Actions\Action::make('checkoutFallback')
                ->label('Penyerahan Khusus')
                ->icon('heroicon-o-exclamation-triangle')
                ->color('warning')
                ->visible(fn (): bool => $this->reservation()->status === ReservationStatus::Approved->value
                    && $this->reservation()->outboundReceipt?->manager_confirmed_at !== null
                    && (auth()->user()?->managesReservation($this->reservation()) ?? false))
                ->requiresConfirmation()
                ->modalDescription('Catat kondisi awal terlebih dahulu. Pengecualian hanya menggantikan konfirmasi peminjam; alasan disimpan permanen.')
                ->form([
                    Forms\Components\Textarea::make('reason')
                        ->label('Alasan pengecualian')
                        ->required()->minLength(10)->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    app(LoanCheckoutService::class)->fallback($this->type, $this->reservationId, $data);
                    Notification::make()->title('Penyerahan khusus dicatat dengan alasan')->warning()->send();
                }),
            Actions\ActionGroup::make([
                Actions\Action::make('overrideReturn')
                    ->label('Override Konfirmasi Pengembalian')
                    ->icon('heroicon-o-shield-exclamation')
                    ->color('warning')
                    ->visible(function (): bool {
                        $reservation = $this->reservation();
                        $actor = auth()->user();
                        return $actor !== null
                            && $reservation->status === ReservationStatus::ReturnRequested->value
                            && $reservation->returnReceipt !== null
                            && $reservation->returnChecklists()->exists()
                            && $actor->managesReservation($reservation)
                            && app(\App\Services\HierarchyOverrideService::class)->can(
                                $actor, $reservation->activity?->user,
                                $reservation->activity?->g001_m001_unit_id,
                            );
                    })
                    ->modalDescription('Tindakan ini menuntaskan administrasi pengembalian tanpa memalsukan konfirmasi peminjam. Checklist fisik dan alasan wajib tersedia.')
                    ->form([
                        Forms\Components\Textarea::make('reason')->label('Alasan override dan hasil pemeriksaan fisik')
                            ->required()->minLength(10)->maxLength(2000),
                    ])
                    ->action(function (array $data): void {
                        app(LoanRequestService::class)->confirmReturnOverride(
                            $this->type, $this->reservationId, auth()->user(), $data['reason'],
                        );
                        Notification::make()->title('Pengembalian dengan override tercatat')->warning()->send();
                    }),
            ])
                ->label('Tindakan lainnya')
                ->button()
                ->outlined()
                ->color('gray'),
        ];
    }

    public function submitReturn(): void
    {
        $reservation = $this->reservation();
        $service = app(LoanRequestService::class);

        if ($service->canRecordManagedReturn($reservation)) {
            $service->completeManagedReturn($this->type, (string) $reservation->getKey(), $this->form->getState());
        } elseif ($service->canRequestReservationReturn($reservation)) {
            $service->requestReservationReturn($this->type, (string) $reservation->getKey(), $this->form->getState());
        } else {
            abort(403);
        }

        Notification::make()
            ->title('Pengembalian dicatat; menunggu konfirmasi pihak kedua')
            ->success()->send();
    }

    private function canConfirmReturn(?Model $reservation = null): bool
    {
        return app(LoanRequestService::class)->canConfirmReturn($reservation ?? $this->reservation());
    }

    private function nextReturnRole(Model $reservation): ?string
    {
        $receipt = $reservation->returnReceipt;

        if ($reservation->status !== ReservationStatus::ReturnRequested->value || ! $receipt || $receipt->completed_at !== null) {
            return null;
        }

        if ($receipt->borrower_confirmed_at !== null && $receipt->manager_confirmed_at === null) {
            return 'Pengelola aset';
        }

        if ($receipt->manager_confirmed_at !== null && $receipt->borrower_confirmed_at === null) {
            return 'Peminjam (unit pemohon)';
        }

        return null;
    }

    protected function getViewData(): array
    {
        $reservation = $this->reservation();
        $qr = app(LoanHandoverQrService::class);
        $nextReturnRole = $this->nextReturnRole($reservation);

        return [
            'record' => $reservation,
            'assetName' => $qr->assetName($this->type, $reservation),
            'qrImage' => $qr->pngDataUri($this->type, $reservation),
            'scanUrl' => $qr->signedScanUrl($this->type, $reservation),
            'canBeginReturn' => $this->canBeginReturn(),
            'canBeginCheckout' => $this->canBeginCheckout(),
            'outboundReceipt' => $reservation->outboundReceipt,
            'nextReturnRole' => $nextReturnRole,
            'canConfirmReturn' => $nextReturnRole !== null && $this->canConfirmReturn($reservation),
            'statusLabel' => ReservationStatus::tryFrom($reservation->status)?->label() ?? $reservation->status,
        ];
    }
}
