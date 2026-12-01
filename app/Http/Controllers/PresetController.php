<?php

namespace App\Http\Controllers;

use App\Models\Preset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Roles: saved instructions sent to the model as its system prompt.
 * Each account has its own.
 */
class PresetController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('roles/Index', [
            'presets' => $request->user()->presets()->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $preset = $request->user()->presets()->create($this->validated($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role saved.')]);

        return to_route('roles.index', ['edit' => $preset->id]);
    }

    public function update(Request $request, Preset $preset): RedirectResponse
    {
        abort_unless($preset->user_id === $request->user()->id, 404);

        $preset->update($this->validated($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role saved.')]);

        return to_route('roles.index', ['edit' => $preset->id]);
    }

    public function destroy(Request $request, Preset $preset): RedirectResponse
    {
        abort_unless($preset->user_id === $request->user()->id, 404);

        $preset->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role deleted.')]);

        return to_route('roles.index');
    }

    /**
     * @return array<string, string|null>
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', 'regex:/\S/'],
            'instructions' => ['nullable', 'string', 'max:8000'],
            'context' => ['nullable', 'string', 'max:20000'],
            'greeting' => ['nullable', 'string', 'max:4000'],
        ]);

        return array_map(fn ($value) => is_string($value) ? trim($value) : $value, $data);
    }
}
