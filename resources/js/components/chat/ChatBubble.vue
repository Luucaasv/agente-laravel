<script setup lang="ts">
import { computed } from 'vue';
import { renderMarkdown } from '@/lib/markdown';
import { cn } from '@/lib/utils';
import type { ChatMessage } from '@/types/chat';

const props = defineProps<{
    message: ChatMessage;
    /** Small label under the bubble, e.g. the role name for a greeting. */
    label?: string;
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
                    'max-w-[85%] rounded-2xl px-4 py-3 text-sm leading-relaxed',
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

            <div v-else-if="message.content" class="markdown" v-html="html" />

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
