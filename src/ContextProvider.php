<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web;

use Psr\Http\Message\ServerRequestInterface;
use Rasuvaeff\AbTesting\AssignmentContext;

/**
 * What targeting may look at in a request: implement it once for the
 * application. The library does not detect anything itself; take the country
 * from a CDN header or a GeoIP database, the device from the User-Agent, the
 * page from the route.
 *
 * Called at most once per request, and only when an experiment is asked for.
 *
 * @api
 */
interface ContextProvider
{
    public function getContext(ServerRequestInterface $request): AssignmentContext;
}
