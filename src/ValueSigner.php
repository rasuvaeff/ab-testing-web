<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * Signs what leaves the server and comes back: receipts and the assignment
 * cookie (HMAC-SHA256, docs/contract-v1.md of `ab-testing`, section 9). The
 * value is signed, not encrypted: anyone can read it.
 *
 * To change the key put the new one first and keep the old one until what it
 * has signed expires: the first key signs, all of them are accepted.
 *
 * @api
 */
final readonly class ValueSigner
{
    private const int MIN_KEY_BYTES = 32;

    private string $signingKey;

    /**
     * @param array<array-key, string> $keys at least 32 bytes each, such as `random_bytes(32)`
     */
    public function __construct(
        #[SensitiveParameter]
        private array $keys,
    ) {
        if ($keys === []) {
            throw new InvalidArgumentException('A signing key is required');
        }

        foreach ($keys as $key) {
            if (\strlen($key) < self::MIN_KEY_BYTES) {
                throw new InvalidArgumentException(
                    sprintf('A signing key must be at least %d bytes, got %d', self::MIN_KEY_BYTES, \strlen($key)),
                );
            }
        }

        $this->signingKey = reset($keys);
    }

    /**
     * @param string $purpose what the value is for; a value signed for one purpose is refused for another
     *
     * @return non-empty-string safe in a cookie, a URL and a form field
     */
    public function sign(string $purpose, string $document): string
    {
        $payload = $this->encode($document);

        return $payload . '.' . $this->signature($this->signingKey, $purpose, $payload);
    }

    /**
     * @return ?string the document, or null when the value was not signed with one of the keys for this purpose
     */
    public function verify(string $purpose, string $signed): ?string
    {
        [$payload, $signature] = [...explode('.', $signed, 2), ''];

        foreach ($this->keys as $key) {
            if (hash_equals($this->signature($key, $purpose, $payload), $signature)) {
                return $this->decode($payload);
            }
        }

        return null;
    }

    private function signature(string $key, string $purpose, string $payload): string
    {
        return $this->encode(hash_hmac('sha256', $purpose . '.' . $payload, $key, binary: true));
    }

    private function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function decode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'), strict: true);
    }
}
