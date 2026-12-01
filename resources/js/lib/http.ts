/**
 * fetch() with Laravel's CSRF protection: sends the XSRF-TOKEN cookie
 * back as the X-XSRF-TOKEN header, like axios does automatically.
 */
export function csrfFetch(
    url: string,
    init: RequestInit = {},
): Promise<Response> {
    const token = document.cookie
        .split('; ')
        .find((cookie) => cookie.startsWith('XSRF-TOKEN='))
        ?.slice('XSRF-TOKEN='.length);

    const headers = new Headers(init.headers);

    if (token) {
        headers.set('X-XSRF-TOKEN', decodeURIComponent(token));
    }

    headers.set('X-Requested-With', 'XMLHttpRequest');

    return fetch(url, { credentials: 'same-origin', ...init, headers });
}

/**
 * Reads a newline-delimited JSON response, calling onLine for each object.
 */
export async function readNdjson<T>(
    response: Response,
    onLine: (line: T) => void,
): Promise<void> {
    const reader = response.body!.getReader();
    const decoder = new TextDecoder();
    let buffer = '';

    for (;;) {
        const { value, done } = await reader.read();

        if (done) {
            break;
        }

        buffer += decoder.decode(value, { stream: true });

        let newline: number;

        while ((newline = buffer.indexOf('\n')) !== -1) {
            const line = buffer.slice(0, newline).trim();
            buffer = buffer.slice(newline + 1);

            if (line) {
                onLine(JSON.parse(line) as T);
            }
        }
    }

    if (buffer.trim()) {
        onLine(JSON.parse(buffer) as T);
    }
}
