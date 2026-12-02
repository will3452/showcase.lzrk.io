<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ContentEntry extends Model
{
    public const KINDS = [
        'work' => 'Project',
        'note' => 'Note',
        'profile' => 'Profile',
        'availability' => 'Availability',
        'resume' => 'Résumé',
        'award' => 'Award',
    ];

    public const NOTE_CATEGORIES = [
        'agentic-development' => 'Agentic development',
        'learning' => 'Learning',
        'hobbies' => 'Hobbies',
        'other' => 'Other',
    ];

    protected $fillable = ['kind', 'slug', 'draft'];

    protected function casts(): array
    {
        return [
            'draft' => 'array',
            'first_published_at' => 'immutable_datetime',
        ];
    }

    public function publishedRevision(): BelongsTo
    {
        return $this->belongsTo(ContentRevision::class, 'published_revision_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(ContentRevision::class);
    }
}
