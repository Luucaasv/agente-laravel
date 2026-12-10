# Agente (Laravel)

A chat app for local [Ollama](https://ollama.com) models: a Laravel + Vue
version of Agente 2.0 (the FastAPI app in `../Agente-2.0`). Each account has
its own chats, roles and "About me". Built on Laravel's official Vue starter
kit (Inertia v3, Vue 3 + TypeScript, Tailwind, Fortify auth, Wayfinder).

## Environment

- Windows 11 PC that also runs Ollama (Tailscale name `home-pc`), with an
  AMD RX 9070 XT (16 GB VRAM). Default model: `gemma4-gpu:latest` (Gemma 4
  26B-A4B QAT; reads images; thinks before answering).
- PHP 8.5, Composer and Node come from **Laravel Herd**. Herd serves the app at
  **http://agente-laravel.test** (nginx + php-cgi), so there's no
  `artisan serve` to run. `.test` only resolves on this PC.
- SQLite database at `database/database.sqlite`.
- **Phone / other devices**: **http://home-pc:8080**, or
  `http://100.75.185.31:8080` / `http://home-pc.tailfa3b98.ts.net:8080`
  (tailnet only). Two settings on this PC, not in the repo, make that work:
    - Tailscale Serve as plain TCP forwarding:
      `tailscale serve --bg --tcp=8080 tcp://127.0.0.1:80`. Check it with
      `tailscale serve status`; turn it off with `tailscale serve --tcp=8080 off`.
      Don't use `--http=8080`: that mode only answers requests addressed to
      the node's names, so the IP gets Tailscale's own "404 page not found".
    - Herd's `~\.config\herd\config\valet\config.json` has
      `"default": "C:\\Users\\USER\\Documents\\GitHub\\agente-laravel"`.
      Requests keep their original `Host` (`home-pc:8080`, the IP, ...), and
      without a default site Herd answers unknown hosts with 404. A backup of
      the earlier file is next to it (`config.json.bak-before-default-site`).
    - If a browser on another device can't find `home-pc`
      (`DNS_PROBE_FINISHED_NXDOMAIN`), Chrome's "Use secure DNS" is probably
      bypassing Tailscale's MagicDNS. Use the IP, or set secure DNS to "With
      your current service provider".
    - Plain HTTP (Tailscale encrypts it), so passkeys don't work there; use the
      password.
- **Herd's dev tools start `php artisan dev` by themselves** (Vite + queue).
  `AppServiceProvider` removes `artisan serve` from it (port 8000 is Agente
  2.0's), and serves built assets to any host other than `APP_URL`'s. Vite's
  `[::1]:5173` URLs only work on this PC, so the phone always gets
  `public/build`. **Run `npm run build` after front-end changes**, or the phone
  shows the old version.
- PowerShell sessions may need the user PATH reloaded to find Herd's tools:
  `$env:Path = [Environment]::GetEnvironmentVariable('Path','Machine') + ';' + [Environment]::GetEnvironmentVariable('Path','User')`

## Commands

| Task                                                     | Command                                                                                       |
| -------------------------------------------------------- | --------------------------------------------------------------------------------------------- |
| Everything CI runs (format, lint, types, PHPStan, tests) | `composer ci:check`                                                                           |
| Tests only                                               | `php artisan test --compact`                                                                  |
| Fix PHP style                                            | `vendor/bin/pint`                                                                             |
| Fix front-end format/lint                                | `npx vp check --fix`                                                                          |
| Front-end type check                                     | `npx vue-tsc --noEmit`                                                                        |
| Build assets (what Herd serves)                          | `npm run build`                                                                               |
| Live-reload front end                                    | `npm run dev` (writes `public/hot`; while it runs, pages load scripts from Vite on port 5173) |
| Regenerate typed route helpers after changing routes     | `php artisan wayfinder:generate --with-form`                                                  |
| Migrate                                                  | `php artisan migrate`                                                                         |

Run `composer ci:check` before calling work done. PHPStan must stay at 0
errors: fix the cause (e.g. relation generics `@return HasMany<Chat, $this>`,
`config()->string()`, `$request->integer()`), don't suppress.

## Layout

- `app/Http/Controllers/ChatController.php`: chat page (`/chat` opens the
  latest chat, `/chat/new` an empty one), History page (`/history`), model
  list, `POST /chat/stream` (NDJSON streaming), `POST /chat/{chat}/stop`,
  `GET /chat/{chat}/progress`, rewind and fork
  (`POST /chat/{chat}/messages/{message}/rewind|fork`), rename and delete.
  Rewinding to a reply keeps it; rewinding to a user message removes it too
  and flashes its text as `prompt` for the box. Fork copies the messages
  into a new chat the same way. Regenerate (client-only) is a rewind to the
  last question followed by sending it again. `/history?q=` searches titles
  and message text (LIKE with `ESCAPE`) and returns a `match` snippet.
- `app/Http/Controllers/PresetController.php`: Roles page (CRUD).
- `app/Http/Controllers/UserPresetController.php`: Users page. User presets
  (name + about) are picked from the chat's "User" menu (remembered per
  device in localStorage); "Me" uses the account's name and About me.
- `app/Http/Controllers/AgenteImportController.php`: imports Agente 2.0's
  `presets.json` (roles) and `users.json` (users). Files are recognised by
  their contents; existing names (case-insensitive) and over-limit entries are
  skipped. UI: `resources/js/components/ImportFromAgente.vue` on the Roles and
  Users pages.
- `app/Services/Ollama.php`: HTTP client for Ollama (`/api/tags`,
  `/api/show` with cached capabilities, streaming `/api/chat`).
- `app/Support/SystemPrompt.php`: builds the system message (role, then
  "## The user" with name + About me) and drops blank `Label:` template lines.
- Models: `Chat` (ULID ids), `Message`, `Preset` (= a "role" in the UI),
  `User` (+ `about`). Migration: `database/migrations/2026_12_01_000001_create_agente_tables.php`.
- Front end: `resources/js/pages/chat/Index.vue`,
  `resources/js/pages/history/Index.vue`, `resources/js/pages/roles/Index.vue`,
  `resources/js/pages/users/Index.vue`, `resources/js/components/chat/*`,
  `resources/js/lib/http.ts` (`csrfFetch`, `readNdjson`),
  `resources/js/lib/markdown.ts` (marked + DOMPurify), `resources/js/types/chat.ts`,
  `resources/js/components/CountedTextarea.vue` (counter, paste-cut-off
  warning, "Use template"; templates in `resources/js/lib/templates.ts`),
  `resources/js/lib/clipboard.ts` (falls back to `execCommand('copy')`:
  the phone's plain-HTTP page has no Clipboard API).
- Tests: `tests/Feature/ChatTest.php`, `tests/Feature/RolesTest.php`,
  `tests/Unit/SystemPromptTest.php`. Ollama is faked with `Http::fake()`.

## Things that matter

- **Streaming under Herd**: `relay()` in `ChatController` calls
  `set_time_limit(0)`, because Herd's `max_execution_time` is 30 s and on Windows
  that's wall-clock time. It flushes each line with
  `if (ob_get_level() > 0) ob_flush(); flush();`, because Herd's php.ini has
  `output_buffering = 4096`. It also sends `X-Accel-Buffering: no` for nginx.
  Don't replace this with `ob_end_flush()` loops, which break
  `TestResponse::streamedContent()`.
- **Dropped connections don't stop a reply**: phones disconnect when you
  switch apps, so `relay()` runs with `ignore_user_abort(true)` and keeps
  generating. About twice a second it saves the text so far in the cache
  (`chat:{id}:progress`, 10 min), and a page that lost its stream catches
  up by polling `/chat/{id}/progress`.
- **Stop button**: `POST /chat/{id}/stop` sets a cache flag
  (`chat:{id}:stop`) that `relay()` checks at each save; it then saves the
  partial reply with `stats.stopped = true`. Deleting a chat sets the same
  flag, and a reply whose chat is gone is dropped with an error line.
- **Failed replies**: if nothing came back, the user's message is deleted
  (or the whole chat, if it was new), and an existing chat gets its title,
  model, role and `updated_at` back. The client puts the text back in the
  box.
- **Greeting**: shown client-side on an empty chat. The server saves it as
  the first assistant message when the first message is sent.
- **Don't send `num_ctx`** or other load-time options to Ollama. The model's
  own settings define them, and a different value makes Ollama reload the
  model on every request.
- **System prompt wording** for the user section was tested in Agente 2.0
  (23/23 correct). Shorter wordings made the model say "you didn't tell me your
  name". Keep it unless you re-test.
- **Ownership**: always look up chats and roles through the user's relations
  (`$user->chats()->findOrFail()`), so other accounts get a 404.
- **Email verification is disabled** (no `MustVerifyEmail`, Fortify feature
  removed): there's no mail server at home.
- `/` and `/dashboard` redirect to `/chat`. The `dashboard` route name stays
  because Fortify redirects there after login.

## Not done yet (second pass)

Images/vision switching (as in Agente 2.0).
