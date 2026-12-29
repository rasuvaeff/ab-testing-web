<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web;

use InvalidArgumentException;

/**
 * Attributes of both cookies, the subject and the assignments: they live and
 * die together, so they are set in one place. Both are always `HttpOnly`.
 *
 * @api
 */
final readonly class CookieSettings
{
    /**
     * @param bool $secure false only where there is no HTTPS, such as a local machine:
     *     a browser drops a Secure cookie that comes over plain HTTP
     * @param int $maxAge seconds; browsers keep a cookie for 400 days at most
     * @param ?string $domain null keeps the cookies on this very host
     */
    public function __construct(
        private bool $secure = true,
        private SameSite $sameSite = SameSite::Lax,
        private int $maxAge = 31_536_000,
        private ?string $domain = null,
        private string $path = '/',
    ) {
        if ($sameSite === SameSite::None && !$secure) {
            throw new InvalidArgumentException('SameSite=None requires a Secure cookie');
        }

        if ($maxAge < 1) {
            throw new InvalidArgumentException(sprintf('Cookie max age must be at least 1 second, got %d', $maxAge));
        }

        if ($domain !== null && preg_match('/^[A-Za-z0-9.-]+\z/', $domain) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid cookie domain "%s"', $domain));
        }

        if (preg_match('~^/[\x21-\x3A\x3C-\x7E]*\z~', $path) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid cookie path "%s"', $path));
        }
    }

    /**
     * `Set-Cookie` header that stores the value.
     *
     * @internal
     */
    public function set(string $name, string $value): string
    {
        return $this->header($name, $value, $this->maxAge);
    }

    /**
     * `Set-Cookie` header that removes the cookie. A browser finds the cookie by
     * its name, domain and path, so they are the ones it was stored with.
     *
     * @internal
     */
    public function remove(string $name): string
    {
        return $this->header($name, value: '', maxAge: 0);
    }

    private function header(string $name, string $value, int $maxAge): string
    {
        return sprintf(
            '%s=%s; Max-Age=%d; Path=%s%s%s; HttpOnly; SameSite=%s',
            $name,
            $value,
            $maxAge,
            $this->path,
            $this->domain === null ? '' : '; Domain=' . $this->domain,
            $this->secure ? '; Secure' : '',
            $this->sameSite->value,
        );
    }
}
