<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property int $user_id
 * @property int|null $preset_id
 * @property string $title
 * @property bool $title_locked True once the user renamed the chat
 * @property string $model
 */
#[Fillable(['title', 'title_locked', 'model', 'preset_id'])]
class Chat extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'title_locked' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Preset, $this>
     */
    public function preset(): BelongsTo
    {
        return $this->belongsTo(Preset::class);
    }

    /**
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class)->orderBy('id');
    }

    /**
     * A short title from the first thing the user wrote.
     */
    public static function titleFrom(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        if ($text === '') {
            return 'New chat';
        }

        return mb_strlen($text) > 50 ? mb_substr($text, 0, 50).'…' : $text;
    }
}
