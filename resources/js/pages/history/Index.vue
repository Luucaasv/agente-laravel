<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import ChatController from '@/actions/App/Http/Controllers/ChatController';
import ChatHistory from '@/components/chat/ChatHistory.vue';
import Heading from '@/components/Heading.vue';
import type { ChatSummary } from '@/types/chat';

defineProps<{
    chats: ChatSummary[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'History', href: ChatController.history.url() }],
    },
});
</script>

<template>
    <Head title="History" />

    <div class="mx-auto flex w-full max-w-2xl flex-col gap-4 p-4">
        <Heading
            variant="small"
            title="Chat history"
            description="Pick a chat to continue it. The most recent is at the top."
        />

        <ChatHistory :chats="chats" />
    </div>
</template>
