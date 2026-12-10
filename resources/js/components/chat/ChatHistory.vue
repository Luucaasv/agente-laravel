<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { Pencil, Plus, Trash2 } from '@lucide/vue';
import ChatController from '@/actions/App/Http/Controllers/ChatController';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import type { ChatSummary } from '@/types/chat';

const props = defineProps<{
    chats: ChatSummary[];
    currentId?: string | null;
    /** The History search, if any: matches are highlighted. */
    search?: string;
}>();

/** The text split around (case-insensitive) matches of the search. */
function parts(text: string): { text: string; hit: boolean }[] {
    const search = props.search?.trim();

    if (!search) {
        return [{ text, hit: false }];
    }

    const escaped = search.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

    return text
        .split(new RegExp(`(${escaped})`, 'gi'))
        .filter((piece) => piece !== '')
        .map((piece) => ({
            text: piece,
            hit: piece.toLowerCase() === search.toLowerCase(),
        }));
}

function rename(chat: ChatSummary): void {
    const title = window.prompt('Rename chat', chat.title)?.trim();

    if (title && title !== chat.title) {
        router.patch(
            ChatController.update.url(chat.id),
            { title },
            { preserveScroll: true, preserveState: true },
        );
    }
}

function remove(chat: ChatSummary): void {
    if (window.confirm(`Delete "${chat.title}"? This can't be undone.`)) {
        router.delete(ChatController.destroy.url(chat.id), {
            preserveScroll: true,
        });
    }
}

function when(iso: string | null): string {
    return iso
        ? new Date(iso).toLocaleString([], {
              dateStyle: 'medium',
              timeStyle: 'short',
          })
        : '';
}
</script>

<template>
    <div class="flex flex-col gap-2">
        <Button as-child variant="outline" class="justify-start">
            <Link :href="ChatController.create.url()">
                <Plus class="size-4" />
                New chat
            </Link>
        </Button>

        <p v-if="!chats.length" class="px-2 py-4 text-sm text-muted-foreground">
            {{
                search?.trim()
                    ? `No chats contain “${search.trim()}”.`
                    : 'No saved chats yet.'
            }}
        </p>

        <ul class="flex flex-col gap-1">
            <li
                v-for="chat in chats"
                :key="chat.id"
                :class="
                    cn(
                        'group flex items-center gap-1 rounded-lg pr-1 hover:bg-muted',
                        chat.id === currentId && 'bg-muted',
                    )
                "
            >
                <!-- Opens the chat on the Chat page. -->
                <Link
                    :href="ChatController.show.url(chat.id)"
                    class="min-w-0 flex-1 px-2 py-1.5"
                >
                    <span class="block truncate text-sm"
                        ><template
                            v-for="(piece, i) in parts(chat.title)"
                            :key="i"
                            ><mark
                                v-if="piece.hit"
                                class="rounded-sm bg-amber-200 text-inherit dark:bg-amber-500/40"
                                >{{ piece.text }}</mark
                            ><template v-else>{{
                                piece.text
                            }}</template></template
                        ></span
                    >
                    <span
                        v-if="chat.match"
                        class="mt-0.5 line-clamp-2 block text-xs text-muted-foreground"
                        ><template
                            v-for="(piece, i) in parts(chat.match)"
                            :key="i"
                            ><mark
                                v-if="piece.hit"
                                class="rounded-sm bg-amber-200 text-foreground dark:bg-amber-500/40"
                                >{{ piece.text }}</mark
                            ><template v-else>{{
                                piece.text
                            }}</template></template
                        ></span
                    >
                    <span class="block text-xs text-muted-foreground">{{
                        when(chat.updated_at)
                    }}</span>
                </Link>
                <button
                    type="button"
                    class="rounded p-1 text-muted-foreground opacity-60 group-hover:opacity-100 hover:text-foreground"
                    title="Rename"
                    @click="rename(chat)"
                >
                    <Pencil class="size-3.5" />
                </button>
                <button
                    type="button"
                    class="rounded p-1 text-muted-foreground opacity-60 group-hover:opacity-100 hover:text-destructive"
                    title="Delete"
                    @click="remove(chat)"
                >
                    <Trash2 class="size-3.5" />
                </button>
            </li>
        </ul>
    </div>
</template>
