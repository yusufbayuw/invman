<?php

namespace Database\Seeders;

use App\Models\G001M001Unit;
use App\Models\G002M003ItemManagement;
use App\Models\G003M006Room;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketCategory;
use App\Models\User;
use App\Models\WorkOrderAssignment;
use App\Models\WorkOrderCashEntry;
use App\Models\WorkOrderJobTitle;
use App\Models\WorkOrderWorkflow;
use App\Services\TicketMaintenanceService;
use App\Services\TicketService;
use App\Services\WorkOrderBacklogService;
use App\Services\WorkOrderCashService;
use App\Services\WorkOrderEstimateService;
use App\Services\WorkOrderExecutionService;
use App\Services\WorkOrderHandlingService;
use App\Services\WorkOrderMaterialsService;
use App\Services\WorkOrderWorkflowService;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Explicit local-only extension of the existing organization demo. */
class InvManAdvancedScenarioSeeder extends Seeder
{
    private const PREFIX = '[DEMO-ORG]';

    private array $files = [];

    public function run(): void
    {
        if (! in_array(app()->environment(), ['local', 'testing'], true)
            || ! in_array(config('app.env'), ['local', 'testing'], true)
            || config('security.seed_demo_users') !== true) {
            throw new RuntimeException('Seeder lanjutan hanya untuk database local/testing terisolasi dan SEED_DEMO_USERS=true.');
        }

        if (! extension_loaded('gd')) {
            throw new RuntimeException('Ekstensi PHP GD diperlukan untuk lampiran simulasi V4.');
        }

        // Require the original scenarios first: their legacy snapshots must not
        // accidentally inherit the published V4 profile.
        $reporter = $this->actor('sarpras.sd');
        $admin = $this->actor('admin');
        $staff = $this->actor('staf.fas');
        $supervisor = $this->actor('spv.fas');
        $manager = $this->actor('man.fas');
        $technician = $this->actor('teknisi');
        $unit = G001M001Unit::query()->where('name', self::PREFIX.' SD')->firstOrFail();
        $group = G002M003ItemManagement::query()->where('name', self::PREFIX.' Fasilitas')->firstOrFail();
        $hall = G003M006Room::query()->where('name', self::PREFIX.' Aula SD')
            ->where('g001_m001_unit_id', $unit->id)->where('g002_m003_item_management_id', $group->id)->firstOrFail();
        $category = TicketCategory::query()->where('slug', 'invman-organization-demo')->firstOrFail();
        if ((int) $reporter->g001_m001_unit_id !== (int) $unit->id
            || ! $category->reporting_enabled || ! $category->is_active
            || ! Ticket::query()->where('source_key', 'invman:org-demo:ticket:sd-triaged')->exists()) {
            throw new RuntimeException('Jalankan matriks peran dan skenario bisnis sebelum demo lanjutan.');
        }

        $titles = [];
        foreach (['staff' => 'Staf Fasilitas', 'supervisor' => 'Supervisor Fasilitas', 'manager' => 'Manager Fasilitas', 'technician' => 'Teknisi'] as $key => $name) {
            $titles[$key] = WorkOrderJobTitle::query()->where('name', self::PREFIX.' '.$name)->where('is_active', true)->firstOrFail()->id;
        }

        $this->files = [];
        try {
            DB::transaction(function () use ($reporter, $admin, $staff, $supervisor, $manager, $technician, $unit, $group, $hall, $category, $titles): void {
                $workflow = $this->profile($unit, $admin, $titles);
                $inspector = $this->inspector($unit, $titles['staff']);
                $workflowService = app(WorkOrderWorkflowService::class);
                $handling = app(WorkOrderHandlingService::class);
                $estimate = app(WorkOrderEstimateService::class);
                $maintenance = app(TicketMaintenanceService::class);
                $materials = app(WorkOrderMaterialsService::class);
                $execution = app(WorkOrderExecutionService::class);
                $cash = app(WorkOrderCashService::class);
                $backlog = app(WorkOrderBacklogService::class);

                $scenarios = [
                    'external-approval' => ['AC perlu servis vendor', 'external'],
                    'hybrid-approval' => ['Perawatan listrik gabungan', 'hybrid'],
                    'stock' => ['Perbaikan kursi dengan stok gudang', 'internal'],
                    'purchase-approval' => ['Pengadaan panel menunggu manajer', 'internal'],
                    'cash-pending' => ['Uang muka menunggu penerimaan teknisi', 'internal'],
                    'qc-pending' => ['Hasil perbaikan menunggu QC staf', 'internal'],
                    'temporary' => ['Perbaikan sementara menunggu tindak lanjut RKA', 'internal'],
                    'cash-qc' => ['Pengadaan selesai, QC ulang dan kas lunas', 'internal'],
                    'replacement' => ['Usulan penggantian instalasi ke RKA', 'internal'],
                ];
                foreach ($scenarios as $key => [$label, $mode]) {
                    $source = 'invman:org-demo:v4:'.$key;
                    $existing = Ticket::query()->where('source_key', $source)->first();
                    if ($existing) {
                        if ((int) $existing->reporter_id !== (int) $reporter->id
                            || (int) $existing->procurement_workflow_id !== (int) $workflow->id
                            || ! str_starts_with((string) $existing->title, self::PREFIX.' ')) {
                            throw new RuntimeException('Identitas tiket V4 demo bertabrakan.');
                        }

                        continue; // Preserve any subsequent work performed by UAT users.
                    }

                    $room = G003M006Room::query()->firstOrCreate([
                        'g003_m005_floor_id' => $hall->g003_m005_floor_id,
                        'name' => self::PREFIX.' Ruang V4 '.$label,
                    ], [
                        'g001_m001_unit_id' => $unit->id, 'g002_m003_item_management_id' => $group->id,
                        'capacity' => 10, 'is_borrowable' => true, 'status' => 'tersedia',
                    ]);
                    if ((int) $room->g001_m001_unit_id !== (int) $unit->id
                        || (int) $room->g002_m003_item_management_id !== (int) $group->id) {
                        throw new RuntimeException('Ruang V4 demo bertabrakan.');
                    }
                    $ticket = app(TicketService::class)->open($reporter, [
                        'ticket_category_id' => $category->id, 'title' => self::PREFIX.' '.$label,
                        'description' => 'SIMULASI: fasilitas contoh membutuhkan penanganan. Bukan laporan operasional.',
                        'location' => $room->name, 'reported_urgency' => 'normal',
                        'asset_type' => 'room', 'asset_id' => $room->id,
                    ]);
                    $ticket->forceFill(['source_key' => $source])->saveQuietly();
                    $vendor = $mode === 'internal' ? null : 'Vendor Latihan (fiktif)';
                    $handling->recordPlan($ticket, $staff, $key === 'replacement' ? 'replace' : 'repair',
                        $key === 'replacement' ? null : $mode, $vendor,
                        $vendor ? 'Pemeriksaan dan servis instalasi contoh.' : null,
                        'Hasil diagnosis awal menunjukkan penanganan diperlukan.', 0);
                    $estimate->record($ticket->fresh(), $staff, [
                        'execution_mode' => $mode, 'vendor_name' => $vendor,
                        'diagnosis' => 'Komponen fasilitas demonstrasi aus.',
                        'amount' => $key === 'replacement' ? '3000000' : '1000000',
                        'materials' => [],
                    ], 0);

                    if ($key === 'replacement') {
                        $source = $backlog->source($ticket->fresh());
                        $backlog->record($ticket->fresh(), $staff, $source['key'], 0, [
                            'budget_year' => now()->year, 'availability' => 'unavailable',
                            'estimate_idr' => '3000000', 'available_idr' => '0',
                            'reference' => 'DEMO-RKA-01', 'budget_notes' => 'Pos anggaran simulasi belum tersedia.',
                            'target_year' => now()->year + 1, 'risk' => 'high',
                            'recommendation' => 'Usulkan penggantian instalasi pada anggaran berikutnya.',
                            'due_on' => now()->addDays(30)->toDateString(),
                        ]);
                    }

                    if ($key === 'external-approval') {
                        continue;
                    }
                    $workflowService->decide($workflowService->next($ticket->fresh(), 'start'), $supervisor,
                        true, 'Supervisor memeriksa kebutuhan dan estimasi demo.', $estimate->current($ticket->fresh())->id);
                    if ($key === 'hybrid-approval') {
                        continue;
                    }
                    $workflowService->decide($workflowService->next($ticket->fresh(), 'start'), $manager,
                        true, 'Manajer menyetujui rencana demo.');
                    if ($key === 'replacement') {
                        $handling->acknowledgeNoRepair($ticket->fresh(), $reporter, 1);
                        $handling->closeNoRepair($ticket->fresh(), $staff, 'Usulan RKA dicatat; tidak ada pekerjaan fisik.');

                        continue;
                    }

                    $maintenance->approve($ticket->fresh(), $staff, $technician->id, 'normal', 'Penugasan simulasi.');
                    $maintenance->accept($ticket->fresh(), $technician);
                    $line = $materials->addRequirement($ticket->fresh(), $technician, 'Panel latihan', 'lembar', 4);
                    $materials->allocateStock($line, $staff, match ($key) {
                        'stock', 'qc-pending' => 4,
                        'temporary' => 0,
                        default => 2,
                    }, 'Gudang demo');
                    if ($key === 'temporary') {
                        $maintenance->waiting($ticket->fresh(), $technician, true, 'Suku cadang belum tersedia.');
                        $maintenance->finish($ticket->fresh(), $technician, 'Suku cadang belum tersedia.',
                            'Pengamanan sementara dilakukan, aset belum layak digunakan.', [], 'temporary',
                            expectedExecutionVersion: 0, evidencePaths: [$this->proof($technician, $ticket, 1)]);
                        $result = $ticket->executionResults()->sole();
                        foreach (['staff' => $staff, 'reporter' => $reporter, 'supervisor' => $supervisor, 'manager' => $manager] as $stage => $actor) {
                            $execution->decide($ticket, $actor, $result->id, $stage, true, 'Hasil sementara simulasi diketahui.');
                        }
                        $source = $backlog->source($ticket->fresh());
                        $backlog->record($ticket->fresh(), $staff, $source['key'], 0, [
                            'budget_year' => now()->year, 'availability' => 'unavailable',
                            'estimate_idr' => '1500000', 'available_idr' => '0',
                            'reference' => 'DEMO-RKA-03', 'budget_notes' => 'Anggaran komponen simulasi belum tersedia.',
                            'target_year' => now()->year + 1, 'risk' => 'high',
                            'recommendation' => 'Usulkan penggantian komponen; pertahankan pengamanan aset.',
                            'due_on' => now()->addDays(20)->toDateString(),
                        ]);
                        $maintenance->close($ticket->fresh(), $staff, false, 'Administrasi selesai; aset belum aman.');

                        continue;
                    }
                    if ($key === 'qc-pending') {
                        $materials->issue($line, $staff, 4);
                        $execution->recordMaterial($line, $technician, 0, 'use', 4, 'Empat panel dipasang.', null, (string) Str::uuid());
                        $maintenance->finish($ticket->fresh(), $technician, 'Panel lama aus.', 'Empat panel dipasang.', [], 'complete',
                            expectedExecutionVersion: 0, evidencePaths: [$this->proof($technician, $ticket, 1)]);

                        continue;
                    }
                    if ($key === 'stock') {
                        $materials->issue($line, $staff, 4);
                        $execution->recordMaterial($line, $technician, 0, 'use', 2, 'Dua panel telah dipasang.', null, (string) Str::uuid());
                        $execution->progress($ticket->fresh(), $technician, 0, 50, 'Pengerjaan tahap pertama.', (string) Str::uuid());

                        continue;
                    }

                    $order = $materials->submitShortage($line, $technician, 2, 'Dua panel tidak tersedia.', (string) Str::uuid());
                    $revision = $materials->reviewShortage($order, $staff, null, 2, 'Panel latihan tahan lembap', 1000000,
                        'DEMO-RKA-02', 'Kebutuhan dan anggaran simulasi diperiksa.');
                    $materials->decideProcurement($order, $supervisor, $revision->id, 'supervisor', 'approved', 'Spesifikasi sesuai.');
                    if ($key === 'purchase-approval') {
                        continue;
                    }
                    $materials->decideProcurement($order, $manager, $revision->id, 'manager', 'approved', 'Anggaran demo sesuai.');
                    $advance = $cash->advance($order, $staff, $revision->id, 1000000, 'DEMO-ADV-'.$ticket->id, (string) Str::uuid());
                    if ($key === 'cash-pending') {
                        continue;
                    }
                    $cash->decide($order, $technician, $revision->id, $advance->id, 'team', true, 'Uang simulasi diterima.');
                    $materials->placeProcurementOrder($order, $staff, $revision->id, 'Toko Demo Fiktif', 'DEMO-PO-'.$ticket->id, 1000000);
                    $tmp = tempnam(sys_get_temp_dir(), 'invman-demo-');
                    if ($tmp === false) {
                        throw new RuntimeException('Tidak dapat membuat nota demo.');
                    }
                    try {
                        file_put_contents($tmp, $this->image('NOTA SIMULASI '.$ticket->id));
                        $expense = $cash->expense($order, $technician, $revision->id, $advance->id, 850000, 2,
                            'Toko Demo Fiktif', 'DEMO-INV-'.$ticket->id,
                            new UploadedFile($tmp, 'nota-demo.png', 'image/png', null, true), (string) Str::uuid());
                        $this->files[] = $expense->evidence_path;
                    } finally {
                        @unlink($tmp);
                    }
                    $cash->decide($order, $staff, $revision->id, $expense->id, 'staff', true, 'Nota simulasi cocok.');
                    $cash->declareDone($order, $technician, $revision->id, 'Seluruh material telah dibeli.');
                    $return = $cash->returnCash($order, $technician, $revision->id, $advance->id, 150000, 'DEMO-RET-'.$ticket->id, (string) Str::uuid());
                    $cash->decide($order, $staff, $revision->id, $return->id, 'staff', true, 'Sisa uang simulasi diterima.');
                    $receipt = $materials->receive($order, $staff, 2, 'DEMO-SJ-'.$ticket->id);
                    $materials->inspect($receipt, $inspector, 2, 'Petugas QC independen memeriksa material contoh.');
                    $materials->issue($line, $staff, 4);
                    $execution->recordMaterial($line, $technician, 0, 'use', 3, 'Tiga panel dipakai.', null, (string) Str::uuid());
                    $unused = $execution->recordMaterial($line, $technician, 0, 'return', 1, 'Satu panel sisa.', 'Gudang demo', (string) Str::uuid());
                    $execution->decideReturn($line, $staff, $unused->id, true, 'Sisa panel diterima.');

                    $maintenance->finish($ticket->fresh(), $technician, 'Panel lama aus.', 'Tiga panel dipasang.', [], 'complete',
                        expectedExecutionVersion: 0, evidencePaths: [$this->proof($technician, $ticket, 1)]);
                    $first = $ticket->executionResults()->sole();
                    $execution->decide($ticket, $staff, $first->id, 'staff', false, 'Finishing contoh belum rapi.');
                    $maintenance->finish($ticket->fresh(), $technician, 'Finishing perlu koreksi.', 'Finishing diperbaiki dan diperiksa.', [], 'complete',
                        expectedExecutionVersion: 1, evidencePaths: [$this->proof($technician, $ticket, 2)]);
                    $last = $ticket->executionResults()->orderByDesc('version')->firstOrFail();
                    foreach (['staff' => $staff, 'reporter' => $reporter, 'supervisor' => $supervisor, 'manager' => $manager] as $stage => $actor) {
                        $execution->decide($ticket, $actor, $last->id, $stage, true, 'Hasil demo telah diperiksa/diketahui.');
                    }
                    $maintenance->close($ticket->fresh(), $staff, true, 'QC, material dan kas simulasi selesai.');
                }
            });
        } catch (Throwable $e) {
            foreach ($this->files as $path) {
                if (! TicketAttachment::query()->where('path', $path)->exists()
                    && ! WorkOrderCashEntry::query()->where('evidence_path', $path)->exists()) {
                    Storage::disk('local')->delete($path);
                }
            }
            throw $e;
        }
        $this->command?->info('Demo V4: workflow SD versi 2, estimasi, persetujuan, pengadaan, kas, QC ulang dan backlog RKA.');
    }

    private function actor(string $username): User
    {
        return User::query()->where('username', $username)->where('email', $username.'@invman.invalid')
            ->where('name', 'like', self::PREFIX.' %')->where('is_enabled', true)->firstOrFail();
    }

    private function profile(G001M001Unit $unit, User $admin, array $titles): WorkOrderWorkflow
    {
        $values = [
            'assign_job_title_id' => $titles['staff'], 'close_job_title_id' => $titles['staff'],
            'dispatch_job_title_id' => $titles['technician'],
            'purchase_supervisor_title_id' => $titles['supervisor'], 'purchase_manager_title_id' => $titles['manager'],
            'material_procurement_v4' => true, 'cash_settlement_v4' => true, 'execution_qc_v4' => true, 'budget_backlog_v4' => true,
            'steps' => app(WorkOrderWorkflowService::class)->validateSteps([
                ['key' => 'v4_demo_supervisor', 'label' => 'Persetujuan Supervisor', 'checkpoint' => 'start',
                    'resolver' => 'job_title', 'job_title_id' => $titles['supervisor'], 'requires_estimate' => true],
                ['key' => 'v4_demo_manager', 'label' => 'Persetujuan Manager', 'checkpoint' => 'start',
                    'resolver' => 'job_title', 'job_title_id' => $titles['manager']],
            ]),
        ];
        $existing = WorkOrderWorkflow::query()->where('g001_m001_unit_id', $unit->id)->where('version', 2)->first();
        if ($existing) {
            foreach ($values as $field => $value) {
                if ($existing->{$field} != $value) {
                    throw new RuntimeException('Versi workflow SD 2 sudah digunakan konfigurasi lain.');
                }
            }
            if ($existing->status !== 'published' || app(WorkOrderWorkflowService::class)->current($unit->id)?->id !== $existing->id) {
                throw new RuntimeException('Workflow V4 demo bukan versi aktif; tidak diubah.');
            }

            return $existing;
        }
        if (WorkOrderWorkflow::query()->where('g001_m001_unit_id', $unit->id)
            ->where(fn ($q) => $q->where('version', '>=', 2)->orWhere('status', 'published'))->exists()) {
            throw new RuntimeException('Workflow SD sudah dikonfigurasi; seeder tidak menimpanya.');
        }
        $workflow = WorkOrderWorkflow::query()->create($values + [
            'g001_m001_unit_id' => $unit->id, 'version' => 2, 'status' => 'draft', 'created_by' => $admin->id,
        ]);
        app(WorkOrderWorkflowService::class)->publish($workflow, $admin);

        return $workflow->fresh();
    }

    private function inspector(G001M001Unit $unit, int $title): User
    {
        $user = User::query()->where('username', 'qc.fas')->first();
        if ($user) {
            if ($user->email !== 'qc.fas@invman.invalid' || $user->name !== self::PREFIX.' Pemeriksa Material'
                || (int) $user->g001_m001_unit_id !== (int) $unit->id || ! $user->is_enabled
                || ! WorkOrderAssignment::query()->where('user_id', $user->id)->where('work_order_job_title_id', $title)
                    ->where('g001_m001_unit_id', $unit->id)->where('is_active', true)->exists()) {
                throw new RuntimeException('Identitas atau penugasan QC demo berubah; tidak ditimpa.');
            }

            return $user;
        }
        $user = User::query()->create([
            'username' => 'qc.fas', 'email' => 'qc.fas@invman.invalid', 'name' => self::PREFIX.' Pemeriksa Material',
            'g001_m001_unit_id' => $unit->id, 'email_verified_at' => now(), 'is_enabled' => true,
            'password' => Hash::make(config('security.seed_demo_password') ?: 'password'),
        ]);
        WorkOrderAssignment::query()->create([
            'user_id' => $user->id, 'work_order_job_title_id' => $title,
            'g001_m001_unit_id' => $unit->id, 'is_active' => true,
        ]);

        return $user;
    }

    private function image(string $label): string
    {
        $image = imagecreatetruecolor(440, 100);
        imagefill($image, 0, 0, imagecolorallocate($image, 250, 250, 250));
        $ink = imagecolorallocate($image, 20, 20, 20);
        imagestring($image, 5, 10, 15, 'DEMO - BUKAN BUKTI OPERASIONAL', $ink);
        imagestring($image, 4, 10, 50, $label, $ink);
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function proof(User $actor, Ticket $ticket, int $version): string
    {
        $path = WorkOrderExecutionService::evidenceDirectory($actor).'/'.Str::uuid().'.png';
        $this->files[] = $path;
        if (! Storage::disk('local')->put($path, $this->image('HASIL SIMULASI '.$ticket->id.' V'.$version), 'private')) {
            throw new RuntimeException('Bukti demo gagal disimpan.');
        }

        return $path;
    }
}
