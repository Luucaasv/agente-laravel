<script setup lang="ts">
import { GitBranch, Undo2 } from '@lucide/vue';
import { computed } from 'vue';
import { renderMarkdown } from '@/lib/markdown';
import { cn } from '@/lib/utils';
import type { ChatMessage } from '@/types/chat';

const props = defineProps<{
    message: ChatMessage;
    /** Small label under the bubble, e.g. the role name for a greeting. */
    label?: string;
    /** Show Rewind and Fork (saved messages, while nothing is being written). */
    actions?: boolean;
}>();

defineEmits<{
    rewind: [message: ChatMessage];
    fork: [message: ChatMessage];
}>();

const isUser = computed(() => props.message.role === 'user');
const html = computed(() => renderMarkdown(props.message.content));

// Thinking stays open while the model is still only thinking.
const thinkingOpen = computed(
    () => !!props.message.streaming && !props.message.content,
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
                    class="markdown"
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
                v-if="actions"
                class="flex gap-1 px-1 text-muted-foreground transition-opacity group-hover:opacity-100 focus-within:opacity-100 [@media(hover:hover)]:opacity-0"
            >
                <button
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
