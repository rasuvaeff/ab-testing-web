<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web;

use Exception;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Rasuvaeff\AbTesting\Event\AssignmentReceipt;
use Rasuvaeff\AbTesting\SystemClock;

/**
 * Turns the receipt of an exposure into a signed text and back: keep it next
 * to the order or put it into a form, and pass the decoded receipt to
 * `convert()` when the goal is reached.
 *
 * The text is a bearer token: whoever presents it converts for the subject
 * inside it. In a link it belongs only where the link is private to the
 * visitor, never in one people share.
 *
 * @api
 */
final readonly class ReceiptCodec
{
    private const string PURPOSE = 'ab-testing.receipt.v1';

    /** Seconds the clocks of two servers may differ by. */
    private const int CLOCK_SKEW = 300;

    private ClockInterface $clock;

    /**
     * @param int $maxAge seconds since the exposure during which a receipt is accepted;
     *     30 days by default. No shorter than the attribution window of the report
     */
    public function __construct(
        private ValueSigner $signer,
        private int $maxAge = 2_592_000,
        ?ClockInterface $clock = null,
    ) {
        if ($maxAge < 1) {
            throw new InvalidArgumentException(sprintf('Receipt max age must be at least 1 second, got %d', $maxAge));
        }

        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * @return non-empty-string
     */
    public function encode(AssignmentReceipt $receipt): string
    {
        return $this->signer->sign(self::PURPOSE, json_encode(
            $receipt->toArray(),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }

    /**
     * Null when the text is not a receipt signed by one of the keys, is too old,
     * or is dated more than five minutes ahead of the clock. That is an ordinary answer, not an error: a visitor may come back to
     * an old page. Fall back to the current assignment or record nothing.
     *
     * A receipt that is accepted says what its subject saw, not who brought it.
     */
    public function decode(string $signed): ?AssignmentReceipt
    {
        $document = $this->signer->verify(self::PURPOSE, $signed);

        if ($document === null) {
            return null;
        }

        // the signature says who wrote the document, not what is in it: whatever
        // a receipt cannot be made of is no receipt, and never an error
        try {
            $receipt = AssignmentReceipt::fromArray((array) json_decode($document, associative: true));
        } catch (Exception) {
            return null;
        }

        $age = $this->clock->now()->getTimestamp() - $receipt->exposedAt->getTimestamp();

        return $age <= $this->maxAge && $age >= -self::CLOCK_SKEW ? $receipt : null;
    }
}
