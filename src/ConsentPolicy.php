<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Whether this visitor allowed the cookies of experiments.
 *
 * Without consent no cookie is written or read, those written earlier are
 * removed, and a guest sees the fallback variants with nothing recorded: not
 * for an assignment, not for a receipt that came with a form. A signed-in user
 * is known without cookies and still takes part: return null from
 * {@see UserIdProvider} if they should not.
 *
 * The answer covers {@see Experiments} only. A conversion recorded elsewhere,
 * by `AbTesting::convert()` in a worker, asks nobody: there the consent is the
 * application's matter.
 *
 * @api
 */
interface ConsentPolicy
{
    public function allowsCookies(ServerRequestInterface $request): bool;
}
