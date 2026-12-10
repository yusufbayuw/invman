<?php

use App\Filament\Pages\BacklogRka;
use App\Filament\Pages\PengetahuanHasilPekerjaan;
use App\Filament\Pages\PersetujuanPengadaan;
use App\Models\G001M001Unit;
use App\Models\Ticket;
use App\Models\TicketCategory;
use App\Models\TicketTeamMember;
use App\Models\User;
use App\Models\WorkOrderAssignment;
use App\Models\WorkOrderJobTitle;
use App\Models\WorkOrderWorkflow;
use App\Services\TicketMaintenanceService;
use App\Services\TicketService;
use App\Services\WorkOrderBacklogService;
use App\Services\WorkOrderCashService;
use App\Services\WorkOrderExecutionService;
use App\Services\WorkOrderHandlingService;
use App\Services\WorkOrderMaterialsService;
use App\Services\WorkOrderWorkflowService;
use Filament\Facades\Filament;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

$root = dirname(__DIR__, 3);
$qa = $root.'/output/operational-uat-runtime/app';
$out = $root.'/docs/operational-readiness/evidence/2026-11-04';
$fixtureFile = $root.'/output/operational-uat-runtime/maintenance-v4-fixture.json';
require $qa.'/vendor/autoload.php';
$app = require $qa.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('INVMAN_V4_BROWSER_QA') !== '1' || ! app()->environment('local')
    || DB::getDriverName() !== 'mysql' || DB::getDatabaseName() !== 'invman_uat_20261104'
    || config('app.url') !== 'http://127.0.0.1:8876'
    || config('security.seed_demo_users') !== true) {
    throw new RuntimeException('Requires explicit isolated synthetic browser QA environment.');
}
$assert = static function (bool $ok, string $message): void {
    if (! $ok) {
        throw new RuntimeException($message);
    }
};
$w = app(WorkOrderWorkflowService::class);
$m = app(TicketMaintenanceService::class);

$material = app(WorkOrderMaterialsService::class);
$handling = app(WorkOrderHandlingService::class);
$execution = app(WorkOrderExecutionService::class);
$rka = app(WorkOrderBacklogService::class);
$mode = $argv[1] ?? '';
if ($mode === 'prepare') {
    $assert(! is_file($fixtureFile), 'Refuse to overwrite an existing V4 browser fixture.');
    $assert(! G001M001Unit::query()->where('name', 'Synthetic Maintenance V4 UAT')->exists(), 'V4 synthetic unit already exists.');
    $password = config('security.seed_demo_password');
    $assert(is_string($password) && strlen($password) >= 12, 'Synthetic seed password required.');
    $unit = G001M001Unit::create(['name' => 'Synthetic Maintenance V4 UAT']);
    $users = $titles = $actors = [];
    foreach (['reporter', 'team', 'staff', 'inspector', 'supervisor', 'manager'] as $role) {
        $username = 'qa.v4.'.$role;
        $assert(! User::query()->where('username', $username)->exists(), 'Synthetic actor already exists.');
        $users[$role] = User::create([
            'name' => 'Synthetic V4 '.ucfirst($role), 'username' => $username,
            'email' => $username.'@invman.local', 'password' => Hash::make($password),
            'g001_m001_unit_id' => $unit->id, 'is_enabled' => true,
        ]);
        $users[$role]->forceFill(['email_verified_at' => now()])->save();
        $actors[$role] = ['id' => $users[$role]->id, 'username' => $username];
    }
    $users['reporter']->assignRole(config('role.sarpras'));
    foreach (['staff', 'inspector'] as $role) {
        $users[$role]->assignRole(config('role.fasilitas'));
    }
    TicketTeamMember::create(['user_id' => $users['team']->id, 'team_name' => 'Synthetic V4 field',
        'team_type' => 'field', 'position' => 'lead', 'is_active' => true]);
    foreach (['staff', 'supervisor', 'manager'] as $role) {
        $titles[$role] = WorkOrderJobTitle::create(['name' => 'Synthetic V4 '.ucfirst($role)]);
        WorkOrderAssignment::create(['user_id' => $users[$role]->id,
            'work_order_job_title_id' => $titles[$role]->id, 'g001_m001_unit_id' => $unit->id]);
    }
    WorkOrderAssignment::create(['user_id' => $users['inspector']->id,
        'work_order_job_title_id' => $titles['staff']->id, 'g001_m001_unit_id' => $unit->id]);
    $admin = User::where('username', 'admin')->firstOrFail();
    $workflow = WorkOrderWorkflow::create([
        'g001_m001_unit_id' => $unit->id, 'version' => 1, 'status' => 'draft', 'created_by' => $admin->id,
        'assign_job_title_id' => $titles['staff']->id, 'close_job_title_id' => $titles['staff']->id,
        'purchase_supervisor_title_id' => $titles['supervisor']->id, 'purchase_manager_title_id' => $titles['manager']->id,
        'material_procurement_v4' => true, 'cash_settlement_v4' => true, 'execution_qc_v4' => true, 'budget_backlog_v4' => true,
        'steps' => collect(['supervisor', 'manager'])->map(fn ($stage) => [
            'key' => 'start_'.$stage, 'label' => 'Start '.$stage, 'checkpoint' => 'start',
            'resolver' => 'job_title', 'job_title_id' => $titles[$stage]->id,
        ])->all(),
    ]);
    $w->publish($workflow, $admin);
    $open = function (string $title) use ($users): Ticket {
        auth()->setUser($users['reporter']);
        return app(TicketService::class)->open($users['reporter'], [
            'ticket_category_id' => TicketCategory::where('slug', 'maintenance_building')->firstOrFail()->id,
            'title' => $title, 'location' => 'Synthetic classroom',
            'description' => 'Synthetic browser scenario. No real asset or actual payment.',
        ]);
    };
    $repair = $open('Synthetic V4 repair');
    $viewerPath = 'tickets/attachments/qa-conversation-'.Str::uuid().'.png';
    $viewerImage = \Illuminate\Http\UploadedFile::fake()->image('qa-conversation.png', 36, 36);
    $assert(\Illuminate\Support\Facades\Storage::disk('local')->put($viewerPath, $viewerImage->getContent()), 'Cannot write synthetic comment attachment.');
    $viewerComment = app(TicketService::class)->comment($repair, $users['reporter'], 'Synthetic compact conversation preview.');
    app(TicketService::class)->attach($repair, $users['reporter'], [$viewerPath], $viewerComment);

    $handling->recordPlan($repair, $users['staff'], 'repair', 'internal', null, null, 'Synthetic internal repair selected.', 0);
    foreach (['supervisor', 'manager'] as $role) {
        $w->decide($w->next($repair->fresh(), 'start'), $users[$role], true, 'Synthetic start approval.');
    }
    $m->approve($repair, $users['staff'], $users['team']->id);
    $m->accept($repair, $users['team']);
    $repair = $repair->fresh();
    $line = $material->addRequirement($repair, $users['team'], 'Synthetic V4 panel', 'lembar', 2);
    $material->allocateStock($line, $users['staff'], 0, 'Synthetic physical stock');
    $order = $material->submitShortage($line, $users['team'], 2, 'Synthetic material shortage.', (string) Str::uuid());
    $revision = $material->reviewShortage($order, $users['staff'], null, 2, 'Synthetic durable panel', 1000000, 'RKA-QA-V4', 'Synthetic manual budget reference.');
    $replace = $open('Synthetic V4 replacement');
    $handling->recordPlan($replace, $users['staff'], 'replace', null, null, null, 'Synthetic replacement is more economical.', 0);
    $assert($repair->budgetBacklogEnabled() && $replace->fresh()->budgetBacklogEnabled(), 'V4 profile must be pinned.');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $manifest = [
        'actors' => $actors, 'repair' => ['id' => $repair->id, 'number' => $repair->number, 'line' => $line->id,
            'order' => $order->id, 'revision' => $revision->id],
        'replace' => ['id' => $replace->id, 'number' => $replace->number],
        'urls' => ['procurement' => PersetujuanPengadaan::getUrl(), 'awareness' => PengetahuanHasilPekerjaan::getUrl(), 'backlog' => BacklogRka::getUrl()],
        'year' => now()->year, 'due_on' => now()->addDays(30)->toDateString(),
    ];
    file_put_contents($fixtureFile, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    foreach (['invoice' => 53, 'proof1' => 61, 'proof2' => 67] as $label => $width) {
        $image = imagecreatetruecolor($width, 40);
        imagefill($image, 0, 0, imagecolorallocate($image, $width, 100, 155));
        imagepng($image, dirname($fixtureFile).'/v4-'.$label.'.png');
        imagedestroy($image);
    }
    echo "Synthetic V4 fixture prepared; no real transaction or production database used.\n";
    exit;
}

$assert(in_array($mode, ['state', 'verify'], true) && is_file($fixtureFile), 'Existing synthetic fixture required.');
$fixture = json_decode(file_get_contents($fixtureFile), true, flags: JSON_THROW_ON_ERROR);
$repair = Ticket::findOrFail($fixture['repair']['id']);
$replace = Ticket::findOrFail($fixture['replace']['id']);
$order = $repair->materialPurchaseOrders()->findOrFail($fixture['repair']['order']);
$line = $repair->workOrderMaterials()->findOrFail($fixture['repair']['line']);
$staff = User::findOrFail($fixture['actors']['staff']['id']);
$cash = $order->status === 'ordered' || $order->status === 'approved'
    ? app(WorkOrderCashService::class)->summary($order, $staff) : null;
$results = $repair->executionResults()->orderBy('version')->with('decisions')->get();
$backlog = $replace->workOrderBacklogs()->with('budgetReview', 'events')->first();
$state = [
    'repair_status' => $repair->status, 'order_status' => $order->status,
    'cash' => $cash ? ['received' => $cash->disbursed, 'spent' => $cash->verifiedSpend,
        'returned' => $cash->confirmedReturns, 'outstanding' => $cash->outstanding,
        'pending_advance' => $cash->pendingAdvance, 'pending_spend' => $cash->pendingSpend,
        'pending_return' => $cash->pendingReturn, 'status' => $cash->status] : null,
    'material' => $execution->materialSummary($line),
    'results' => $results->map(fn ($result) => ['version' => $result->version,
        'proof_count' => count($result->evidence), 'decisions' => $result->decisions->map(fn ($d) => [
            'stage' => $d->stage, 'decision' => $d->decision, 'actor' => $d->actor_id,
        ])->all()])->all(),
    'safe_released' => $repair->maintenance->asset_released_at !== null,
    'replace_status' => $replace->status, 'replace_released' => $replace->maintenance->asset_released_at !== null,
    'replace_has_fake_execution' => $replace->maintenance->work_finished_at !== null || $replace->executionResults()->exists(),
    'backlog' => $backlog ? ['status' => $backlog->status, 'year' => $backlog->target_year,
        'version' => $backlog->version, 'amount' => $backlog->budgetReview->estimate_idr,
        'availability' => $backlog->budgetReview->availability, 'events' => $backlog->events->count(),
        'external_reference' => $backlog->external_reference] : null,
];
if ($mode === 'verify') {
    $assert($state['repair_status'] === 'closed' && $state['safe_released'], 'Repair must close with explicit safety release.');
    $assert($state['cash']['status'] === 'settled' && $state['cash']['spent'] === 850000
        && $state['cash']['returned'] === 150000 && $state['cash']['outstanding'] === 0, 'Exact cash ledger reconciliation failed.');
    $assert($state['material']['used'] === '1.000' && $state['material']['returned'] === '1.000'
        && $state['material']['unaccounted'] === '0.000', 'Material accountability failed.');
    $assert(count($state['results']) === 2 && $state['results'][0]['decisions'][0]['decision'] === 'rejected'
        && $state['results'][0]['proof_count'] === 1 && $state['results'][1]['proof_count'] === 1, 'Rework version/evidence lost.');
    $expected = ['staff', 'reporter', 'supervisor', 'manager'];
    foreach ($expected as $stage) {
        $decision = collect($state['results'][1]['decisions'])->firstWhere('stage', $stage);
        $assert($decision && $decision['actor'] === $fixture['actors'][$stage]['id']
            && $decision['decision'] === (in_array($stage, ['staff', 'reporter']) ? 'accepted' : 'acknowledged'), 'Distinct QC or awareness decision missing: '.$stage);
    }
    $assert($state['replace_status'] === 'closed' && ! $state['replace_released'] && ! $state['replace_has_fake_execution'], 'Replacement must not fabricate work or release an asset.');
    $assert($state['backlog']['status'] === 'submitted' && $state['backlog']['year'] === $fixture['year'] + 2
        && $state['backlog']['version'] === 3 && $state['backlog']['events'] === 3
        && $state['backlog']['external_reference'] === 'QA-RKA-HANDOFF', 'Durable carry-forward and handoff failed.');
    $state['pass'] = true;
    file_put_contents($out.'/maintenance-v4-database-invariants.json', json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
}
echo json_encode($state, JSON_THROW_ON_ERROR).PHP_EOL;
