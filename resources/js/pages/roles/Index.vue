<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import PresetController from '@/actions/App/Http/Controllers/PresetController';
import Heading from '@/components/Heading.vue';
import ImportFromAgente from '@/components/ImportFromAgente.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import type { Preset } from '@/types/chat';

const props = defineProps<{
    presets: Preset[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Roles', href: PresetController.index.url() }],
    },
});

const LIMITS = {
    name: 60,
    instructions: 8000,
    context: 20000,
    greeting: 4000,
} as const;

// Which role is open in the editor (null = a new one). The server sends
// ?edit=<id> back after saving so the saved role stays open.
const editingId = ref<number | null>(
    Number(new URLSearchParams(window.location.search).get('edit')) || null,
);

const editing = computed(
    () => props.presets.find((p) => p.id === editingId.value) ?? null,
);

const form = useForm({ name: '', instructions: '', context: '', greeting: '' });

function load(preset: Preset | null): void {
    editingId.value = preset?.id ?? null;
    form.defaults({
        name: preset?.name ?? '',
        instructions: preset?.instructions ?? '',
        context: preset?.context ?? '',
        greeting: preset?.greeting ?? '',
    });
    form.reset();
    form.clearErrors();
}

load(editing.value);

// After saving, the list comes back from the server.
watch(
    () => props.presets,
    () => load(editing.value),
);

function save(): void {
    if (editing.value) {
        form.submit(PresetController.update(editing.value.id), {
            preserveScroll: true,
        });
    } else {
        form.submit(PresetController.store(), { preserveScroll: true });
    }
}

function remove(): void {
    if (
        editing.value &&
        window.confirm(`Delete the role "${editing.value.name}"?`)
    ) {
        router.delete(PresetController.destroy.url(editing.value.id), {
            preserveScroll: true,
            onSuccess: () => load(null),
        });
    }
}

const fields = [
    {
        key: 'instructions',
        label: 'Instructions',
        rows: 6,
        placeholder: 'Who the model should be and how it should answer.',
    },
    {
        key: 'context',
        label: 'Context (optional)',
        rows: 4,
        placeholder: 'Background notes, rules or facts to keep in mind.',
    },
    {
        key: 'greeting',
        label: 'Greeting (optional)',
        rows: 3,
        placeholder:
            "The model's first message when a new chat starts with this role.",
    },
] as const;

const textareaClass =
    'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30';
</script>

<template>
    <Head title="Roles" />

    <div class="flex flex-1 flex-col gap-6 p-4 md:flex-row">
        <aside class="flex w-full shrink-0 flex-col gap-2 md:w-56">
            <Button variant="outline" class="justify-start" @click="load(null)">
                <Plus class="size-4" />
                New role
            </Button>

            <button
                v-for="preset in presets"
                :key="preset.id"
                type="button"
                :class="
                    cn(
                        'truncate rounded-lg px-3 py-2 text-left text-sm hover:bg-muted',
                        preset.id === editingId && 'bg-muted font-medium',
                    )
                "
                @click="load(preset)"
            >
                {{ preset.name }}
            </button>

            <p
                v-if="!presets.length"
                class="px-2 text-sm text-muted-foreground"
            >
                No roles yet.
            </p>

            <ImportFromAgente class="mt-4" />
        </aside>

        <form
            class="flex max-w-2xl flex-1 flex-col gap-5"
            @submit.prevent="save"
        >
            <Heading
                variant="small"
                :title="editing ? `Edit “${editing.name}”` : 'New role'"
                description="Sent to the model as its instructions in every chat that uses this role."
            />

            <div class="grid gap-2">
                <Label for="name">Name</Label>
                <Input
                    id="name"
                    v-model="form.name"
                    :maxlength="LIMITS.name"
                    placeholder="e.g. Cooking tutor"
                    required
                />
                <div class="flex justify-between text-xs text-muted-foreground">
                    <InputError :message="form.errors.name" />
                    <span class="ml-auto"
                        >{{ form.name.length }} / {{ LIMITS.name }}</span
                    >
                </div>
            </div>

            <div v-for="field in fields" :key="field.key" class="grid gap-2">
                <Label :for="field.key">{{ field.label }}</Label>
                <textarea
                    :id="field.key"
                    v-model="form[field.key]"
                    :rows="field.rows"
                    :maxlength="LIMITS[field.key]"
                    :placeholder="field.placeholder"
                    :class="textareaClass"
                />
                <div class="flex justify-between text-xs text-muted-foreground">
                    <InputError :message="form.errors[field.key]" />
                    <span class="ml-auto"
                        >{{ form[field.key].length.toLocaleString() }} /
                        {{ LIMITS[field.key].toLocaleString() }}</span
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
