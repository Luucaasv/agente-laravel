/**
 * Fill-in-the-blanks templates (as in Agente 2.0). Lines left empty (just
 * "Label: ") are dropped by the server (App\Support\SystemPrompt), so only
 * the ones that matter need filling in.
 */
const LABELS = {
    role: [
        'Who you are',
        'Personality',
        'How to answer (length, tone, format)',
        'Always',
        'Never',
    ],
    about: [
        'Where I live',
        'Language I want answers in',
        'Work / studies',
        'Hobbies and interests',
        'How I like answers (length, tone)',
        'Things to avoid',
        'Other',
    ],
} as const;

export type TemplateName = keyof typeof LABELS;

/** "Label: " lines, with the space after the colon ready for typing. */
export function template(name: TemplateName): string {
    return LABELS[name].map((label) => `${label}: `).join('\n');
}
