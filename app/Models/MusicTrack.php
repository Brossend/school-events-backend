<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasUuid7;
use Illuminate\Database\Eloquent\Model;

final class MusicTrack extends Model
{
    use HasUuid7;

    protected $fillable = ['school_id', 'user_id', 'revision_id', 'stage_id', 'stage_title', 'title', 'settings', 'favorite'];

    protected $hidden = ['school_id', 'user_id', 'score'];

    protected function casts(): array
    {
        return ['settings' => 'array', 'score' => 'array', 'favorite' => 'boolean'];
    }

    public function path(): string
    {
        return 'music/'.$this->school_id.'/'.$this->id.'.mp3';
    }
}
