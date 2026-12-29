<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Whether this visitor allowed the cookies of experiments.
 *
 * Without consent no cookie is written or read, those written earlier are
 * removed, and a guest sees the fallback variants with nothing recorded. A
 * signed-in user is known without cookies and still takes part: return null from
 * {@see UserIdProvider} if they should not.
 *
 * @api
 */
interface ConsentPolicy
{
    public function allowsCookies(ServerRequestInterface $request): bool;
}
