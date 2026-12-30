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
use Rasuvaeff\AbTesting\Web\Internal\SubjectCookie;
use Rasuvaeff\AbTesting\Web\Internal\Visit;

/**
 * Puts {@see Experiments} into the request and writes the cookies into the
 * response. Run it after what the providers need: authentication, routing.
 *
 * A page that asks for no experiment gets no id and no cookie. The one exception
 * is a visitor who did not allow cookies and still sends ours: they are removed,
 * whatever the page.
 *
 * The middleware adds no cache headers: keep a response that depends on a
 * variant out of shared caches yourself.
 *
 * @api
 */
final readonly class AbTestingMiddleware implements MiddlewareInterface
{
    private SubjectCookie $subjectCookie;

    private ?TransferableAssignmentStore $transferTo;

    /**
     * @param ValueSigner $signer signs the subject cookie: only an id issued here is taken back
     * @param ?AssignmentCookie $assignmentCookie keeps variants in place when the weights change.
     *     Null uses the store of `$abTesting`, when it has one
     * @param CookieSettings $cookies of both cookies
     * @param ?ContextProvider $context null gives targeting an empty context
     * @param ?UserIdProvider $userId null knows every visitor by the cookie, signed in or not
     * @param ?ConsentPolicy $consent null means cookies are allowed
     * @param bool $transferOnSignIn a visitor who signs in keeps the variants seen as a guest.
     *     Needs a `$userId` and a {@see TransferableAssignmentStore} in `$abTesting`, shared by
     *     all requests: a cookie cannot keep the variants of a user. By default a user is
     *     drawn as the user, the same on every device
     *
     * @throws InvalidArgumentException when the parameters do not go together
     */
    public function __construct(
        private AbTesting $abTesting,
        ValueSigner $signer,
        private ?AssignmentCookie $assignmentCookie = null,
        private CookieSettings $cookies = new CookieSettings(),
        private ?ContextProvider $context = null,
        private ?UserIdProvider $userId = null,
        private ?ConsentPolicy $consent = null,
        bool $transferOnSignIn = false,
        string $subjectCookieName = 'ab_id',
    ) {
        $this->subjectCookie = new SubjectCookie($signer, $subjectCookieName);

        if ($assignmentCookie instanceof AssignmentCookie && $subjectCookieName === $assignmentCookie->name) {
            throw new InvalidArgumentException(sprintf('Both cookies are named "%s"', $subjectCookieName));
        }

        $this->transferTo = $transferOnSignIn ? $this->sharedStore() : null;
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
            subjectCookie: $this->subjectCookie,
            assignmentCookie: $this->assignmentCookie,
            sharedStore: $this->abTesting->store(),
            contextProvider: $this->context,
            userIdProvider: $this->userId,
            consentPolicy: $this->consent,
            transferTo: $this->transferTo,
        );
        $response = $handler->handle(
            $request->withAttribute(Experiments::class, new Experiments($this->abTesting, $visit)),
        );

        foreach ($visit->close() as $cookie) {
            $response = $response->withAddedHeader('Set-Cookie', $cookie);
        }

        return $response;
    }

    /**
     * Where the variants of a guest go on sign-in. An assignment cookie is no such
     * place: it holds one subject, the next page as a guest draws for a new id and
     * overwrites it, and the next sign-in would give the user that guest's variants.
     */
    private function sharedStore(): TransferableAssignmentStore
    {
        if (!$this->userId instanceof UserIdProvider) {
            throw new InvalidArgumentException('Transfer on sign-in needs a UserIdProvider');
        }

        if ($this->assignmentCookie instanceof AssignmentCookie) {
            throw new InvalidArgumentException(
                'Transfer on sign-in does not work with an AssignmentCookie, which cannot keep the variants of a user: '
                . 'remove it and give AbTesting a store that implements TransferableAssignmentStore',
            );
        }

        $store = $this->abTesting->store();

        return $store instanceof TransferableAssignmentStore ? $store : throw new InvalidArgumentException(
            'Transfer on sign-in needs a store shared by all requests: '
            . 'give AbTesting a store that implements TransferableAssignmentStore',
        );
    }
}
