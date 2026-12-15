<?php

namespace App\Filament\Resources\WorkOrderWorkflowResource\Pages;

use App\Filament\Resources\WorkOrderWorkflowResource;
use App\Models\WorkOrderJobTitle;
use App\Models\WorkOrderWorkflow;
use App\Services\WorkOrderWorkflowService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Model;

class CreateWorkflow extends CreateRecord
{
    protected static string $resource = WorkOrderWorkflowResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...parent::getHeaderActions(),
            Action::make('standardV4')
                ->label('Gunakan Alur Standar V4')
                ->icon('heroicon-o-clipboard-document-list')
                ->color('gray')
                ->modalHeading('Siapkan draft alur standar V4')
                ->modalDescription('Pilih tiga jabatan yang berbeda. Sistem akan mengisi tahap supervisor dan manajer, penugasan/pengesahan staf, serta pengadaan, kas, QC dan backlog RKA. Pilihan unit tetap sama. Tahapan dan konfigurasi tersebut akan diganti pada draft ini; belum ada publikasi atau perubahan kewenangan.')
                ->modalSubmitActionLabel('Isi draft')
                ->form([
                    self::presetTitle('staff_title_id', 'Jabatan staf fasilitas'),
                    self::presetTitle('supervisor_title_id', 'Jabatan supervisor')->different('staff_title_id'),
                    self::presetTitle('manager_title_id', 'Jabatan manajer')
                        ->different('staff_title_id')->different('supervisor_title_id'),
                ])
                ->action(function (array $data): void {
                    abort_unless(WorkOrderWorkflowResource::canCreate(), 403);

                    $staff = (int) $data['staff_title_id'];
                    $supervisor = (int) $data['supervisor_title_id'];
                    $manager = (int) $data['manager_title_id'];
                    $titles = [$staff, $supervisor, $manager];
                    if (count(array_unique($titles)) !== 3
                        || WorkOrderJobTitle::query()->whereIn('id', $titles)->where('is_active', true)->count() !== 3) {
                        throw ValidationException::withMessages(['workflow' => 'Pilih tiga jabatan aktif yang berbeda.']);
                    }

                    $this->form->fill(array_replace($this->data ?? [], [
                        'assign_job_title_id' => $staff,
                        'require_initial_assessment' => true,
                        'close_job_title_id' => $staff,
                        'purchase_supervisor_title_id' => $supervisor,
                        'purchase_manager_title_id' => $manager,
                        'material_procurement_v4' => true,
                        'cash_settlement_v4' => true,
                        'execution_qc_v4' => true,
                        'budget_backlog_v4' => true,
                        'steps' => [
                            ['key' => 'start_supervisor', 'label' => 'Persetujuan Supervisor',
                                'checkpoint' => 'start', 'resolver' => 'job_title', 'job_title_id' => $supervisor],
                            ['key' => 'start_manager', 'label' => 'Persetujuan Manajer',
                                'checkpoint' => 'start', 'resolver' => 'job_title', 'job_title_id' => $manager],
                        ],
                    ]));
                }),
        ];
    }

    private static function presetTitle(string $name, string $label): Select
    {
        return Select::make($name)->label($label)
            ->options(fn (): array => WorkOrderJobTitle::query()->where('is_active', true)
                ->orderBy('name')->pluck('name', 'id')->all())
            ->searchable()->preload()->required()
            ->rule(Rule::exists('work_order_job_titles', 'id')->where('is_active', true));
    }

    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data): WorkOrderWorkflow {
            $unit = $data['g001_m001_unit_id'] ?? null;
            $management = $data['g002_m003_item_management_id'] ?? null;
            app(WorkOrderWorkflowService::class)->lockScope($unit, $management);
            $hasDraft = WorkOrderWorkflow::query()
                ->forScope($unit, $management)->where('status', 'draft')->exists();
            if ($hasDraft) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'workflow' => 'Masih ada draft untuk cakupan ini. Sunting draft tersebut terlebih dahulu.',
                ]);
            }
            $data['steps'] = app(WorkOrderWorkflowService::class)->validateSteps($data['steps'] ?? []);
            $data['version'] = (int) WorkOrderWorkflow::query()->forScope($unit, $management)->max('version') + 1;
            $data['status'] = 'draft';
            $data['created_by'] = auth()->id();
            return WorkOrderWorkflow::query()->create($data);
        }, 3);
    }
}
