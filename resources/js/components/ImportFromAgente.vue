<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Upload } from '@lucide/vue';
import { ref } from 'vue';
import AgenteImportController from '@/actions/App/Http/Controllers/AgenteImportController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';

/*
    Imports roles (presets.json) and user presets (users.json) from
    Agente 2.0. The server recognises each file by its contents, so both
    can be picked at once. The result shows up as a toast.
*/
const form = useForm<{ files: File[] }>({ files: [] });
const input = ref<HTMLInputElement | null>(null);

function pick(event: Event): void {
    form.files = Array.from((event.target as HTMLInputElement).files ?? []);
    form.clearErrors();
}

function submit(): void {
    form.post(AgenteImportController.store.url(), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            form.reset();

            if (input.value) {
                input.value.value = '';
            }
        },
    });
}
</script>

<template>
    <form
        class="flex flex-col gap-2 rounded-lg border border-dashed border-sidebar-border/70 p-3 text-sm dark:border-sidebar-border"
        @submit.prevent="submit"
    >
        <p class="font-medium">Import from Agente 2.0</p>
        <p class="text-xs text-muted-foreground">
            Pick <code>presets.json</code> (roles) and/or
            <code>users.json</code> (users) from the Agente-2.0 folder. Names
            you already have are skipped.
        </p>
        <input
            ref="input"
            type="file"
            accept=".json,application/json"
            multiple
            class="text-xs file:mr-2 file:rounded-md file:border file:border-input file:bg-transparent file:px-2 file:py-1 file:text-xs"
            @change="pick"
        />
        <InputError :message="form.errors.files ?? form.errors['files.0']" />
        <Button
            type="submit"
            size="sm"
            variant="outline"
            :disabled="!form.files.length || form.processing"
        >
            <Upload class="size-4" />
            Import
        </Button>
    </form>
</template>
