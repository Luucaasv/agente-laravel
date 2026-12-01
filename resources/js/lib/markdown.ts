import DOMPurify from 'dompurify';
import { marked } from 'marked';

marked.setOptions({ gfm: true, breaks: true });

/**
 * Model output as safe HTML: Markdown is rendered, then anything that
 * could run code (scripts, event handlers, ...) is removed.
 */
export function renderMarkdown(text: string): string {
    return DOMPurify.sanitize(marked.parse(text, { async: false }));
}
