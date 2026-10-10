<?php

namespace CashierSipay\Exceptions;

use Exception;
use Throwable;

/**
 * Transport-level failure talking to Sipay (connection error, timeout, 5xx, non-JSON).
 * Sipay business errors are returned as data, not thrown.
 */
class SipayApiException extends Exception
{
    public int $httpStatus = 0;

    public string $body = '';

    public static function invalidResponse(string $method, string $path, int $status, string $body): static
    {
        $exception = new static("Sipay returned an invalid response for {$method} {$path} (HTTP {$status}).");
        $exception->httpStatus = $status;
        $exception->body = mb_substr($body, 0, 2000);

        return $exception;
    }

    public static function connectionFailed(string $method, string $path, Throwable $previous): static
    {
        return new static("Could not connect to Sipay for {$method} {$path}: {$previous->getMessage()}", 0, $previous);
    }

    public static function authenticationFailed(array $response): static
    {
        return new static('Sipay authentication failed: '.($response['status_description'] ?? $response['message'] ?? 'invalid credentials'));
    }
}
