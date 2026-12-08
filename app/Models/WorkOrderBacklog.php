<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class WorkOrderBacklog extends Model
{
    protected $fillable = ['recommendation'];
    protected $casts = [
        'ticket_snapshot' => 'array', 'source_version' => 'integer', 'version' => 'integer',
        'target_year' => 'integer', 'owner_id' => 'integer', 'budget_review_id' => 'integer', 'due_on' => 'date',
    ];

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw ValidationException::withMessages(['backlog' => 'Histori tindak lanjut tidak boleh dihapus.']));
        static::updating(function (self $entry): void {
            $fields = ['version', 'budget_review_id', 'target_year', 'risk', 'recommendation', 'owner_id', 'due_on',
                'status', 'external_reference', 'resolution_reference', 'updated_at'];
            if ($entry->version !== (int) $entry->getOriginal('version') + 1
                || array_diff(array_keys($entry->getDirty()), $fields)) {
                throw ValidationException::withMessages(['backlog' => 'Perubahan wajib melalui versi baru; identitas sumber tidak dapat diubah.']);
            }
        });
    }

    public function ticket(): BelongsTo { return $this->belongsTo(Ticket::class); }
    public function owner(): BelongsTo { return $this->belongsTo(User::class, 'owner_id'); }
    public function budgetReview(): BelongsTo { return $this->belongsTo(WorkOrderBudgetReview::class); }
    public function events(): HasMany { return $this->hasMany(WorkOrderBacklogEvent::class, 'backlog_id'); }
}
