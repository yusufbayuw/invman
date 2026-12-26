<?php

namespace Tests\Feature;

use App\Filament\Pages\PersetujuanPengadaan;
use App\Filament\Resources\RelationManagers\TicketWorkOrderMaterialOrdersRelationManager;
use App\Filament\Resources\RelationManagers\TicketWorkOrderMaterialsRelationManager;
use App\Filament\Resources\TicketResource;
use App\Filament\Resources\TicketResource\Pages\ViewTicket;
use App\Models\G001M001Unit;
use App\Models\G002M003ItemManagement;
use App\Models\Ticket;
use App\Models\TicketCategory;
use App\Models\TicketTeamMember;
use App\Models\User;
use App\Models\WorkOrderAssignment;
use App\Models\WorkOrderJobTitle;
use App\Models\WorkOrderWorkflow;
use App\Services\ModuleManager;
use App\Services\TicketMaintenanceService;
use App\Services\TicketService;
use App\Services\WorkOrderMaterialsService;
use App\Services\WorkOrderWorkflowService;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class WorkOrderProcurementV4Test extends TestCase
{
    use RefreshDatabase;

    private WorkOrderMaterialsService $materials;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->materials = app(WorkOrderMaterialsService::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function fixture(bool $publish = true, bool $cash = false, bool $execution = false, bool $budget = false): array
    {
        $unit = G001M001Unit::query()->create(['name' => 'Unit Material']);
        $reporter = User::factory()->create(['g001_m001_unit_id' => $unit->id]);
        $reporter->assignRole(config('role.sarpras'));
        $admin = User::factory()->create();
        $admin->assignRole(config('role.admin'));
        $team = User::factory()->create(['g001_m001_unit_id' => $unit->id]);
        TicketTeamMember::query()->create([
            'user_id' => $team->id, 'team_name' => 'Tim Bangunan', 'team_type' => 'field',
            'position' => 'lead', 'is_active' => true,
        ]);

        $titles = [];
        $actors = [];
        foreach (['staff', 'supervisor', 'manager'] as $role) {
            $titles[$role] = $title = WorkOrderJobTitle::query()->create(['name' => 'Jabatan uji '.$role]);
            $actors[$role] = User::factory()->create();
            $this->grant($actors[$role], $title, $unit);
        }
        $actors['staff']->assignRole(config('role.fasilitas'));
        $steps = [];
        foreach (['supervisor', 'manager'] as $stage) {
            $steps[] = ['key' => 'start_'.$stage, 'label' => 'Awal '.$stage, 'checkpoint' => 'start',
                'resolver' => 'job_title', 'job_title_id' => $titles[$stage]->id];
        }
        $workflow = WorkOrderWorkflow::query()->create([
            'g001_m001_unit_id' => $unit->id, 'created_by' => $admin->id, 'version' => 1, 'status' => 'draft',
            'assign_job_title_id' => $titles['staff']->id, 'material_procurement_v4' => true, 'cash_settlement_v4' => $cash, 'execution_qc_v4' => $execution, 'budget_backlog_v4' => $budget,
            'purchase_supervisor_title_id' => $titles['supervisor']->id, 'purchase_manager_title_id' => $titles['manager']->id,
            'steps' => $steps,
        ]);
        if ($publish) {
            app(WorkOrderWorkflowService::class)->publish($workflow, $admin);
        }

        return $actors + compact('unit', 'reporter', 'admin', 'team', 'titles', 'workflow', 'steps');
    }

    private function grant(User $actor, WorkOrderJobTitle $title, G001M001Unit $unit, ?G002M003ItemManagement $group = null): WorkOrderAssignment
    {
        return WorkOrderAssignment::query()->create([
            'user_id' => $actor->id, 'work_order_job_title_id' => $title->id,
            'g001_m001_unit_id' => $unit->id, 'g002_m003_item_management_id' => $group?->id,
        ]);
    }

    private function open(User $reporter): Ticket
    {
        return app(TicketService::class)->open($reporter, [
            'ticket_category_id' => TicketCategory::query()->where('slug', 'maintenance_building')->firstOrFail()->id,
            'location' => 'Ruang kelas', 'description' => 'Plafon ruangan retak dan harus diperbaiki sebelum dipakai.',
        ]);
    }

    private function start(array $d, ?Ticket $ticket = null): Ticket
    {
        $ticket ??= $this->open($d['reporter']);
        $workflow = app(WorkOrderWorkflowService::class);
        $maintenance = app(TicketMaintenanceService::class);
        $this->denied(fn () => $maintenance->approve($ticket, $d['staff'], $d['team']->id));
        foreach (['supervisor', 'manager'] as $role) {
            $workflow->decide($workflow->next($ticket, 'start'), $d[$role], true, 'Rencana perbaikan layak.');
        }
        $maintenance->approve($ticket, $d['staff'], $d['team']->id);
        $maintenance->accept($ticket, $d['team']);

        return $ticket->fresh();
    }

    private function denied(callable $action): void
    {
        try {
            $action();
            $this->fail('Tindakan pengadaan yang dilarang berhasil.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }

    private function rkaData(array $overrides = []): array
    {
        return $overrides + [
            'budget_year' => now()->year, 'availability' => 'unavailable',
            'estimate_idr' => '3000000', 'available_idr' => '0', 'reference' => 'RKA-UJI-01',
            'budget_notes' => 'Dokumen anggaran diperiksa; pos belum tersedia.',
            'target_year' => now()->year + 1, 'risk' => 'high',
            'recommendation' => 'Usulkan penggantian panel pada anggaran berikutnya.',
            'due_on' => now()->addDays(30)->toDateString(),
        ];
    }

    private function rkaWorkbookText(\App\Services\WorkOrderBacklogService $service, User $actor, int $year): string
    {
        $response = $service->export($actor, $year);
        $this->assertSame(\App\Services\DataExchange\XlsxDataFile::MIME_TYPE, $response->headers->get('Content-Type'));
        ob_start();
        try {
            $response->sendContent();
            $bytes = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $path = tempnam(sys_get_temp_dir(), 'rka-export-test-');
        file_put_contents($path, $bytes);
        $reader = new \OpenSpout\Reader\XLSX\Reader;
        try {
            $reader->open($path);
            $values = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    foreach ($row->getCells() as $cell) {
                        $this->assertNotInstanceOf(\OpenSpout\Common\Entity\Cell\FormulaCell::class, $cell);
                        $values[] = (string) $cell->getValue();
                    }
                }
            }

            return implode("\n", $values);
        } finally {
            $reader->close();
            @unlink($path);
        }
    }

    public function test_rka_backlog_gates_replacement_decision_and_survives_administrative_closure(): void
    {
        $d = $this->fixture(cash: true, execution: true, budget: true);
        $ticket = $this->open($d['reporter']);
        $this->assertTrue($ticket->budgetBacklogEnabled());
        $handling = app(\App\Services\WorkOrderHandlingService::class);
        $workflow = app(WorkOrderWorkflowService::class);
        $rka = app(\App\Services\WorkOrderBacklogService::class);
        $handling->recordPlan($ticket, $d['staff'], 'replace', null, null, null, 'Panel tidak layak diperbaiki secara ekonomis.', 0);
        $ticket = $ticket->fresh();
        $source = $rka->source($ticket);
        $this->assertSame('replace', $source['reason']);
        $this->denied(fn () => $handling->acknowledgeNoRepair($ticket, $d['reporter'], 1));
        $this->denied(fn () => $workflow->decide($workflow->next($ticket, 'start'), $d['supervisor'], true, 'Pemeriksaan anggaran belum dicatat.'));
        $this->denied(fn () => $rka->record($ticket, $d['reporter'], $source['key'], 0, $this->rkaData()));
        $this->denied(fn () => $rka->record($ticket, $d['staff'], $source['key'], 0,
            $this->rkaData(['availability' => 'available'])));
        $this->denied(fn () => $rka->record($ticket, $d['staff'], $source['key'], 0,
            $this->rkaData(['estimate_idr' => '3000000.50'])));

        Livewire::actingAs($d['staff'])->test(ViewTicket::class, ['record' => $ticket->id])
            ->callAction('recordRkaBacklog', data: $this->rkaData())
            ->assertHasNoActionErrors();
        $entry = $ticket->workOrderBacklogs()->sole();
        $this->assertSame('unavailable', $entry->budgetReview->availability);
        $this->assertSame(3000000, $entry->budgetReview->estimate_idr);
        $this->assertSame(0, $entry->budgetReview->available_idr);
        $this->assertSame('open', $entry->status);
        $this->assertSame(1, $entry->version);
        $this->assertSame($d['staff']->id, $entry->owner_id);

        $other = User::factory()->create();
        $otherUnit = G001M001Unit::query()->create(['name' => 'Unit di luar cakupan']);
        $other->assignRole(config('role.fasilitas'));
        $this->grant($other, $d['titles']['staff'], $otherUnit);
        $this->assertFalse($rka->query($other)->exists());
        $this->assertFalse($rka->query($d['reporter'])->exists());
        $this->assertTrue($rka->query($d['supervisor'])->whereKey($entry->id)->exists());
        $this->assertTrue($rka->query($d['manager'])->whereKey($entry->id)->exists());
        $this->denied(fn () => $rka->transition($entry, $other, 1, 'carry', [
            'target_year' => now()->year + 2, 'due_on' => now()->addDays(40)->toDateString(), 'notes' => 'Akses unit tidak sesuai.',
        ]));

        foreach (['supervisor', 'manager'] as $role) {
            $workflow->decide($workflow->next($ticket->fresh(), 'start'), $d[$role], true, 'Usulan penggantian diketahui dan diperiksa.');
        }
        $this->denied(fn () => $rka->record($ticket, $d['staff'], $source['key'], 1, $this->rkaData()));
        Livewire::actingAs($d['staff'])->test(ViewTicket::class, ['record' => $ticket->id])
            ->assertActionHidden('approveMaintenance')
            ->assertActionHidden('overrideApproveMaintenance');
        $handling->acknowledgeNoRepair($ticket, $d['reporter'], 1);
        $handling->closeNoRepair($ticket, $d['staff'], 'Tidak ada pekerjaan teknisi; usulan penggantian dicatat.');
        $ticket = $ticket->fresh();
        $this->assertSame('closed', $ticket->status);
        $this->assertNull($ticket->maintenance->asset_released_at);
        $this->assertNull($ticket->maintenance->work_finished_at);
        $this->assertSame('open', $entry->fresh()->status);
        $this->assertSame($source['key'], $rka->source($ticket)['key']);
        Livewire::actingAs($d['staff'])->test(\App\Filament\Pages\BacklogRka::class)
            ->assertCanSeeTableRecords([$entry])
            ->callTableAction('backlog_carry', $entry->getKey(), [
                'target_year' => now()->year + 2,
                'due_on' => now()->addDays(40)->toDateString(), 'notes' => 'Belum masuk alokasi; tinjau pada siklus berikutnya.',
            ])->assertHasNoTableActionErrors();
        $entry = $entry->fresh();
        $this->assertSame(now()->year + 2, $entry->target_year);
        $this->assertSame(2, $entry->version);
        $this->assertSame(now()->year + 1, $entry->events()->where('version', 2)->firstOrFail()->before['target_year']);
        $this->denied(fn () => $rka->transition($entry, $d['staff'], 1, 'submit', ['reference' => 'RKA-STALE', 'notes' => 'Versi form sudah berubah.']));
        $rka->transition($entry, $d['staff'], 2, 'submit', ['reference' => 'RKA-USUL-01', 'notes' => 'Usulan telah disampaikan secara manual.']);
        $entry = $entry->fresh();
        $this->assertStringContainsString('RKA-USUL-01', $this->rkaWorkbookText($rka, $d['manager'], $entry->target_year));
        $this->denied(fn () => $rka->transition($entry, $d['staff'], $entry->version, 'complete', [
            'reference' => 'BUKTI-01', 'notes' => 'Pemilik tidak boleh menyelesaikan sendiri.',
        ]));
        $rka->transition($entry, $d['manager'], $entry->version, 'complete', [
            'reference' => 'BA-PENGGANTIAN-01', 'notes' => 'Dokumen penggantian telah diperiksa secara manual.',
        ]);
        $this->assertSame('resolved', $entry->fresh()->status);
        $this->assertSame(4, $entry->events()->count());
        $this->assertNull($ticket->fresh()->maintenance->asset_released_at);
        $this->assertStringNotContainsString('RKA-USUL-01', $this->rkaWorkbookText($rka, $d['manager'], $entry->target_year));
        $this->denied(fn () => $entry->budgetReview->update(['notes' => 'Bukti diubah.']));
        $this->denied(fn () => $entry->fresh()->delete());
    }

    public function test_rka_preserves_external_submission_when_plan_changes_and_requires_manual_reconciliation(): void
    {
        $d = $this->fixture(cash: true, execution: true, budget: true);
        $ticket = $this->open($d['reporter']);
        $handling = app(\App\Services\WorkOrderHandlingService::class);
        $rka = app(\App\Services\WorkOrderBacklogService::class);
        $handling->recordPlan($ticket, $d['staff'], 'defer', null, null, null, 'Penanganan ditunda sampai anggaran tersedia.', 0);
        $ticket = $ticket->fresh();
        $source = $rka->source($ticket);
        $entry = $rka->record($ticket, $d['staff'], $source['key'], 0, $this->rkaData([
            'availability' => 'unknown', 'available_idr' => null, 'reference' => null,
            'estimate_idr' => null, 'recommendation' => '=FORMULA_UJI tidak boleh dieksekusi sebagai rumus.',
        ]));
        $this->assertStringContainsString("'=FORMULA_UJI", $this->rkaWorkbookText($rka, $d['staff'], $entry->target_year));
        $rka->transition($entry, $d['staff'], 1, 'submit', ['reference' => 'USUL-TUNDA-01', 'notes' => 'Pengajuan telah disampaikan secara manual.']);
        $this->denied(fn () => $rka->transition($entry->fresh(), $d['staff'], 2, 'carry', [
            'target_year' => now()->year + 2, 'due_on' => now()->addDays(30)->toDateString(), 'notes' => 'Pengajuan harus direkonsiliasi terlebih dahulu.',
        ]));
        $handling->recordPlan($ticket, $d['staff'], 'repair', 'internal', null, null, 'Tim dapat mengerjakan perbaikan dengan metode baru.', 1);
        $entry = $entry->fresh();
        $this->assertSame('review_required', $entry->status);
        $this->assertSame('USUL-TUNDA-01', $entry->external_reference);
        $this->assertSame('submitted', $entry->events()->where('version', 3)->firstOrFail()->before['status']);
        $this->assertStringNotContainsString('USUL-TUNDA-01', $this->rkaWorkbookText($rka, $d['staff'], $entry->target_year));
        $this->denied(fn () => $rka->record($ticket->fresh(), $d['staff'], $source['key'], 3, $this->rkaData()));
        $rka->transition($entry, $d['staff'], 3, 'withdraw', [
            'reference' => 'BA-TARIK-01', 'notes' => 'Pengajuan lama ditarik dari daftar RKA secara manual.',
        ]);
        $entry = $entry->fresh();
        $this->assertSame('superseded', $entry->status);
        $this->assertNull($entry->external_reference);
        $this->assertSame('USUL-TUNDA-01', $entry->events()->where('version', 4)->firstOrFail()->before['external_reference']);
    }

    public function test_rka_is_required_to_close_a_temporary_result_without_releasing_asset_safety(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $d = $this->fixture(cash: true, execution: true, budget: true);
        $ticket = $this->start($d);
        $maintenance = app(TicketMaintenanceService::class);
        $execution = app(\App\Services\WorkOrderExecutionService::class);
        $rka = app(\App\Services\WorkOrderBacklogService::class);
        $line = $this->materials->addRequirement($ticket, $d['team'], 'Suku cadang', 'pcs', 1);
        $this->materials->allocateStock($line, $d['staff'], 0, 'Gudang fisik A');
        $maintenance->waiting($ticket, $d['team'], true, 'Suku cadang belum tersedia.');
        $waiting = $rka->source($ticket->fresh());
        $this->assertSame('pending', $waiting['kind']);
        $pending = $rka->record($ticket->fresh(), $d['staff'], $waiting['key'], 0, $this->rkaData());
        $proof = $this->executionProof($d['team'], 47);
        $maintenance->finish($ticket, $d['team'], 'Suku cadang kosong.', 'Penanganan sementara dilakukan.', [], 'temporary',
            expectedExecutionVersion: 0, evidencePaths: [$proof]);
        $this->assertSame('superseded', $pending->fresh()->status);
        $result = $ticket->executionResults()->sole();
        foreach (['staff', 'reporter', 'supervisor', 'manager'] as $stage) {
            $execution->decide($ticket, $d[$stage], $result->id, $stage, true, 'Hasil sementara telah diperiksa atau diketahui.');
        }
        $this->denied(fn () => $maintenance->close($ticket, $d['staff'], false, 'Belum ada tindak lanjut RKA.'));
        $source = $rka->source($ticket->fresh());
        $this->assertSame('temporary', $source['reason']);
        $followup = $rka->record($ticket->fresh(), $d['staff'], $source['key'], 0, $this->rkaData());
        $this->denied(fn () => $maintenance->close($ticket, $d['staff'], true, 'Tidak boleh menganggap aset aman.'));
        $maintenance->close($ticket, $d['staff'], false, 'Pekerjaan sementara selesai secara administratif.');
        $this->assertSame('closed', $ticket->fresh()->status);
        $this->assertNull($ticket->fresh()->maintenance->asset_released_at);
        $this->assertSame('open', $followup->fresh()->status);
        $this->assertSame($source['key'], $rka->source($ticket->fresh())['key']);
    }

    private function executionProof(User $actor, int $width): string
    {
        $file = \Illuminate\Http\UploadedFile::fake()->image('hasil.png', $width, 40);

        return $file->storeAs(\App\Services\WorkOrderExecutionService::evidenceDirectory($actor),
            (string) Str::uuid().'.png', ['disk' => 'local', 'visibility' => 'private']);
    }

    public function test_execution_v4_preserves_rework_versions_and_requires_distinct_physical_qc_and_awareness(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $d = $this->fixture(cash: true, execution: true);
        $ticket = $this->start($d);
        $this->assertTrue($ticket->executionQcEnabled());

        // Read access to material history must not suggest operational duties to the reporter.
        Livewire::actingAs($d['reporter'])->test(ViewTicket::class, ['record' => $ticket->id])
            ->assertSee('Pantau tahap dan riwayat penanganan.')
            ->assertDontSee('Periksa tab Kebutuhan Material dan pembelian yang tersedia.');
        Livewire::actingAs($d['team'])->test(ViewTicket::class, ['record' => $ticket->id])
            ->assertSee('Periksa tab Kebutuhan Material dan pembelian yang tersedia.');
        Livewire::actingAs($d['staff'])->test(ViewTicket::class, ['record' => $ticket->id])
            ->assertSee('Periksa tab Kebutuhan Material dan pembelian yang tersedia.');

        $execution = app(\App\Services\WorkOrderExecutionService::class);
        $maintenance = app(TicketMaintenanceService::class);
        $line = $this->materials->addRequirement($ticket, $d['team'], 'Panel', 'lembar', 4);
        $this->materials->allocateStock($line, $d['staff'], 4, 'Gudang fisik A');
        $this->materials->issue($line, $d['staff'], 4);

        $params = ['ownerRecord' => $ticket, 'pageClass' => ViewTicket::class];
        Livewire::actingAs($d['team'])->test(TicketWorkOrderMaterialsRelationManager::class, $params)
            ->callTableAction('execution_material_use', $line->getKey(), ['quantity' => '3', 'notes' => 'Tiga panel dipasang.'])
            ->assertHasNoTableActionErrors();
        $returned = $execution->recordMaterial($line, $d['team'], 0, 'return', 1, 'Satu panel tidak digunakan.', 'Gudang fisik A', (string) Str::uuid());
        $this->assertSame('pending', $returned->status);
        $this->assertSame('1.000', $execution->materialSummary($line->fresh())['unaccounted']);
        $this->denied(fn () => $execution->recordMaterial($line, $d['team'], 0, 'use', 1, 'Melebihi saldo material.', null, (string) Str::uuid()));
        $this->denied(fn () => $execution->decideReturn($line, $d['team'], $returned->id, true, 'Tidak dapat menerima sendiri.'));
        $proof1 = $this->executionProof($d['team'], 41);
        $this->denied(fn () => $maintenance->finish($ticket, $d['team'], 'Panel rusak.', 'Tiga panel diganti.', [], 'complete',
            expectedExecutionVersion: 0, evidencePaths: [$proof1]));
        $execution->decideReturn($line, $d['staff'], $returned->id, true, 'Satu panel sudah diterima kembali.');
        $this->assertSame('0.000', $execution->materialSummary($line->fresh())['unaccounted']);
        $this->assertSame('1.000', $execution->materialSummary($line->fresh())['returned']);

        $execution->progress($ticket, $d['team'], 0, 70, 'Pemasangan tahap akhir.', (string) Str::uuid());
        $this->denied(fn () => $execution->progress($ticket, $d['team'], 0, 60, 'Progres tidak boleh mundur.', (string) Str::uuid()));
        $this->denied(fn () => $maintenance->finish($ticket, $d['team'], 'Panel rusak.', 'Tiga panel diganti.', [], 'complete'));
        $this->denied(fn () => $maintenance->finish($ticket, $d['team'], 'Panel rusak.', 'Tiga panel diganti.', [], 'complete',
            expectedExecutionVersion: 0, evidencePaths: []));
        $maintenance->finish($ticket, $d['team'], 'Panel rusak.', 'Tiga panel diganti.', [], 'complete',
            expectedExecutionVersion: 0, evidencePaths: [$proof1]);
        $r1 = $ticket->executionResults()->sole();
        $this->assertSame(1, $r1->version);
        $this->assertSame('3.000', $r1->material_snapshot[0]['used']);
        $this->denied(fn () => $maintenance->verify($ticket, $d['reporter'], true));
        $this->denied(fn () => $execution->decide($ticket, $d['reporter'], $r1->id, 'reporter', true, 'QC staf belum dilakukan.'));
        $this->denied(fn () => $execution->decide($ticket, $d['team'], $r1->id, 'staff', true, 'PIC bukan pemeriksa.'));
        $execution->decide($ticket, $d['staff'], $r1->id, 'staff', false, 'Finishing belum rapi.');
        $html = view('pdf.tickets.maintenance', ['ticket' => $ticket->fresh()])->render();
        $this->assertStringContainsString('Hasil dikembalikan untuk perbaikan', $html);
        $this->assertStringContainsString('Dikembalikan', $html);
        $this->assertStringNotContainsString('DOKUMEN PENYELESAIAN', $html);
        $this->assertSame('in_progress', $ticket->fresh()->status);
        $this->assertNull($ticket->fresh()->maintenance->work_finished_at);
        $this->denied(fn () => $execution->progress($ticket, $d['team'], 0, 90, 'Versi lama tidak berlaku.', (string) Str::uuid()));
        $execution->progress($ticket, $d['team'], 1, 25, 'Mulai koreksi finishing.', (string) Str::uuid());
        $this->denied(fn () => $maintenance->finish($ticket, $d['team'], 'Finishing kurang.', 'Finishing dikoreksi.', [], 'complete',
            expectedExecutionVersion: 1, evidencePaths: [$proof1]));
        $proof2 = $this->executionProof($d['team'], 42);
        $maintenance->finish($ticket, $d['team'], 'Finishing kurang.', 'Finishing dikoreksi.', [], 'complete',
            expectedExecutionVersion: 1, evidencePaths: [$proof2]);
        $r2 = $ticket->executionResults()->orderByDesc('version')->firstOrFail();
        $this->denied(fn () => $execution->decide($ticket, $d['staff'], $r1->id, 'staff', true, 'Versi lama tidak berlaku.'));
        $execution->decide($ticket, $d['staff'], $r2->id, 'staff', true, 'Pemeriksaan fisik sesuai.');
        $execution->decide($ticket, $d['reporter'], $r2->id, 'reporter', false, 'Masih ada bagian yang longgar.');
        $this->assertSame('in_progress', $ticket->fresh()->status);
        $this->assertNull($ticket->fresh()->maintenance->verified_at);

        $proof3 = $this->executionProof($d['team'], 43);
        $maintenance->finish($ticket, $d['team'], 'Sambungan longgar.', 'Sambungan diperkuat dan diuji.', [], 'complete',
            expectedExecutionVersion: 2, evidencePaths: [$proof3]);
        $r3 = $ticket->executionResults()->orderByDesc('version')->firstOrFail();
        Livewire::actingAs($d['staff'])->test(ViewTicket::class, ['record' => $ticket->id])
            ->callAction('verifyExecution', data: ['decision' => 'accepted', 'notes' => 'Sambungan diuji secara fisik.'])
            ->assertHasNoActionErrors();
        Livewire::actingAs($d['reporter'])->test(ViewTicket::class, ['record' => $ticket->id])
            ->callAction('verifyExecution', data: ['decision' => 'accepted', 'notes' => 'Ruang kembali berfungsi.'])
            ->assertHasNoActionErrors();

        $this->denied(fn () => $execution->decide($ticket, $d['manager'], $r3->id, 'manager', true, 'Supervisor belum mengetahui.'));
        $this->denied(fn () => $maintenance->close($ticket, $d['staff'], true, 'Belum diketahui pimpinan.'));
        $this->grant($d['supervisor'], $d['titles']['manager'], $d['unit']);
        $this->actingAs($d['supervisor']);
        $this->assertContains('Ketahui Hasil Pekerjaan', array_column(app(\App\Filament\Widgets\DashboardShortcuts::class)->shortcuts(), 'label'));
        Livewire::test(\App\Filament\Pages\PengetahuanHasilPekerjaan::class)
            ->assertCanSeeTableRecords([$r3])
            ->callTableAction('exportScopedTable')->assertFileDownloaded('pengetahuan-hasil-pekerjaan.xlsx')
            ->callTableAction('acknowledge', $r3->getKey(), ['notes' => 'Supervisor mengetahui hasil QC.'])
            ->assertHasNoTableActionErrors();
        $this->denied(fn () => $execution->decide($ticket, $d['supervisor'], $r3->id, 'manager', true, 'Tidak boleh merangkap dua tahap.'));
        $this->assertFalse($execution->acknowledgementInbox($d['supervisor'])->exists());
        $this->assertNotContains('Ketahui Hasil Pekerjaan', array_column(app(\App\Filament\Widgets\DashboardShortcuts::class)->shortcuts(), 'label'));
        Livewire::actingAs($d['manager'])->test(\App\Filament\Pages\PengetahuanHasilPekerjaan::class)
            ->assertCanSeeTableRecords([$r3])
            ->callTableAction('acknowledge', $r3->getKey(), ['notes' => 'Manajer mengetahui hasil perbaikan.'])
            ->assertHasNoTableActionErrors();
        $this->assertNotNull($ticket->fresh()->maintenance->execution_acknowledged_at);
        $this->assertSame(4, $r3->decisions()->count());
        Livewire::actingAs($d['staff'])->test(\App\Filament\Resources\RelationManagers\TicketExecutionResultsRelationManager::class, $params)
            ->callTableAction('export_qc', $r3->getKey())->assertFileDownloaded('qc-hasil-'.$r3->id.'.xlsx');

        $this->assertSame(3, $ticket->executionResults()->count());
        $this->assertSame('rejected', $r1->decisions()->where('stage', 'staff')->value('decision'));
        $this->assertSame('rejected', $r2->decisions()->where('stage', 'reporter')->value('decision'));
        $this->denied(fn () => $r1->fresh()->update(['actions' => 'Riwayat dipalsukan.']));
        $this->denied(fn () => $r1->fresh()->delete());
        $maintenance->close($ticket, $d['staff'], true, 'Seluruh pemeriksaan dan rekonsiliasi lengkap.');
        $this->assertSame('closed', $ticket->fresh()->status);
        $html = view('pdf.tickets.maintenance', ['ticket' => $ticket->fresh()])->render();
        $this->assertStringContainsString('DOKUMEN PENYELESAIAN', $html);
        $this->assertStringContainsString('Pemeriksaan hasil v3', $html);
        $this->assertStringContainsString('QC Staf Fasilitas', $html);
        $this->assertStringContainsString('Diketahui Supervisor', $html);
        $this->assertStringContainsString('Diketahui Manajer', $html);
        $this->assertStringContainsString('Material / sparepart terpakai', $html);
        $this->assertStringContainsString('Sambungan diperkuat dan diuji.', $html);
        $this->assertStringNotContainsString('Pemeriksaan hasil v1', $html);
        $this->assertStringNotContainsString('acknowledged</td>', $html);
    }

    public function test_execution_v4_temporary_result_keeps_safety_hold_and_rejects_tampered_evidence(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $d = $this->fixture(cash: true, execution: true);
        $ticket = $this->start($d);
        $execution = app(\App\Services\WorkOrderExecutionService::class);
        $maintenance = app(TicketMaintenanceService::class);
        $line = $this->materials->addRequirement($ticket, $d['team'], 'Suku cadang', 'pcs', 1);
        $this->materials->allocateStock($line, $d['staff'], 0, 'Gudang fisik A');
        $maintenance->waiting($ticket, $d['team'], true, 'Suku cadang belum tersedia.');
        $proof = $this->executionProof($d['team'], 44);
        $maintenance->finish($ticket, $d['team'], 'Suku cadang kosong.', 'Penanganan sementara dilakukan.', [], 'temporary',
            expectedExecutionVersion: 0, evidencePaths: [$proof]);
        $result = $ticket->executionResults()->sole();
        $original = \Illuminate\Support\Facades\Storage::disk('local')->get($proof);
        \Illuminate\Support\Facades\Storage::disk('local')->put($proof, 'Berkas telah berubah.');
        $this->denied(fn () => $execution->decide($ticket, $d['staff'], $result->id, 'staff', true, 'Bukti rusak tidak dapat diterima.'));
        \Illuminate\Support\Facades\Storage::disk('local')->put($proof, $original);
        $execution->decide($ticket, $d['staff'], $result->id, 'staff', true, 'Hasil sementara diperiksa.');
        $execution->decide($ticket, $d['reporter'], $result->id, 'reporter', true, 'Mengetahui hasil sementara.');
        $execution->decide($ticket, $d['supervisor'], $result->id, 'supervisor', true, 'Diketahui supervisor.');
        $execution->decide($ticket, $d['manager'], $result->id, 'manager', true, 'Diketahui manajer.');
        $this->denied(fn () => $maintenance->close($ticket, $d['staff'], true, 'Tidak boleh dilepas sebagai aman.'));
        $maintenance->close($ticket, $d['staff'], false, 'Sementara; aset tidak dinyatakan layak.');
        $this->assertSame('closed', $ticket->fresh()->status);
        $this->assertNull($ticket->fresh()->maintenance->asset_released_at);
    }

    public function test_cash_requires_exact_approval_custody_receipt_and_return_before_closure(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $d = $this->fixture(cash: true);
        $ticket = $this->start($d);
        $this->assertTrue($ticket->cashSettlementEnabled());
        $cash = app(\App\Services\WorkOrderCashService::class);
        $line = $this->materials->addRequirement($ticket, $d['team'], 'Panel', 'lembar', 2);
        $this->materials->allocateStock($line, $d['staff'], 0, 'Gudang fisik');
        $order = $this->materials->submitShortage($line, $d['team'], 2, 'Panel tidak tersedia.', (string) Str::uuid());
        $revision = $this->materials->reviewShortage($order, $d['staff'], null, 2, 'Panel tahan lembap', 1000000, 'RKA-01', 'Periksa kebutuhan dan anggaran.');
        $this->denied(fn () => $cash->advance($order, $d['staff'], $revision->id, 1000000, 'ADV-01', (string) Str::uuid()));
        foreach (['supervisor', 'manager'] as $role) {
            $this->materials->decideProcurement($order, $d[$role], $revision->id, $role, 'approved', 'Anggaran dan kebutuhan sesuai.');
        }
        $this->denied(fn () => $this->materials->placeProcurementOrder($order, $d['staff'], $revision->id, 'Toko Panel', 'PO-01', 1000000));
        $this->denied(fn () => $cash->advance($order, $d['team'], $revision->id, 1000000, 'ADV-01', (string) Str::uuid()));
        $params = ['ownerRecord' => $ticket, 'pageClass' => ViewTicket::class];
        Livewire::actingAs($d['staff'])->test(TicketWorkOrderMaterialOrdersRelationManager::class, $params)
            ->callTableAction('cash_advance', $order->getKey(), ['amount' => '1000000', 'reference' => 'ADV-01'])
            ->assertHasNoTableActionErrors();
        $advance = \App\Models\WorkOrderCashEntry::query()->where('revision_id', $revision->id)->where('kind', 'advance')->sole();
        $key = $advance->submission_key;
        // Even the descriptive field cannot be rewritten after recording the handover.
        $this->denied(fn () => $advance->fresh()->update(['reference' => 'FORGED-ADV']));
        $this->denied(fn () => $advance->fresh()->delete());
        $this->assertSame('ADV-01', $advance->fresh()->reference);
        Livewire::actingAs($d['staff'])->test(TicketWorkOrderMaterialOrdersRelationManager::class, $params)
            ->assertTableActionHidden('cash_advance', $order->getKey());
        $this->denied(fn () => $cash->advance($order, $d['staff'], $revision->id, 1, 'ADV-02', (string) Str::uuid()));
        $this->denied(fn () => $cash->advance($order, $d['staff'], $revision->id, 1000000, 'ADV-01', $key));
        $this->denied(fn () => $this->materials->cancelProcurement($order, $d['staff'], $revision->id, 'Tidak boleh membatalkan dana tertunda.'));
        $this->denied(fn () => $cash->decide($order, $d['staff'], $revision->id, $advance->id, 'staff', true, 'Tidak boleh mengonfirmasi sendiri.'));
        $cash->decide($order, $d['team'], $revision->id, $advance->id, 'team', true, 'Uang diterima lengkap.');
        $this->materials->placeProcurementOrder($order, $d['staff'], $revision->id, 'Toko Panel', 'PO-01', 1000000);
        $invoice = \Illuminate\Http\UploadedFile::fake()->image('nota.png');
        $expense = $cash->expense($order, $d['team'], $revision->id, $advance->id, 850000, 2, 'Toko Panel', 'INV-01', $invoice, (string) Str::uuid());
        $this->denied(fn () => $cash->summary($order, $d['reporter']));
        Livewire::actingAs($d['staff'])->test(TicketWorkOrderMaterialOrdersRelationManager::class, $params)
            ->callTableAction('export_cash', $order->getKey())->assertFileDownloaded('kas-material-'.$order->id.'.xlsx')
            ->callTableAction('export_procurement_detail', $order->getKey())->assertFileDownloaded('rincian-pengadaan-'.$order->id.'.xlsx');

        $this->denied(fn () => $cash->download($order, $d['reporter'], $expense->id));
        $invoiceUrl = route('files.cash', ['order' => $order->id, 'entry' => $expense->id]);
        $this->actingAs($d['reporter'])->get($invoiceUrl)->assertNotFound();
        $this->actingAs($d['reporter'])->get($invoiceUrl.'?download=1')->assertNotFound();
        $preview = $this->actingAs($d['staff'])->get($invoiceUrl)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertStringContainsString('inline', $preview->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $preview->headers->get('Cache-Control'));
        $this->assertStringContainsString('attachment', $this->actingAs($d['team'])->get($invoiceUrl.'?download=1')->assertOk()->headers->get('Content-Disposition'));
        $this->assertDatabaseHas('ticket_events', ['ticket_id' => $ticket->id, 'action' => 'work_order_cash_receipt_viewed']);
        $this->actingAs($d['staff'])->get(route('files.cash', ['order' => $order->id, 'entry' => $advance->id]))->assertNotFound();

        $this->denied(fn () => $cash->returnCash($order, $d['team'], $revision->id, $advance->id, 150001, 'RET-01', (string) Str::uuid()));
        $this->assertSame(1000000, $cash->summary($order, $d['staff'])->outstanding);
        $this->denied(fn () => $cash->declareDone($order, $d['team'], $revision->id, 'Nota masih menunggu.'));
        $cash->decide($order, $d['staff'], $revision->id, $expense->id, 'staff', true, 'Nota dan jumlah pembelian cocok.');
        $cash->declareDone($order, $d['team'], $revision->id, 'Tidak ada material lain yang harus dibeli.');
        $completion = \App\Models\WorkOrderCashCompletion::query()->where('revision_id', $revision->id)->sole();
        $this->denied(fn () => $completion->fresh()->update(['notes' => 'Pernyataan dipalsukan.']));
        $this->denied(fn () => $completion->fresh()->delete());
        $this->assertSame('Tidak ada material lain yang harus dibeli.', $completion->fresh()->notes);
        Livewire::actingAs($d['team'])->test(TicketWorkOrderMaterialOrdersRelationManager::class, $params)
            ->assertTableActionHidden('cash_expense', $order->getKey())
            ->assertTableActionHidden('cash_purchasing_done', $order->getKey())
            ->assertTableActionVisible('cash_return', $order->getKey());
        $return = $cash->returnCash($order, $d['team'], $revision->id, $advance->id, 150000, 'RET-01', (string) Str::uuid());
        $this->assertSame(150000, $cash->summary($order, $d['staff'])->outstanding);

        $inspector = User::factory()->create();
        $inspector->assignRole(config('role.fasilitas'));
        $this->grant($inspector, $d['titles']['staff'], $d['unit']);
        $receipt = $this->materials->receive($order, $d['staff'], 2, 'SJ-01');
        $this->materials->inspect($receipt, $inspector, 2, 'Barang sesuai dan layak.');
        $this->materials->issue($line, $d['staff'], 2);
        $maintenance = app(TicketMaintenanceService::class);
        $maintenance->finish($ticket, $d['team'], 'Panel rusak.', 'Panel diganti dan diuji.', [['name' => 'Panel', 'quantity' => 2, 'unit' => 'lembar']], 'complete');
        $maintenance->verify($ticket, $d['reporter'], true);
        $this->denied(fn () => $maintenance->close($ticket, $d['staff'], true, 'Kas belum direkonsiliasi.'));
        $this->assertSame('resolved', $ticket->fresh()->status);
        $cash->decide($order, $d['staff'], $revision->id, $return->id, 'staff', true, 'Uang kembalian sudah diterima.');
        $this->assertTrue($cash->summary($order, $d['staff'])->isSettled());
        Livewire::actingAs($d['team'])->test(TicketWorkOrderMaterialOrdersRelationManager::class, ['ownerRecord' => $ticket->fresh(), 'pageClass' => ViewTicket::class])
            ->assertTableActionHidden('cash_return', $order->getKey())
            ->assertTableActionHidden('cash_expense', $order->getKey())
            ->assertTableActionHidden('cash_purchasing_done', $order->getKey());
        $maintenance->close($ticket, $d['staff'], true, 'Kas sudah direkonsiliasi.');
        $this->assertSame('closed', $ticket->fresh()->status);
    }

    public function test_native_material_workflow_reaches_issue_through_two_separate_approvals_and_independent_qc(): void
    {
        $d = $this->fixture();
        $ticket = $this->start($d);
        $this->assertSame($d['workflow']->id, $ticket->procurement_workflow_id);
        $params = ['ownerRecord' => $ticket, 'pageClass' => ViewTicket::class];

        Livewire::actingAs($d['team'])->test(TicketWorkOrderMaterialsRelationManager::class, $params)
            ->callTableAction('add_requirement', data: ['name' => 'Panel plafon', 'quantity' => 8, 'unit' => 'lembar'])
            ->assertHasNoTableActionErrors();
        $line = $ticket->workOrderMaterials()->sole();
        $this->denied(fn () => $this->materials->submitShortage($line, $d['team'], 5, 'Stok belum dikonfirmasi.', (string) Str::uuid()));
        Livewire::actingAs($d['staff'])->test(TicketWorkOrderMaterialsRelationManager::class, $params)
            ->callTableAction('allocate_stock', $line->getKey(), ['quantity' => 3, 'source' => 'Gudang fisik A'])
            ->assertHasNoTableActionErrors();
        $this->assertSame('5.000', $this->materials->summary($line)['shortage']);
        $line->refresh();
        Livewire::actingAs($d['team'])->test(TicketWorkOrderMaterialsRelationManager::class, $params)
            ->assertTableActionHidden('request_purchase', $line->getKey())
            ->callTableAction('submit_shortage', $line->getKey(), ['quantity' => 5, 'reason' => 'Lima panel masih kurang.'])
            ->assertHasNoTableActionErrors();
        $order = $ticket->materialPurchaseOrders()->sole();
        $this->assertSame('0.000', $this->materials->summary($line)['shortage']);
        Livewire::actingAs($d['staff'])->test(TicketWorkOrderMaterialOrdersRelationManager::class, $params)
            ->assertTableActionHidden('approve_purchase', $order->getKey())
            ->callTableAction('review_shortage', $order->getKey(), [
                'quantity' => 5, 'specification' => 'Panel tahan lembap 9 mm',
                'estimate' => '725000', 'budget' => 'RKA-26-001', 'notes' => 'Spesifikasi dan anggaran diperiksa.',
            ])->assertHasNoTableActionErrors();
        $revision = $order->currentRevision()->sole();
        $this->assertSame($d['staff']->id, $revision->reviewed_by);
        $this->assertSame('725000', $revision->estimate_idr);

        $this->actingAs($d['supervisor'])->get(TicketResource::getUrl('view', ['record' => $ticket]))->assertNotFound();
        $this->get(PersetujuanPengadaan::getUrl())->assertOk();
        $links = collect(app(\App\Filament\Widgets\DashboardShortcuts::class)->shortcuts());
        $this->assertTrue($links->contains(fn ($link) => $link['label'] === 'Putuskan Pengadaan' && $link['url'] === PersetujuanPengadaan::getUrl()));
        Livewire::test(PersetujuanPengadaan::class)->assertCanSeeTableRecords([$order])
            ->callTableAction('exportScopedTable')->assertFileDownloaded('persetujuan-pengadaan.xlsx')
            ->assertSee('RKA-26-001')->assertTableActionHidden('decide_manager', $order->getKey())
            ->callTableAction('decide_supervisor', $order->getKey(), ['decision' => 'approved', 'reason' => 'Kebutuhan dan spesifikasi sesuai.'])
            ->assertHasNoTableActionErrors();
        $this->assertNotContains('Putuskan Pengadaan', array_column(app(\App\Filament\Widgets\DashboardShortcuts::class)->shortcuts(), 'label'));
        $this->actingAs($d['manager']);
        $this->assertContains('Putuskan Pengadaan', array_column(app(\App\Filament\Widgets\DashboardShortcuts::class)->shortcuts(), 'label'));
        Livewire::test(PersetujuanPengadaan::class)
            ->assertCanSeeTableRecords([$order])
            ->callTableAction('decide_manager', $order->getKey(), ['decision' => 'approved', 'reason' => 'Anggaran yang diajukan sesuai.'])
            ->assertHasNoTableActionErrors();

        Livewire::actingAs($d['staff'])->test(TicketWorkOrderMaterialOrdersRelationManager::class, $params)
            ->assertTableActionHidden('place_order', $order->getKey())
            ->callTableAction('place_procurement_order', $order->getKey(), ['vendor' => 'Toko Panel', 'reference' => 'PO-01', 'amount' => '725000'])
            ->assertHasNoTableActionErrors();
        $this->assertSame('725000', $order->fresh()->amount);
        $this->assertSame('ordered', $order->fresh()->status);
        $this->assertSame([$d['staff']->id, $d['supervisor']->id, $d['manager']->id],
            $revision->decisions()->orderBy('id')->pluck('actor_id')->all());

        $receipt = $this->materials->receive($order, $d['staff'], 3, 'SJ-01');
        $this->denied(fn () => $this->materials->inspect($receipt, $d['staff'], 3, 'Tidak boleh oleh penerima.'));
        $this->denied(fn () => $this->materials->issue($line, $d['staff'], 8));
        $inspector = User::factory()->create();
        $this->grant($inspector, $d['titles']['staff'], $d['unit']);
        $this->materials->inspect($receipt, $inspector, 2, 'Satu panel pecah saat dikirim.');
        $this->assertSame('1.000', $this->materials->summary($line)['shortage']);
        $this->assertSame('5.000', $order->fresh()->quantity);
        $receipt2 = $this->materials->receive($order, $d['staff'], 2, 'SJ-02');
        $this->materials->inspect($receipt2, $inspector, 2, 'Jenis dan kondisi sesuai.');
        $replacement = $this->materials->submitShortage($line, $d['team'], 1, 'Penggantian panel yang rusak.', (string) Str::uuid());
        $this->assertSame('staff_review', $replacement->status);
        $this->materials->issue($line, $d['staff'], 7);
        $this->denied(fn () => $this->materials->assertAllIssued($ticket));
        $this->assertSame('7.000', $this->materials->summary($line)['issued']);
        $replacementRevision = $this->materials->reviewShortage($replacement, $d['staff'], null, 1, 'Panel tahan lembap 9 mm', 145000, 'RKA-26-001', 'Untuk panel yang ditolak QC.');
        foreach (['supervisor', 'manager'] as $role) {
            $this->materials->decideProcurement($replacement, $d[$role], $replacementRevision->id, $role, 'approved', 'Penggantian diperlukan.');
        }
        $this->materials->placeProcurementOrder($replacement, $d['staff'], $replacementRevision->id, 'Toko Panel', 'PO-02', 145000);
        $lastReceipt = $this->materials->receive($replacement, $d['staff'], 1, 'SJ-03');
        $this->materials->inspect($lastReceipt, $inspector, 1, 'Barang pengganti sesuai.');
        $this->materials->issue($line, $d['staff'], 1);
        app(TicketMaintenanceService::class)->finish($ticket, $d['team'], 'Panel lama berjamur.', 'Panel diganti dan diuji.', [
            ['name' => 'Panel plafon', 'quantity' => 8, 'unit' => 'lembar'],
        ], 'complete');
        $this->assertSame('resolved', $ticket->fresh()->status);
        $this->assertSame('8.000', $this->materials->summary($line)['issued']);
    }

    public function test_revision_scope_conflicts_and_legacy_bypass_are_checked_under_the_ticket(): void
    {
        $d = $this->fixture();
        $ticket = $this->start($d);
        $line = $this->materials->addRequirement($ticket, $d['team'], 'Panel', 'lembar', 6);
        $this->materials->allocateStock($line, $d['staff'], 1, 'Gudang A');
        $this->denied(fn () => $this->materials->requestPurchase($line, $d['team'], 5, 'Mencoba alur lama.'));
        $this->denied(fn () => $this->materials->submitShortage($line, $d['staff'], 5, 'Hanya tim yang mengajukan.', (string) Str::uuid()));
        $this->denied(fn () => $this->materials->submitShortage($line, $d['team'], 6, 'Melebihi sisa kebutuhan.', (string) Str::uuid()));
        $submissionKey = (string) Str::uuid();
        $order = $this->materials->submitShortage($line, $d['team'], 5, 'Panel tidak tersedia.', $submissionKey);
        $retried = $this->materials->submitShortage($line, $d['team'], 5, 'Panel tidak tersedia.', $submissionKey);
        $this->assertSame($order->id, $retried->id);
        $this->assertDatabaseCount('work_order_material_orders', 1);
        $this->denied(fn () => $this->materials->submitShortage($line, $d['team'], 1, 'Panel tidak tersedia.', $submissionKey));
        $this->denied(fn () => $this->materials->submitShortage($line, $d['team'], 1, 'Permintaan duplikat kekurangan.', (string) Str::uuid()));
        $this->denied(fn () => $this->materials->approvePurchase($order, $d['staff'], true, 'Mencoba approval lama.'));
        $this->denied(fn () => $this->materials->reviewShortage($order, $d['staff'], null, 5, 'Panel 9 mm', '750000.01', 'RKA-1', 'Periksa catatan.'));
        $first = $this->materials->reviewShortage($order, $d['staff'], null, 5, 'Panel 9 mm', '750000', 'RKA-1', 'Periksa catatan.');

        $otherUnit = G001M001Unit::query()->create(['name' => 'Di luar unit']);
        $otherGroup = G002M003ItemManagement::query()->create(['name' => 'Di luar kelompok']);
        $wrongUnit = User::factory()->create();
        $wrongGroup = User::factory()->create();
        $inactive = User::factory()->create();
        $this->grant($wrongUnit, $d['titles']['supervisor'], $otherUnit);
        $this->grant($wrongGroup, $d['titles']['supervisor'], $d['unit'], $otherGroup);
        $this->grant($inactive, $d['titles']['supervisor'], $d['unit']);
        $inactive->update(['is_enabled' => false]);
        foreach (['staff', 'team', 'reporter'] as $role) {
            $this->grant($d[$role], $d['titles']['supervisor'], $d['unit']);
        }
        $this->grant($d['supervisor'], $d['titles']['manager'], $d['unit']);
        foreach ([$wrongUnit, $wrongGroup, $inactive, $d['staff'], $d['team'], $d['reporter'], $d['admin']] as $unqualified) {
            $this->denied(fn () => $this->materials->decideProcurement($order, $unqualified, $first->id, 'supervisor', 'approved', 'Mencoba setujui.'));
            $this->assertFalse($this->materials->procurementInbox($unqualified)->exists());
        }

        $this->denied(fn () => $this->materials->decideProcurement($order, $d['manager'], $first->id, 'manager', 'approved', 'Tahap terlalu dini.'));
        $this->materials->decideProcurement($order, $d['supervisor'], $first->id, 'supervisor', 'approved', 'Kebutuhan diperiksa.');
        $this->denied(fn () => $this->materials->decideProcurement($order, $d['supervisor'], $first->id, 'manager', 'approved', 'Aktor sama dilarang.'));
        $this->assertFalse($this->materials->procurementInbox($d['supervisor'])->exists());
        $this->materials->decideProcurement($order, $d['manager'], $first->id, 'manager', 'revise', 'Kurangi jumlah dan perbaiki anggaran.');
        $this->assertSame('revision_requested', $order->fresh()->status);
        $this->denied(fn () => $this->materials->reviewShortage($order, $d['staff'], null, 4, 'Panel 12 mm', 600000, 'RKA-2', 'Alasan versi baru.'));
        $second = $this->materials->reviewShortage($order, $d['staff'], $first->id, 4, 'Panel 12 mm', 600000, 'RKA-2', 'Alasan versi baru.');
        $this->assertSame('1.000', $this->materials->summary($line)['shortage']);
        $this->assertSame('750000', $first->fresh()->estimate_idr);
        $this->assertSame('600000', $second->estimate_idr);
        $this->assertSame('5.000', $order->fresh()->requested_quantity);
        $this->assertSame('revise', $first->decisions()->where('stage', 'manager')->sole()->decision);
        $this->denied(fn () => $first->update(['estimate_idr' => '12']));
        $this->denied(fn () => $this->materials->decideProcurement($order, $d['supervisor'], $first->id, 'supervisor', 'approved', 'Versi lama dilarang.'));
        $this->denied(fn () => $this->materials->decideProcurement($order, $d['manager'], $second->id, 'manager', 'approved', 'Perlu persetujuan ulang.'));
        $this->materials->decideProcurement($order, $d['supervisor'], $second->id, 'supervisor', 'approved', 'Perubahan sesuai.');
        $this->materials->decideProcurement($order, $d['manager'], $second->id, 'manager', 'approved', 'Anggaran diperbarui.');
        $this->denied(fn () => $this->materials->placeOrder($order, $d['staff'], 'Toko Panel', 'PO-1', '600000'));
        $this->denied(fn () => $this->materials->placeProcurementOrder($order, $d['staff'], $first->id, 'Toko Panel', 'PO-1', '600000'));
        $this->denied(fn () => $this->materials->placeProcurementOrder($order, $d['staff'], $second->id, 'Toko Panel', 'PO-1', '750000'));
        $this->denied(fn () => $this->materials->placeProcurementOrder($order, $d['staff'], $second->id, 'Toko Panel', 'PO-1', '599999'));
        $order->fresh()->forceFill(['quantity' => '5.000'])->save();
        $this->denied(fn () => $this->materials->placeProcurementOrder($order, $d['staff'], $second->id, 'Toko Panel', 'PO-1', '600000'));
        $order->fresh()->forceFill(['quantity' => '4.000'])->save();
        $third = $this->materials->reviewShortage($order, $d['staff'], $second->id, 4, 'Panel 12 mm', 605000, 'RKA-2', 'Harga berubah sebelum pencatatan.');
        $this->denied(fn () => $this->materials->placeProcurementOrder($order, $d['staff'], $third->id, 'Toko Panel', 'PO-1', '605000'));
        $this->materials->cancelProcurement($order, $d['staff'], $third->id, 'Stok lokal ditemukan.');
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('5.000', $this->materials->summary($line)['shortage']);
        $this->assertDatabaseCount('work_order_procurement_decisions', 7);
    }

    public function test_group_scoped_v4_requires_handler_membership_even_with_matching_global_staff_title(): void
    {
        $d = $this->fixture(publish: false, cash: true, execution: true, budget: true);
        $group = G002M003ItemManagement::create(['name' => 'Tim layanan IT QA']);
        $group->users()->attach($d['staff']->id);
        $d['team']->ticketTeamMember()->firstOrFail()->update(['g002_m003_item_management_id' => $group->id]);
        $profile = $d['workflow']->replicate();
        $profile->g002_m003_item_management_id = $group->id;
        $profile->save();
        app(WorkOrderWorkflowService::class)->publish($profile, $d['admin']);
        TicketCategory::where('slug', 'maintenance_building')->firstOrFail()->update(['default_management_id' => $group->id]);
        $outside = User::factory()->create();
        $outside->assignRole(config('role.fasilitas'));
        $this->grant($outside, $d['titles']['staff'], $d['unit']);
        $ticket = $this->start($d);
        $this->assertSame($profile->id, $ticket->procurement_workflow_id);
        $this->assertTrue($ticket->handling_scoped);
        $this->assertFalse($this->materials->mayManage($ticket, $outside, true));
        $this->assertFalse($this->materials->mayViewProcurementFinance($ticket, $outside));
        $this->assertFalse($this->materials->mayUseCash($ticket, $outside, 'staff'));
        $this->assertFalse(app(\App\Services\WorkOrderExecutionService::class)->mayReconcile($ticket, $outside));
        $line = $this->materials->addRequirement($ticket, $d['team'], 'Kabel jaringan', 'meter', 2);
        $this->denied(fn () => $this->materials->allocateStock($line, $outside, 1, 'Gudang lain'));
        $this->materials->allocateStock($line, $d['staff'], 1, 'Gudang IT');
        $order = $this->materials->submitShortage($line, $d['team'], 1, 'Kabel masih kurang.', (string) Str::uuid());
        $revision = $this->materials->reviewShortage($order, $d['staff'], null, 1, 'Kabel jaringan', 10000, 'RKA-IT', 'Tinjauan material IT.');
        $this->assertTrue($this->materials->procurementInbox($d['supervisor'])->whereKey($order->id)->exists());
        $this->materials->decideProcurement($order, $d['supervisor'], $revision->id, 'supervisor', 'approved', 'Persetujuan pusat sesuai alur.');
        $this->assertTrue($this->materials->procurementInbox($d['manager'])->whereKey($order->id)->exists());
        $this->materials->decideProcurement($order, $d['manager'], $revision->id, 'manager', 'approved', 'Persetujuan pusat kedua.');
        $this->assertSame('approved', $order->fresh()->status);
    }

    public function test_full_stock_and_explicit_no_material_and_module_hard_off(): void
    {
        $d = $this->fixture();
        $ticket = $this->start($d);
        $params = ['ownerRecord' => $ticket, 'pageClass' => ViewTicket::class];
        $this->denied(fn () => $this->materials->assertAllIssued($ticket));
        Livewire::actingAs($d['team'])->test(TicketWorkOrderMaterialsRelationManager::class, $params)
            ->callTableAction('no_material')->assertHasNoTableActionErrors();
        $this->assertSame($d['team']->id, $ticket->fresh()->no_material_by);
        $this->assertTrue($this->materials->allIssued($ticket->fresh()));
        $line = $this->materials->addRequirement($ticket, $d['team'], 'Panel', 'lembar', 4);
        $this->assertNull($ticket->fresh()->no_material_at);
        $this->materials->allocateStock($line, $d['staff'], 2, 'Gudang B');
        $this->materials->allocateStock($line, $d['staff'], 2, 'Gudang B');
        $this->assertSame('2.000', $line->fresh()->stock_allocated_quantity);
        $this->assertSame('2.000', $this->materials->summary($line)['shortage']);
        $this->denied(fn () => $this->materials->allocateStock($line, $d['staff'], 1, 'Gudang B'));
        $this->materials->allocateStock($line, $d['staff'], 4, 'Gudang B');
        $this->denied(fn () => $this->materials->submitShortage($line, $d['team'], 1, 'Stok sudah mencukupi.', (string) Str::uuid()));
        $this->materials->issue($line, $d['staff'], 4);
        $this->assertTrue($this->materials->allIssued($ticket->fresh()));
        $this->assertDatabaseCount('work_order_material_orders', 0);

        $secondLine = $this->materials->addRequirement($ticket, $d['team'], 'Sekrup', 'pcs', 4);
        $this->materials->allocateStock($secondLine, $d['staff'], 0, 'Gudang B');
        $order = $this->materials->submitShortage($secondLine, $d['team'], 4, 'Stok fisik kosong.', (string) Str::uuid());
        $revision = $this->materials->reviewShortage($order, $d['staff'], null, 4, 'Sekrup baja', 15000, 'RKA-3', 'Telah ditinjau staf.');
        $this->grant($d['admin'], $d['titles']['supervisor'], $d['unit']);
        $inbox = Livewire::actingAs($d['admin'])->test(PersetujuanPengadaan::class)->assertCanSeeTableRecords([$order]);
        $module = app(ModuleManager::class);
        $module->save($d['admin'], ['work_orders' => false]);
        $inbox->call('$refresh')->assertForbidden();
        $this->get(PersetujuanPengadaan::getUrl())->assertForbidden();
        $this->get(TicketResource::getUrl('view', ['record' => $ticket]))->assertNotFound();
        $this->denied(fn () => $this->materials->decideProcurement($order, $d['admin'], $revision->id, 'supervisor', 'approved', 'Di modul yang sudah mati.'));
        $this->denied(fn () => $this->materials->issue($secondLine, $d['staff'], 1));
        $module->save($d['admin'], ['work_orders' => true, 'tickets' => false]);
        $this->assertFalse($this->materials->procurementInbox($d['admin'])->exists());
        $this->denied(fn () => $this->materials->cancelProcurement($order, $d['staff'], $revision->id, 'Modul induk dinonaktifkan.'));
        $this->assertSame('supervisor_review', $order->fresh()->status);
    }

    public function test_publication_is_explicit_profile_fails_closed_and_new_versions_do_not_change_existing_tickets(): void
    {
        $d = $this->fixture(false);
        $service = app(WorkOrderWorkflowService::class);
        $legacy = $this->open($d['reporter']);
        $this->assertNull($legacy->procurement_workflow_id);
        $d['workflow']->update(['steps' => array_reverse($d['steps'])]);
        $this->denied(fn () => $service->publish($d['workflow'], $d['admin']));
        $d['workflow']->update(['purchase_manager_title_id' => null, 'steps' => $d['steps']]);
        $this->denied(fn () => $service->publish($d['workflow'], $d['admin']));
        $this->assertSame('draft', $d['workflow']->fresh()->status);

        // Simulate a malformed imported snapshot to verify the runtime also fails closed.
        $d['workflow']->forceFill(['status' => 'published', 'published_at' => now()])->save();
        $broken = $this->open($d['reporter']);
        $this->assertSame($d['workflow']->id, $broken->procurement_workflow_id);
        foreach (['supervisor', 'manager'] as $role) {
            $service->decide($service->next($broken, 'start'), $d[$role], true, 'Tahap awal tercatat.');
        }
        $this->denied(fn () => app(TicketMaintenanceService::class)->approve($broken, $d['staff'], $d['team']->id));
        $this->denied(fn () => $this->materials->addRequirement($broken, $d['team'], 'Panel', 'lembar', 1));

        $next = $d['workflow']->replicate(['published_at'])->fill([
            'status' => 'draft', 'version' => 2, 'purchase_manager_title_id' => $d['titles']['manager']->id,
        ]);
        $next->save();
        $this->grant($d['supervisor'], $d['titles']['manager'], $d['unit']);
        $service->publish($next, $d['admin']);
        $valid = $this->open($d['reporter']);
        $service->decide($service->next($valid, 'start'), $d['supervisor'], true, 'Tahap pertama disetujui.');
        $this->denied(fn () => $service->decide($service->next($valid, 'start'), $d['supervisor'], true, 'Aktor tahap pertama sama.'));
        $this->assertSame($next->id, $valid->procurement_workflow_id);
        $this->assertSame($d['workflow']->id, $broken->fresh()->procurement_workflow_id);
        $this->assertNull($legacy->fresh()->procurement_workflow_id);

        $last = $next->replicate(['published_at'])->fill(['status' => 'draft', 'version' => 3, 'material_procurement_v4' => false]);
        $last->save();
        $service->publish($last, $d['admin']);
        $this->assertNull($this->open($d['reporter'])->procurement_workflow_id);
        $this->assertSame($next->id, $valid->fresh()->procurement_workflow_id);
    }
}
