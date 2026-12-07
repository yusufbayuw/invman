<?php

use App\Models\{G001M001Unit, Ticket, TicketCategory, TicketTeamMember, User, WorkOrderAssignment, WorkOrderJobTitle, WorkOrderMaterialLine, WorkOrderMaterialOrder, WorkOrderWorkflow};
use App\Services\{TicketMaintenanceService, TicketService, WorkOrderBacklogService, WorkOrderCashService, WorkOrderExecutionService, WorkOrderHandlingService, WorkOrderMaterialsService, WorkOrderWorkflowService};
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\{Artisan, DB, Notification};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('INVMAN_FINAL_QA') !== '1' || ! app()->environment('testing')
    || DB::getDriverName() !== 'mysql' || DB::getDatabaseName() !== 'invman_ci') {
    throw new RuntimeException('Requires explicit isolated MySQL invman_ci testing database.');
}
Notification::fake();
$require = static function (bool $ok, string $message): void {
    if (! $ok) {
        throw new RuntimeException($message);
    }
};
$wait = static function (string $file): void {
    $until = microtime(true) + 20;
    while (! is_file($file)) {
        if (microtime(true) > $until) {
            throw new RuntimeException('Concurrency synchronization timeout.');
        }
        usleep(20000);
    }
};
$budgetData = static fn (): array => [
    'budget_year' => now()->year, 'availability' => 'unavailable',
    'estimate_idr' => 1000000, 'available_idr' => 0, 'reference' => 'SYNTHETIC-RKA',
    'budget_notes' => 'Synthetic budget not available.', 'target_year' => now()->year + 1,
    'risk' => 'high', 'recommendation' => 'Synthetic carry-forward for next year.',
    'due_on' => now()->addDays(30)->toDateString(),
];
if (($argv[1] ?? '') === 'worker') {
    $p = json_decode(file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR);
    $actor = User::findOrFail($p['actor']);
    $ticket = Ticket::findOrFail($p['ticket']);
    $prefix = $p['prefix'];
    if ($p['slot'] === 'first') {
        $table = match ($p['action']) {
            'advance' => 'work_order_cash_entries',
            'use' => 'work_order_material_dispositions',
            'backlog' => 'work_order_budget_reviews',
        };
        $reached = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($table, $prefix, $wait, &$reached): void {
            $normalized = str_replace([chr(96), '"'], '', strtolower(ltrim($sql)));
            if (! $reached && str_starts_with($normalized, 'insert into '.$table.' ')) {
                $reached = true;
                file_put_contents($prefix.'.first-locked', 'ready');
                $wait($prefix.'.release');
            }
        });
    } else {
        file_put_contents($prefix.'.second-started', 'ready');
    }
    try {
        match ($p['action']) {
            'advance' => app(WorkOrderCashService::class)->advance(WorkOrderMaterialOrder::findOrFail($p['order']), $actor,
                $p['revision'], 700000, 'SYNTHETIC-ADV-'.$p['slot'], (string) Str::uuid()),
            'use' => app(WorkOrderExecutionService::class)->recordMaterial(WorkOrderMaterialLine::findOrFail($p['line']),
                $actor, 0, 'use', '1.500', 'Synthetic concurrent material consumption.', null, (string) Str::uuid()),
            'backlog' => app(WorkOrderBacklogService::class)->record($ticket, $actor, $p['source'], 0, $budgetData()),
        };
        echo 'committed';
    } catch (ValidationException) {
        echo 'rejected';
    }
    exit;
}

Artisan::call('db:seed', ['--class' => RoleSeeder::class, '--force' => true]);
$unit = G001M001Unit::create(['name' => 'Synthetic V4 concurrency '.Str::random(8)]);
$actors = [];
foreach (['reporter', 'team', 'staff1', 'staff2', 'supervisor', 'manager', 'admin'] as $key) {
    $actors[$key] = User::factory()->create(['g001_m001_unit_id' => $unit->id]);
}
$actors['reporter']->assignRole(config('role.sarpras'));
$actors['admin']->assignRole(config('role.admin'));
$actors['staff1']->assignRole(config('role.fasilitas'));
$actors['staff2']->assignRole(config('role.fasilitas'));
TicketTeamMember::create(['user_id' => $actors['team']->id, 'team_name' => 'Synthetic V4 concurrency team',
    'team_type' => 'field', 'position' => 'lead', 'is_active' => true]);
$titles = [];
foreach (['staff', 'supervisor', 'manager'] as $role) {
    $titles[$role] = WorkOrderJobTitle::create(['name' => 'Synthetic V4 '.$role.' '.Str::random(8)]);
    foreach ($role === 'staff' ? ['staff1', 'staff2'] : [$role] as $member) {
        WorkOrderAssignment::create(['user_id' => $actors[$member]->id,
            'work_order_job_title_id' => $titles[$role]->id, 'g001_m001_unit_id' => $unit->id]);
    }
}
$workflow = WorkOrderWorkflow::create([
    'g001_m001_unit_id' => $unit->id, 'version' => 1, 'status' => 'draft', 'created_by' => $actors['admin']->id,
    'assign_job_title_id' => $titles['staff']->id, 'material_procurement_v4' => true,
    'cash_settlement_v4' => true, 'execution_qc_v4' => true, 'budget_backlog_v4' => true,
    'purchase_supervisor_title_id' => $titles['supervisor']->id, 'purchase_manager_title_id' => $titles['manager']->id,
    'steps' => collect(['supervisor', 'manager'])->map(fn ($role) => [
        'key' => 'start_'.$role, 'label' => 'Start '.$role, 'checkpoint' => 'start',
        'resolver' => 'job_title', 'job_title_id' => $titles[$role]->id,
    ])->all(),
]);
$w = app(WorkOrderWorkflowService::class);
$w->publish($workflow, $actors['admin']);
$material = app(WorkOrderMaterialsService::class);
$execution = app(WorkOrderExecutionService::class);
$backlog = app(WorkOrderBacklogService::class);
$open = function (string $title) use ($actors): Ticket {
    return app(TicketService::class)->open($actors['reporter'], [
        'ticket_category_id' => TicketCategory::where('slug', 'maintenance_building')->firstOrFail()->id,
        'title' => $title, 'description' => 'Synthetic maintenance concurrency fixture.', 'location' => 'QA',
    ]);
};
$start = function (string $title) use ($actors, $open, $w): Ticket {
    $ticket = $open($title);
    foreach (['supervisor', 'manager'] as $role) {
        $w->decide($w->next($ticket->fresh(), 'start'), $actors[$role], true, 'Synthetic start decision.');
    }
    app(TicketMaintenanceService::class)->approve($ticket, $actors['staff1'], $actors['team']->id);
    app(TicketMaintenanceService::class)->accept($ticket, $actors['team']);
    return $ticket->fresh();
};

$dir = sys_get_temp_dir().'/invman-v4-race-'.bin2hex(random_bytes(10));
$require(mkdir($dir, 0700), 'Cannot create isolated synchronization directory.');
$spawn = static function (array $data) use ($dir): array {
    $file = $dir.'/'.$data['action'].'-'.$data['slot'].'.json';
    file_put_contents($file, json_encode($data, JSON_THROW_ON_ERROR));
    $process = proc_open([PHP_BINARY, '-c', php_ini_loaded_file(), __FILE__, 'worker', $file],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($process)) {
        throw new RuntimeException('Worker startup failed.');
    }
    fclose($pipes[0]);
    return [$process, $pipes];
};
$finish = static function (array $worker): string {
    [$process, $pipes] = $worker;
    $out = trim(stream_get_contents($pipes[1]));
    $err = trim(stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('Worker failed: '.$err);
    }
    return $out;
};
$race = function (array $data, int $first, int $second) use ($dir, $wait, $spawn, $finish, $require): array {
    $prefix = $dir.'/'.$data['action'];
    $a = $spawn($data + ['slot' => 'first', 'actor' => $first, 'prefix' => $prefix]);
    $b = null;
    try {
        $wait($prefix.'.first-locked');
        $b = $spawn($data + ['slot' => 'second', 'actor' => $second, 'prefix' => $prefix]);
        $wait($prefix.'.second-started');
        usleep(250000);
    } finally {
        file_put_contents($prefix.'.release', 'release');
    }
    $require($b !== null, 'Second worker not started.');
    $outcomes = [$finish($a), $finish($b)];
    sort($outcomes);
    $require($outcomes === ['committed', 'rejected'], $data['action'].' must commit exactly once.');
    return $outcomes;
};

$ticket = $start('Synthetic concurrent cash');
$line = $material->addRequirement($ticket, $actors['team'], 'Synthetic cash material', 'pcs', 2);
$material->allocateStock($line, $actors['staff1'], 0, 'Synthetic stock');
$order = $material->submitShortage($line, $actors['team'], 2, 'Synthetic shortage.', (string) Str::uuid());
$revision = $material->reviewShortage($order, $actors['staff1'], null, 2, 'Synthetic material spec', 1000000, 'QA-RKA-01', 'Synthetic review.');
foreach (['supervisor', 'manager'] as $role) {
    $material->decideProcurement($order, $actors[$role], $revision->id, $role, 'approved', 'Synthetic procurement approval.');
}
$cashRace = $race(['action' => 'advance', 'ticket' => $ticket->id, 'order' => $order->id, 'revision' => $revision->id],
    $actors['staff1']->id, $actors['staff2']->id);
$cash = app(WorkOrderCashService::class)->summary($order, $actors['staff1']);
$require($cash->committed === 700000 && $cash->pendingAdvance === 700000 && $cash->disbursed === 0,
    'Concurrent advances exceeded ceiling or fabricated cash receipt.');
$require($ticket->events()->where('action', 'work_order_cash_advance_recorded')->count() === 1, 'Duplicate cash event.');

$ticket2 = $start('Synthetic concurrent material');
$line2 = $material->addRequirement($ticket2, $actors['team'], 'Synthetic issued material', 'pcs', 2);
$material->allocateStock($line2, $actors['staff1'], 2, 'Synthetic stock');
$material->issue($line2, $actors['staff1'], 2);
$materialRace = $race(['action' => 'use', 'ticket' => $ticket2->id, 'line' => $line2->id], $actors['team']->id, $actors['team']->id);
$balances = $execution->materialSummary($line2->fresh());
$require($balances['used'] === '1.500' && $balances['available'] === '0.500'
    && $line2->dispositions()->count() === 1, 'Concurrent material use overdraws issued quantity.');

$ticket3 = $open('Synthetic concurrent RKA backlog');
app(WorkOrderHandlingService::class)->recordPlan($ticket3, $actors['staff1'], 'defer', null, null, null,
    'Synthetic follow-up deferred pending budget.', 0);
$source = $backlog->source($ticket3->fresh());
$backlogRace = $race(['action' => 'backlog', 'ticket' => $ticket3->id, 'source' => $source['key']],
    $actors['staff1']->id, $actors['staff2']->id);
$entry = $ticket3->workOrderBacklogs()->sole();
$require($ticket3->budgetReviews()->count() === 1 && $entry->version === 1 && $entry->events()->count() === 1,
    'Concurrent RKA recommendations duplicated source or history.');

echo json_encode(['pass' => true, 'cash_advance_race' => $cashRace, 'cash_committed' => $cash->committed,
    'material_use_race' => $materialRace, 'material_balance' => $balances, 'rka_source_race' => $backlogRace,
    'rka_entries' => $ticket3->workOrderBacklogs()->count(), 'rka_reviews' => $ticket3->budgetReviews()->count()],
    JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
foreach (glob($dir.'/*') as $file) {
    unlink($file);
}
rmdir($dir);
