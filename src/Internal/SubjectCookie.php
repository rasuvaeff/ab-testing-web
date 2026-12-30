<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web\Internal;

use Rasuvaeff\AbTesting\Web\ValueSigner;

/**
 * The id of a visitor as the browser keeps it. It is signed, so only an id that
 * was issued here comes back: whoever sends another one, a user id or the id of
 * someone else's receipt, is a new visitor.
 *
 * Document: `{"id": 32 lowercase hexadecimal characters}`.
 *
 * @internal
 */
final readonly class SubjectCookie
{
    private const string PURPOSE = 'ab-testing.subject.v1:';

    private const string ID_PATTERN = '/^[0-9a-f]{32}\z/';

    public function __construct(
        private ValueSigner $signer,
        public string $name,
    ) {
        CookieName::validate($name);
    }

    /**
     * @return non-empty-string value of the cookie
     */
    public function write(string $id): string
    {
        return $this->signer->sign(self::PURPOSE . $this->name, json_encode(['id' => $id], JSON_THROW_ON_ERROR));
    }

    /**
     * The id, or null when the value was not written here. The signature says who
     * wrote the document, not which version did, so the shape is checked anyway.
     */
    public function read(string $value): ?string
    {
        $document = $this->signer->verify(self::PURPOSE . $this->name, $value);

        return $document === null ? null : self::idOf(json_decode($document, associative: true));
    }

    private static function idOf(mixed $data): ?string
    {
        return \is_array($data) && isset($data['id']) && \is_string($data['id']) && preg_match(self::ID_PATTERN, $data['id']) === 1
            ? $data['id']
            : null;
    }
}
