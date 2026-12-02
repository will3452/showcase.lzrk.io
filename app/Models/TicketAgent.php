<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class TicketAgent extends Model
{
    protected $fillable = ['name', 'can_plan', 'can_build'];

    protected $hidden = ['token_hash'];

    protected $attributes = ['can_plan' => false, 'can_build' => false];

    protected function casts(): array
    {
        return [
            'can_plan' => 'boolean',
            'can_build' => 'boolean',
            'revoked_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
        ];
    }

    public function allowedTypes(): array
    {
        return array_keys(array_filter([
            Ticket::TYPE_PLAN => $this->can_plan,
            Ticket::TYPE_BUILD => $this->can_build,
        ]));
    }

    public function issueToken(): string
    {
        $token = 'sq_'.Str::random(64);

        self::query()->whereKey($this->id)->update([
            'token_hash' => hash('sha256', $token),
            'revoked_at' => null,
        ]);
        $this->refresh();

        return $token;
    }

    public function revokeToken(): void
    {
        self::query()->whereKey($this->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $this->refresh();
    }
}
