<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A saved role: instructions (and optional context and greeting) that
 * are sent to the model as its system prompt.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string|null $instructions
 * @property string|null $context
 * @property string|null $greeting
 */
#[Fillable(['name', 'instructions', 'context', 'greeting'])]
class Preset extends Model
{
    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
