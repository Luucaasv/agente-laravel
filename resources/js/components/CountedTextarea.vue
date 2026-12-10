<script setup lang="ts">
import { nextTick, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';
import { charactersCutByPaste } from '@/lib/pasteLimit';
import type { TemplateName } from '@/lib/templates';
import { template as templateText } from '@/lib/templates';
import { cn } from '@/lib/utils';

/**
 * A labelled textarea with a character counter, a warning when a paste
 * didn't fit, and optionally a "Use template" button.
 */
const props = defineProps<{
    id: string;
    label: string;
    maxlength: number;
    rows?: number;
    placeholder?: string;
    error?: string;
    /** Form field name, for plain <Form> submissions. */
    name?: string;
    template?: TemplateName;
}>();

const model = defineModel<string>({ default: '' });

const box = ref<HTMLTextAreaElement | null>(null);
const cutOff = ref(0);

function onPaste(event: ClipboardEvent): void {
    cutOff.value = charactersCutByPaste(event);
}

// The warning stays until the next key press (Ctrl+V's own key press
// comes before the paste, so it doesn't clear it).
function onKeydown(): void {
    cutOff.value = 0;
}

async function useTemplate(): Promise<void> {
    if (!props.template) {
        return;
    }

    if (
        model.value.trim() &&
        !window.confirm("Replace what's in this box with the template?")
    ) {
        return;
    }

    model.value = templateText(props.template);
    cutOff.value = 0;

    // Cursor at the end of the first line, ready to type.
    await nextTick();
    const end = model.value.indexOf('\n');
    box.value?.focus();
    box.value?.setSelectionRange(end, end);
}

const n = (value: number) => value.toLocaleString();
</script>

<template>
    <div class="grid gap-2">
        <div class="flex items-center justify-between gap-2">
            <Label :for="id">{{ label }}</Label>
            <button
                v-if="template"
                type="button"
                class="text-xs text-muted-foreground underline-offset-2 hover:text-foreground hover:underline"
                @click="useTemplate"
            >
                Use template
            </button>
        </div>
        <textarea
            :id="id"
            ref="box"
            v-model="model"
            :name="name"
            :rows="rows ?? 4"
            :maxlength="maxlength"
            :placeholder="placeholder"
            class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
            @paste="onPaste"
            @keydown="onKeydown"
        />
        <div class="flex justify-between gap-2 text-xs text-muted-foreground">
            <InputError :message="error" />
            <span
                :class="
                    cn(
                        'ml-auto shrink-0 text-right tabular-nums',
                        cutOff > 0
                            ? 'text-destructive'
                            : model.length >= maxlength * 0.9 &&
                                  'text-amber-600 dark:text-amber-500',
                    )
                "
                aria-live="polite"
            >
                {{ n(model.length) }} / {{ n(maxlength) }}
                <template v-if="cutOff > 0">
                    · pasted text was cut off ({{ n(cutOff) }} characters didn't
                    fit)
                </template>
            </span>
        </div>
    </div>
</template>
