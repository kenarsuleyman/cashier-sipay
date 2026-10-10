<?php

namespace CashierSipay\Sipay;

use CashierSipay\Exceptions\SipayApiException;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Log;

/**
 * Sipay REST client: JSON over HTTPS with a cached Bearer token (valid 2 hours).
 *
 * Business errors (declines, validation) come back as arrays with a status_code;
 * only transport failures throw SipayApiException.
 */
class SipayClient
{
    public function __construct(
        protected HttpFactory $http,
        protected Cache $cache,
        protected string $appId,
        protected string $appSecret,
        protected string $baseUrl,
        protected array $options = [],
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function post(string $path, array $body = []): array
    {
        return $this->request('POST', $path, $body);
    }

    /**
     * Sipay's card listing is a GET with a JSON body.
     */
    public function get(string $path, array $body = []): array
    {
        return $this->request('GET', $path, $body);
    }

    public function request(string $method, string $path, array $body = [], bool $retryOnUnauthorized = true): array
    {
        if (! array_key_exists('app_lang', $body) && isset($this->options['locale'])) {
            $body['app_lang'] = $this->options['locale'];
        }

        $response = $this->send($method, $path, $body, $this->token());

        if ($response['__http'] === 401 && $retryOnUnauthorized) {
            $this->forgetToken();

            return $this->request($method, $path, $body, false);
        }

        unset($response['__http']);

        return $response;
    }

    /**
     * 3D endpoints answer with an auto-submitting HTML form for the bank, not JSON.
     */
    public function postForHtml(string $path, array $body): string
    {
        $body['app_lang'] ??= $this->options['locale'] ?? null;

        try {
            $response = $this->http
                ->withToken($this->token())
                ->accept('text/html, application/json')
                ->asJson()
                ->timeout((int) ($this->options['timeout'] ?? 30))
                ->connectTimeout((int) ($this->options['connect_timeout'] ?? 10))
                ->post($this->baseUrl.'/'.ltrim($path, '/'), array_filter($body, fn ($value) => $value !== null));
        } catch (ConnectionException $e) {
            throw SipayApiException::connectionFailed('POST', $path, $e);
        }

        $json = $response->json();

        // Errors come back as JSON.
        if (is_array($json) || ! $response->successful() || ! str_contains($response->body(), '<form')) {
            throw \CashierCore\Exceptions\InvalidGatewayRequest::fromResponse(
                'sipay',
                isset($json['status_code']) ? (string) $json['status_code'] : (string) $response->status(),
                $json['status_description'] ?? $json['message'] ?? 'Unexpected 3D Secure response',
                is_array($json) ? $json : [],
            );
        }

        return $response->body();
    }

    /**
     * The Bearer token, cached until shortly before it expires.
     */
    public function token(): string
    {
        return $this->cache->remember($this->tokenCacheKey(), now()->addMinutes(100), function () {
            $response = $this->send('POST', '/api/token', ['app_id' => $this->appId, 'app_secret' => $this->appSecret], null);

            $token = $response['data']['token'] ?? null;

            if ((int) ($response['status_code'] ?? 0) !== 100 || ! $token) {
                throw SipayApiException::authenticationFailed($response);
            }

            $this->cache->put($this->tokenCacheKey().':is_3d', (int) ($response['data']['is_3d'] ?? 1), now()->addMinutes(100));

            return $token;
        });
    }

    /**
     * Which flows the merchant may use: 0 non-3D only, 1 both, 2 3D only, 4 hosted page only.
     */
    public function is3d(): int
    {
        $this->token();

        return (int) $this->cache->get($this->tokenCacheKey().':is_3d', 1);
    }

    public function forgetToken(): void
    {
        $this->cache->forget($this->tokenCacheKey());
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * @return array<string, mixed> decoded body plus "__http" (status code)
     */
    protected function send(string $method, string $path, array $body, ?string $token): array
    {
        $path = '/'.ltrim($path, '/');

        $pending = $this->http
            ->acceptJson()
            ->asJson()
            ->timeout((int) ($this->options['timeout'] ?? 30))
            ->connectTimeout((int) ($this->options['connect_timeout'] ?? 10));

        if ($token) {
            $pending = $pending->withToken($token);
        }

        try {
            $response = $pending->send($method, $this->baseUrl.$path, ['json' => $body]);
        } catch (ConnectionException $e) {
            throw SipayApiException::connectionFailed($method, $path, $e);
        }

        $data = $response->json();

        if ($response->serverError() || ! is_array($data)) {
            $this->log($method, $path, ['http_status' => $response->status(), 'body' => mb_substr($response->body(), 0, 1000)]);

            throw SipayApiException::invalidResponse($method, $path, $response->status(), $response->body());
        }

        if ((int) ($data['status_code'] ?? 100) !== 100) {
            $this->log($method, $path, array_intersect_key($data, array_flip(['status_code', 'status_description', 'message'])));
        }

        return $data + ['__http' => $response->status()];
    }

    protected function tokenCacheKey(): string
    {
        return 'cashier-sipay:token:'.sha1($this->baseUrl.$this->appId);
    }

    protected function log(string $method, string $path, array $context): void
    {
        if (! empty($this->options['logger'])) {
            Log::channel($this->options['logger'])->warning("Sipay request failed: {$method} {$path}", $context);
        }
    }
}
