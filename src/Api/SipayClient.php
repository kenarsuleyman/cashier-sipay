<?php

namespace CashierSipay\Api;

use CashierCore\Events\GatewayCalled;
use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierSipay\Api\Responses\SipayResponse;
use CashierSipay\Exceptions\SipayApiException;
use CashierSipay\SipayConfig;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;

/**
 * Sipay REST client: JSON over HTTPS with a cached Bearer token (valid 2 hours).
 *
 * Business errors (declines, validation) come back as a SipayResponse with a status_code;
 * only transport failures throw SipayApiException.
 */
class SipayClient
{
    /** Request fields that must never be logged. */
    protected const SENSITIVE = ['cc_no', 'cvv', 'card_number', 'app_secret', 'merchant_key'];

    public function __construct(protected HttpFactory $http, protected Cache $cache, protected SipayConfig $config)
    {
    }

    /**
     * @template T of SipayResponse
     *
     * @param  class-string<T>  $as
     * @return T
     */
    public function post(string $path, array $body = [], string $as = SipayResponse::class): SipayResponse
    {
        return $this->request('POST', $path, $body, $as);
    }

    /**
     * Sipay's card listing is a GET with a JSON body.
     */
    public function get(string $path, array $body = []): SipayResponse
    {
        return $this->request('GET', $path, $body);
    }

    /**
     * @template T of SipayResponse
     *
     * @param  class-string<T>  $as
     * @return T
     */
    public function request(string $method, string $path, array $body = [], string $as = SipayResponse::class, bool $retryOnUnauthorized = true): SipayResponse
    {
        $body += ['app_lang' => $this->config->locale];

        [$data, $status] = $this->send($method, $path, $body, $this->token());

        if ($status === 401 && $retryOnUnauthorized) {
            $this->forgetToken();

            return $this->request($method, $path, $body, $as, false);
        }

        return new $as($data, $status);
    }

    /**
     * 3D endpoints answer with an auto-submitting HTML form for the bank, not JSON.
     */
    public function postForHtml(string $path, array $body): string
    {
        $body += ['app_lang' => $this->config->locale];
        $started = microtime(true);

        try {
            $response = $this->http
                ->withToken($this->token())
                ->accept('text/html, application/json')
                ->asJson()
                ->timeout($this->config->timeout)
                ->connectTimeout($this->config->connectTimeout)
                ->post($this->config->baseUrl.'/'.ltrim($path, '/'), array_filter($body, fn ($value) => $value !== null));
        } catch (ConnectionException $e) {
            $this->report('POST', $path, $body, null, null, $started, $e->getMessage());

            throw SipayApiException::connectionFailed('POST', $path, $e);
        }

        $json = $response->json();
        $this->report('POST', $path, $body, is_array($json) ? $json : '[HTML '.strlen($response->body()).' bytes]', $response->status(), $started);

        // Errors come back as JSON.
        if (is_array($json) || ! $response->successful() || ! str_contains($response->body(), '<form')) {
            throw InvalidGatewayRequest::fromResponse(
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
            [$response] = $this->send('POST', '/api/token', ['app_id' => $this->config->appId, 'app_secret' => $this->config->appSecret], null);

            $token = $response['data']['token'] ?? null;

            if ((int) ($response['status_code'] ?? 0) !== SipayResponse::SUCCESS || ! $token) {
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
        return $this->config->baseUrl;
    }

    /**
     * @return array{0: array<string, mixed>, 1: int} decoded body and HTTP status
     */
    protected function send(string $method, string $path, array $body, ?string $token): array
    {
        $path = '/'.ltrim($path, '/');
        $started = microtime(true);

        $pending = $this->http
            ->acceptJson()
            ->asJson()
            ->timeout($this->config->timeout)
            ->connectTimeout($this->config->connectTimeout);

        if ($token) {
            $pending = $pending->withToken($token);
        }

        try {
            $response = $pending->send($method, $this->config->baseUrl.$path, ['json' => $body]);
        } catch (ConnectionException $e) {
            $this->report($method, $path, $body, null, null, $started, $e->getMessage());

            throw SipayApiException::connectionFailed($method, $path, $e);
        }

        $data = $response->json();
        $this->report($method, $path, $body, is_array($data) ? $data : mb_substr($response->body(), 0, 1000), $response->status(), $started);

        if ($response->serverError() || ! is_array($data)) {
            throw SipayApiException::invalidResponse($method, $path, $response->status(), $response->body());
        }

        return [$data, $response->status()];
    }

    protected function tokenCacheKey(): string
    {
        return 'cashier-sipay:token:'.sha1($this->config->baseUrl.$this->config->appId);
    }

    protected function report(string $method, string $path, array $request, array|string|null $response, ?int $status, float $started, ?string $error = null): void
    {
        foreach (self::SENSITIVE as $field) {
            if (isset($request[$field])) {
                $request[$field] = '***';
            }
        }

        if (is_array($response) && isset($response['data']['token'])) {
            $response['data']['token'] = '***';
        }

        GatewayCalled::dispatch($this->config->gateway, $method, $path, $request, $response, $status, (microtime(true) - $started) * 1000, $error);
    }
}
