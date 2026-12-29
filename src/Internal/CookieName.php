<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web\Internal;

use InvalidArgumentException;

/**
 * @internal
 */
final class CookieName
{
    /**
     * Narrower than RFC 6265 on purpose: PHP turns a dot or a space of a cookie
     * name into "_", so such a cookie would be written and never found again.
     */
    public static function validate(string $name): void
    {
        if (preg_match('/^[A-Za-z0-9_-]+\z/', $name) !== 1) {
            throw new InvalidArgumentException(
                sprintf('Invalid cookie name "%s": letters, digits, "_" and "-" only', $name),
            );
        }
    }
}
