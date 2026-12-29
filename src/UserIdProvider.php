<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web;

use Psr\Http\Message\ServerRequestInterface;

/**
 * The signed-in user, when experiments should follow the person and not the
 * browser. Without a provider every visitor is known by a cookie, signed in or
 * not.
 *
 * @api
 */
interface UserIdProvider
{
    /**
     * Stored with the events: an internal id, never an email or a phone. Null for a guest.
     */
    public function getUserId(ServerRequestInterface $request): ?string;
}
