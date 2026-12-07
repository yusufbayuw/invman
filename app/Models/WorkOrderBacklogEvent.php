<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class WorkOrderBacklogEvent extends Model
{
    public $timestamps = false;
    protected $fillable = ['notes'];
    protected $casts = [
        'version' => 'integer', 'actor_id' => 'integer',
        'before' => 'array', 'after' => 'array', 'recorded_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        $immutable = fn (): never => throw ValidationException::withMessages(['backlog' => 'Histori tindak lanjut bersifat tetap.']);
        static::updating($immutable);
        static::deleting($immutable);
    }
}
