<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Department extends Model
{
    protected $fillable = ['name', 'is_active', 'leader_user_id'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'leader_user_id' => 'integer',
        ];
    }

    public function leader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'leader_user_id');
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(Room::class);
    }

    public function placements(): HasMany
    {
        return $this->hasMany(EmployeePlacement::class);
    }
}
