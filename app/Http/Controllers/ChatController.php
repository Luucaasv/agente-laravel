<?php

namespace App\Http\Controllers;

use App\Models\Chat;
use App\Models\Message;
use App\Models\User;
use App\Services\Ollama;
use App\Support\SystemPrompt;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ChatController extends Controller
{
    /**
     * The Chat button: opens the most recent chat, or an empty one if
     * there are none yet.
     */
    public function index(Request $request): Response|RedirectResponse
    {
        $latest = $request->user()->chats()->latest('updated_at')->first();

        return $latest
            ? to_route('chat.show', $latest->id)
            : $this->page($request->user(), null);
    }

    /**
     * An empty chat, ready for the first message ("New chat").
     */
    public function create(Request $request): Response
    {
        return $this->page($request->user(), null);
    }

    /**
     * The History page: every chat, newest first. With ?q=, only chats whose
     * title or messages contain it, each with a snippet of the first match.
     */
    public function history(Request $request): Response
    {
        $request->validate(['q' => ['nullable', 'string', 'max:200']]);
        $search = trim($request->string('q')->toString());

        if ($search === '') {
            return Inertia::render('history/Index', [
                'chats' => $this->chatsOf($request->user())->map(fn (Chat $c) => $this->chatSummary($c)),
                'search' => '',
            ]);
        }

        // LIKE with its wildcards escaped, so "50%" or "a_b" match literally.
        $pattern = '%'.addcslashes($search, '\\%_').'%';
        $like = "LIKE ? ESCAPE '\\'";

        $chats = $request->user()->chats()
            ->where(fn ($query) => $query
                ->whereRaw("title {$like}", [$pattern])
                ->orWhereHas('messages', fn ($m) => $m->whereRaw("content {$like}", [$pattern])))
            ->latest('updated_at')
            ->limit(100)
            ->get(['id', 'title', 'updated_at']);

        return Inertia::render('history/Index', [
            'chats' => $chats->map(function (Chat $chat) use ($like, $pattern, $search) {
                $content = $chat->messages()->whereRaw("content {$like}", [$pattern])->value('content');

                return [
                    ...$this->chatSummary($chat),
                    'match' => is_string($content) ? self::snippet($content, $search) : null,
                ];
            }),
            'search' => $search,
        ]);
    }

    /**
     * About 140 characters of text around the first place it contains $search.
     */
    private static function snippet(string $text, string $search): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        $at = mb_stripos($text, $search);
        $start = max(0, ($at === false ? 0 : $at) - 50);
        $piece = mb_substr($text, $start, 140);

        return ($start > 0 ? '…' : '').$piece.($start + 140 < mb_strlen($text) ? '…' : '');
    }

    public function show(Request $request, string $chat): Response
    {
        return $this->page($request->user(), $this->ownedChat($request, $chat));
    }

    /**
     * Installed models, loaded by the page after it opens so a slow or
     * stopped Ollama doesn't delay the page itself.
     */
    public function models(): JsonResponse
    {
        try {
            return response()->json([
                'models' => Ollama::fromConfig()->models(),
                'default' => config('services.ollama.default_model'),
            ]);
        } catch (ConnectionException $exception) {
            return response()->json(['message' => 'Could not reach Ollama at '.config('services.ollama.url').'.'], 502);
        } catch (Throwable $exception) {
            return response()->json(['message' => $exception->getMessage()], 502);
        }
    }

    /**
     * Sends a message and streams the reply back as newline-delimited JSON:
     *   {"type":"chat","chat":{...}}           which chat this went to
     *   {"type":"delta","content":"...","thinking":"..."}   as it arrives
     *   {"type":"done","message":{...}}        the saved reply
     *   {"type":"error","message":"..."}       if something went wrong
     */
    public function stream(Request $request): StreamedResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'chat_id' => ['nullable', 'string'],
            'model' => ['required', 'string', 'max:200'],
            'preset_id' => ['nullable', 'integer'],
            'user_preset_id' => ['nullable', 'integer'],
            'message' => ['required', 'string', 'max:20000', 'regex:/\S/'],
        ]);

        // Only the user's own roles and user presets are found; anyone
        // else's gives a 404.
        $preset = $request->filled('preset_id')
            ? $user->presets()->findOrFail($request->integer('preset_id'))
            : null;

        $userPreset = $request->filled('user_preset_id')
            ? $user->userPresets()->findOrFail($request->integer('user_preset_id'))
            : null;

        $isNew = empty($data['chat_id']);

        // What an existing chat looked like before this message, so a reply
        // that fails can put it back (title, model and role).
        $before = null;

        if ($isNew) {
            $chat = $user->chats()->create([
                'title' => Chat::titleFrom($data['message']),
                'model' => $data['model'],
                'preset_id' => $preset?->id,
            ]);
        } else {
            $chat = $this->ownedChat($request, $data['chat_id']);
            $before = $chat->only(['title', 'model', 'preset_id', 'updated_at']);
            $chat->update(['model' => $data['model'], 'preset_id' => $preset?->id]);

            // History shows the latest message (chats often start the same
            // way), unless the user gave the chat its own name.
            if (! $chat->title_locked) {
                $chat->update(['title' => Chat::titleFrom($data['message'])]);
            }
        }

        // The role's greeting becomes the chat's first message, so the model
        // sees what it "said" before the user wrote. Also for a chat that was
        // rewound to the start.
        if ($preset && trim($preset->greeting ?? '') !== '' && $chat->messages()->doesntExist()) {
            $chat->messages()->create(['role' => 'assistant', 'content' => trim($preset->greeting)]);
        }

        $userMessage = $chat->messages()->create(['role' => 'user', 'content' => $data['message']]);

        $history = [['role' => 'system', 'content' => SystemPrompt::build($preset, $user, $userPreset)]];

        foreach ($chat->messages()->get() as $message) {
            $history[] = ['role' => $message->role, 'content' => $message->content];
        }

        return response()->stream(
            fn () => $this->relay($chat, $userMessage, $before, $data['model'], $history),
            200,
            [
                'Content-Type' => 'application/x-ndjson',
                'Cache-Control' => 'no-cache',
                // Stop nginx (Herd) from holding the reply back until it's done.
                'X-Accel-Buffering' => 'no',
            ],
        );
    }

    public function update(Request $request, string $chat): RedirectResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:80', 'regex:/\S/']]);

        // A renamed chat keeps its name instead of following new messages.
        $this->ownedChat($request, $chat)->update(['title' => trim($data['title']), 'title_locked' => true]);

        return back();
    }

    public function destroy(Request $request, string $chat): RedirectResponse
    {
        $chat = $this->ownedChat($request, $chat);
        $chat->delete();

        // If a reply is still being written, stop it: there's nowhere to
        // save it now.
        Cache::put(self::stopKey($chat), true, 120);

        // If the chat that was deleted is the one on screen, go to a new chat.
        if (str_contains(url()->previous(), $chat->id)) {
            return to_route('chat.index');
        }

        return back();
    }

    /**
     * Rewind: go back to a message and forget everything after it.
     *
     * - A reply stays, and the chat continues from it.
     * - One of the user's messages goes too, and its text comes back in the
     *   box (flashed as "prompt") to be edited and sent again.
     */
    public function rewind(Request $request, string $chat, string $message): RedirectResponse
    {
        $chat = $this->ownedChat($request, $chat);
        $target = $this->messageIn($chat, $message);

        if ($this->isAnswering($chat)) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('Wait for the reply to finish (or stop it) first.')]);

            return back();
        }

        $fromUser = $target->role === 'user';

        Message::query()
            ->where('chat_id', $chat->id)
            ->where('id', $fromUser ? '>=' : '>', $target->id)
            ->delete();

        // The title follows the latest message, unless the user named the chat.
        $latest = $chat->messages()->where('role', 'user')->reorder('id', 'desc')->value('content');

        if (! $chat->title_locked && is_string($latest)) {
            $chat->title = Chat::titleFrom($latest);
        }

        $chat->touch();
        Cache::forget(self::progressKey($chat));

        if ($fromUser) {
            Inertia::flash('prompt', $target->content);
        }

        return to_route('chat.show', $chat->id);
    }

    /**
     * Fork: a new chat with this one's messages up to the given message, to
     * try another direction without losing the original. Forking from one
     * of the user's messages copies what came before it and puts its text
     * in the box, like rewind.
     */
    public function fork(Request $request, string $chat, string $message): RedirectResponse
    {
        $source = $this->ownedChat($request, $chat);
        $target = $this->messageIn($source, $message);
        $fromUser = $target->role === 'user';

        $fork = $request->user()->chats()->create([
            'title' => mb_substr($source->title, 0, 72).' (fork)',
            'title_locked' => $source->title_locked,
            'model' => $source->model,
            'preset_id' => $source->preset_id,
        ]);

        $source->messages()
            ->where('id', $fromUser ? '<' : '<=', $target->id)
            ->get()
            ->each(fn (Message $m) => $fork->messages()->save($m->replicate(['chat_id'])));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Forked into a new chat.')]);

        if ($fromUser) {
            Inertia::flash('prompt', $target->content);
        }

        return to_route('chat.show', $fork->id);
    }

    private function messageIn(Chat $chat, string $id): Message
    {
        // Only messages of this (already owned) chat are found.
        return $chat->messages()->findOrFail($id);
    }

    /**
     * Whether a reply is being written in this chat right now.
     */
    private function isAnswering(Chat $chat): bool
    {
        $progress = Cache::get(self::progressKey($chat));

        return is_array($progress) && ($progress['status'] ?? null) === 'running';
    }

    /**
     * Token figures for a finished reply.
     *
     * - tokens: everything generated (thinking + answer), as Ollama counts it
     * - thinking_tokens / answer_tokens: that total split by the share of
     *   streamed pieces (an estimate; Ollama doesn't report the split)
     * - prompt_tokens: what was sent in (instructions + chat so far)
     *
     * @param  array<string, mixed>  $chunk  Ollama's final "done" chunk
     * @return array<string, int|float|null>
     */
    private function replyStats(array $chunk, int $thinkingPieces, int $answerPieces): array
    {
        $tokens = is_int($chunk['eval_count'] ?? null) ? $chunk['eval_count'] : null;
        $pieces = $thinkingPieces + $answerPieces;

        $thinkingTokens = $tokens !== null && $pieces > 0
            ? (int) round($tokens * $thinkingPieces / $pieces)
            : null;

        return [
            'tokens' => $tokens,
            'thinking_tokens' => $thinkingTokens,
            'answer_tokens' => $tokens !== null && $thinkingTokens !== null ? $tokens - $thinkingTokens : null,
            'prompt_tokens' => is_int($chunk['prompt_eval_count'] ?? null) ? $chunk['prompt_eval_count'] : null,
            'seconds' => is_numeric($chunk['eval_duration'] ?? null) ? round($chunk['eval_duration'] / 1e9, 2) : null,
        ];
    }

    /**
     * Runs inside the streamed response: forwards Ollama's reply as it
     * arrives and saves it at the end.
     *
     * @param  array<string, mixed>|null  $before  the chat as it was before this message; null if it's new
     * @param  list<array{role: string, content: string}>  $history
     */
    private function relay(Chat $chat, Message $userMessage, ?array $before, string $model, array $history): void
    {
        // Keep generating if the browser disconnects: phones cut the
        // connection when you switch apps. Only the Stop button (a flag set
        // by stop()) ends a reply early; the page catches up via progress().
        ignore_user_abort(true);

        // A long reply can take minutes. On Windows max_execution_time counts
        // real time, so the default 30 seconds would cut answers off.
        set_time_limit(0);

        $connected = true;

        $send = function (array $line) use (&$connected): void {
            if (! $connected) {
                return;
            }

            echo json_encode($line, JSON_UNESCAPED_UNICODE)."\n";

            // Send each piece right away (same as Laravel's own streams).
            if (ob_get_level() > 0) {
                ob_flush();
            }

            flush();

            $connected = connection_aborted() === 0;
        };

        Cache::forget(self::stopKey($chat));
        Cache::put(self::progressKey($chat), ['status' => 'running', 'content' => '', 'thinking' => ''], self::PROGRESS_TTL);

        $send(['type' => 'chat', 'chat' => $this->chatSummary($chat)]);

        $content = '';
        $thinking = '';
        $stats = [];
        $stopped = false;
        $error = null;

        // Ollama only reports the total generated tokens, so count the
        // streamed pieces to split that total into thinking and answer.
        $thinkingPieces = 0;
        $answerPieces = 0;

        $ollama = Ollama::fromConfig();
        $lastSync = microtime(true);

        try {
            foreach ($ollama->streamChat($model, $history) as $chunk) {
                $piece = $chunk['message']['content'] ?? '';
                $thought = $chunk['message']['thinking'] ?? '';

                $content .= $piece;
                $thinking .= $thought;
                $thinkingPieces += $thought !== '' ? 1 : 0;
                $answerPieces += $piece !== '' ? 1 : 0;

                if (! empty($chunk['done'])) {
                    $stats = $this->replyStats($chunk, $thinkingPieces, $answerPieces);
                }

                if ($piece !== '' || $thought !== '') {
                    $send(['type' => 'delta', 'content' => $piece, 'thinking' => $thought]);
                }

                // A few times a second (or every 25 pieces): save progress
                // for a page that lost the stream, and check for Stop.
                if (microtime(true) - $lastSync >= 0.5 || ($thinkingPieces + $answerPieces) % 25 === 0) {
                    $lastSync = microtime(true);

                    Cache::put(self::progressKey($chat), ['status' => 'running', 'content' => $content, 'thinking' => $thinking], self::PROGRESS_TTL);

                    if (Cache::has(self::stopKey($chat))) {
                        $stopped = true;
                        break;
                    }
                }
            }
        } catch (ConnectionException) {
            $error = 'Could not reach Ollama at '.config('services.ollama.url').'.';
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }

        Cache::forget(self::stopKey($chat));

        // The chat was deleted while the reply was being written: there's
        // nothing to save it to.
        if (! Chat::whereKey($chat->id)->exists()) {
            Cache::forget(self::progressKey($chat));
            $send(['type' => 'error', 'message' => 'This chat was deleted.']);

            return;
        }

        if (trim($content) === '') {
            // Nothing came back: undo this message so it can simply be sent
            // again (and drop the chat if it was only just created).
            if ($before === null) {
                $chat->delete();
            } else {
                $userMessage->delete();

                // Put back the title, model and role it had, without
                // moving it up the history.
                $chat->timestamps = false;
                $chat->forceFill($before)->save();
            }

            $message = $error ?? ($stopped ? 'Stopped.' : 'The model sent an empty reply.');

            Cache::put(self::progressKey($chat), ['status' => 'failed', 'message' => $message], self::PROGRESS_TTL);
            $send(['type' => 'error', 'message' => $message]);

            return;
        }

        if ($stats !== []) {
            // For the context bar; null if Ollama can't say.
            $stats['context'] = $ollama->contextLength($model);
        }

        $reply = $chat->messages()->create([
            'role' => 'assistant',
            'content' => $content,
            'thinking' => $thinking !== '' ? $thinking : null,
            'model' => $model,
            'stats' => array_filter([...$stats, 'stopped' => $stopped ?: null, 'error' => $error]),
        ]);

        $chat->touch();

        Cache::put(self::progressKey($chat), ['status' => 'done', 'message' => $this->messageData($reply)], self::PROGRESS_TTL);
        $send(['type' => 'done', 'message' => $this->messageData($reply)]);
    }

    /**
     * The Stop button: ask a running reply to stop. Kept separate from the
     * connection, because a phone drops it whenever you switch apps.
     */
    public function stop(Request $request, string $chat): JsonResponse
    {
        Cache::put(self::stopKey($this->ownedChat($request, $chat)), true, 120);

        return response()->json(['ok' => true]);
    }

    /**
     * Where the latest reply in a chat is: "running" (with the text so
     * far), "done" (with the saved message), "failed", or "idle". Used by a
     * page that lost its stream, e.g. after switching apps on the phone.
     */
    public function progress(Request $request, string $chat): JsonResponse
    {
        $progress = Cache::get(self::progressKey($this->ownedChat($request, $chat)));

        return response()->json(is_array($progress) ? $progress : ['status' => 'idle']);
    }

    /** How long progress is kept after a reply (seconds). */
    private const PROGRESS_TTL = 600;

    private static function progressKey(Chat $chat): string
    {
        return "chat:{$chat->id}:progress";
    }

    private static function stopKey(Chat $chat): string
    {
        return "chat:{$chat->id}:stop";
    }

    /**
     * The user's chats, newest first (for the History page).
     *
     * @return Collection<int, Chat>
     */
    private function chatsOf(User $user)
    {
        return $user->chats()->latest('updated_at')->get(['id', 'title', 'updated_at']);
    }

    private function page(User $user, ?Chat $chat): Response
    {
        return Inertia::render('chat/Index', [
            'chat' => $chat ? $this->chatSummary($chat) : null,
            'messages' => $chat
                ? $chat->messages()->get()->map(fn (Message $m) => $this->messageData($m))
                : [],
            'presets' => $user->presets()->orderBy('name')->get(['id', 'name', 'greeting']),
            'userPresets' => $user->userPresets()->orderBy('name')->get(['id', 'name']),
            'defaultModel' => config('services.ollama.default_model'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function chatSummary(Chat $chat): array
    {
        return [
            'id' => $chat->id,
            'title' => $chat->title,
            'model' => $chat->model,
            'preset_id' => $chat->preset_id,
            'updated_at' => $chat->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function messageData(Message $message): array
    {
        return [
            'id' => $message->id,
            'role' => $message->role,
            'content' => $message->content,
            'thinking' => $message->thinking,
            'model' => $message->model,
            'stats' => $message->stats,
        ];
    }

    private function ownedChat(Request $request, string $id): Chat
    {
        // Only the owner's chats are found; anyone else gets a 404.
        return $request->user()->chats()->findOrFail($id);
    }
}
