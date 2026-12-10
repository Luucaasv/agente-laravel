<script setup lang="ts">
import { Check, Copy, GitBranch, RotateCcw, Undo2 } from '@lucide/vue';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { copyText } from '@/lib/clipboard';
import { renderMarkdown } from '@/lib/markdown';
import { cn } from '@/lib/utils';
import type { ChatMessage } from '@/types/chat';

const props = defineProps<{
    message: ChatMessage;
    /** Small label under the bubble, e.g. the role name for a greeting. */
    label?: string;
    /** Show Rewind and Fork (saved messages, while nothing is being written). */
    actions?: boolean;
    /** The chat's last reply: offers Regenerate instead of Rewind. */
    last?: boolean;
}>();

defineEmits<{
    rewind: [message: ChatMessage];
    fork: [message: ChatMessage];
    regenerate: [message: ChatMessage];
}>();

const isUser = computed(() => props.message.role === 'user');
const html = computed(() => renderMarkdown(props.message.content));

// Thinking stays open while the model is still only thinking.
const thinkingOpen = computed(
    () => !!props.message.streaming && !props.message.content,
);

// Copy the whole message (as Markdown, the way the model wrote it).
const copied = ref(false);

async function copyMessage(): Promise<void> {
    if (await copyText(props.message.content)) {
        copied.value = true;
        window.setTimeout(() => (copied.value = false), 1500);
    }
}

// A "Copy" button on each code block of a finished reply. The rendered
// Markdown is replaced whenever it changes, so the buttons are added again.
const markdownEl = ref<HTMLElement | null>(null);

function addCodeButtons(): void {
    if (props.message.streaming || !markdownEl.value) {
        return;
    }

    for (const pre of markdownEl.value.querySelectorAll('pre')) {
        if (pre.parentElement?.classList.contains('code-block')) {
            continue;
        }

        const wrapper = document.createElement('div');
        wrapper.className = 'code-block';
        pre.replaceWith(wrapper);
        wrapper.appendChild(pre);

        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'code-copy';
        button.textContent = 'Copy';
        button.dataset.copyCode = '';
        wrapper.appendChild(button);
    }
}

async function onMarkdownClick(event: MouseEvent): Promise<void> {
    const button = (event.target as HTMLElement).closest<HTMLButtonElement>(
        '[data-copy-code]',
    );
    const code = button?.parentElement?.querySelector('pre')?.textContent;

    if (button && code != null && (await copyText(code))) {
        button.textContent = 'Copied';
        window.setTimeout(() => (button.textContent = 'Copy'), 1500);
    }
}

onMounted(addCodeButtons);
watch(
    () => [html.value, props.message.streaming],
    () => void nextTick(addCodeButtons),
    { flush: 'post' },
);

const meta = computed(() => {
    if (props.label) {
        return props.label;
    }

    const { model, stats } = props.message;
    const parts: string[] = [];

    if (model) {
        parts.push(model);
    }

    if (stats?.tokens) {
        const n = (value: number) => value.toLocaleString();

        // "≈820 thinking + 396 answer" when the model thought first; the
        // split is an estimate, the total is Ollama's own count.
        parts.push(
            stats.thinking_tokens && stats.answer_tokens != null
                ? `≈${n(stats.thinking_tokens)} thinking + ${n(stats.answer_tokens)} answer`
                : `${n(stats.tokens)} tokens`,
        );

        if (stats.seconds) {
            parts.push(`${(stats.tokens / stats.seconds).toFixed(1)} tok/s`);
        }
    }

    if (stats?.stopped) {
        parts.push('stopped');
    }

    if (stats?.error) {
        parts.push(`error: ${stats.error}`);
    }

    return parts.join(' • ');
});
</script>

<template>
    <div :class="cn('flex', isUser ? 'justify-end' : 'justify-start')">
        <div
            :class="
                cn(
                    'group flex max-w-[85%] min-w-0 flex-col gap-1',
                    isUser ? 'items-end' : 'items-start',
                )
            "
        >
            <div
                :class="
                    cn(
                        'max-w-full rounded-2xl px-4 py-3 text-sm leading-relaxed',
                        isUser
                            ? 'bg-primary text-primary-foreground'
                            : 'border border-sidebar-border/70 bg-card dark:border-sidebar-border',
                    )
                "
            >
                <details
                    v-if="message.thinking"
                    :open="thinkingOpen"
                    class="mb-2 text-xs text-muted-foreground"
                >
                    <summary class="cursor-pointer select-none">
                        {{ message.content ? 'Thought process' : 'Thinking…' }}
                    </summary>
                    <!-- Capped so long thinking scrolls inside the box instead of pushing the page. -->
                    <p
                        class="mt-1 max-h-64 overflow-y-auto whitespace-pre-wrap"
                        v-text="message.thinking"
                    />
                </details>

                <p v-if="isUser" class="whitespace-pre-wrap">
                    {{ message.content }}
                </p>

                <div
                    v-else-if="message.content"
                    ref="markdownEl"
                    class="markdown"
                    @click="onMarkdownClick"
                    v-html="html"
                />

                <p
                    v-else-if="message.streaming && !message.thinking"
                    class="animate-pulse text-muted-foreground"
                >
                    Waiting for the model…
                </p>

                <p
                    v-if="meta"
                    :class="
                        cn(
                            'mt-2 text-xs',
                            isUser
                                ? 'text-primary-foreground/70'
                                : 'text-muted-foreground',
                        )
                    "
                >
                    {{ meta }}
                </p>
            </div>

            <!-- Always visible on touch screens; on hover (or keyboard focus)
             where there's a mouse. -->
            <div
                v-if="!message.streaming && message.content"
                class="flex gap-1 px-1 text-muted-foreground transition-opacity group-hover:opacity-100 focus-within:opacity-100 [@media(hover:hover)]:opacity-0"
            >
                <button
                    type="button"
                    class="flex items-center gap-1 rounded-md px-1.5 py-1 text-xs hover:bg-muted hover:text-foreground"
                    title="Copy this message"
                    @click="copyMessage"
                >
                    <Check v-if="copied" class="size-3.5" />
                    <Copy v-else class="size-3.5" />
                    {{ copied ? 'Copied' : 'Copy' }}
                </button>
                <button
                    v-if="actions && last && !isUser"
                    type="button"
                    class="flex items-center gap-1 rounded-md px-1.5 py-1 text-xs hover:bg-muted hover:text-foreground"
                    title="Regenerate: ask again for a new reply, with the model and role picked now"
                    @click="$emit('regenerate', message)"
                >
                    <RotateCcw class="size-3.5" />
                    Regenerate
                </button>
                <button
                    v-if="actions && !(last && !isUser)"
                    type="button"
                    class="flex items-center gap-1 rounded-md px-1.5 py-1 text-xs hover:bg-muted hover:text-foreground"
                    :title="
                        isUser
                            ? 'Rewind: delete this message and everything after it, and put its text back in the box'
                            : 'Rewind: delete everything after this reply'
                    "
                    @click="$emit('rewind', message)"
                >
                    <Undo2 class="size-3.5" />
                    Rewind
                </button>
                <button
                    v-if="actions"
                    type="button"
                    class="flex items-center gap-1 rounded-md px-1.5 py-1 text-xs hover:bg-muted hover:text-foreground"
                    :title="
                        isUser
                            ? 'Fork: a new chat with everything before this message, and its text in the box'
                            : 'Fork: a new chat with everything up to this reply'
                    "
                    @click="$emit('fork', message)"
                >
                    <GitBranch class="size-3.5" />
                    Fork
                </button>
            </div>
        </div>
    </div>
</template>

<style scoped>
/* Basic Markdown styling for model replies. */
.markdown :deep(p) {
    margin: 0.4em 0;
}
.markdown :deep(p:first-child) {
    margin-top: 0;
}
.markdown :deep(p:last-child) {
    margin-bottom: 0;
}
.markdown :deep(ul) {
    list-style: disc;
    padding-left: 1.4em;
    margin: 0.4em 0;
}
.markdown :deep(ol) {
    list-style: decimal;
    padding-left: 1.4em;
    margin: 0.4em 0;
}
.markdown :deep(h1),
.markdown :deep(h2),
.markdown :deep(h3) {
    font-weight: 600;
    margin: 0.8em 0 0.3em;
}
.markdown :deep(code) {
    font-family: ui-monospace, monospace;
    font-size: 0.9em;
    padding: 0.1em 0.3em;
    border-radius: 0.3em;
    background: var(--muted);
}
.markdown :deep(pre) {
    overflow-x: auto;
    padding: 0.8em;
    border-radius: 0.5em;
    background: var(--muted);
    margin: 0.6em 0;
}
.markdown :deep(.code-block) {
    position: relative;
}
.markdown :deep(.code-copy) {
    position: absolute;
    top: 0.4em;
    right: 0.4em;
    padding: 0.15em 0.5em;
    border-radius: 0.3em;
    border: 1px solid var(--border);
    background: var(--card);
    color: var(--muted-foreground);
    font-size: 0.75rem;
}
.markdown :deep(.code-copy:hover) {
    color: var(--foreground);
}
.markdown :deep(pre code) {
    padding: 0;
    background: none;
}
.markdown :deep(table) {
    border-collapse: collapse;
    margin: 0.6em 0;
    display: block;
    overflow-x: auto;
}
.markdown :deep(th),
.markdown :deep(td) {
    border: 1px solid var(--border);
    padding: 0.3em 0.6em;
}
.markdown :deep(a) {
    text-decoration: underline;
}
.markdown :deep(blockquote) {
    border-left: 3px solid var(--border);
    padding-left: 0.8em;
    color: var(--muted-foreground);
}
</style>
