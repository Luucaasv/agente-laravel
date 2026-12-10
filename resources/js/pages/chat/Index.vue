<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { Plus, Send, SlidersHorizontal, Square } from '@lucide/vue';
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import ChatController from '@/actions/App/Http/Controllers/ChatController';
import ChatBubble from '@/components/chat/ChatBubble.vue';
import ChatPickers from '@/components/chat/ChatPickers.vue';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { csrfFetch, readNdjson } from '@/lib/http';
import { charactersCutByPaste } from '@/lib/pasteLimit';
import type {
    ChatMessage,
    ChatSummary,
    OllamaModel,
    PresetOption,
    StreamLine,
    UserPresetOption,
} from '@/types/chat';

const props = defineProps<{
    chat: ChatSummary | null;
    messages: ChatMessage[];
    presets: PresetOption[];
    userPresets: UserPresetOption[];
    defaultModel: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Chat', href: ChatController.index.url() }],
    },
});

const NO_ROLE = 'none';

const messages = ref<ChatMessage[]>([...props.messages]);
const chatId = ref<string | null>(props.chat?.id ?? null);
const prompt = ref('');

// Rewinding or forking from one of your own messages sends its text back
// (flashed as "prompt") to be edited and sent again.
const page = usePage();
const flashedPrompt = () =>
    (page.flash as { prompt?: unknown } | undefined)?.prompt;

watch(
    flashedPrompt,
    (text) => {
        if (typeof text === 'string') {
            prompt.value = text;
        }
    },
    { immediate: true },
);
const error = ref('');

const models = ref<OllamaModel[]>([]);
const modelsError = ref('');
const model = ref(props.chat?.model ?? props.defaultModel);
const presetId = ref(
    props.chat?.preset_id ? String(props.chat.preset_id) : NO_ROLE,
);

// Who is talking: "me" (the account's name and About me) or a saved user
// preset. Like Agente 2.0, each device remembers its own pick.
const ME = 'me';
const USER_PRESET_KEY = 'agente.userPreset';

function rememberedUserPreset(): string {
    try {
        const saved = localStorage.getItem(USER_PRESET_KEY) ?? ME;

        return props.userPresets.some((u) => String(u.id) === saved)
            ? saved
            : ME;
    } catch {
        return ME;
    }
}

const userPresetId = ref(rememberedUserPreset());

watch(userPresetId, (value) => {
    try {
        localStorage.setItem(USER_PRESET_KEY, value);
    } catch {
        /* storage unavailable */
    }
});

const abortController = ref<AbortController | null>(null);

// The stream broke (phones cut it when you switch apps) but the server keeps
// writing; the page is catching up through the progress endpoint.
const resuming = ref(false);

// Stop was pressed; sent to the server as soon as the chat id is known.
const stopRequested = ref(false);

const streaming = computed(
    () => abortController.value !== null || resuming.value,
);

// How full the model's context window is, from the latest reply: what was
// sent in (instructions + chat so far) plus the visible answer, which is
// sent back with the next message. Thinking isn't sent back.
const contextUse = computed(() => {
    const stats = [...messages.value]
        .reverse()
        .find((m) => m.role === 'assistant' && m.stats?.prompt_tokens)?.stats;

    if (!stats?.prompt_tokens || !stats.context) {
        return null;
    }

    const used =
        stats.prompt_tokens + (stats.answer_tokens ?? stats.tokens ?? 0);
    const percent = Math.min(100, Math.round((used / stats.context) * 100));

    return { used, total: stats.context, percent };
});

// A new page visit (another chat, or after a reply was saved) brings new props.
watch(
    () => [props.chat?.id, props.messages] as const,
    () => {
        if (!streaming.value) {
            messages.value = [...props.messages];
            chatId.value = props.chat?.id ?? null;
            model.value = props.chat?.model ?? model.value;
            presetId.value = props.chat
                ? props.chat.preset_id
                    ? String(props.chat.preset_id)
                    : NO_ROLE
                : presetId.value;
        }
    },
);

const selectedPreset = computed(
    () =>
        props.presets.find((preset) => String(preset.id) === presetId.value) ??
        null,
);

// Phones: the pickers live in a bottom panel behind a one-line summary.
const pickersOpen = ref(false);

const pickerSummary = computed(() => {
    const user =
        props.userPresets.find((u) => String(u.id) === userPresetId.value)
            ?.name ?? 'Me';

    return [
        model.value.replace(/:latest$/, '') || 'No model',
        selectedPreset.value?.name ?? 'No role',
        user,
    ].join(' · ');
});

// Shown at the top of an empty chat; the server saves it as the first
// message once the first message is sent.
const greeting = computed<ChatMessage | null>(() => {
    const text = selectedPreset.value?.greeting?.trim();

    // Also for a chat rewound back to the start.
    return messages.value.length === 0 && text
        ? { id: 'greeting', role: 'assistant', content: text }
        : null;
});

onMounted(async () => {
    scrollToBottom('instant');

    try {
        const response = await fetch(ChatController.models.url(), {
            headers: { Accept: 'application/json' },
        });
        const data = await response.json();

        if (!response.ok) {
            throw new Error(data.message ?? 'Could not load the models.');
        }

        models.value = data.models;

        if (!models.value.some((m) => m.name === model.value)) {
            model.value =
                models.value.find((m) => m.name === data.default)?.name ??
                models.value[0]?.name ??
                '';
        }
    } catch (caught) {
        modelsError.value =
            caught instanceof Error
                ? caught.message
                : 'Could not load the models.';
    }
});

function scrollToBottom(behavior: ScrollBehavior = 'smooth'): void {
    void nextTick(() =>
        window.scrollTo({ top: document.body.scrollHeight, behavior }),
    );
}

function isNearBottom(): boolean {
    return (
        window.innerHeight + window.scrollY >= document.body.scrollHeight - 160
    );
}

async function send(): Promise<void> {
    const text = prompt.value.trim();

    if (!text || streaming.value || !model.value) {
        return;
    }

    error.value = '';
    prompt.value = '';

    const userMessage: ChatMessage = {
        id: `local-${Date.now()}`,
        role: 'user',
        content: text,
    };

    if (greeting.value) {
        messages.value.push(greeting.value);
    }

    messages.value.push(userMessage);
    messages.value.push({
        id: 'draft',
        role: 'assistant',
        content: '',
        thinking: '',
        model: model.value,
        streaming: true,
    });

    // Work on the reactive copy so Vue re-renders as text arrives.
    const reply = messages.value[messages.value.length - 1];

    scrollToBottom();

    const controller = new AbortController();
    abortController.value = controller;
    stopRequested.value = false;

    let failed: string | null = null;
    let finished = false;
    let connectionLost = false;
    // True once the server has started the reply (it sent the chat line).
    let started = false;

    try {
        const response = await csrfFetch(ChatController.stream.url(), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/x-ndjson',
            },
            body: JSON.stringify({
                chat_id: chatId.value,
                model: model.value,
                preset_id: selectedPreset.value?.id ?? null,
                user_preset_id:
                    userPresetId.value === ME
                        ? null
                        : Number(userPresetId.value),
                message: text,
            }),
            signal: controller.signal,
        });

        if (!response.ok) {
            const data = await response.json().catch(() => ({}));

            throw new Error(
                data.message ?? `Request failed (HTTP ${response.status}).`,
            );
        }

        await readNdjson<StreamLine>(response, (line) => {
            const stick = isNearBottom();

            if (line.type === 'chat') {
                chatId.value = line.chat.id;
                started = true;

                if (stopRequested.value) {
                    void requestStop();
                }
            } else if (line.type === 'delta') {
                reply.content += line.content;
                reply.thinking = (reply.thinking ?? '') + line.thinking;
            } else if (line.type === 'done') {
                Object.assign(reply, line.message, { streaming: false });
                finished = true;
            } else if (line.type === 'error') {
                failed = line.message;
            }

            if (stick) {
                scrollToBottom('instant');
            }
        });
    } catch (caught) {
        if (started && !failed) {
            // The connection dropped mid-reply (e.g. you switched apps on
            // the phone). The server keeps going, so catch up below.
            connectionLost = true;
        } else {
            failed =
                caught instanceof Error
                    ? caught.message
                    : 'Something went wrong.';
        }
    } finally {
        abortController.value = null;
    }

    // The stream can also end early without an error being thrown.
    if (started && !finished && !failed) {
        connectionLost = true;
    }

    if (connectionLost && chatId.value) {
        const result = await catchUp(chatId.value, reply);

        finished = result.finished;
        failed = result.failed;
    }

    reply.streaming = false;

    if (failed && !finished) {
        // Nothing was saved: take the message back out and put the text
        // back in the box so it can be sent again.
        messages.value = messages.value.filter(
            (m) =>
                m !== reply && m.id !== userMessage.id && m.id !== 'greeting',
        );
        prompt.value = text;
        error.value = failed;

        return;
    }

    // Reload from the server: the saved messages, the updated history list,
    // and the chat's own address (for a new chat).
    if (chatId.value) {
        router.visit(ChatController.show.url(chatId.value), {
            replace: true,
            preserveScroll: true,
            preserveState: true,
        });
    }
}

let wakeCatchUp: (() => void) | null = null;

// Coming back to the tab checks on the reply right away.
function onVisibilityChange(): void {
    if (document.visibilityState === 'visible') {
        wakeCatchUp?.();
    }
}

onMounted(() =>
    document.addEventListener('visibilitychange', onVisibilityChange),
);
onUnmounted(() =>
    document.removeEventListener('visibilitychange', onVisibilityChange),
);

/**
 * Follows a reply the page lost the stream for, until the server has
 * finished it, showing the text as it grows.
 */
async function catchUp(
    id: string,
    reply: ChatMessage,
): Promise<{ finished: boolean; failed: string | null }> {
    resuming.value = true;
    error.value = '';

    try {
        for (;;) {
            try {
                const response = await fetch(ChatController.progress.url(id), {
                    headers: { Accept: 'application/json' },
                });
                const progress = await response.json();

                if (progress.status === 'running') {
                    reply.content = progress.content;
                    reply.thinking = progress.thinking;
                } else if (progress.status === 'done') {
                    Object.assign(reply, progress.message);

                    return { finished: true, failed: null };
                } else if (progress.status === 'failed') {
                    return { finished: false, failed: progress.message };
                } else {
                    // Nothing known: the page reload will show what was saved.
                    return { finished: true, failed: null };
                }
            } catch {
                // Still offline (tab in the background): try again shortly.
            }

            await new Promise<void>((resolve) => {
                wakeCatchUp = resolve;
                window.setTimeout(resolve, 1000);
            });
            wakeCatchUp = null;
        }
    } finally {
        resuming.value = false;
    }
}

async function requestStop(): Promise<void> {
    if (!chatId.value) {
        return; // sent as soon as the chat id arrives
    }

    try {
        await csrfFetch(ChatController.stop.url(chatId.value), {
            method: 'POST',
            headers: { Accept: 'application/json' },
        });
    } catch {
        // The reply simply finishes normally.
    }
}

/**
 * Stop asks the server to end the reply; the stream (or the catch-up)
 * then finishes on its own with what was written so far.
 */
function stop(): void {
    stopRequested.value = true;
    void requestStop();
}

// Saved messages (not the draft or a local copy) can be rewound or forked.
function isSaved(message: ChatMessage): boolean {
    return typeof message.id === 'number' && !message.streaming;
}

function rewind(message: ChatMessage): void {
    if (!chatId.value || streaming.value) {
        return;
    }

    const index = messages.value.indexOf(message);
    const fromUser = message.role === 'user';
    const removed = messages.value.length - index - (fromUser ? 0 : 1);

    if (removed === 0) {
        return; // already the last message
    }

    const question = fromUser
        ? `Rewind to before this message? It and ${removed - 1 === 1 ? 'the message' : `the ${removed - 1} messages`} after it will be deleted, and its text goes back in the box.`
        : `Rewind to this reply? ${removed === 1 ? 'The message' : `The ${removed} messages`} after it will be deleted.`;

    if (!window.confirm(question)) {
        return;
    }

    error.value = '';
    router.post(
        ChatController.rewind.url({ chat: chatId.value, message: message.id }),
        {},
        { preserveScroll: true },
    );
}

// The last reply can be regenerated when it answers one of your messages.
const regenerable = computed(() => {
    const [before, last] = messages.value.slice(-2);

    return last?.role === 'assistant' && before?.role === 'user'
        ? { reply: last, question: before }
        : null;
});

/**
 * Regenerate: rewind to the question (which removes it and the reply),
 * then send it again with the model and role picked now.
 */
function regenerate(): void {
    const target = regenerable.value;

    if (!chatId.value || streaming.value || !target) {
        return;
    }

    error.value = '';
    router.post(
        ChatController.rewind.url({
            chat: chatId.value,
            message: target.question.id,
        }),
        {},
        {
            preserveScroll: true,
            onSuccess: () =>
                void nextTick(() => {
                    // Refused (e.g. a reply is still running): leave it.
                    if (messages.value.some((m) => m.id === target.reply.id)) {
                        return;
                    }

                    prompt.value = target.question.content;
                    void send();
                }),
        },
    );
}

function fork(message: ChatMessage): void {
    if (!chatId.value || streaming.value) {
        return;
    }

    error.value = '';
    router.post(
        ChatController.fork.url({ chat: chatId.value, message: message.id }),
    );
}

// How much of a paste didn't fit in the box (its maxlength cuts it).
const pasteCutOff = ref(0);

function onPaste(event: ClipboardEvent): void {
    pasteCutOff.value = charactersCutByPaste(event);
}

function onKeydown(event: KeyboardEvent): void {
    pasteCutOff.value = 0;

    // Enter sends, Shift+Enter adds a line. On phones Enter adds a line.
    const touch = window.matchMedia('(pointer: coarse)').matches;

    if (
        event.key === 'Enter' &&
        !event.shiftKey &&
        !touch &&
        !event.isComposing
    ) {
        event.preventDefault();
        void send();
    }
}
</script>

<template>
    <Head :title="chat?.title ?? 'New chat'" />

    <div class="flex flex-1 gap-4 p-4">
        <div class="mx-auto flex w-full max-w-3xl min-w-0 flex-1 flex-col">
            <!-- New chat, model, role and user. Pinned just below the top
                 bar (h-12 on phones, h-16 / h-12 collapsed on wider
                 screens) so they stay reachable while scrolling. On phones
                 the pickers fold into one "island" that opens a panel. -->
            <div
                class="sticky top-12 z-10 -mx-1 -mt-4 flex items-center gap-2 bg-background px-1 pt-3 pb-3 sm:flex-wrap sm:pt-4 sm:pb-4 md:top-16 md:group-has-data-[collapsible=icon]/sidebar-wrapper:top-12"
            >
                <Button
                    as-child
                    variant="outline"
                    size="icon"
                    class="shrink-0"
                    title="New chat"
                    aria-label="New chat"
                >
                    <Link :href="ChatController.create.url()">
                        <Plus class="size-4" />
                    </Link>
                </Button>

                <!-- Phones: one pill with the current choices. -->
                <Sheet v-model:open="pickersOpen">
                    <SheetTrigger as-child>
                        <button
                            type="button"
                            class="flex h-9 min-w-0 flex-1 items-center gap-2 rounded-full border border-input bg-card px-3 text-sm shadow-xs sm:hidden"
                            aria-label="Model, role and user"
                        >
                            <SlidersHorizontal
                                class="size-4 shrink-0 text-muted-foreground"
                            />
                            <span class="truncate">{{ pickerSummary }}</span>
                        </button>
                    </SheetTrigger>
                    <SheetContent side="bottom" class="rounded-t-2xl p-4 pb-8">
                        <SheetHeader class="p-0 pb-2">
                            <SheetTitle>Chat settings</SheetTitle>
                        </SheetHeader>
                        <ChatPickers
                            v-model:model="model"
                            v-model:preset-id="presetId"
                            v-model:user-preset-id="userPresetId"
                            :models="models"
                            :presets="presets"
                            :user-presets="userPresets"
                            :models-error="modelsError"
                            :disabled="streaming"
                            :no-role="NO_ROLE"
                            :me="ME"
                            stacked
                        />
                    </SheetContent>
                </Sheet>

                <!-- Wider screens: the pickers in a row. -->
                <div class="hidden flex-wrap items-center gap-2 sm:flex">
                    <ChatPickers
                        v-model:model="model"
                        v-model:preset-id="presetId"
                        v-model:user-preset-id="userPresetId"
                        :models="models"
                        :presets="presets"
                        :user-presets="userPresets"
                        :models-error="modelsError"
                        :disabled="streaming"
                        :no-role="NO_ROLE"
                        :me="ME"
                    />
                </div>
            </div>

            <p
                v-if="modelsError"
                class="mb-4 rounded-lg border border-destructive/40 px-3 py-2 text-sm text-destructive"
            >
                {{ modelsError }}
            </p>

            <!-- Messages -->
            <div class="flex flex-1 flex-col gap-4 pb-4">
                <div
                    v-if="!messages.length && !greeting"
                    class="flex flex-1 flex-col items-center justify-center gap-2 py-16 text-center text-muted-foreground"
                >
                    <p class="text-lg font-medium text-foreground">
                        What's on your mind?
                    </p>
                    <p class="text-sm">Send a message to start a new chat.</p>
                </div>

                <ChatBubble
                    v-if="greeting"
                    :message="greeting"
                    :label="selectedPreset?.name"
                />

                <ChatBubble
                    v-for="message in messages"
                    :key="message.id"
                    :message="message"
                    :actions="!streaming && isSaved(message)"
                    :last="message === regenerable?.reply"
                    @rewind="rewind"
                    @fork="fork"
                    @regenerate="regenerate"
                />
            </div>

            <!-- Composer -->
            <form
                class="sticky bottom-0 -mx-1 bg-background px-1 pt-2 pb-4"
                @submit.prevent="streaming ? stop() : send()"
            >
                <p
                    v-if="error"
                    class="mb-2 rounded-lg border border-destructive/40 px-3 py-2 text-sm text-destructive"
                >
                    {{ error }}
                </p>

                <p
                    v-if="resuming"
                    class="mb-2 animate-pulse px-1 text-xs text-muted-foreground"
                >
                    Connection lost — the model keeps writing on the PC.
                    Catching up…
                </p>

                <div
                    v-if="contextUse"
                    class="mb-2 flex items-center gap-2 px-1 text-xs text-muted-foreground"
                    :title="`The model can keep ${contextUse.total.toLocaleString()} tokens of this chat in mind. When it's full, the oldest messages are dropped.`"
                >
                    <span class="shrink-0">Context</span>
                    <div
                        class="h-1.5 flex-1 overflow-hidden rounded-full bg-muted"
                    >
                        <div
                            class="h-full rounded-full transition-all"
                            :class="
                                contextUse.percent >= 90
                                    ? 'bg-destructive'
                                    : contextUse.percent >= 75
                                      ? 'bg-amber-500'
                                      : 'bg-primary/60'
                            "
                            :style="{ width: `${contextUse.percent}%` }"
                        />
                    </div>
                    <span class="shrink-0 tabular-nums">
                        {{ contextUse.used.toLocaleString() }} /
                        {{ contextUse.total.toLocaleString() }} ({{
                            contextUse.percent
                        }}%)
                    </span>
                </div>
                <p
                    v-if="contextUse && contextUse.percent >= 90"
                    class="mb-2 px-1 text-xs text-destructive"
                >
                    Almost full: the oldest messages will start being forgotten.
                    Start a new chat to keep everything in view.
                </p>

                <p
                    v-if="pasteCutOff > 0"
                    class="mb-2 px-1 text-xs text-destructive"
                >
                    The pasted text was cut off:
                    {{ pasteCutOff.toLocaleString() }} characters didn't fit (a
                    message can be up to 20,000).
                </p>

                <div
                    class="flex items-end gap-2 rounded-2xl border border-input bg-card p-2 shadow-xs focus-within:ring-[3px] focus-within:ring-ring/50"
                >
                    <textarea
                        v-model="prompt"
                        rows="1"
                        maxlength="20000"
                        placeholder="Message the model…"
                        class="field-sizing-content max-h-48 min-h-9 flex-1 resize-none bg-transparent px-2 py-1.5 text-sm outline-none placeholder:text-muted-foreground"
                        @keydown="onKeydown"
                        @paste="onPaste"
                    />
                    <Button
                        type="submit"
                        size="icon"
                        :variant="streaming ? 'secondary' : 'default'"
                        :disabled="!streaming && (!prompt.trim() || !model)"
                        :title="streaming ? 'Stop' : 'Send'"
                    >
                        <Square v-if="streaming" class="size-4" />
                        <Send v-else class="size-4" />
                    </Button>
                </div>
            </form>
        </div>
    </div>
</template>
