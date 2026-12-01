<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A saved "who is talking" preset: the name and notes the model is given
 * about the person it's chatting with (Agente 2.0's "users").
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string|null $about
 */
#[Fillable(['name', 'about'])]
class UserPreset extends Model
{
    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
