<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class StoryTracker extends Model
{
    use BelongsToTenant;

    protected $table = 'content_story_trackers';

    protected $guarded = ['id', 'tenant_id'];
}
