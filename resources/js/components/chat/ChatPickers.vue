<script setup lang="ts">
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { OllamaModel, PresetOption, UserPresetOption } from '@/types/chat';

/*
    The model, role and user pickers. Shown as a row on wide screens and
    stacked with labels inside the phone's bottom panel.
*/
defineProps<{
    models: OllamaModel[];
    presets: PresetOption[];
    userPresets: UserPresetOption[];
    modelsError: string;
    disabled: boolean;
    /** Stack them with labels (phone panel) instead of a row. */
    stacked?: boolean;
    noRole: string;
    me: string;
}>();

const model = defineModel<string>('model', { required: true });
const presetId = defineModel<string>('presetId', { required: true });
const userPresetId = defineModel<string>('userPresetId', { required: true });
</script>

<template>
    <div :class="stacked ? 'grid gap-4' : 'contents'">
        <div :class="stacked ? 'grid gap-1.5' : 'contents'">
            <Label v-if="stacked">Model</Label>
            <Select v-model="model" :disabled="disabled || !models.length">
                <SelectTrigger
                    :class="stacked ? 'w-full' : 'w-56'"
                    aria-label="Model"
                >
                    <SelectValue
                        :placeholder="
                            modelsError
                                ? 'Ollama unavailable'
                                : 'Loading models…'
                        "
                    />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem
                        v-for="m in models"
                        :key="m.name"
                        :value="m.name"
                    >
                        {{ m.name }}
                    </SelectItem>
                </SelectContent>
            </Select>
        </div>

        <div :class="stacked ? 'grid gap-1.5' : 'contents'">
            <Label v-if="stacked">Role</Label>
            <Select v-model="presetId" :disabled="disabled">
                <SelectTrigger
                    :class="stacked ? 'w-full' : 'w-44'"
                    aria-label="Role"
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem :value="noRole">No role</SelectItem>
                    <SelectItem
                        v-for="p in presets"
                        :key="p.id"
                        :value="String(p.id)"
                    >
                        {{ p.name }}
                    </SelectItem>
                </SelectContent>
            </Select>
        </div>

        <div :class="stacked ? 'grid gap-1.5' : 'contents'">
            <Label v-if="stacked">User</Label>
            <Select v-model="userPresetId" :disabled="disabled">
                <SelectTrigger
                    :class="stacked ? 'w-full' : 'w-40'"
                    aria-label="User"
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem :value="me">Me</SelectItem>
                    <SelectItem
                        v-for="u in userPresets"
                        :key="u.id"
                        :value="String(u.id)"
                    >
                        {{ u.name }}
                    </SelectItem>
                </SelectContent>
            </Select>
        </div>
    </div>
</template>
