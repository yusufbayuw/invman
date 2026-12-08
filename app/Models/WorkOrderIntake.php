<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class WorkOrderIntake extends Model
{
    protected $primaryKey = 'ticket_id';
    public $incrementing = false;
    public $timestamps = false;
    protected $keyType = 'string';
    protected $fillable = ['received_by', 'received_at'];
    protected $casts = ['received_by' => 'integer', 'received_at' => 'datetime'];

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    protected static function booted(): void
    {
        $deny = fn (): never => throw ValidationException::withMessages(['intake' => 'Riwayat penerimaan bersifat permanen.']);
        static::updating($deny);
        static::deleting($deny);
    }
}
