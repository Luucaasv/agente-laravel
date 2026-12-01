<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import UserPresetController from '@/actions/App/Http/Controllers/UserPresetController';
import Heading from '@/components/Heading.vue';
import ImportFromAgente from '@/components/ImportFromAgente.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import type { UserPreset } from '@/types/chat';

const props = defineProps<{
    userPresets: UserPreset[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Users', href: UserPresetController.index.url() },
        ],
    },
});

const LIMITS = { name: 60, about: 4000 } as const;

// Which user preset is open (null = a new one). The server sends
// ?edit=<id> back after saving so it stays open.
const editingId = ref<number | null>(
    Number(new URLSearchParams(window.location.search).get('edit')) || null,
);

const editing = computed(
    () => props.userPresets.find((u) => u.id === editingId.value) ?? null,
);

const form = useForm({ name: '', about: '' });

function load(userPreset: UserPreset | null): void {
    editingId.value = userPreset?.id ?? null;
    form.defaults({
        name: userPreset?.name ?? '',
        about: userPreset?.about ?? '',
    });
    form.reset();
    form.clearErrors();
}

load(editing.value);

watch(
    () => props.userPresets,
    () => load(editing.value),
);

function save(): void {
    if (editing.value) {
        form.submit(UserPresetController.update(editing.value.id), {
            preserveScroll: true,
        });
    } else {
        form.submit(UserPresetController.store(), { preserveScroll: true });
    }
}

function remove(): void {
    if (
        editing.value &&
        window.confirm(`Delete the user "${editing.value.name}"?`)
    ) {
        router.delete(UserPresetController.destroy.url(editing.value.id), {
            preserveScroll: true,
            onSuccess: () => load(null),
        });
    }
}

const textareaClass =
    'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30';
</script>

<template>
    <Head title="Users" />

    <div class="flex flex-1 flex-col gap-6 p-4 md:flex-row">
        <aside class="flex w-full shrink-0 flex-col gap-2 md:w-56">
            <Button variant="outline" class="justify-start" @click="load(null)">
                <Plus class="size-4" />
                New user
            </Button>

            <button
                v-for="userPreset in userPresets"
                :key="userPreset.id"
                type="button"
                :class="
                    cn(
                        'truncate rounded-lg px-3 py-2 text-left text-sm hover:bg-muted',
                        userPreset.id === editingId && 'bg-muted font-medium',
                    )
                "
                @click="load(userPreset)"
            >
                {{ userPreset.name }}
            </button>

            <p
                v-if="!userPresets.length"
                class="px-2 text-sm text-muted-foreground"
            >
                No users yet.
            </p>

            <ImportFromAgente class="mt-4" />
        </aside>

        <form
            class="flex max-w-2xl flex-1 flex-col gap-5"
            @submit.prevent="save"
        >
            <Heading
                variant="small"
                :title="editing ? `Edit “${editing.name}”` : 'New user'"
                description="Who the model is talking to. Pick one from the User menu in the chat; without one, your account's name and About me are used."
            />

            <div class="grid gap-2">
                <Label for="name">Name</Label>
                <Input
                    id="name"
                    v-model="form.name"
                    :maxlength="LIMITS.name"
                    placeholder="e.g. Lucas"
                    required
                />
                <div class="flex justify-between text-xs text-muted-foreground">
                    <InputError :message="form.errors.name" />
                    <span class="ml-auto"
                        >{{ form.name.length }} / {{ LIMITS.name }}</span
                    >
                </div>
            </div>

            <div class="grid gap-2">
                <Label for="about">About (optional)</Label>
                <textarea
                    id="about"
                    v-model="form.about"
                    rows="7"
                    :maxlength="LIMITS.about"
                    placeholder="Where they live, what they like, and how they want answers (language, length, tone)."
                    :class="textareaClass"
                />
                <div class="flex justify-between text-xs text-muted-foreground">
                    <InputError :message="form.errors.about" />
                    <span class="ml-auto"
                        >{{ form.about.length.toLocaleString() }} /
                        {{ LIMITS.about.toLocaleString() }}</span
                    >
                </div>
            </div>

            <div class="flex items-center gap-3">
                <Button type="submit" :disabled="form.processing">Save</Button>
                <Button
                    v-if="editing"
                    type="button"
                    variant="destructive"
                    :disabled="form.processing"
                    @click="remove"
                >
                    Delete
                </Button>
            </div>
        </form>
    </div>
</template>
