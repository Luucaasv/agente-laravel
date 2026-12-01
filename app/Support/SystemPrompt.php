<?php

namespace App\Support;

use App\Models\Preset;
use App\Models\User;
use App\Models\UserPreset;

/**
 * Builds the system message: the chosen role, then who the user is.
 */
class SystemPrompt
{
    /**
     * @param  UserPreset|null  $userPreset  Who is talking, if picked in the chat;
     *                                       otherwise the account's own name and About me.
     */
    public static function build(?Preset $preset, User $user, ?UserPreset $userPreset = null): string
    {
        $parts = [];

        if ($preset) {
            $instructions = self::dropEmptyTemplateLines($preset->instructions ?? '');
            $context = trim($preset->context ?? '');

            if ($instructions !== '') {
                $parts[] = $instructions;
            }

            if ($context !== '') {
                $parts[] = "Context:\n{$context}";
            }
        }

        $parts[] = $userPreset
            ? self::aboutUser($userPreset->name, $userPreset->about)
            : self::aboutUser($user->name, $user->about);

        return implode("\n\n", $parts);
    }

    /**
     * Tested wording (Agente 2.0, 23/23 correct with qwen3:14b): naming the
     * person and saying who "I"/"me" refers to stops the model from
     * claiming it doesn't know the user's name.
     */
    private static function aboutUser(string $name, ?string $notes): string
    {
        $text = "## The user\n"
            ."You are chatting with a person named {$name}. When they say "
            ."\"I\", \"me\" or \"my\", they mean {$name}. Their name is {$name}.";

        $about = self::dropEmptyTemplateLines($notes ?? '');

        if ($about !== '') {
            $text .= "\nThe notes below describe {$name} (the user), not you:\n{$about}";
        }

        return $text;
    }

    /**
     * Removes "Label:" lines left blank in a template, unless the next line
     * holds their content (a heading over a list).
     */
    public static function dropEmptyTemplateLines(string $text): string
    {
        $lines = preg_split('/\R/u', $text) ?: [];
        $kept = [];

        foreach ($lines as $index => $line) {
            if (preg_match('/^\p{L}[^:\n]{0,59}:\s*$/u', trim($line))) {
                $following = '';

                foreach (array_slice($lines, $index + 1) as $next) {
                    if (trim($next) !== '') {
                        $following = trim($next);
                        break;
                    }
                }

                if ($following === '' || preg_match('/^\p{L}[^:\n]{0,59}:.*$/u', $following)) {
                    continue;
                }
            }

            $kept[] = $line;
        }

        return trim(implode("\n", $kept));
    }
}
