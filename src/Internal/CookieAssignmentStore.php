<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web\Internal;

use Rasuvaeff\AbTesting\StoredAssignment;
use Rasuvaeff\AbTesting\TransferableAssignmentStore;
use Rasuvaeff\AbTesting\Web\ValueSigner;

/**
 * The assignments of one subject for the time of one request: read from the
 * cookie, written back when something has changed.
 *
 * Document: `{"s": fingerprint of the subject, "x": [[experiment, variant,
 * fingerprint of the salt, allocation id], …]}`, the oldest entry first.
 *
 * @internal
 */
final class CookieAssignmentStore implements TransferableAssignmentStore
{
    private const string PURPOSE = 'ab-testing.assignments.v1:';

    /** Browsers drop a cookie above 4096 bytes together with its name and attributes. */
    private const int MAX_VALUE_BYTES = 3800;

    /** Fingerprint of the subject the cookie belongs to, empty when it belongs to nobody */
    private string $subject = '';

    /** @var array<string, StoredAssignment> by experiment, the oldest first */
    private array $assignments = [];

    private bool $changed = false;

    public function __construct(
        private readonly ValueSigner $signer,
        private readonly string $cookieName,
        ?string $value,
    ) {
        $document = $value === null ? null : $signer->verify(self::PURPOSE . $cookieName, $value);

        if ($document !== null) {
            $this->restore((array) json_decode($document, associative: true));
        }
    }

    #[\Override]
    public function get(string $experiment, string $subjectId): ?StoredAssignment
    {
        return $this->belongsTo($subjectId) ? $this->assignments[$experiment] ?? null : null;
    }

    #[\Override]
    public function put(string $experiment, string $subjectId, StoredAssignment $assignment): void
    {
        if (!$this->belongsTo($subjectId)) {
            $this->subject = $this->fingerprint($subjectId);
            $this->assignments = [];
        }

        unset($this->assignments[$experiment]);
        $this->assignments[$experiment] = $assignment;
        $this->changed = true;
    }

    /**
     * The cookie has room for one subject, so it changes hands as a whole.
     */
    #[\Override]
    public function transfer(string $from, string $to): void
    {
        if ($this->belongsTo($from)) {
            $this->subject = $this->fingerprint($to);
            $this->changed = true;
        }
    }

    /**
     * New value of the cookie, null when nothing has changed.
     */
    public function value(): ?string
    {
        if (!$this->changed) {
            return null;
        }

        $entries = [];

        foreach ($this->assignments as $experiment => $assignment) {
            $entries[] = [$experiment, $assignment->variant, $assignment->saltFingerprint, $assignment->allocationId];
        }

        do {
            $value = $this->signer->sign(self::PURPOSE . $this->cookieName, json_encode(
                ['s' => $this->subject, 'x' => $entries],
                JSON_THROW_ON_ERROR,
            ));
            array_shift($entries);
        } while (\strlen($value) > self::MAX_VALUE_BYTES);

        return $value;
    }

    /**
     * The signature says who wrote the document, not which version did, so the
     * shape is checked anyway: an entry that does not fit is as good as absent.
     *
     * @param array<array-key, mixed> $document
     */
    private function restore(array $document): void
    {
        if (!isset($document['s'], $document['x']) || !\is_string($document['s']) || !\is_array($document['x'])) {
            return;
        }

        $this->subject = $document['s'];

        /** @var mixed $entry */
        foreach ($document['x'] as $entry) {
            if (!\is_array($entry) || \count(array_filter($entry, is_string(...))) !== 4 || !array_is_list($entry)) {
                continue;
            }

            /** @var array{string, string, string, string} $entry */
            [$experiment, $variant, $saltFingerprint, $allocationId] = $entry;
            $this->assignments[$experiment] = new StoredAssignment($variant, $saltFingerprint, $allocationId);
        }
    }

    private function belongsTo(string $subjectId): bool
    {
        return hash_equals($this->fingerprint($subjectId), $this->subject);
    }

    private function fingerprint(string $subjectId): string
    {
        return substr(hash('sha256', $subjectId), 0, 16);
    }
}
