export type ChatSummary = {
    id: string;
    title: string;
    model: string;
    preset_id: number | null;
    updated_at: string | null;
};

export type MessageStats = {
    tokens?: number | null;
    seconds?: number | null;
    stopped?: boolean;
    error?: string;
};

export type ChatMessage = {
    id: number | string;
    role: 'user' | 'assistant';
    content: string;
    thinking?: string | null;
    model?: string | null;
    stats?: MessageStats | null;
    /** Still being written by the model. */
    streaming?: boolean;
};

export type PresetOption = {
    id: number;
    name: string;
    greeting: string | null;
};

export type Preset = PresetOption & {
    instructions: string | null;
    context: string | null;
};

/** Who the model is talking to (Agente 2.0's "users"). */
export type UserPresetOption = {
    id: number;
    name: string;
};

export type UserPreset = UserPresetOption & {
    about: string | null;
};

export type OllamaModel = {
    name: string;
    size: number | null;
    capabilities: string[];
};

/** One line of the /chat/stream response. */
export type StreamLine =
    | { type: 'chat'; chat: ChatSummary }
    | { type: 'delta'; content: string; thinking: string }
    | { type: 'done'; message: ChatMessage }
    | { type: 'error'; message: string };
