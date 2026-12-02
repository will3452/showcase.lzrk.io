<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Ticket extends Model
{
    public const TYPE_PLAN = 'plan';

    public const TYPE_BUILD = 'build';

    public const STATUS_OPEN = 'open';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_FOR_REVIEW = 'for_review';

    public const STATUS_BLOCKED = 'blocked';

    public const STATUS_CLOSED = 'closed';

    protected $fillable = ['title', 'type', 'prompt'];

    protected $attributes = ['status' => self::STATUS_OPEN];

    protected function casts(): array
    {
        return [
            'approved_attempt_id' => 'integer',
            'closed_at' => 'immutable_datetime',
        ];
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(TicketAttempt::class);
    }

    public function latestAttempt(): HasOne
    {
        return $this->hasOne(TicketAttempt::class)->latestOfMany();
    }

    public function sourcePlan(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_plan_id');
    }

    public function linkedBuild(): HasOne
    {
        return $this->hasOne(self::class, 'source_plan_id');
    }
}
