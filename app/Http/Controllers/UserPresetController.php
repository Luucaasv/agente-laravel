<?php

namespace App\Http\Controllers;

use App\Models\UserPreset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * User presets: who the model is talking to (name + about), picked from
 * the "User" dropdown in the chat. Each account has its own.
 */
class UserPresetController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('users/Index', [
            'userPresets' => $request->user()->userPresets()->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $userPreset = $request->user()->userPresets()->create($this->validated($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('User saved.')]);

        return to_route('users.index', ['edit' => $userPreset->id]);
    }

    public function update(Request $request, UserPreset $userPreset): RedirectResponse
    {
        abort_unless($userPreset->user_id === $request->user()->id, 404);

        $userPreset->update($this->validated($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('User saved.')]);

        return to_route('users.index', ['edit' => $userPreset->id]);
    }

    public function destroy(Request $request, UserPreset $userPreset): RedirectResponse
    {
        abort_unless($userPreset->user_id === $request->user()->id, 404);

        $userPreset->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('User deleted.')]);

        return to_route('users.index');
    }

    /**
     * @return array<string, string|null>
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', 'regex:/\S/'],
            'about' => ['nullable', 'string', 'max:4000'],
        ]);

        return array_map(fn ($value) => is_string($value) ? trim($value) : $value, $data);
    }
}
