<?php

namespace CashierSipay\Tests\Unit;

use CashierSipay\Sipay\HashKey;
use PHPUnit\Framework\TestCase;

class HashKeyTest extends TestCase
{
    public function test_round_trip_and_format(): void
    {
        $hash = new HashKey('b46a67571aa1e7ef5641dc3fa6f1712a');

        for ($i = 0; $i < 50; $i++) {
            $key = $hash->generate(['10.50', 1, 'TRY', '$2y$10$merchant', 'INV-'.$i]);

            $this->assertMatchesRegularExpression('/^[0-9a-f]{16}:[0-9a-f]{4}:[A-Za-z0-9+_=]+$/', $key);
            $this->assertStringNotContainsString('/', $key);
            $this->assertSame('10.50|1|TRY|$2y$10$merchant|INV-'.$i, $hash->decrypt($key));
        }
    }

    public function test_compatible_with_the_official_sdk_algorithm(): void
    {
        // Re-implementation of sipay-php-sdk Utils\HashKey::generateHashKey with fixed iv/salt.
        $secret = 'b46a67571aa1e7ef5641dc3fa6f1712a';
        $iv = 'ae07cf03e25c3e97';
        $salt = '1edc';
        $encrypted = openssl_encrypt('1|10.50|INV-1|VP1|TRY', 'aes-256-cbc', hash('sha256', sha1($secret).$salt), 0, $iv);
        $sdkHash = str_replace('/', '__', "{$iv}:{$salt}:{$encrypted}");

        $this->assertSame(
            ['status' => '1', 'total' => '10.50', 'invoice_id' => 'INV-1', 'order_id' => 'VP1', 'currency' => 'TRY'],
            (new HashKey($secret))->decryptPayment($sdkHash),
        );
    }

    public function test_invalid_hashes(): void
    {
        $hash = new HashKey('secret');

        $this->assertNull($hash->decrypt(null));
        $this->assertNull($hash->decrypt('garbage'));
        $this->assertNull((new HashKey('other-secret'))->decryptPayment($hash->generate(['1', '10', 'INV', 'VP', 'TRY'])));
        $this->assertSame('a|b', $hash->decrypt(rawurlencode($hash->generate(['a', 'b']))));
    }
}
