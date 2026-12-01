<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $chat_id
 * @property string $role user | assistant
 * @property string $content
 * @property string|null $thinking
 * @property string|null $model
 * @property array<string, mixed>|null $stats
 */
#[Fillable(['role', 'content', 'thinking', 'model', 'stats'])]
class Message extends Model
{
    protected function casts(): array
    {
        return [
            'stats' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Chat, $this>
     */
    public function chat(): BelongsTo
    {
        return $this->belongsTo(Chat::class);
    }
}
