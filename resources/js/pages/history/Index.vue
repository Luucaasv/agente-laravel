<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Search, X } from '@lucide/vue';
import { onUnmounted, ref, watch } from 'vue';
import ChatController from '@/actions/App/Http/Controllers/ChatController';
import ChatHistory from '@/components/chat/ChatHistory.vue';
import Heading from '@/components/Heading.vue';
import type { ChatSummary } from '@/types/chat';

const props = defineProps<{
    chats: ChatSummary[];
    search: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'History', href: ChatController.history.url() }],
    },
});

const query = ref(props.search);
let timer: number | undefined;

// Search as you type, a moment after the last key. The address keeps ?q=
// so going back to the page shows the same results.
watch(query, (value) => {
    window.clearTimeout(timer);
    timer = window.setTimeout(() => {
        const q = value.trim();

        router.get(
            ChatController.history.url(q ? { query: { q } } : undefined),
            {},
            { preserveState: true, preserveScroll: true, replace: true },
        );
    }, 300);
});

onUnmounted(() => window.clearTimeout(timer));
</script>

<template>
    <Head title="History" />

    <div class="mx-auto flex w-full max-w-2xl flex-col gap-4 p-4">
        <Heading
            variant="small"
            title="Chat history"
            description="Pick a chat to continue it. The most recent is at the top."
        />

        <div
            class="flex items-center gap-2 rounded-md border border-input bg-transparent px-3 shadow-xs focus-within:border-ring focus-within:ring-[3px] focus-within:ring-ring/50 dark:bg-input/30"
        >
            <Search class="size-4 shrink-0 text-muted-foreground" />
            <input
                v-model="query"
                type="search"
                maxlength="200"
                placeholder="Search titles and messages"
                aria-label="Search chats"
                class="h-9 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground [&::-webkit-search-cancel-button]:hidden"
            />
            <button
                v-if="query"
                type="button"
                class="rounded p-0.5 text-muted-foreground hover:text-foreground"
                title="Clear the search"
                @click="query = ''"
            >
                <X class="size-4" />
            </button>
        </div>

        <ChatHistory :chats="chats" :search="search" />
    </div>
</template>
