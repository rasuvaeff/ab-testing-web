<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rasuvaeff\AbTesting\AbTesting;
use Rasuvaeff\AbTesting\TransferableAssignmentStore;
use Rasuvaeff\AbTesting\Web\Internal\CookieName;
use Rasuvaeff\AbTesting\Web\Internal\Visit;

/**
 * Puts {@see Experiments} into the request and writes the cookies into the
 * response. Run it after what the providers need: authentication, routing.
 *
 * A page that asks for no experiment gets no id and no cookie.
 *
 * @api
 */
final readonly class AbTestingMiddleware implements MiddlewareInterface
{
    /**
     * @param ?AssignmentCookie $assignmentCookie keeps variants in place when the weights change.
     *     Null uses the store of `$abTesting`, when it has one
     * @param CookieSettings $cookies of both cookies
     * @param ?ContextProvider $context null gives targeting an empty context
     * @param ?UserIdProvider $userId null knows every visitor by the cookie, signed in or not
     * @param ?ConsentPolicy $consent null means cookies are allowed
     * @param bool $transferOnSignIn a visitor who signs in keeps the variants seen as a guest.
     *     By default they are drawn as the user, the same on every device
     */
    public function __construct(
        private AbTesting $abTesting,
        private ?AssignmentCookie $assignmentCookie = null,
        private CookieSettings $cookies = new CookieSettings(),
        private ?ContextProvider $context = null,
        private ?UserIdProvider $userId = null,
        private ?ConsentPolicy $consent = null,
        private bool $transferOnSignIn = false,
        private string $subjectCookieName = 'ab_id',
    ) {
        CookieName::validate($subjectCookieName);

        if ($assignmentCookie instanceof AssignmentCookie && $subjectCookieName === $assignmentCookie->name) {
            throw new InvalidArgumentException(sprintf('Both cookies are named "%s"', $subjectCookieName));
        }

        if (!$transferOnSignIn) {
            return;
        }

        if (!$userId instanceof UserIdProvider) {
            throw new InvalidArgumentException('Transfer on sign-in needs a UserIdProvider');
        }

        if (!$assignmentCookie instanceof AssignmentCookie && !$abTesting->store() instanceof TransferableAssignmentStore) {
            throw new InvalidArgumentException(
                'Transfer on sign-in needs an AssignmentCookie or a store that implements TransferableAssignmentStore',
            );
        }
    }

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // a long-running worker reads the definitions once per request, as FPM
        // does: otherwise an experiment that was switched off goes on
        $this->abTesting->experiments()->reset();

        $visit = new Visit(
            request: $request,
            cookies: $this->cookies,
            subjectCookieName: $this->subjectCookieName,
            assignmentCookie: $this->assignmentCookie,
            sharedStore: $this->abTesting->store(),
            contextProvider: $this->context,
            userIdProvider: $this->userId,
            consentPolicy: $this->consent,
            transferOnSignIn: $this->transferOnSignIn,
        );
        $response = $handler->handle(
            $request->withAttribute(Experiments::class, new Experiments($this->abTesting, $visit)),
        );

        foreach ($visit->close() as $cookie) {
            $response = $response->withAddedHeader('Set-Cookie', $cookie);
        }

        return $response;
    }
}
