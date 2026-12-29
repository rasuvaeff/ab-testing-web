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
    private const string ID_PATTERN = '/^[0-9a-f]{32}\z/';

    private ?bool $consent = null;

    private bool $identified = false;

    private ?string $subjectId = null;

    private ?AssignmentContext $context = null;

    private ?CookieAssignmentStore $cookieStore = null;

    /** `Set-Cookie` header of the subject cookie, when it changes */
    private ?string $subjectCookie = null;

    private bool $closed = false;

    public function __construct(
        private readonly ServerRequestInterface $request,
        private readonly CookieSettings $cookies,
        private readonly string $subjectCookieName,
        private readonly ?AssignmentCookie $assignmentCookie,
        private readonly ?AssignmentStore $sharedStore,
        private readonly ?ContextProvider $contextProvider,
        private readonly ?UserIdProvider $userIdProvider,
        private readonly ?ConsentPolicy $consentPolicy,
        private readonly bool $transferOnSignIn,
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

    /**
     * Ends the visit: whatever is asked after this can no longer reach the browser.
     *
     * @return array<int, string> `Set-Cookie` headers
     */
    public function close(): array
    {
        $this->closed = true;
        $names = [$this->subjectCookieName, ...($this->assignmentCookie instanceof AssignmentCookie ? [$this->assignmentCookie->name] : [])];
        $present = array_filter($names, fn(string $name): bool => $this->cookie($name) !== null);

        if ($present !== [] && !$this->hasConsent()) {
            return array_map($this->cookies->remove(...), $present);
        }

        $assignments = $this->cookieStore?->value();

        return array_filter([
            $this->subjectCookie,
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

        if ($this->transferOnSignIn && $visitorId !== null) {
            $store = $this->store();

            if ($store instanceof TransferableAssignmentStore) {
                $store->transfer($visitorId, $userId);
            }

            // once: without the id nobody who signs in here later can take the
            // same assignments again
            $this->subjectCookie = $this->cookies->remove($this->subjectCookieName);
        }

        return $userId;
    }

    /**
     * Only an id of our own format: the cookie is under the control of the
     * browser, and whatever is accepted here goes into the events.
     */
    private function visitorId(): ?string
    {
        $value = $this->cookie($this->subjectCookieName);

        return $value !== null && preg_match(self::ID_PATTERN, $value) === 1 && $this->hasConsent() ? $value : null;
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
        $this->subjectCookie = $this->cookies->set($this->subjectCookieName, $id);

        return $id;
    }

    private function hasConsent(): bool
    {
        return $this->consent ??= $this->consentPolicy?->allowsCookies($this->request) ?? true;
    }

    private function cookie(string $name): ?string
    {
        $cookies = $this->request->getCookieParams();

        return isset($cookies[$name]) && \is_string($cookies[$name]) ? $cookies[$name] : null;
    }
}
