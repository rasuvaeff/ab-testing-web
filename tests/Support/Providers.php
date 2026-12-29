<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web\Tests\Support;

use Psr\Http\Message\ServerRequestInterface;
use Rasuvaeff\AbTesting\AssignmentContext;
use Rasuvaeff\AbTesting\Web\ConsentPolicy;
use Rasuvaeff\AbTesting\Web\ContextProvider;
use Rasuvaeff\AbTesting\Web\UserIdProvider;

/**
 * The three questions an application answers, answered from request headers.
 */
final class Providers implements ConsentPolicy, ContextProvider, UserIdProvider
{
    public int $contextCalls = 0;

    public int $consentCalls = 0;

    public int $userCalls = 0;

    #[\Override]
    public function getContext(ServerRequestInterface $request): AssignmentContext
    {
        ++$this->contextCalls;

        return new AssignmentContext(environment: 'web', attributes: ['device' => $request->getHeaderLine('X-Device')]);
    }

    #[\Override]
    public function getUserId(ServerRequestInterface $request): ?string
    {
        ++$this->userCalls;

        return $request->hasHeader('X-User') ? $request->getHeaderLine('X-User') : null;
    }

    #[\Override]
    public function allowsCookies(ServerRequestInterface $request): bool
    {
        ++$this->consentCalls;

        return !$request->hasHeader('X-No-Cookies');
    }
}
