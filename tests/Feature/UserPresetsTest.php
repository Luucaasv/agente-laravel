<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UserPresetsTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_presets_can_be_created_updated_and_deleted(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('users.index'))->assertOk();

        $this->actingAs($user)->post(route('users.store'), ['name' => ' Lucas ', 'about' => 'Plays games.'])->assertRedirect();
        $userPreset = $user->userPresets()->firstOrFail();
        $this->assertSame('Lucas', $userPreset->name);

        $this->actingAs($user)->put(route('users.update', $userPreset), ['name' => 'Lucas', 'about' => ''])->assertRedirect();
        $this->assertNull($userPreset->fresh()->about);

        $this->actingAs($user)->delete(route('users.destroy', $userPreset))->assertRedirect();
        $this->assertSame(0, $user->userPresets()->count());
    }

    public function test_user_preset_limits_and_ownership(): void
    {
        $owner = User::factory()->create();
        $userPreset = $owner->userPresets()->create(['name' => 'Mine']);
        $other = User::factory()->create();

        $this->actingAs($owner)->post(route('users.store'), ['name' => '  ', 'about' => str_repeat('a', 4001)])
            ->assertSessionHasErrors(['name', 'about']);

        $this->actingAs($other)->put(route('users.update', $userPreset), ['name' => 'x'])->assertNotFound();
        $this->actingAs($other)->delete(route('users.destroy', $userPreset))->assertNotFound();
        $this->actingAs($other)->postJson(route('chat.stream'), [
            'model' => 'm', 'message' => 'hi', 'user_preset_id' => $userPreset->id,
        ])->assertNotFound();

        $this->assertSame('Mine', $userPreset->fresh()->name);
    }

    public function test_the_chosen_user_preset_replaces_the_account_in_the_prompt(): void
    {
        Http::fake(['*/api/chat' => Http::response(json_encode(['message' => ['content' => 'Oi!'], 'done' => true])."\n")]);
        $user = User::factory()->create(['name' => 'Account Name', 'about' => 'Account notes.']);
        $userPreset = $user->userPresets()->create(['name' => 'Rafael', 'about' => 'Has a cat named Biscoito.']);

        $this->actingAs($user)->post(route('chat.stream'), [
            'model' => 'm', 'message' => 'Who am I?', 'user_preset_id' => $userPreset->id,
        ])->streamedContent();

        Http::assertSent(function (HttpRequest $request) {
            if (! str_ends_with($request->url(), '/api/chat')) {
                return false;
            }

            $system = $request['messages'][0]['content'];

            return str_contains($system, 'Their name is Rafael.')
                && str_contains($system, 'Has a cat named Biscoito.')
                && ! str_contains($system, 'Account Name')
                && ! str_contains($system, 'Account notes.');
        });
    }

    public function test_roles_and_users_can_be_imported_from_agente(): void
    {
        $user = User::factory()->create();
        $user->presets()->create(['name' => 'Already here']);

        $presets = UploadedFile::fake()->createWithContent('presets.json', json_encode([
            ['id' => 'a1', 'name' => 'Cooking tutor', 'role' => 'You teach cooking.', 'context' => '', 'greeting' => 'Olá!'],
            ['id' => 'a2', 'name' => 'already HERE', 'role' => 'dup', 'context' => '', 'greeting' => ''],
            ['id' => 'a3', 'name' => 'Too long', 'role' => str_repeat('x', 8001)],
            ['id' => 'a4', 'name' => '', 'role' => 'no name'],
        ]));
        $users = UploadedFile::fake()->createWithContent('users.json', json_encode([
            ['id' => 'b1', 'name' => 'Rafael', 'about' => 'Lives in Curitiba.'],
        ]));

        // The files are recognised by their contents, not their order or name.
        $this->actingAs($user)->post(route('import.agente'), ['files' => [$users, $presets]])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $role = $user->presets()->where('name', 'Cooking tutor')->firstOrFail();
        $this->assertSame('You teach cooking.', $role->instructions);
        $this->assertNull($role->context);
        $this->assertSame('Olá!', $role->greeting);
        $this->assertSame(2, $user->presets()->count()); // duplicate, too long and nameless skipped

        $this->assertSame('Lives in Curitiba.', $user->userPresets()->where('name', 'Rafael')->firstOrFail()->about);

        // Importing again adds nothing new.
        $this->actingAs($user)->post(route('import.agente'), ['files' => [
            UploadedFile::fake()->createWithContent('users.json', json_encode([['id' => 'b1', 'name' => 'rafael', 'about' => 'x']])),
        ]])->assertRedirect();
        $this->assertSame(1, $user->userPresets()->count());
    }

    public function test_a_file_that_is_not_from_agente_is_rejected(): void
    {
        $user = User::factory()->create();

        foreach (['{"name": "not a list"}', 'not json at all', '[1, 2, 3]'] as $content) {
            $this->actingAs($user)->post(route('import.agente'), [
                'files' => [UploadedFile::fake()->createWithContent('other.json', $content)],
            ])->assertSessionHasErrors('files');
        }

        $this->actingAs($user)->post(route('import.agente'), [])->assertSessionHasErrors('files');

        $this->assertSame(0, $user->presets()->count() + $user->userPresets()->count());
    }
}
