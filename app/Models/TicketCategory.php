<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TicketCategory extends Model
{
    protected $fillable = ['name', 'slug', 'is_active', 'reporting_enabled', 'default_management_id'];
    protected $casts = ['is_active' => 'boolean', 'reporting_enabled' => 'boolean'];

    protected static function booted(): void
    {
        static::saving(function (self $category): void {
            if ($category->isDirty('default_management_id') && $category->default_management_id
                && ! $category->defaultManagement()->whereHas('users', fn ($users) => $users->where('is_enabled', true))->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'default_management_id' => 'Pengelola default harus memiliki setidaknya satu anggota aktif.',
                ]);
            }
        });
    }

    public function defaultManagement(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(G002M003ItemManagement::class, 'default_management_id');
    }

    public function tickets(): HasMany { return $this->hasMany(Ticket::class); }
}
