<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WatchHistory extends Model
{
    protected $fillable = [
        'slug',
        'title',
        'poster',
        'episode_number',
        'episodes_count',
        'watched',
        'resume_seconds',
        'deleted',
        'dirty',
        'synced',
        'updated_at_ms',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'episode_number' => 'integer',
            'episodes_count' => 'integer',
            'watched' => 'array',
            'resume_seconds' => 'integer',
            'deleted' => 'boolean',
            'dirty' => 'boolean',
            'synced' => 'boolean',
            'updated_at_ms' => 'integer',
        ];
    }
}
