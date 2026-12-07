<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class WorkOrderCashCompletion extends Model
{
    public $timestamps = false;
    // Only descriptive input is mass assignable. Financial values, ownership,
    // links and decisions must be assigned explicitly by WorkOrderCashService.
    // Persisted history remains protected by the immutable model events below.
    protected $fillable = ['notes'];
    protected $casts = ['declared_at' => 'datetime'];

    protected static function booted(): void
    {
        $immutable = fn (): never => throw ValidationException::withMessages(['cash' => 'Pernyataan selesai belanja bersifat tetap.']);
        static::updating($immutable);
        static::deleting($immutable);
    }
}
