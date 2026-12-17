<?php

namespace App\Filament\Resources\TicketResource\Pages;

use App\Filament\Resources\TicketResource;
use App\Services\TicketService;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateTicket extends CreateRecord
{
    protected static string $resource = TicketResource::class;

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Kirim Laporan');
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Laporan kerusakan berhasil dikirim';
    }

    protected function getCancelFormAction(): Action
    {
        return parent::getCancelFormAction()->url(TicketResource::getUrl('index'));
    }

    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();
        $reporterId = $data['on_behalf_of'] ?? null;
        return $actor->isFacility() && filled($reporterId)
            ? app(TicketService::class)->openOnBehalf(
                $actor, \App\Models\User::query()->findOrFail((int) $reporterId),
                $data, (string) ($data['override_reason'] ?? ''),
            )
            : app(TicketService::class)->open($actor, $data);
    }
}
