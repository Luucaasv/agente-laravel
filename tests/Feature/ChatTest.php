<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChatTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A streamed Ollama reply ("Hello there!") as NDJSON.
     */
    private function fakeOllamaReply(string $content = 'Hello there!'): void
    {
        $words = preg_split('/(?<= )/', $content);
        $lines = [json_encode(['message' => ['role' => 'assistant', 'content' => '', 'thinking' => 'Hmm.'], 'done' => false])];

        foreach ($words as $word) {
            $lines[] = json_encode(['message' => ['role' => 'assistant', 'content' => $word], 'done' => false]);
        }

        $lines[] = json_encode([
            'message' => ['role' => 'assistant', 'content' => ''], 'done' => true,
            'eval_count' => 12, 'eval_duration' => 400000000, 'prompt_eval_count' => 300,
        ]);

        Http::fake([
            '*/api/chat' => Http::response(implode("\n", $lines)."\n"),
            '*/api/ps' => Http::response(['models' => [['name' => 'gemma4-gpu:latest', 'context_length' => 32768]]]),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lines(string $ndjson): array
    {
        return array_map(fn ($line) => json_decode($line, true), array_values(array_filter(explode("\n", $ndjson))));
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get('/')->assertRedirect('/chat');
        $this->get(route('chat.index'))->assertRedirect(route('login'));
    }

    public function test_chat_page_opens(): void
    {
        // No chats yet: an empty chat.
        $this->actingAs(User::factory()->create())
            ->get(route('chat.index'))
            ->assertOk();
    }

    public function test_the_chat_button_opens_the_most_recent_chat(): void
    {
        $user = User::factory()->create();
        $old = $user->chats()->create(['title' => 'Old', 'model' => 'm']);
        $recent = $user->chats()->create(['title' => 'Recent', 'model' => 'm']);
        $old->forceFill(['updated_at' => now()->subDay()])->save();

        // Another account's newer chat doesn't count.
        User::factory()->create()->chats()->create(['title' => 'Not mine', 'model' => 'm']);

        $this->actingAs($user)->get(route('chat.index'))->assertRedirect(route('chat.show', $recent->id));
        $this->actingAs($user)->get(route('chat.create'))->assertOk();
    }

    public function test_history_lists_only_your_chats(): void
    {
        $user = User::factory()->create();
        $user->chats()->create(['title' => 'Mine', 'model' => 'm']);
        User::factory()->create()->chats()->create(['title' => 'Not mine', 'model' => 'm']);

        $this->actingAs($user)->get(route('history.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('history/Index')
                ->has('chats', 1)
                ->where('chats.0.title', 'Mine'));
    }

    public function test_sending_a_message_streams_and_saves_the_reply(): void
    {
        $this->fakeOllamaReply();
        $user = User::factory()->create(['name' => 'Rafael', 'about' => "Where I live: Curitiba\nThings to avoid: "]);
        $preset = $user->presets()->create(['name' => 'Pirate', 'instructions' => 'You are a pirate.', 'greeting' => 'Ahoy!']);

        $response = $this->actingAs($user)->post(route('chat.stream'), [
            'model' => 'gemma4-gpu:latest',
            'preset_id' => $preset->id,
            'message' => 'What is my name?',
        ]);

        $response->assertOk();
        $lines = $this->lines($response->streamedContent());

        $this->assertSame('chat', $lines[0]['type']);
        $this->assertSame('done', end($lines)['type']);
        $this->assertSame('Hello there!', implode('', array_column(array_filter($lines, fn ($l) => $l['type'] === 'delta'), 'content')));

        $chat = Chat::firstOrFail();
        $this->assertSame('What is my name?', $chat->title);
        $this->assertSame(
            [['assistant', 'Ahoy!'], ['user', 'What is my name?'], ['assistant', 'Hello there!']],
            $chat->messages->map(fn ($m) => [$m->role, $m->content])->all(),
        );
        $this->assertSame('Hmm.', $chat->messages->last()->thinking);
        // 12 tokens over 1 thinking piece and 2 answer pieces ("Hello ",
        // "there!"): split 4 + 8. Context = what was sent + the answer.
        $this->assertSame(
            ['tokens' => 12, 'thinking_tokens' => 4, 'answer_tokens' => 8, 'prompt_tokens' => 300, 'seconds' => 0.4, 'context' => 32768],
            $chat->messages->last()->stats,
        );

        // The system prompt has the role and who the user is; blank
        // template lines ("Things to avoid:") are left out. The greeting is
        // sent as the model's first message.
        Http::assertSent(function (HttpRequest $request) {
            if (! str_ends_with($request->url(), '/api/chat')) {
                return false;
            }

            $messages = $request['messages'];
            $system = $messages[0]['content'];

            return $messages[0]['role'] === 'system'
                && str_contains($system, 'You are a pirate.')
                && str_contains($system, 'Their name is Rafael.')
                && str_contains($system, 'Where I live: Curitiba')
                && ! str_contains($system, 'Things to avoid')
                && $messages[1] === ['role' => 'assistant', 'content' => 'Ahoy!']
                && ! isset($request['options']);
        });
    }

    public function test_follow_up_messages_include_the_history(): void
    {
        $this->fakeOllamaReply('Second answer');
        $user = User::factory()->create();
        $chat = $user->chats()->create(['title' => 'Old', 'model' => 'gemma4-gpu:latest']);
        $chat->messages()->create(['role' => 'user', 'content' => 'First question']);
        $chat->messages()->create(['role' => 'assistant', 'content' => 'First answer']);

        $this->actingAs($user)->post(route('chat.stream'), [
            'chat_id' => $chat->id,
            'model' => 'gemma4-gpu:latest',
            'message' => 'Second question',
        ])->streamedContent();

        $this->assertSame(4, $chat->messages()->count());

        // The history title follows the latest message.
        $this->assertSame('Second question', $chat->fresh()->title);

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/chat')
            && array_column($r['messages'], 'content') === [
                $r['messages'][0]['content'], 'First question', 'First answer', 'Second question',
            ]);
    }

    public function test_progress_reports_the_finished_reply(): void
    {
        $this->fakeOllamaReply();
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('chat.stream'), ['model' => 'gemma4-gpu:latest', 'message' => 'Hi'])->streamedContent();
        $chat = Chat::firstOrFail();

        $this->actingAs($user)->getJson(route('chat.progress', $chat->id))
            ->assertOk()
            ->assertJsonPath('status', 'done')
            ->assertJsonPath('message.content', 'Hello there!');

        // Someone else can't follow or stop it.
        $other = User::factory()->create();
        $this->actingAs($other)->getJson(route('chat.progress', $chat->id))->assertNotFound();
        $this->actingAs($other)->postJson(route('chat.stop', $chat->id))->assertNotFound();
    }

    public function test_stop_ends_the_reply_and_keeps_what_was_written(): void
    {
        $user = User::factory()->create();
        $chat = $user->chats()->create(['title' => 'Story', 'model' => 'gemma4-gpu:latest']);
        $words = array_map(fn ($i) => "w{$i} ", range(1, 200));

        // Stop is pressed while the reply is being written.
        Http::fake(['*/api/chat' => function () use ($user, $chat, $words) {
            $this->actingAs($user)->postJson(route('chat.stop', $chat->id))->assertOk();

            $lines = array_map(fn ($w) => json_encode(['message' => ['content' => $w], 'done' => false]), $words);

            return Http::response(implode("\n", $lines)."\n");
        }]);

        $this->actingAs($user)->post(route('chat.stream'), [
            'chat_id' => $chat->id, 'model' => 'gemma4-gpu:latest', 'message' => 'Tell me a long story',
        ])->streamedContent();

        $reply = $chat->messages()->get()->last();
        $this->assertSame('assistant', $reply->role);
        $this->assertTrue($reply->stats['stopped']);
        $this->assertLessThan(strlen(implode('', $words)), strlen($reply->content));
        $this->assertNotSame('', trim($reply->content));
    }

    public function test_a_renamed_chat_keeps_its_name(): void
    {
        $this->fakeOllamaReply();
        $user = User::factory()->create();
        $chat = $user->chats()->create(['title' => 'Old', 'model' => 'gemma4-gpu:latest']);

        $this->actingAs($user)->patch(route('chat.update', $chat->id), ['title' => 'My trip plan']);
        $this->actingAs($user)->post(route('chat.stream'), [
            'chat_id' => $chat->id, 'model' => 'gemma4-gpu:latest', 'message' => 'Another question',
        ])->streamedContent();

        $this->assertSame('My trip plan', $chat->fresh()->title);
        $this->assertTrue($chat->fresh()->title_locked);
    }

    public function test_a_reply_is_kept_even_if_the_context_size_is_unknown(): void
    {
        // Only the chat is faked: the context-size lookup fails.
        Http::fake(['*/api/chat' => Http::response(json_encode(['message' => ['content' => 'Hi!'], 'done' => true, 'eval_count' => 3])."\n")]);
        $user = User::factory()->create();

        $lines = $this->lines($this->actingAs($user)->post(route('chat.stream'), ['model' => 'm', 'message' => 'Hi'])->streamedContent());

        $this->assertSame('done', last($lines)['type']);
        $this->assertNull(Chat::firstOrFail()->messages->last()->stats['context'] ?? null);
        $this->assertArrayNotHasKey('error', Chat::firstOrFail()->messages->last()->stats);
    }

    public function test_an_ollama_error_is_reported_and_nothing_is_kept(): void
    {
        Http::fake(['*/api/chat' => Http::response(['error' => "model 'nope' not found"], 404)]);
        $user = User::factory()->create();

        $content = $this->actingAs($user)->post(route('chat.stream'), [
            'model' => 'nope',
            'message' => 'Hi',
        ])->streamedContent();

        $last = last($this->lines($content));
        $this->assertSame('error', $last['type']);
        $this->assertStringContainsString("model 'nope' not found", $last['message']);
        $this->assertSame(0, Chat::count());
    }

    public function test_a_failed_reply_leaves_an_existing_chat_as_it_was(): void
    {
        Http::fake(['*/api/chat' => Http::response(['error' => 'out of memory'], 500)]);
        $user = User::factory()->create();
        $role = $user->presets()->create(['name' => 'Pirate', 'instructions' => 'Talk like a pirate.']);
        $chat = $user->chats()->create(['title' => 'Trip plan', 'model' => 'old-model']);
        $chat->messages()->create(['role' => 'user', 'content' => 'Where to?']);
        $chat->forceFill(['updated_at' => now()->subDay()])->save();
        $updatedAt = $chat->fresh()->updated_at;

        $this->actingAs($user)->post(route('chat.stream'), [
            'chat_id' => $chat->id, 'model' => 'new-model', 'preset_id' => $role->id, 'message' => 'Something else',
        ])->streamedContent();

        $chat->refresh();
        $this->assertSame('Trip plan', $chat->title);
        $this->assertSame('old-model', $chat->model);
        $this->assertNull($chat->preset_id);
        $this->assertTrue($updatedAt->equalTo($chat->updated_at));
        $this->assertSame(['Where to?'], $chat->messages()->pluck('content')->all());
    }

    public function test_deleting_a_chat_while_it_is_answering_stops_the_reply(): void
    {
        $user = User::factory()->create();
        $chat = $user->chats()->create(['title' => 'Story', 'model' => 'gemma4-gpu:latest']);

        // The chat is deleted while the reply is being written.
        Http::fake(['*/api/chat' => function () use ($user, $chat) {
            $this->actingAs($user)->delete(route('chat.destroy', $chat->id));

            $lines = array_map(fn ($i) => json_encode(['message' => ['content' => "w{$i} "], 'done' => false]), range(1, 200));

            return Http::response(implode("\n", $lines)."\n");
        }]);

        $lines = $this->lines($this->actingAs($user)->post(route('chat.stream'), [
            'chat_id' => $chat->id, 'model' => 'gemma4-gpu:latest', 'message' => 'Tell me a long story',
        ])->streamedContent());

        $this->assertSame(['type' => 'error', 'message' => 'This chat was deleted.'], last($lines));
        $this->assertSame(0, Chat::count());
        $this->assertDatabaseCount('messages', 0);
    }

    /**
     * A chat with: greeting, Q1, A1, Q2, A2.
     *
     * @return array{0: User, 1: Chat, 2: list<int>}
     */
    private function chatWithTwoTurns(): array
    {
        $user = User::factory()->create();
        $chat = $user->chats()->create(['title' => 'Second question', 'model' => 'gemma4-gpu:latest']);
        $ids = [];

        foreach ([['assistant', 'Ahoy!'], ['user', 'First question'], ['assistant', 'First answer'], ['user', 'Second question'], ['assistant', 'Second answer']] as [$role, $content]) {
            $ids[] = $chat->messages()->create(['role' => $role, 'content' => $content])->id;
        }

        return [$user, $chat, $ids];
    }

    public function test_rewinding_to_a_reply_forgets_what_came_after(): void
    {
        [$user, $chat, $ids] = $this->chatWithTwoTurns();

        $this->actingAs($user)
            ->post(route('chat.rewind', [$chat->id, $ids[2]]))
            ->assertRedirect(route('chat.show', $chat->id));

        $this->assertSame(['Ahoy!', 'First question', 'First answer'], $chat->messages()->pluck('content')->all());
        // The title follows the latest message left.
        $this->assertSame('First question', $chat->fresh()->title);
    }

    public function test_rewinding_to_your_own_message_puts_it_back_in_the_box(): void
    {
        [$user, $chat, $ids] = $this->chatWithTwoTurns();

        $this->actingAs($user)
            ->followingRedirects()
            ->post(route('chat.rewind', [$chat->id, $ids[3]]))
            ->assertInertia(fn ($page) => $page->hasFlash('prompt', 'Second question'));

        $this->assertSame(['Ahoy!', 'First question', 'First answer'], $chat->messages()->pluck('content')->all());
    }

    public function test_a_chat_rewound_to_the_start_gets_its_greeting_again(): void
    {
        $this->fakeOllamaReply();
        $user = User::factory()->create();
        $role = $user->presets()->create(['name' => 'Pirate', 'instructions' => 'Talk like a pirate.', 'greeting' => 'Ahoy!']);
        $chat = $user->chats()->create(['title' => 'Hi', 'model' => 'gemma4-gpu:latest', 'preset_id' => $role->id]);
        $first = $chat->messages()->create(['role' => 'user', 'content' => 'Hi']);
        $chat->messages()->create(['role' => 'assistant', 'content' => 'Hello']);

        $this->actingAs($user)->post(route('chat.rewind', [$chat->id, $first->id]));
        $this->assertSame(0, $chat->messages()->count());

        $this->actingAs($user)->post(route('chat.stream'), [
            'chat_id' => $chat->id, 'model' => 'gemma4-gpu:latest', 'preset_id' => $role->id, 'message' => 'Hi again',
        ])->streamedContent();

        $this->assertSame(['Ahoy!', 'Hi again', 'Hello there!'], $chat->messages()->pluck('content')->all());
    }

    public function test_no_rewinding_while_a_reply_is_being_written(): void
    {
        [$user, $chat, $ids] = $this->chatWithTwoTurns();
        Cache::put("chat:{$chat->id}:progress", ['status' => 'running', 'content' => '', 'thinking' => ''], 60);

        $this->actingAs($user)->post(route('chat.rewind', [$chat->id, $ids[2]]));

        $this->assertSame(5, $chat->messages()->count());
    }

    public function test_forking_from_a_reply_copies_the_chat_up_to_it(): void
    {
        [$user, $chat, $ids] = $this->chatWithTwoTurns();
        $chat->messages()->find($ids[2])->update(['thinking' => 'Hmm.', 'model' => 'm', 'stats' => ['tokens' => 7]]);

        $response = $this->actingAs($user)->post(route('chat.fork', [$chat->id, $ids[2]]));

        $fork = $user->chats()->whereKeyNot($chat->id)->firstOrFail();
        $response->assertRedirect(route('chat.show', $fork->id));

        $this->assertSame('Second question (fork)', $fork->title);
        $this->assertSame(['Ahoy!', 'First question', 'First answer'], $fork->messages()->pluck('content')->all());
        $copied = $fork->messages()->get()->last();
        $this->assertSame(['Hmm.', 'm', ['tokens' => 7]], [$copied->thinking, $copied->model, $copied->stats]);

        // The original is untouched.
        $this->assertSame(5, $chat->messages()->count());
    }

    public function test_forking_from_your_own_message_puts_it_in_the_box(): void
    {
        [$user, $chat, $ids] = $this->chatWithTwoTurns();

        $this->actingAs($user)
            ->followingRedirects()
            ->post(route('chat.fork', [$chat->id, $ids[3]]))
            ->assertInertia(fn ($page) => $page->hasFlash('prompt', 'Second question'));

        $fork = $user->chats()->whereKeyNot($chat->id)->firstOrFail();
        $this->assertSame(['Ahoy!', 'First question', 'First answer'], $fork->messages()->pluck('content')->all());
    }

    public function test_other_peoples_chats_cant_be_rewound_or_forked(): void
    {
        [, $chat, $ids] = $this->chatWithTwoTurns();
        [$other, $otherChat] = $this->chatWithTwoTurns();

        $this->actingAs($other)->post(route('chat.rewind', [$chat->id, $ids[2]]))->assertNotFound();
        $this->actingAs($other)->post(route('chat.fork', [$chat->id, $ids[2]]))->assertNotFound();
        // A message id from another chat, even through your own chat.
        $this->actingAs($other)->post(route('chat.rewind', [$otherChat->id, $ids[2]]))->assertNotFound();

        $this->assertSame(5, $chat->messages()->count());
        $this->assertSame(2, Chat::count());
    }

    public function test_history_search_finds_titles_and_messages(): void
    {
        $user = User::factory()->create();
        $trip = $user->chats()->create(['title' => 'Trip to Lisbon', 'model' => 'm']);
        $soup = $user->chats()->create(['title' => 'Dinner', 'model' => 'm']);
        $soup->messages()->create(['role' => 'user', 'content' => 'How long should a pumpkin SOUP simmer?']);
        $user->chats()->create(['title' => 'Unrelated', 'model' => 'm']);
        User::factory()->create()->chats()->create(['title' => 'Soup, not mine', 'model' => 'm']);

        $this->actingAs($user)->get(route('history.index', ['q' => 'lisbon']))
            ->assertInertia(fn ($page) => $page
                ->where('search', 'lisbon')
                ->has('chats', 1)
                ->where('chats.0.id', $trip->id)
                ->where('chats.0.match', null));

        $this->actingAs($user)->get(route('history.index', ['q' => 'soup']))
            ->assertInertia(fn ($page) => $page
                ->has('chats', 1)
                ->where('chats.0.id', $soup->id)
                ->where('chats.0.match', 'How long should a pumpkin SOUP simmer?'));

        // No search: everything.
        $this->actingAs($user)->get(route('history.index'))
            ->assertInertia(fn ($page) => $page->has('chats', 3)->where('search', ''));
    }

    public function test_history_search_treats_wildcards_literally(): void
    {
        $user = User::factory()->create();
        $user->chats()->create(['title' => 'Save 50% now', 'model' => 'm']);
        $user->chats()->create(['title' => 'Save 50 dollars', 'model' => 'm']);
        $user->chats()->create(['title' => 'snake_case names', 'model' => 'm']);
        $user->chats()->create(['title' => 'snakeXcase names', 'model' => 'm']);

        $this->actingAs($user)->get(route('history.index', ['q' => '50%']))
            ->assertInertia(fn ($page) => $page->has('chats', 1)->where('chats.0.title', 'Save 50% now'));

        $this->actingAs($user)->get(route('history.index', ['q' => 'snake_case']))
            ->assertInertia(fn ($page) => $page->has('chats', 1)->where('chats.0.title', 'snake_case names'));
    }

    public function test_history_search_shows_text_around_a_match_in_a_long_message(): void
    {
        $user = User::factory()->create();
        $chat = $user->chats()->create(['title' => 'Long', 'model' => 'm']);
        $chat->messages()->create(['role' => 'assistant', 'content' => str_repeat('filler ', 50).'the needle is here '.str_repeat('more ', 50)]);

        $this->actingAs($user)->get(route('history.index', ['q' => 'needle']))
            ->assertInertia(function ($page) {
                $page->where('chats.0.match', function (string $match) {
                    return str_starts_with($match, '…') && str_ends_with($match, '…')
                        && str_contains($match, 'the needle is here') && mb_strlen($match) <= 142;
                });
            });
    }

    public function test_blank_and_missing_messages_are_rejected(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('chat.stream'), ['model' => 'x', 'message' => '   '])
            ->assertUnprocessable()->assertJsonValidationErrors('message');
        $this->actingAs($user)->postJson(route('chat.stream'), ['model' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('message');
    }

    public function test_chats_can_be_renamed_and_deleted(): void
    {
        $user = User::factory()->create();
        $chat = $user->chats()->create(['title' => 'Old', 'model' => 'm']);

        $this->actingAs($user)->patch(route('chat.update', $chat->id), ['title' => '  New name '])->assertRedirect();
        $this->assertSame('New name', $chat->fresh()->title);

        $this->actingAs($user)->delete(route('chat.destroy', $chat->id))->assertRedirect();
        $this->assertNull($chat->fresh());
    }

    public function test_other_peoples_chats_and_roles_are_off_limits(): void
    {
        $owner = User::factory()->create();
        $chat = $owner->chats()->create(['title' => 'Private', 'model' => 'm']);
        $preset = $owner->presets()->create(['name' => 'Mine']);
        $other = User::factory()->create();

        $this->actingAs($other)->get(route('chat.show', $chat->id))->assertNotFound();
        $this->actingAs($other)->patch(route('chat.update', $chat->id), ['title' => 'x'])->assertNotFound();
        $this->actingAs($other)->delete(route('chat.destroy', $chat->id))->assertNotFound();
        $this->actingAs($other)->post(route('chat.stream'), ['chat_id' => $chat->id, 'model' => 'm', 'message' => 'hi'])->assertNotFound();
        $this->actingAs($other)->post(route('chat.stream'), ['preset_id' => $preset->id, 'model' => 'm', 'message' => 'hi'])->assertNotFound();
        $this->actingAs($other)->put(route('roles.update', $preset), ['name' => 'x'])->assertNotFound();
        $this->actingAs($other)->delete(route('roles.destroy', $preset))->assertNotFound();

        $this->assertSame('Private', $chat->fresh()->title);
        $this->assertSame('Mine', $preset->fresh()->name);
    }
}
