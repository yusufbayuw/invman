<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>Formulir Perawatan {{ $ticket->number }}</title>
<style>
@page { margin: 12mm 13mm; }
body { font-family: DejaVu Sans, sans-serif; font-size: 10pt; color: #18212d; line-height: 1.16; margin: 0; }
h1 { text-align: center; font-size: 14pt; margin: 0 0 4pt; }
small { color: #475467; font-size: 8pt; }
.subtitle { text-align: center; margin: 0 0 7pt; }
h2 { color: #19416e; font-size: 10.5pt; margin: 7pt 0 2pt; padding-bottom: 2pt; border-bottom: 1px solid #b6c4d5; page-break-after: avoid; }
p { margin: 3pt 0; }
table { width: 100%; border-collapse: collapse; }
td, th { text-align: left; vertical-align: top; padding: 1.5pt 4pt; }
th { background: #eef2f8; }
thead { display: table-header-group; }
.bordered td, .bordered th { border: 1px solid #c7cbd1; }
.key { width: 31%; color: #475467; }
.long { white-space: pre-wrap; word-wrap: break-word; }
.pair-key { width: 19%; color: #475467; }
.pair-value { width: 31%; }
.narrative { margin: 3pt 4pt; }
.receipt-summary, .audit-row { page-break-inside: avoid; }
.note { border-top: 1px solid #b7bdc9; padding-top: 4pt; margin-top: 6pt; font-size: 8pt; color: #475467; }
.page-footer { position: fixed; bottom: -7mm; left: 0; right: 0; font-size: 8pt; color: #667085; text-align: right; }
.status { text-align: center; font-weight: bold; font-size: 10pt; padding: 5pt; background: #f5f7fa; border: 1px solid #adb8c9; }
</style>
</head>
<body>
@php
    $case = $ticket->maintenance;
    $plan = $ticket->handlingPlan;
    $intake = $ticket->workOrderIntake;
    $assessment = $ticket->workOrderAssessments->sortByDesc('version')->first();
    $execution = $ticket->executionQcEnabled() ? $ticket->currentExecutionResult : null;
    $closed = $ticket->status === 'closed';
    $cancelled = $ticket->status === 'cancelled';
    $finished = $case->work_finished_at !== null;
    $noRepair = $closed && $plan && $plan->decision !== 'repair';
    $rework = !$finished && (filled($case->repair_actions) || $execution);
    $approvalHistory = $ticket->workOrderApprovalHistory->filter(fn ($approval) =>
        $approval->decided_at || $approval->superseded_at || in_array($approval->status, ['approved', 'rejected'], true));
    $hasActivity = \App\Filament\Resources\TicketResource::hasMaintenanceActivity($ticket);
    $hierarchyAudit = $ticket->operationalOverrides;
    $acceptEvent = $case->accepted_at ? $ticket->events()->whereIn('action', ['maintenance_accepted', 'maintenance_accept_overridden'])->with('actor')->latest('id')->first() : null;
    $finishEvent = $finished ? $ticket->events()->whereIn('action', ['maintenance_work_finished', 'maintenance_finish_overridden'])->with('actor')->latest('id')->first() : null;
    $overrideLabels = ['open_on_behalf' => 'Pelaporan atas nama pegawai', 'work_order_decision' => 'Keputusan persetujuan', 'work_order_estimate' => 'Pencatatan estimasi', 'approve_assign' => 'Penugasan petugas', 'accept_task' => 'Penerimaan tugas', 'finish_work' => 'Pencatatan hasil', 'verify_work' => 'Verifikasi hasil', 'close_work' => 'Pengesahan akhir'];
    $executionModes = ['internal' => 'Tim internal', 'external' => 'Vendor eksternal', 'hybrid' => 'Gabungan internal/vendor'];
    $outcomes = ['complete' => 'Selesai sempurna', 'temporary' => 'Selesai sementara', 'unrepairable' => 'Tidak dapat diperbaiki'];
    $assetTypes = app(\App\Services\TicketService::class)->assetTypeOptions();
    $date = fn ($value) => $value?->format('d/m/Y H:i');
@endphp
<h1>{{ $hasActivity ? 'FORMULIR PERMINTAAN PERAWATAN / PERBAIKAN' : 'BUKTI LAPORAN KERUSAKAN' }}</h1>
<div class="subtitle">
    Dokumen: <strong>{{ $ticket->number }}</strong> · Dicetak {{ now()->format('d/m/Y H:i') }}<br>
    <small>Rekaman digital InvMan · Persetujuan dan identitas bersumber dari akun login</small>
</div>
<div class="page-footer">InvMan · {{ $ticket->number }}</div>
<div class="status">
    @if($cancelled)
        LAPORAN DIBATALKAN — BUKAN BUKTI PERBAIKAN
    @elseif($closed)
        @if($noRepair)
            DITUTUP TANPA PERBAIKAN — KEPUTUSAN ADMINISTRATIF
        @elseif($case->final_approved_at)
            DOKUMEN PENYELESAIAN — {{ $case->asset_released_at ? 'LAYAK PAKAI' : 'TANPA PERNYATAAN LAYAK PAKAI' }}
        @else
            DITUTUP — PENGESAHAN AKHIR TIDAK TERCATAT
        @endif
    @else
        DOKUMEN DALAM PROSES — {{ mb_strtoupper(\App\Filament\Resources\TicketResource::statusLabel($ticket->status)) }}
    @endif
</div>

<h2>I. DATA PEMOHON</h2>
<table>
<tr>
<td class="pair-key">Nama pelapor</td><td class="pair-value">{{ $ticket->reporter?->name ?? 'Tidak tercatat' }}</td>
@if($ticket->unit)<td class="pair-key">Unit kerja</td><td class="pair-value">{{ $ticket->unit->name }}</td>@else<td colspan="2"></td>@endif
</tr>
<tr>
<td class="pair-key">Tanggal / jam</td><td class="pair-value">{{ $date($ticket->created_at) }}</td>
@if($ticket->management)<td class="pair-key">Pengelola</td><td class="pair-value">{{ $ticket->management->name }}</td>@else<td colspan="2"></td>@endif
</tr>
@if(filled($ticket->location))<tr><td class="pair-key">Lokasi kerusakan</td><td colspan="3">{{ $ticket->location }}</td></tr>@endif
</table>

<h2>II. DESKRIPSI KERUSAKAN</h2>
<table>
<tr><td class="pair-key">Jenis masalah</td><td class="pair-value">{{ $ticket->category?->name ?? 'Tidak tercatat' }}</td>
<td class="pair-key">Prioritas</td><td class="pair-value">{{ \App\Filament\Resources\TicketResource::PRIORITY_LABELS[$ticket->priority] ?? $ticket->priority }}</td></tr>
@if(filled($ticket->reported_urgency))
<tr><td class="pair-key">Urgensi pelapor</td><td colspan="3">{{ ['normal' => 'Biasa', 'urgent' => 'Penting', 'emergency' => 'Darurat'][$ticket->reported_urgency] ?? $ticket->reported_urgency }}</td></tr>
@endif
</table>
<p class="long narrative"><b>Uraian kerusakan</b><br>{{ $ticket->description }}</p>
@if($ticket->visibleAssets->isNotEmpty())
<table>
<tr><td class="key">Inventaris terkait</td><td>
@foreach($ticket->visibleAssets as $asset)
{{ $asset->asset_name }} ({{ $assetTypes[$asset->asset_type] ?? $asset->asset_type }} #{{ $asset->asset_id }})@if(!$loop->last)<br>@endif
@endforeach
</td></tr>
@if($case->asset_hold_at || $case->asset_released_at)
<tr><td class="key">Kondisi kelayakan</td><td>{{ $case->asset_released_at ? 'Dinyatakan layak pakai pada tiket ini setelah pemeriksaan' : 'Belum dinyatakan layak pakai / penahanan aset tetap berlaku' }}</td></tr>
@endif
</table>
@endif

@if($intake || $assessment || $plan || $case->approved_at || $case->accepted_at || $approvalHistory->isNotEmpty() || $ticket->workOrderRevisions->isNotEmpty() || $ticket->workOrderEstimates->isNotEmpty())
<h2>III. VALIDASI &amp; PERSETUJUAN</h2>
<table>
@if($intake)<tr><td class="key">Laporan diterima</td><td>{{ $intake->receiver?->name ?? 'Tidak tercatat' }} · {{ $date($intake->received_at) }}</td></tr>@endif
@if($assessment)
<tr><td class="key">Penilaian awal (v{{ $assessment->version }})</td><td>{{ $assessment->recorder?->name ?? 'Tidak tercatat' }} · {{ $date($assessment->recorded_at) }}</td></tr>
@endif
@if($plan)
<tr><td class="key">Keputusan penanganan</td><td>{{ \App\Filament\Support\TicketWorkForms::DECISIONS[$plan->decision] ?? $plan->decision }} · v{{ $plan->version }}<br><small>{{ $plan->recorder?->name ?? 'Tidak tercatat' }} · {{ $date($plan->recorded_at) }}</small></td></tr>

@if($plan->execution_mode)<tr><td class="key">Pelaksana</td><td>{{ $executionModes[$plan->execution_mode] ?? $plan->execution_mode }}</td></tr>@endif
@if(filled($plan->vendor_name))<tr><td class="key">Vendor</td><td>{{ $plan->vendor_name }}</td></tr>@endif

@if($plan->acknowledged_at)<tr><td class="key">Diketahui pelapor</td><td>{{ $plan->acknowledger?->name ?? 'Tidak tercatat' }} · {{ $date($plan->acknowledged_at) }}</td></tr>@endif
@endif
@if($case->approved_at)
<tr><td class="key">Disetujui oleh</td><td>{{ $case->approver?->name ?? 'Tidak tercatat' }} · {{ $date($case->approved_at) }}</td></tr>
@endif
@if($ticket->assignee && !$case->accepted_at)<tr><td class="key">Petugas ditugaskan</td><td>{{ $ticket->assignee->name }}</td></tr>@endif
@if($case->accepted_at)
<tr><td class="key">Penerimaan tugas</td><td>Penerimaan dicatat oleh: <strong>{{ $case->technician?->name ?? $acceptEvent?->actor?->name ?? 'Tidak tercatat' }}</strong>@if($acceptEvent?->action === 'maintenance_accept_overridden') <small>(override)</small>@endif · {{ $date($case->accepted_at) }}</td></tr>
@endif

@if($case->approved_at || $intake)
<tr><td class="key">Tenggat penanganan</td><td>Respons: {{ $date($case->response_due_at) ?? 'Tidak tercatat' }} · Penyelesaian: {{ $date($case->resolution_due_at) ?? 'Tidak tercatat' }}</td></tr>
@endif
</table>
@if($assessment)<p class="long narrative"><b>Diagnosis awal:</b> {{ $assessment->diagnosis }}</p>@endif
@if($plan)<p class="long narrative"><b>Dasar keputusan:</b> {{ $plan->reason }}</p>@endif
@if(filled($plan?->vendor_scope))<p class="long narrative"><b>Lingkup pekerjaan:</b> {{ $plan->vendor_scope }}</p>@endif
@if(filled($case->approval_notes))<p class="long narrative"><b>Catatan persetujuan:</b> {{ $case->approval_notes }}</p>@endif

@if($approvalHistory->isNotEmpty())
<p><b>Jejak persetujuan Work Order</b>@if($ticket->workOrderApprovals->first()?->workflow?->version) · Versi alur {{ $ticket->workOrderApprovals->first()->workflow->version }}@endif</p>
<table class="bordered">
<thead><tr><th style="width:27%">Tahap</th><th style="width:18%">Status</th><th style="width:25%">Keputusan oleh / waktu</th><th>Catatan</th></tr></thead>
<tbody>
@foreach($approvalHistory->sortBy([['revision', 'asc'], ['sequence', 'asc']]) as $approval)
<tr>
<td>{{ $approval->label }}<br><small>Revisi {{ $approval->revision }} · {{ $approval->superseded_at ? 'Arsip' : 'Aktif' }} · {{ $approval->checkpoint === 'final' ? 'Pengesahan akhir' : 'Sebelum penugasan' }}</small></td>
<td>{{ ['approved' => 'Disetujui', 'rejected' => 'Ditolak', 'pending' => 'Menunggu', 'blocked' => 'Belum ada pejabat'][$approval->status] ?? $approval->status }}</td>
<td>@if($approval->decided_at){{ $approval->decisionMaker?->name ?? 'Tidak tercatat' }}<br><small>{{ $date($approval->decided_at) }}</small>@else Tidak diputuskan @endif</td>
<td class="long">{{ $approval->notes ?? '-' }}@if($approval->estimate_id)<br>Estimasi #{{ $approval->estimate_id }}@endif</td>
</tr>
@endforeach
</tbody></table>
@endif
@foreach($ticket->workOrderRevisions as $revision)
<p class="long"><b>Pengiriman ulang revisi {{ $revision->revision }}</b> · {{ $revision->actor?->name ?? 'Tidak tercatat' }} · {{ $date($revision->created_at) }}<br>{{ $revision->reason }}</p>
@endforeach
@foreach($ticket->workOrderEstimates as $estimate)
<p class="long"><b>Tinjauan / estimasi #{{ $estimate->id }}</b> · Versi {{ $estimate->version }} · Revisi laporan {{ $estimate->revision }}<br>
Pelaksana: {{ $executionModes[$estimate->execution_mode] ?? $estimate->execution_mode }}@if($estimate->vendor_name) · {{ $estimate->vendor_name }}@endif<br>
Diagnosis awal: {{ $estimate->diagnosis }}<br>
Total estimasi: Rp {{ number_format((int) $estimate->amount, 0, ',', '.') }}</p>
@if(!empty($estimate->materials))
<table class="bordered"><thead><tr><th>Rencana material</th><th>Jumlah</th><th>Satuan</th></tr></thead><tbody>
@foreach($estimate->materials as $part)<tr><td>{{ $part['name'] }}</td><td>{{ $part['quantity'] }}</td><td>{{ $part['unit'] }}</td></tr>@endforeach
</tbody></table>
@endif
@endforeach
@endif

@if($case->accepted_at || $finished || $rework || $ticket->workOrderMaterials->isNotEmpty() || $ticket->no_material_at || $plan?->vendor_dispatched_at)
<h2>IV. TINDAKAN PERBAIKAN</h2>
<table>
@if($ticket->assignee)<tr><td class="key">Teknisi penanggung jawab</td><td>{{ $ticket->assignee->name }}</td></tr>@endif
@if($case->accepted_at)<tr><td class="key">Tanggal mulai</td><td>{{ $date($case->accepted_at) }}</td></tr>@endif
@if($ticket->executionQcEnabled() && ($case->accepted_at || $execution))
<tr><td class="key">Perkembangan</td><td>{{ app(\App\Services\WorkOrderExecutionService::class)->summary($ticket) }}</td></tr>
@endif
@if($plan?->vendor_dispatched_at)
<tr><td class="key">Penyerahan ke vendor</td><td>{{ $plan->vendor_reference }} · {{ $date($plan->vendor_dispatched_at) }}</td></tr>
@endif
@if($plan?->vendor_completed_at)
<tr><td class="key">Hasil servis vendor</td><td>{{ $date($plan->vendor_completed_at) }}</td></tr>
@endif
@if($plan?->vendor_inspected_at)
<tr><td class="key">Pemeriksaan vendor</td><td>{{ $plan->vendor_accepted ? 'Sesuai' : 'Tidak sesuai' }} · {{ $date($plan->vendor_inspected_at) }}</td></tr>
@endif
@if($finished || $rework)
@if($rework)<tr><td class="key">Catatan hasil terdahulu</td><td>Hasil dikembalikan untuk perbaikan; belum menjadi hasil akhir yang diterima.</td></tr>@endif
@if($finished)<tr><td class="key">Tanggal selesai</td><td>{{ $date($case->work_finished_at) }}@if($case->outcome) · Hasil: {{ $outcomes[$case->outcome] ?? $case->outcome }}@endif</td></tr>@endif



@endif
</table>
@if($plan?->vendor_completed_at && filled($plan->vendor_result))<p class="long narrative"><b>Hasil servis vendor:</b> {{ $plan->vendor_result }}</p>@endif
@if($plan?->vendor_inspected_at && filled($plan->vendor_inspection_notes))<p class="long narrative"><b>Catatan pemeriksaan vendor:</b> {{ $plan->vendor_inspection_notes }}</p>@endif
@if($finished || $rework)
@if(filled($case->diagnosis))<p class="long narrative"><b>Analisis masalah:</b> {{ $case->diagnosis }}</p>@endif
@if(filled($case->repair_actions))<p class="long narrative"><b>Tindakan perbaikan:</b> {{ $case->repair_actions }}</p>@endif
@endif
@if($finished)
<p>Hasil dicatat oleh: <strong>{{ $execution?->submitter?->name ?? $finishEvent?->actor?->name ?? 'Tidak tercatat' }}</strong>@if($finishEvent?->action === 'maintenance_finish_overridden') <small>(override atas nama petugas)</small>@endif</p>
@endif
@if($ticket->no_material_at)
<p><b>Material:</b> Dikonfirmasi tidak memerlukan material.</p>
@elseif(!empty($case->materials))
<p><b>{{ $rework ? 'Material tercatat pada hasil sebelumnya' : 'Material / sparepart terpakai' }}</b></p>
<table class="bordered"><thead><tr><th>Nama material</th><th style="width:18%">Jumlah</th><th style="width:20%">Satuan</th></tr></thead><tbody>
@foreach($case->materials as $part)
<tr><td>{{ $part['name'] ?? '-' }}</td><td>{{ $part['quantity'] ?? '-' }}</td><td>{{ $part['unit'] ?? '-' }}</td></tr>
@endforeach
</tbody></table>
@elseif($ticket->workOrderMaterials->isNotEmpty())
<p><b>Kebutuhan material tercatat</b> <small>(bukan pemakaian aktual)</small></p>
<table class="bordered"><thead><tr><th>Nama material</th><th>Jumlah kebutuhan</th><th>Diserahkan</th><th>Satuan</th></tr></thead><tbody>
@foreach($ticket->workOrderMaterials as $part)
<tr><td>{{ $part->name }}</td><td>{{ $part->required_quantity }}</td><td>{{ $part->issued_quantity }}</td><td>{{ $part->unit }}</td></tr>
@endforeach
</tbody></table>
@elseif($finished)
<p><b>Material:</b> Tidak ada material tercatat.</p>
@endif
@endif

@if($finished || $case->verified_at || $case->final_approved_at || $closed || $cancelled)
<div class="receipt-summary">
<h2>V. SERAH TERIMA &amp; PENYELESAIAN</h2>
<table>
@if($cancelled)
@php($cancellation = $ticket->events()->where('action', 'maintenance_cancelled')->with('actor')->latest('id')->first())
<tr><td class="key">Pembatalan</td><td>{{ $cancellation?->actor?->name ?? 'Tidak tercatat' }}@if($cancellation?->created_at) · {{ $date($cancellation->created_at) }}@endif</td></tr>
@if(filled($cancellation?->notes))<tr><td class="key">Alasan pembatalan</td><td class="long">{{ $cancellation->notes }}</td></tr>@endif
@elseif($noRepair)
<tr><td class="key">Hasil penyelesaian</td><td>Tidak ada pekerjaan perbaikan yang diselesaikan. Penutupan berdasarkan keputusan administratif.</td></tr>
@elseif($finished)
<tr><td class="key">Verifikasi hasil</td><td>{{ $case->verified_at ? ($case->verifier?->name ?? 'Tidak tercatat').' · '.$date($case->verified_at) : 'Menunggu verifikasi sesuai alur tiket' }}</td></tr>
@endif
@if($case->final_approved_at)
<tr><td class="key">Pengesahan akhir</td><td>{{ $case->finalApprover?->name ?? 'Tidak tercatat' }} · {{ $date($case->final_approved_at) }}</td></tr>
@elseif($finished && !$closed)
<tr><td class="key">Pengesahan akhir</td><td>Belum disahkan</td></tr>
@endif
@if($ticket->executionQcEnabled() && $case->execution_acknowledged_at)
<tr><td class="key">Pengetahuan manajerial</td><td>{{ $date($case->execution_acknowledged_at) }}</td></tr>
@endif
</table>
</div>
@if(filled($case->closure_notes))<p class="long narrative"><b>Catatan pengesahan:</b> {{ $case->closure_notes }}</p>@endif
@endif

@if($execution && $execution->decisions->isNotEmpty())
<p><b>Pemeriksaan hasil v{{ $execution->version }}</b> @if($rework)<small>(hasil sebelumnya)</small>@endif</p>
<table class="bordered">
<thead><tr><th>Tahap</th><th>Keputusan</th><th>Oleh / waktu</th></tr></thead><tbody>
@foreach($execution->decisions->sortBy('id') as $decision)
<tr><td>{{ \App\Services\WorkOrderExecutionService::STAGES[$decision->stage] ?? $decision->stage }}</td><td>{{ ['approved'=>'Disetujui', 'accepted'=>'Diterima', 'acknowledged'=>'Diketahui', 'rejected'=>'Dikembalikan'][$decision->decision] ?? $decision->decision }}</td><td>{{ $decision->actor?->name ?? 'Tidak tercatat' }}<br><small>{{ $date($decision->decided_at) }}</small></td></tr>
@endforeach
</tbody></table>
@endif

@if($hierarchyAudit->isNotEmpty())
<h2>VI. AUDIT PENGECUALIAN HIERARKI</h2>
<p>Identitas asli dan akun pelaku dipertahankan. Waktu audit ditampilkan sesuai rekaman tersimpan.</p>
<table class="bordered">
<thead><tr><th>Tindakan</th><th>Pelaku login</th><th>Pegawai diwakili</th><th>Waktu tersimpan / alasan</th></tr></thead>
<tbody>
@foreach($hierarchyAudit as $override)
<tr class="audit-row">
<td>{{ $overrideLabels[$override->action] ?? $override->action }}<br><small>{{ \App\Filament\Resources\TicketResource::statusLabel($override->from_status) }} → {{ \App\Filament\Resources\TicketResource::statusLabel($override->to_status) }}</small></td>
<td>{{ $override->actor?->name ?? '-' }}@if($override->details['self_approval'] ?? false)<br><b>Persetujuan diri sendiri (override)</b>@endif</td>
<td>{{ $override->subject?->name ?? 'Kewenangan tahap' }}</td>
<td class="long">{{ $date($override->created_at) }}<br><small>{{ $override->details['recorded_timezone'] ?? 'Zona waktu historis tidak terekam' }}</small><br>{{ $override->reason }}</td>
</tr>
@endforeach
</tbody>
</table>
@endif
<div class="note">
    Catatan elektronik internal, bukan tanda tangan digital tersertifikasi. Tahap yang belum dijalankan bukan persetujuan.
    Histori dan bukti tersimpan privat di InvMan; dokumen mengikuti data saat dicetak.
</div>
</body>
</html>
