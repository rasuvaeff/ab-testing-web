<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web;

use Rasuvaeff\AbTesting\Web\Internal\CookieAssignmentStore;
use Rasuvaeff\AbTesting\Web\Internal\CookieName;

/**
 * Keeps the variants of a visitor in a signed cookie, so that a change of
 * weights moves nobody who is already in. Give it to {@see AbTestingMiddleware};
 * no database is needed.
 *
 * The cookie holds about forty experiments, the oldest give way to new ones, and
 * belongs to one subject: someone else who signs in on the same browser does not
 * inherit it. For the same reason it cannot hand the variants of a guest to the
 * user who signs in: `transferOnSignIn` needs a store shared by all requests.
 *
 * @api
 */
final readonly class AssignmentCookie
{
    public function __construct(
        private ValueSigner $signer,
        public string $name = 'ab_variants',
    ) {
        CookieName::validate($name);
    }

    /**
     * @internal
     */
    public function open(?string $value): CookieAssignmentStore
    {
        return new CookieAssignmentStore(signer: $this->signer, cookieName: $this->name, value: $value);
    }
}
