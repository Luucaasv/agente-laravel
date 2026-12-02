<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { History, Send, Square } from '@lucide/vue';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import ChatController from '@/actions/App/Http/Controllers/ChatController';
import ChatBubble from '@/components/chat/ChatBubble.vue';
import ChatHistory from '@/components/chat/ChatHistory.vue';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Sheet,
    SheetContent,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { csrfFetch, readNdjson } from '@/lib/http';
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
    chats: ChatSummary[];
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
const error = ref('');
const historyOpen = ref(false);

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
const streaming = computed(() => abortController.value !== null);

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

// Shown at the top of an empty chat; the server saves it as the first
// message once the first message is sent.
const greeting = computed<ChatMessage | null>(() => {
    const text = selectedPreset.value?.greeting?.trim();

    return !chatId.value && messages.value.length === 0 && text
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

    let failed: string | null = null;
    let finished = false;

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
        if (!(caught instanceof DOMException && caught.name === 'AbortError')) {
            failed =
                caught instanceof Error
                    ? caught.message
                    : 'Something went wrong.';
        }
    } finally {
        abortController.value = null;
        reply.streaming = false;
    }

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
    // and the chat's own address (for a new chat). After "Stop" the server
    // needs a moment to save what was written.
    if (chatId.value) {
        const id = chatId.value;

        window.setTimeout(
            () =>
                router.visit(ChatController.show.url(id), {
                    replace: true,
                    preserveScroll: true,
                    preserveState: true,
                }),
            finished ? 0 : 800,
        );
    }
}

function stop(): void {
    abortController.value?.abort();
}

function onKeydown(event: KeyboardEvent): void {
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
        <!-- History (wide screens) -->
        <aside class="hidden w-64 shrink-0 lg:block">
            <div class="sticky top-4 max-h-[calc(100dvh-6rem)] overflow-y-auto">
                <ChatHistory :chats="chats" :current-id="chatId" />
            </div>
        </aside>

        <div class="mx-auto flex w-full max-w-3xl min-w-0 flex-1 flex-col">
            <!-- Model, role and history (phones) -->
            <div class="flex flex-wrap items-center gap-2 pb-4">
                <Sheet v-model:open="historyOpen">
                    <SheetTrigger as-child>
                        <Button
                            variant="outline"
                            size="icon"
                            class="lg:hidden"
                            title="History"
                        >
                            <History class="size-4" />
                        </Button>
                    </SheetTrigger>
                    <SheetContent side="left" class="w-72 overflow-y-auto p-4">
                        <SheetHeader class="p-0">
                            <SheetTitle>Chat history</SheetTitle>
                        </SheetHeader>
                        <ChatHistory
                            :chats="chats"
                            :current-id="chatId"
                            @click="historyOpen = false"
                        />
                    </SheetContent>
                </Sheet>

                <Select v-model="model" :disabled="streaming || !models.length">
                    <SelectTrigger class="w-56" aria-label="Model">
                        <SelectValue
                            :placeholder="
                                modelsError
                                    ? 'Ollama unavailable'
                                    : 'Loading models…'
                            "
                        />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem
                            v-for="m in models"
                            :key="m.name"
                            :value="m.name"
                        >
                            {{ m.name }}
                        </SelectItem>
                    </SelectContent>
                </Select>

                <Select v-model="presetId" :disabled="streaming">
                    <SelectTrigger class="w-44" aria-label="Role">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem :value="NO_ROLE">No role</SelectItem>
                        <SelectItem
                            v-for="p in presets"
                            :key="p.id"
                            :value="String(p.id)"
                        >
                            {{ p.name }}
                        </SelectItem>
                    </SelectContent>
                </Select>

                <Select v-model="userPresetId" :disabled="streaming">
                    <SelectTrigger class="w-40" aria-label="User">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem :value="ME">Me</SelectItem>
                        <SelectItem
                            v-for="u in userPresets"
                            :key="u.id"
                            :value="String(u.id)"
                        >
                            {{ u.name }}
                        </SelectItem>
                    </SelectContent>
                </Select>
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
