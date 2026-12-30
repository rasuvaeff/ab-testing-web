<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web\Internal;

use Psr\Http\Message\ServerRequestInterface;
use Rasuvaeff\AbTesting\AssignmentContext;
use Rasuvaeff\AbTesting\AssignmentStore;
use Rasuvaeff\AbTesting\TransferableAssignmentStore;
use Rasuvaeff\AbTesting\Web\AssignmentCookie;
use Rasuvaeff\AbTesting\Web\ConsentPolicy;
use Rasuvaeff\AbTesting\Web\ContextProvider;
use Rasuvaeff\AbTesting\Web\CookieSettings;
use Rasuvaeff\AbTesting\Web\UserIdProvider;

/**
 * Who is asking, for the time of one request. Everything is found out on the
 * first question, so a page without experiments issues no id and sets no
 * cookie.
 *
 * @internal
 */
final class Visit
{
    private ?bool $consent = null;

    private bool $identified = false;

    private ?string $subjectId = null;

    private ?AssignmentContext $context = null;

    private ?CookieAssignmentStore $cookieStore = null;

    /** `Set-Cookie` header of the subject cookie, when it changes */
    private ?string $subjectHeader = null;

    private bool $closed = false;

    public function __construct(
        private readonly ServerRequestInterface $request,
        private readonly CookieSettings $cookies,
        private readonly SubjectCookie $subjectCookie,
        private readonly ?AssignmentCookie $assignmentCookie,
        private readonly ?AssignmentStore $sharedStore,
        private readonly ?ContextProvider $contextProvider,
        private readonly ?UserIdProvider $userIdProvider,
        private readonly ?ConsentPolicy $consentPolicy,
        private readonly ?TransferableAssignmentStore $transferTo,
    ) {}

    /**
     * Null when there is nobody to remember.
     */
    public function subjectId(): ?string
    {
        if (!$this->identified) {
            $this->subjectId = $this->identify();
            $this->identified = true;
        }

        return $this->subjectId;
    }

    public function context(): AssignmentContext
    {
        return $this->context ??= $this->contextProvider?->getContext($this->request) ?? new AssignmentContext();
    }

    public function store(): ?AssignmentStore
    {
        if (!$this->assignmentCookie instanceof AssignmentCookie || !$this->hasConsent()) {
            return $this->sharedStore;
        }

        return $this->cookieStore ??= $this->assignmentCookie->open($this->cookie($this->assignmentCookie->name));
    }

    public function hasConsent(): bool
    {
        return $this->consent ??= $this->consentPolicy?->allowsCookies($this->request) ?? true;
    }

    /**
     * Ends the visit: whatever is asked after this can no longer reach the browser.
     *
     * Without consent the cookies the request brought are removed, and that is the
     * one case where a page that asked for no experiment gets a `Set-Cookie`.
     *
     * @return array<int, string> `Set-Cookie` headers
     */
    public function close(): array
    {
        $this->closed = true;
        $names = [$this->subjectCookie->name, ...($this->assignmentCookie instanceof AssignmentCookie ? [$this->assignmentCookie->name] : [])];
        $present = array_filter($names, fn(string $name): bool => $this->cookie($name) !== null);

        if ($present !== [] && !$this->hasConsent()) {
            return array_map($this->cookies->remove(...), $present);
        }

        $assignments = $this->cookieStore?->value();

        return array_filter([
            $this->subjectHeader,
            $assignments !== null && $this->assignmentCookie instanceof AssignmentCookie
                ? $this->cookies->set($this->assignmentCookie->name, $assignments)
                : null,
        ]);
    }

    private function identify(): ?string
    {
        $visitorId = $this->visitorId();
        $userId = $this->userIdProvider?->getUserId($this->request);

        if ($userId === null) {
            return $visitorId ?? $this->issueVisitorId();
        }

        if ($this->transferTo instanceof TransferableAssignmentStore && $visitorId !== null) {
            $this->transferTo->transfer($visitorId, $userId);
            // once: without the id nobody who signs in here later can take the
            // same assignments again
            $this->subjectHeader = $this->cookies->remove($this->subjectCookie->name);
        }

        return $userId;
    }

    /**
     * Only an id that was issued here: the cookie is under the control of the
     * browser, and whatever is accepted here goes into the events and, on
     * sign-in, takes the assignments of that id.
     */
    private function visitorId(): ?string
    {
        $value = $this->cookie($this->subjectCookie->name);

        return $value !== null && $this->hasConsent() ? $this->subjectCookie->read($value) : null;
    }

    /**
     * No id once the headers are gone, as when a template is rendered after the
     * middleware: the browser would never learn it, and the next page would be
     * a new participant.
     */
    private function issueVisitorId(): ?string
    {
        if ($this->closed || !$this->hasConsent()) {
            return null;
        }

        $id = bin2hex(random_bytes(16));
        $this->subjectHeader = $this->cookies->set($this->subjectCookie->name, $this->subjectCookie->write($id));

        return $id;
    }

    private function cookie(string $name): ?string
    {
        $cookies = $this->request->getCookieParams();

        return isset($cookies[$name]) && \is_string($cookies[$name]) ? $cookies[$name] : null;
    }
}
