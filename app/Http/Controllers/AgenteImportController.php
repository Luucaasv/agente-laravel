<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Imports roles (presets.json) and user presets (users.json) from
 * Agente 2.0 into the current account. Each file is recognised by its
 * contents, so they can be picked in any order.
 */
class AgenteImportController extends Controller
{
    /** Same limits as the Roles and Users forms. */
    private const LIMITS = [
        'name' => 60,
        'instructions' => 8000,
        'context' => 20000,
        'greeting' => 4000,
        'about' => 4000,
    ];

    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:5'],
            'files.*' => ['file', 'max:2048'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $counts = ['roles' => 0, 'users' => 0, 'skipped' => 0];
        $skipped = [];

        /** @var list<UploadedFile> $files */
        $files = $request->file('files');

        foreach ($files as $file) {
            $entries = $this->entries($file);

            foreach ($entries as $entry) {
                $result = $this->looksLikeRole($entry)
                    ? $this->importRole($user, $entry)
                    : $this->importUser($user, $entry);

                if ($result === 'role' || $result === 'user') {
                    $counts[$result.'s']++;
                } else {
                    $counts['skipped']++;
                    $skipped[] = $result;
                }
            }
        }

        $message = sprintf(
            'Imported %d %s and %d %s.',
            $counts['roles'], $counts['roles'] === 1 ? 'role' : 'roles',
            $counts['users'], $counts['users'] === 1 ? 'user' : 'users',
        );

        if ($counts['skipped'] > 0) {
            $message .= ' Skipped '.$counts['skipped'].': '.implode('; ', array_slice($skipped, 0, 5)).'.';
        }

        Inertia::flash('toast', [
            'type' => $counts['roles'] + $counts['users'] > 0 ? 'success' : 'warning',
            'message' => $message,
        ]);

        return back();
    }

    /**
     * The entries in an Agente 2.0 JSON file (a list of objects).
     *
     * @return list<array<string, mixed>>
     */
    private function entries(UploadedFile $file): array
    {
        $data = json_decode((string) file_get_contents($file->getRealPath()), true);

        $isList = is_array($data) && array_is_list($data)
            && array_filter($data, fn ($entry) => ! is_array($entry)) === [];

        if (! $isList) {
            throw ValidationException::withMessages([
                'files' => "\"{$file->getClientOriginalName()}\" isn't an Agente 2.0 presets.json or users.json file.",
            ]);
        }

        /** @var list<array<string, mixed>> $data */
        return $data;
    }

    /**
     * Agente 2.0 roles have role/context/greeting; users have about.
     *
     * @param  array<string, mixed>  $entry
     */
    private function looksLikeRole(array $entry): bool
    {
        return array_key_exists('role', $entry)
            || array_key_exists('context', $entry)
            || array_key_exists('greeting', $entry);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return string "role", or why it was skipped
     */
    private function importRole(User $user, array $entry): string
    {
        $fields = [
            'name' => $this->text($entry, 'name'),
            'instructions' => $this->text($entry, 'role'),
            'context' => $this->text($entry, 'context'),
            'greeting' => $this->text($entry, 'greeting'),
        ];

        if ($problem = $this->problem($fields)) {
            return $problem;
        }

        if ($user->presets()->whereRaw('lower(name) = ?', [mb_strtolower($fields['name'])])->exists()) {
            return "role \"{$fields['name']}\" already exists";
        }

        // Empty optional fields are stored as null, like the Roles form does.
        $user->presets()->create(array_map(fn (string $value) => $value === '' ? null : $value, $fields));

        return 'role';
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return string "user", or why it was skipped
     */
    private function importUser(User $user, array $entry): string
    {
        $fields = [
            'name' => $this->text($entry, 'name'),
            'about' => $this->text($entry, 'about'),
        ];

        if ($problem = $this->problem($fields)) {
            return $problem;
        }

        if ($user->userPresets()->whereRaw('lower(name) = ?', [mb_strtolower($fields['name'])])->exists()) {
            return "user \"{$fields['name']}\" already exists";
        }

        $user->userPresets()->create([
            'name' => $fields['name'],
            'about' => $fields['about'] === '' ? null : $fields['about'],
        ]);

        return 'user';
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function text(array $entry, string $key): string
    {
        return is_string($entry[$key] ?? null) ? trim($entry[$key]) : '';
    }

    /**
     * Why an entry can't be imported, or null if it's fine.
     *
     * @param  array<string, string>  $fields
     */
    private function problem(array $fields): ?string
    {
        if ($fields['name'] === '') {
            return 'an entry without a name';
        }

        foreach ($fields as $key => $value) {
            if (mb_strlen($value) > self::LIMITS[$key]) {
                return "\"{$fields['name']}\" has a {$key} over ".number_format(self::LIMITS[$key]).' characters';
            }
        }

        return null;
    }
}
