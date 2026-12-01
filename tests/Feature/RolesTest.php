<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_roles_can_be_created_updated_and_deleted(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('roles.index'))->assertOk();

        $this->actingAs($user)->post(route('roles.store'), [
            'name' => ' Pirate ',
            'instructions' => 'You are a pirate.',
            'greeting' => 'Ahoy!',
        ])->assertRedirect();

        $preset = $user->presets()->firstOrFail();
        $this->assertSame('Pirate', $preset->name);
        $this->assertSame('Ahoy!', $preset->greeting);

        $this->actingAs($user)->put(route('roles.update', $preset), ['name' => 'Captain', 'greeting' => ''])->assertRedirect();
        $this->assertSame('Captain', $preset->fresh()->name);
        $this->assertNull($preset->fresh()->greeting);

        $this->actingAs($user)->delete(route('roles.destroy', $preset))->assertRedirect();
        $this->assertSame(0, $user->presets()->count());
    }

    public function test_role_limits_are_enforced(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('roles.store'), [
            'name' => str_repeat('a', 61),
            'greeting' => str_repeat('g', 4001),
        ])->assertSessionHasErrors(['name', 'greeting']);

        $this->actingAs($user)->post(route('roles.store'), ['name' => '   '])->assertSessionHasErrors('name');
    }

    public function test_about_me_is_saved_with_the_profile(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->patch(route('profile.update'), [
            'name' => $user->name,
            'email' => $user->email,
            'about' => 'Lives in Curitiba. Has a cat named Biscoito.',
        ])->assertSessionHasNoErrors();

        $this->assertSame('Lives in Curitiba. Has a cat named Biscoito.', $user->fresh()->about);
    }
}
