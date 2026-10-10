<?php

namespace CashierSipay\Sipay;

/**
 * Sipay "hash_key": AES-256-CBC of the "|"-joined fields.
 *
 * key    = first 32 chars of sha256(sha1(app_secret) . salt)
 * format = "iv:salt:base64(ciphertext)" with "/" replaced by "__"
 *
 * @see .reference/sipay-docs/en/hash-validation-2106880m0.md
 * @see docs/feature-matrix.md (field orders verified in the provisioning sandbox)
 */
class HashKey
{
    public function __construct(protected string $appSecret)
    {
    }

    /**
     * @param  list<string|int>  $fields
     */
    public function generate(array $fields): string
    {
        $iv = bin2hex(random_bytes(8));     // 16 characters, used as raw IV bytes
        $salt = bin2hex(random_bytes(2));   // 4 characters

        $encrypted = openssl_encrypt(implode('|', $fields), 'aes-256-cbc', $this->key($salt), 0, $iv);

        return str_replace('/', '__', "{$iv}:{$salt}:{$encrypted}");
    }

    /**
     * Decrypt a hash_key from a response, callback or webhook; null when it is not valid.
     */
    public function decrypt(?string $hashKey): ?string
    {
        if (! $hashKey) {
            return null;
        }

        $hashKey = str_replace('__', '/', $hashKey);

        // Callback values may still be percent-encoded ("+" must not become a space).
        if (str_contains($hashKey, '%')) {
            $hashKey = rawurldecode($hashKey);
        }

        $parts = explode(':', $hashKey);

        if (count($parts) < 3 || strlen($parts[0]) !== 16) {
            return null;
        }

        [$iv, $salt, $encrypted] = $parts;

        $decrypted = openssl_decrypt($encrypted, 'aes-256-cbc', $this->key($salt), 0, $iv);

        return $decrypted === false ? null : $decrypted;
    }

    /**
     * Decrypt a payment hash: "status|total|invoice_id|order_id|currency".
     *
     * @return array{status: string, total: string, invoice_id: string, order_id: string, currency: string}|null
     */
    public function decryptPayment(?string $hashKey): ?array
    {
        $parts = explode('|', (string) $this->decrypt($hashKey));

        if (count($parts) < 5) {
            return null;
        }

        return [
            'status' => $parts[0],
            'total' => $parts[1],
            'invoice_id' => $parts[2],
            'order_id' => $parts[3],
            'currency' => $parts[4],
        ];
    }

    protected function key(string $salt): string
    {
        return substr(hash('sha256', sha1($this->appSecret).$salt), 0, 32);
    }
}
