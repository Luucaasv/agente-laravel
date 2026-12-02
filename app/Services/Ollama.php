<?php

namespace App\Services;

use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Talks to the Ollama server set in config/services.php.
 */
class Ollama
{
    public function __construct(
        private readonly string $url,
        private readonly int $timeout,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            rtrim(config()->string('services.ollama.url'), '/'),
            config()->integer('services.ollama.timeout'),
        );
    }

    public function url(): string
    {
        return $this->url;
    }

    /**
     * Installed models with what they can do (e.g. "vision").
     *
     * @return list<array{name: string, size: int|null, capabilities: list<string>}>
     *
     * @throws ConnectionException|RuntimeException
     */
    public function models(): array
    {
        $response = Http::connectTimeout(5)->timeout(20)->get("{$this->url}/api/tags");

        if (! $response->successful()) {
            throw new RuntimeException($this->errorFrom($response->json(), $response->status()));
        }

        $models = [];

        foreach ((array) $response->json('models', []) as $model) {
            // Skip anything that isn't a proper model entry.
            if (! is_array($model) || ! is_string($model['name'] ?? null)) {
                continue;
            }

            $models[] = [
                'name' => $model['name'],
                'size' => is_int($model['size'] ?? null) ? $model['size'] : null,
                'capabilities' => $this->capabilities($model['name'], is_string($model['digest'] ?? null) ? $model['digest'] : ''),
            ];
        }

        return $models;
    }

    /**
     * /api/tags doesn't list capabilities; /api/show does. They only change
     * when the model file does, so cache them by digest.
     *
     * @return list<string>
     */
    private function capabilities(string $name, string $digest): array
    {
        return Cache::rememberForever("ollama.capabilities.{$name}.{$digest}", function () use ($name) {
            try {
                $response = Http::connectTimeout(5)->timeout(10)
                    ->post("{$this->url}/api/show", ['model' => $name]);

                return $response->json('capabilities') ?? ['completion'];
            } catch (ConnectionException) {
                return ['completion'];
            }
        });
    }

    /**
     * The context window (in tokens) the model is loaded with: what
     * `ollama ps` shows. Falls back to the model's num_ctx setting.
     */
    public function contextLength(string $model): ?int
    {
        try {
            foreach ((array) Http::connectTimeout(3)->timeout(5)->get("{$this->url}/api/ps")->json('models', []) as $loaded) {
                if (is_array($loaded) && ($loaded['name'] ?? null) === $model && is_int($loaded['context_length'] ?? null)) {
                    return $loaded['context_length'];
                }
            }

            $parameters = Http::connectTimeout(3)->timeout(5)
                ->post("{$this->url}/api/show", ['model' => $model])
                ->json('parameters');

            if (is_string($parameters) && preg_match('/^num_ctx\s+(\d+)/m', $parameters, $match)) {
                return (int) $match[1];
            }
        } catch (Throwable) {
            // Only used for the context bar: if Ollama can't say, the page
            // just doesn't show it. Never let this break a reply.
        }

        return null;
    }

    /**
     * Streams a chat reply, yielding each piece Ollama sends:
     * ['message' => ['content' => ..., 'thinking' => ...], 'done' => bool, ...].
     *
     * The context size is not sent: it comes from the model's own settings,
     * and a different value would make Ollama reload the model.
     *
     * @param  list<array{role: string, content: string}>  $messages
     * @return Generator<int, array<string, mixed>>
     *
     * @throws ConnectionException|RuntimeException
     */
    public function streamChat(string $model, array $messages): Generator
    {
        $response = Http::withOptions([
            'stream' => true,
            // Give up if nothing arrives for this long (the model is stuck),
            // but allow long replies as long as pieces keep coming.
            'read_timeout' => $this->timeout,
        ])
            ->connectTimeout(10)
            ->timeout(0)
            ->post("{$this->url}/api/chat", [
                'model' => $model,
                'messages' => $messages,
                'stream' => true,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException($this->errorFrom($response->json(), $response->status()));
        }

        $body = $response->toPsrResponse()->getBody();
        $buffer = '';

        while (! $body->eof()) {
            $buffer .= $body->read(8192);

            while (($newline = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $newline));
                $buffer = substr($buffer, $newline + 1);

                if ($line !== '') {
                    yield $this->decode($line);
                }
            }
        }

        if (trim($buffer) !== '') {
            yield $this->decode(trim($buffer));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $line): array
    {
        $chunk = json_decode($line, true);

        if (! is_array($chunk)) {
            throw new RuntimeException('Ollama sent something that is not JSON.');
        }

        if (isset($chunk['error'])) {
            throw new RuntimeException('Ollama error: '.$chunk['error']);
        }

        return $chunk;
    }

    private function errorFrom(mixed $json, int $status): string
    {
        $detail = is_array($json) && isset($json['error']) ? $json['error'] : 'no details';

        return "Ollama error (HTTP {$status}): {$detail}";
    }
}
