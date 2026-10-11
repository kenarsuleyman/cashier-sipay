<?php

namespace CashierSipay\Api\Responses;

/**
 * A decoded Sipay response: {"status_code": 100, "status_description": "...", "data": ...}.
 */
class SipayResponse
{
    public const SUCCESS = 100;

    final public function __construct(
        protected array $data,
        public readonly int $httpStatus = 200,
    ) {
    }

    public function statusCode(): int
    {
        return (int) ($this->data['status_code'] ?? 0);
    }

    public function ok(): bool
    {
        return $this->statusCode() === self::SUCCESS;
    }

    public function description(): ?string
    {
        return $this->data['status_description'] ?? $this->data['message'] ?? null;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return data_get($this->data, $key, $default);
    }

    /** The "data" object of payment responses. */
    public function payload(): array
    {
        return is_array($this->data['data'] ?? null) ? $this->data['data'] : [];
    }

    public function toArray(): array
    {
        return $this->data;
    }

    public static function from(SipayResponse $response): static
    {
        return new static($response->data, $response->httpStatus);
    }
}
