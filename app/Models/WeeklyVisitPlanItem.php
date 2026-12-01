<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WeeklyVisitPlanItem extends Model
{
    protected $fillable = [
        'scheduled_date',
        'sales_user_id',
        'sales_name',
        'partner_id',
        'partner_identifier',
        'customer_name',
        'priority',
        'task',
        'errors',
        'warnings',
        'row_number',
        'sent_at',
    ];

    protected $casts = [
        'scheduled_date' => 'date:Y-m-d',
        'sales_user_id' => 'integer',
        'partner_id' => 'integer',
        'errors' => 'array',
        'warnings' => 'array',
        'row_number' => 'integer',
        'sent_at' => 'datetime',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(WeeklyVisitPlan::class, 'weekly_visit_plan_id');
    }

    public function sales(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sales_user_id');
    }
}
