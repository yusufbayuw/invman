<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class WorkOrderExecutionProgress extends Model
{
    protected $table = 'work_order_execution_progress';
    public $timestamps = false;
    protected $fillable = ['notes'];
    protected $casts = ['attempt' => 'integer', 'percent' => 'integer', 'actor_id' => 'integer', 'recorded_at' => 'datetime'];

    protected static function booted(): void
    {
        $immutable = fn (): never => throw ValidationException::withMessages(['execution' => 'Riwayat progres tidak dapat diubah atau dihapus.']);
        static::updating($immutable);
        static::deleting($immutable);
    }
}
