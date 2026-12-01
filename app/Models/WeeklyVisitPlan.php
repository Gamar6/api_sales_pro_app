<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WeeklyVisitPlan extends Model
{
    protected $fillable = [
        'week_start',
        'published_at',
    ];

    protected $casts = [
        'week_start' => 'date:Y-m-d',
        'published_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(WeeklyVisitPlanItem::class)->orderBy('scheduled_date')->orderBy('id');
    }
}
