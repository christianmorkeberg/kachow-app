<?php

declare(strict_types=1);

namespace App\Assistant;

use RuntimeException;

/**
 * Minimal REST client for the Gemini generateContent endpoint.
 *
 * No official PHP SDK exists — this speaks raw JSON over HTTP. The HTTP transport
 * is injectable (a callable) so the assistant loop is fully testable without
 * network; production uses the built-in cURL transport.
 */
final class GeminiClient
{
    private const BASE = 'https://generativelanguage.googleapis.com/v1beta';

    /** @var callable(string,array,array,?int):array{0:int,1:string} (4th arg: timeout ms) */
    private $transport;

    /** @var list<string> Ordered model chain: primary first, then fallbacks. */
    private array $models;

    /**
     * @param array<int, string>|string $models One model, or a chain (primary first).
     */
    public function __construct(
        private string $apiKey,
        array|string $models = ['gemini-3.6-flash'],
        ?callable $transport = null,
        // Caps the model's internal "thinking" tokens. These are mostly lookup/tool
        // tasks that don't need deep reasoning, and thinking dominates the response
        // latency, so a low budget is much faster. null = leave the model default;
        // 0 = thinking off; N>0 = token cap; -1 = dynamic. Set via GEMINI_THINKING_BUDGET.
        // On Gemini 3+ it is sent as a thinkingLevel instead (Google no longer
        // accepts numeric budgets there; see thinkingFor); $thinkingLevel wins when both are set.
        private ?int $thinkingBudget = null,
        private ?string $thinkingLevel = null,
        // Called after every answered call with (purpose, model, usage tokens): fromEnv() wires it to the usage log; tests leave it out.
        private $usageSink = null,
        private string $purpose = 'chat',
    ) {
        $this->models = self::normalizeModels($models);
        $this->transport = $transport ?? [$this, 'curlTransport'];
    }

    /**
     * The thinking field for one model: a thinkingLevel for Gemini 3 and later, a thinkingBudget for older models. A level set in the env wins over a budget;
     * when only the other kind is set it is translated (budget → level: 0 minimal, ≤ 1024 low, ≤ 8192 medium, more high; level → budget: minimal 0, low 512,
     * medium 2048, high dynamic). A dynamic budget (-1) means the model's own default: nothing is sent to a level model.
     *
     * @return array<string, int|string>
     */
    public static function thinkingFor(string $model, ?string $level, ?int $budget): array
    {
        $level = $level !== null ? strtolower(trim($level)) : null;
        $level = in_array($level, ['minimal', 'low', 'medium', 'high'], true) ? $level : null;
        if (preg_match('/^gemini-(\d+)/', $model, $m) === 1 && (int) $m[1] >= 3) {
            if ($level === null && $budget !== null && $budget >= 0) {
                $level = $budget === 0 ? 'minimal' : ($budget <= 1024 ? 'low' : ($budget <= 8192 ? 'medium' : 'high'));
            }

            return $level !== null ? ['thinkingLevel' => $level] : [];
        }
        if ($budget === null && $level !== null) {
            $budget = ['minimal' => 0, 'low' => 512, 'medium' => 2048, 'high' => -1][$level];
        }

        return $budget !== null ? ['thinkingBudget' => $budget] : [];
    }

    public static function fromEnv(?callable $transport = null, string $purpose = 'chat'): self
    {
        $key = $_ENV['GEMINI_API_KEY'] ?? '';
        if ($key === '') {
            throw new RuntimeException('GEMINI_API_KEY missing from environment.');
        }
        $primary   = $_ENV['GEMINI_MODEL'] ?? 'gemini-3.6-flash';
        $fallbacks = $_ENV['GEMINI_FALLBACK_MODELS'] ?? 'gemini-2.5-flash,gemini-3.1-flash-lite';
        $models    = array_merge([$primary], explode(',', $fallbacks));

        $budget = isset($_ENV['GEMINI_THINKING_BUDGET']) && $_ENV['GEMINI_THINKING_BUDGET'] !== ''
            ? (int) $_ENV['GEMINI_THINKING_BUDGET']
            : null;

        $level = isset($_ENV['GEMINI_THINKING_LEVEL']) && $_ENV['GEMINI_THINKING_LEVEL'] !== ''
            ? (string) $_ENV['GEMINI_THINKING_LEVEL']
            : null;

        $sink = static function (string $purpose, string $model, array $u): void {
            (new \App\Data\UsageLog())->record($purpose, $model, $u);   // best effort: never breaks a call
        };

        return new self($key, $models, $transport, $budget, $level, $sink, $purpose);
    }

    /**
     * The model chain (primary first), so the loop can fall back on rate limits.
     *
     * @return list<string>
     */
    public function models(): array
    {
        return $this->models;
    }

    /**
     * Calls generateContent and returns the decoded response array.
     *
     * @param array<int, array<string, mixed>> $contents             Gemini "contents"
     * @param array<int, array<string, mixed>> $functionDeclarations  from ToolRegistry::declarations()
     * @param string|null                       $model                Override; defaults to the primary.
     * @param int|null                          $timeoutMs            Cap on this call's wall time
     *                                                                (null = the 60s default).
     * @param string|null                       $functionCallingMode  'NONE' forces a text answer
     *                                                                (tools stay declared).
     *
     * @throws RateLimitException on HTTP 429 (quota) or 503 (overloaded).
     * @throws GeminiTimeoutException when the call doesn't answer within $timeoutMs.
     */
    public function generate(
        array $contents,
        array $functionDeclarations = [],
        ?string $systemInstruction = null,
        ?string $model = null,
        ?array $generationConfig = null,
        ?int $timeoutMs = null,
        ?string $functionCallingMode = null,
        bool $googleSearch = false,
        bool $codeExecution = false,
        ?string $purpose = null,
    ): array {
        $model ??= $this->models[0];

        // No sampling overrides (temperature/top_p/top_k) — Gemini has ignored custom
        // values since 3.6-flash, and upcoming models reject them outright.
        $genConfig = $generationConfig ?? [];
        // Apply the configured thinking control, preserving any thinkingConfig keys (e.g. includeThoughts) the caller already set. Gemini 3+ models take a
        // thinkingLevel (and will REJECT thinkingBudget, 400 INVALID_ARGUMENT, from the next model generation); older models (2.5) only know the numeric budget.
        // So the field follows the model, each translated from whichever the env sets (see thinkingFor).
        $thinking = self::thinkingFor($model, $this->thinkingLevel, $this->thinkingBudget);
        if ($thinking !== []) {
            $genConfig['thinkingConfig'] = array_merge($genConfig['thinkingConfig'] ?? [], $thinking);
        }

        $payload = ['contents' => $contents];
        if ($genConfig !== []) {
            // PHP's [] is a JSON array, not object — only attach it non-empty so an
            // empty config never serializes as "generationConfig":[] (Gemini expects
            // an object there).
            $payload['generationConfig'] = $genConfig;
        }

        if ($systemInstruction !== null && $systemInstruction !== '') {
            $payload['system_instruction'] = ['parts' => [['text' => $systemInstruction]]];
        }
        if ($functionDeclarations !== []) {
            $payload['tools'] = [['function_declarations' => $functionDeclarations]];
            if ($functionCallingMode !== null) {
                $payload['tool_config'] = ['function_calling_config' => ['mode' => $functionCallingMode]];
            }
        }

        if ($googleSearch) {
            // Gemini's built-in Google Search grounding. Used on its OWN call (WebSearch), never
            // alongside the app's function tools, so it works whatever the model allows mixing.
            $payload['tools'][] = ['google_search' => new \stdClass()];
        }

        if ($codeExecution) {
            // Gemini's built-in Python sandbox (RunPython). Like Google Search it goes on its OWN call, never alongside the app's function tools.
            $payload['tools'][] = ['code_execution' => new \stdClass()];
        }

        $url = self::BASE . '/models/' . rawurlencode($model) . ':generateContent';
        $headers = [
            'Content-Type: application/json',
            'x-goog-api-key: ' . $this->apiKey,
        ];

        [$status, $body] = ($this->transport)($url, $payload, $headers, $timeoutMs);

        $decoded = json_decode($body, true);
        $apiMessage = is_array($decoded) ? ($decoded['error']['message'] ?? null) : null;
        if (($status < 200 || $status >= 300) && AiCreditsException::matches(is_string($apiMessage) ? $apiMessage : null)) {
            throw new AiCreditsException('Gemini API error: ' . $apiMessage);   // out of credits: no other model will do better
        }
        if ($status === 429 || $status === 503) {
            $message = is_array($decoded) ? ($decoded['error']['message'] ?? null) : null;
            throw new RateLimitException(
                'Gemini model "' . $model . '" is rate-limited (HTTP ' . $status . ')'
                . ($message !== null ? ': ' . $message : ''),
                $status,
                $message
            );
        }
        if ($status < 200 || $status >= 300) {
            $message = is_array($decoded) ? ($decoded['error']['message'] ?? null) : null;
            throw new RuntimeException('Gemini API error: ' . ($message ?? ('HTTP ' . $status)));
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('Gemini API returned invalid JSON.');
        }
        $this->noteUsage($decoded, $purpose ?? $this->purpose, $model);

        return $decoded;
    }

    /**
     * @param array<int, string>|string $models
     * @return list<string>
     */
    private static function normalizeModels(array|string $models): array
    {
        $list = [];
        foreach ((array) $models as $m) {
            $m = trim((string) $m);
            if ($m !== '' && !in_array($m, $list, true)) {
                $list[] = $m;
            }
        }

        return $list !== [] ? $list : ['gemini-3.6-flash'];
    }

    /**
     * Extracts functionCall parts from a response.
     *
     * @return array<int, array{name: string, args: array<string, mixed>}>
     */
    public static function extractFunctionCalls(array $response): array
    {
        $calls = [];
        foreach (self::firstCandidateParts($response) as $part) {
            if (isset($part['functionCall']['name'])) {
                $call = [
                    'name' => (string) $part['functionCall']['name'],
                    'args' => (array) ($part['functionCall']['args'] ?? []),
                ];
                // Preserve the call id so the functionResponse can be paired to it.
                if (isset($part['functionCall']['id'])) {
                    $call['id'] = (string) $part['functionCall']['id'];
                }
                $calls[] = $call;
            }
        }

        return $calls;
    }

    /**
     * Concatenates the reply text parts, skipping "thought" parts (which are only
     * present when thinkingConfig.includeThoughts is on — those go to extractThoughts).
     */
    public static function extractText(array $response): string
    {
        $text = '';
        foreach (self::firstCandidateParts($response) as $part) {
            if (isset($part['text']) && empty($part['thought'])) {
                $text .= (string) $part['text'];
            }
        }

        return $text;
    }

    /**
     * What the built-in sandbox ran: the Python the model wrote and what it printed, in order (a call can run several snippets).
     *
     * @return list<array{code:string, output:string, outcome:string}>
     */
    public static function extractCodeRuns(array $response): array
    {
        $runs = [];
        foreach (self::firstCandidateParts($response) as $part) {
            if (isset($part['executableCode']['code'])) {
                $runs[] = ['code' => (string) $part['executableCode']['code'], 'output' => '', 'outcome' => ''];
            } elseif (isset($part['codeExecutionResult']) && $runs !== []) {
                $last = count($runs) - 1;
                $runs[$last]['output']  = (string) ($part['codeExecutionResult']['output'] ?? '');
                $runs[$last]['outcome'] = (string) ($part['codeExecutionResult']['outcome'] ?? '');
            }
        }

        return $runs;
    }

    /**
     * The sites a grounded (Google Search) answer drew on: [{title, url}], de-duplicated by title.
     * The url is Google's redirect link; the title is normally the site's domain.
     *
     * @return list<array{title: string, url: string}>
     */
    public static function extractSources(array $response): array
    {
        $out = [];
        $chunks = $response['candidates'][0]['groundingMetadata']['groundingChunks'] ?? [];
        foreach (is_array($chunks) ? $chunks : [] as $chunk) {
            $title = trim((string) ($chunk['web']['title'] ?? ''));
            $url   = trim((string) ($chunk['web']['uri'] ?? ''));
            if ($title === '' || $url === '' || isset($out[$title])) {
                continue;
            }
            $out[$title] = ['title' => $title, 'url' => $url];
        }

        return array_values($out);
    }

    /**
     * Concatenates any thought-summary parts (present only when includeThoughts is on).
     * Used to capture the model's reasoning into per-turn diagnostics.
     */
    public static function extractThoughts(array $response): string
    {
        $text = '';
        foreach (self::firstCandidateParts($response) as $part) {
            if (isset($part['text']) && !empty($part['thought'])) {
                $text .= (string) $part['text'];
            }
        }

        return trim($text);
    }

    /**
     * The model's response content, verbatim, with role forced to "model".
     *
     * Must be echoed back into the next request's contents unchanged — thinking
     * models (e.g. gemini-3.x) attach a `thoughtSignature` to functionCall parts
     * that the API requires on the follow-up call. Rebuilding the turn from just
     * name+args drops it and the API rejects the request.
     *
     * @return array<string, mixed>
     */
    public static function firstCandidateContent(array $response): array
    {
        $content = $response['candidates'][0]['content'] ?? ['parts' => []];
        $content['role'] = 'model';

        // A no-argument functionCall comes back as args:[] (empty), which re-encodes
        // as a JSON array and the API rejects the follow-up ("function_call ... cannot
        // start list"). Force empty args to a JSON object. NB: iterate the array
        // directly — `$content['parts'] ?? []` would return a copy and break the ref.
        if (isset($content['parts']) && is_array($content['parts'])) {
            foreach ($content['parts'] as &$part) {
                if (isset($part['functionCall']) && ($part['functionCall']['args'] ?? null) === []) {
                    $part['functionCall']['args'] = new \stdClass();
                }
            }
            unset($part);
        }

        return $content;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function firstCandidateParts(array $response): array
    {
        return $response['candidates'][0]['content']['parts'] ?? [];
    }

    /**
     * @return array{0:int,1:string} [statusCode, body]
     */
    private function curlTransport(string $url, array $payload, array $headers, ?int $timeoutMs = null): array
    {
        $timeoutMs ??= 60000;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST              => true,
            CURLOPT_POSTFIELDS        => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER        => $headers,
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_CONNECTTIMEOUT_MS => min(5000, $timeoutMs),
            CURLOPT_TIMEOUT_MS        => $timeoutMs,
            CURLOPT_NOSIGNAL          => true, // sub-second timeouts on some builds need this
        ]);

        $body = curl_exec($ch);
        if ($body === false) {
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            curl_close($ch);
            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                error_log(sprintf('timing gemini: TIMEOUT after %dms', $timeoutMs));
                throw new GeminiTimeoutException('Gemini did not answer within ' . $timeoutMs . 'ms: ' . $error);
            }
            throw new RuntimeException('Gemini request failed: ' . $error);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        // Timing breakdown so we can see WHERE Gemini calls spend time:
        //   conn = DNS+TCP, tls = TLS handshake  → network distance to Google
        //   think = time after the request is sent until the first byte → Gemini itself
        // A fresh handle each call means every round re-pays conn+tls (no keep-alive).
        $ms      = static fn (int $k): int => (int) round(((float) curl_getinfo($ch, $k)) * 1000);
        $conn    = $ms(CURLINFO_CONNECT_TIME);
        $appconn = $ms(CURLINFO_APPCONNECT_TIME);      // 0 if the connection was reused
        $ttfb    = $ms(CURLINFO_STARTTRANSFER_TIME);
        $total   = $ms(CURLINFO_TOTAL_TIME);
        $tls     = $appconn > 0 ? max(0, $appconn - $conn) : 0;
        $think   = max(0, $ttfb - ($appconn > 0 ? $appconn : $conn));
        self::$lastCurlMs = ['conn' => $conn, 'tls' => $tls, 'think' => $think, 'total' => $total];
        error_log(sprintf(
            'timing gemini: conn=%dms tls=%dms think=%dms total=%dms http=%d',
            $conn, $tls, $think, $total, $status
        ));

        curl_close($ch);

        return [$status, (string) $body];
    }

    /** The token counts a response reports (usageMetadata), as plain ints. @return array{prompt:int, cached:int, output:int, thoughts:int, tool:int} */
    public static function usageFrom(array $response): array
    {
        $m = is_array($response['usageMetadata'] ?? null) ? $response['usageMetadata'] : [];

        return [
            'prompt'   => (int) ($m['promptTokenCount'] ?? 0),
            'cached'   => (int) ($m['cachedContentTokenCount'] ?? 0),
            'output'   => (int) ($m['candidatesTokenCount'] ?? 0),
            'thoughts' => (int) ($m['thoughtsTokenCount'] ?? 0),
            'tool'     => (int) ($m['toolUsePromptTokenCount'] ?? 0),
        ];
    }

    /** @var array{calls:int, prompt:int, cached:int, output:int, thoughts:int, tool:int} What every call since resetTurnUsage() reported (one chat turn can make several). */
    private static array $turnUsage = ['calls' => 0, 'prompt' => 0, 'cached' => 0, 'output' => 0, 'thoughts' => 0, 'tool' => 0];

    public static function resetTurnUsage(): void
    {
        self::$turnUsage = ['calls' => 0, 'prompt' => 0, 'cached' => 0, 'output' => 0, 'thoughts' => 0, 'tool' => 0];
    }

    /** @return array{calls:int, prompt:int, cached:int, output:int, thoughts:int, tool:int} */
    public static function turnUsage(): array
    {
        return self::$turnUsage;
    }

    private function noteUsage(array $response, string $purpose, string $model): void
    {
        $u = self::usageFrom($response);
        self::$turnUsage['calls']++;
        foreach ($u as $k => $v) {
            self::$turnUsage[$k] += $v;
        }
        if ($this->usageSink !== null) {
            try {
                ($this->usageSink)($purpose, $model, $u);
            } catch (\Throwable $e) {
                error_log('Gemini usage sink: ' . $e->getMessage());
            }
        }
    }

    /** @var array{conn:int, tls:int, think:int, total:int}|null Timing of the last cURL call. */
    private static ?array $lastCurlMs = null;

    /** Timing (ms) of the most recent Gemini HTTP call, or null (e.g. injected transport). */
    public static function lastCallTiming(): ?array
    {
        return self::$lastCurlMs;
    }
}
