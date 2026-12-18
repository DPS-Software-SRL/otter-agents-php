<?php

declare(strict_types=1);

namespace OtterAgents;

/**
 * Talks to the engine. URL and key come from OTTER_AGENTS_URL and OTTER_AGENTS_KEY, which Otter
 * puts in the service.
 *
 * Network errors and 503 are retried with backoff. Every retry repeats the same request, and
 * creating a run is idempotent by its key, so a retry never makes a second run.
 */
final class Client
{
    public const VERSION = '0.1.0';
    public const JSON = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    private const BY_STATUS = [
        400 => InvalidException::class,
        401 => UnauthorizedException::class,
        404 => NotFoundException::class,
        409 => SpecChangedException::class,
        410 => RunFinishedException::class,
        429 => LimitException::class,
    ];

    private readonly string $url;
    private readonly string $key;
    private ?\CurlHandle $curl = null;

    /**
     * @param int   $maxRetries  retries after the first try
     * @param float $tryTimeout  seconds for each try; longer than the engine's 30 s long-poll, so a
     *                           /next cut by a proxy is asked again instead of hanging
     * @param float $backoff     seconds before the first retry; it doubles up to 10 s
     */
    public function __construct(
        ?string $url = null,
        ?string $key = null,
        public readonly int $maxRetries = 8,
        private readonly float $tryTimeout = 45.0,
        private readonly float $backoff = 0.5,
    ) {
        $url = $url ?: self::env('OTTER_AGENTS_URL');
        $key = $key ?: self::env('OTTER_AGENTS_KEY');
        if ($url === '' || $key === '') {
            throw new InvalidException('set OTTER_AGENTS_URL and OTTER_AGENTS_KEY, or pass url and key');
        }
        $this->url = rtrim($url, '/');
        $this->key = $key;
    }

    public function createRun(array $body): array
    {
        return $this->request('POST', '/v1/runs', $body);
    }

    public function next(string $runId, int $afterStep, array $toolResults): array
    {
        return $this->request('POST', "/v1/runs/$runId/next", ['after_step' => $afterStep, 'tool_results' => $toolResults]);
    }

    public function getRun(string $runId): array
    {
        return $this->request('GET', "/v1/runs/$runId");
    }

    /** Cancels the run. Throws RunFinishedException if it already completed or failed. */
    public function cancel(string $runId): array
    {
        return $this->request('POST', "/v1/runs/$runId/cancel");
    }

    /** One call of the protocol, retrying network errors and 503 until maxRetries. */
    public function request(string $method, string $path, ?array $body = null): array
    {
        $payload = $body === null ? null : json_encode($body, self::JSON);
        for ($attempt = 0; ; $attempt++) {
            [$status, $data, $failure] = $this->try($method, $path, $payload);
            if ($failure === '') {
                if ($status < 400) {
                    return $data === '' ? [] : json_decode($data, true, 512, JSON_THROW_ON_ERROR);
                }
                $error = self::error($status, $data);
                if ($status !== 503) {
                    throw $error;
                }
                $failure = $error->getMessage();
            }
            if ($attempt >= $this->maxRetries) {
                throw new UnavailableException(
                    sprintf('the engine did not answer after %d tries: %s', $attempt + 1, $failure), 'unavailable', true);
            }
            $delay = min($this->backoff * 2 ** $attempt, 10.0) * (0.5 + mt_rand() / mt_getrandmax() / 2);
            usleep((int) ($delay * 1e6));
        }
    }

    /**
     * Sends the request once.
     *
     * @return array{int, string, string} status, body, and the network error or ''
     */
    private function try(string $method, string $path, ?string $payload): array
    {
        $this->curl ??= curl_init();
        curl_reset($this->curl);
        $headers = [
            'Authorization: Bearer ' . $this->key,
            'User-Agent: otter-agents-php/' . self::VERSION,
            'Accept: application/json',
        ];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($this->curl, CURLOPT_POSTFIELDS, $payload);
        } elseif ($method !== 'GET') {
            curl_setopt($this->curl, CURLOPT_POSTFIELDS, ''); // a POST without a body still sends Content-Length: 0
        }
        curl_setopt_array($this->curl, [
            CURLOPT_URL => $this->url . $path,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 10_000,
            CURLOPT_TIMEOUT_MS => (int) ($this->tryTimeout * 1000),
        ]);
        $data = curl_exec($this->curl);
        if ($data === false) {
            return [0, '', curl_error($this->curl) ?: 'network error'];
        }
        return [curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE), $data, ''];
    }

    private static function error(int $status, string $data): OtterAgentsException
    {
        $body = json_decode($data, true);
        $error = is_array($body) && is_array($body['error'] ?? null) ? $body['error'] : [];
        $message = (string) ($error['message'] ?? '') ?: substr($data, 0, 500);
        $class = $status === 503 ? UnavailableException::class : (self::BY_STATUS[$status] ?? OtterAgentsException::class);
        return new $class($message, (string) ($error['code'] ?? ''), (bool) ($error['retryable'] ?? false) || $status === 503);
    }

    private static function env(string $name): string
    {
        // Laravel's .env lands in $_ENV and $_SERVER; Otter's variables, also in getenv().
        return (string) ($_ENV[$name] ?? $_SERVER[$name] ?? getenv($name) ?: '');
    }
}
