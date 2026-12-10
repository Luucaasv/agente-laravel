/**
 * A box with a maxlength silently cuts pasted text at the limit. Called
 * from a paste event, this says how many characters won't fit, so the
 * page can warn about it (as Agente 2.0 does).
 */
export function charactersCutByPaste(event: ClipboardEvent): number {
    const field = event.target;

    if (
        !(field instanceof HTMLTextAreaElement) &&
        !(field instanceof HTMLInputElement)
    ) {
        return 0;
    }

    const limit = field.maxLength;

    if (limit < 0) {
        return 0; // no limit
    }

    // Browsers turn \r\n into \n before counting.
    const pasted = (event.clipboardData?.getData('text') ?? '').replace(
        /\r\n?/g,
        '\n',
    );
    const kept =
        field.value.length -
        ((field.selectionEnd ?? 0) - (field.selectionStart ?? 0));

    return Math.max(0, kept + pasted.length - limit);
}
