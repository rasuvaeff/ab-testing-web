<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use Rasuvaeff\AbTesting\Event\AssignmentReceipt;
use Rasuvaeff\AbTesting\Web\ReceiptCodec;
use Rasuvaeff\AbTesting\Web\Tests\Support\FrozenClock;
use Rasuvaeff\AbTesting\Web\ValueSigner;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(ReceiptCodec::class)]
#[Covers(ValueSigner::class)]
final class ReceiptCodecTest
{
    private const string KEY = 'key-one-key-one-key-one-key-one-';

    private array $reference;

    private AssignmentReceipt $receipt;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->reference = json_decode(
            (string) file_get_contents(__DIR__ . '/../fixtures/signed-values.json'),
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );
        $this->receipt = AssignmentReceipt::fromArray($this->reference['receipt']['data']);
    }

    /**
     * Against a value computed without this code, see fixtures/generate.py.
     */
    public function writesTheReferenceValue(): void
    {
        $keys = $this->reference['keys'];
        $codec = $this->codec(keys: [$keys['current'], $keys['old']]);

        Assert::same($codec->encode($this->receipt), $this->reference['receipt']['signed']);
        Assert::equals($codec->decode($this->reference['receipt']['signed']), $this->receipt);
        Assert::equals($codec->decode($this->reference['receipt']['signedWithOldKey']), $this->receipt);
    }

    /**
     * T7.
     */
    #[DataProvider('ageProvider')]
    public function acceptsAReceiptUntilItIsTooOld(string $now, bool $accepted): void
    {
        $signed = $this->codec()->encode($this->receipt);

        Assert::same($this->codec(now: $now, maxAge: 60)->decode($signed) instanceof \Rasuvaeff\AbTesting\Event\AssignmentReceipt, $accepted);
    }

    public static function ageProvider(): iterable
    {
        // exposed at 2025-12-31 23:59:59.999
        yield 'at once' => ['2025-12-31 23:59:59.999 UTC', true];
        yield 'the last second' => ['2026-01-01 00:00:59.999 UTC', true];
        yield 'one second later' => ['2026-01-01 00:01:00.000 UTC', false];
        yield 'years later' => ['2030-01-01 UTC', false];
        yield 'a clock that is behind' => ['2025-12-31 23:54:59 UTC', true];
        yield 'from the future' => ['2025-12-31 23:54:58 UTC', false];
    }

    public function acceptsAReceiptForThirtyDaysByDefault(): void
    {
        $codec = static fn(string $now): ReceiptCodec => new ReceiptCodec(
            signer: new ValueSigner([self::KEY]),
            clock: new FrozenClock(new DateTimeImmutable($now)),
        );
        $signed = $codec('2026-01-01 UTC')->encode($this->receipt);

        Assert::notNull($codec('2026-01-30 23:59:59 UTC')->decode($signed));
        Assert::null($codec('2026-01-31 00:00:00 UTC')->decode($signed));
    }

    public function usesTheTimeOfTheMachineByDefault(): void
    {
        $codec = new ReceiptCodec(new ValueSigner([self::KEY]), maxAge: 1);

        Assert::null($codec->decode($codec->encode($this->receipt)));
    }

    #[DataProvider('documentProvider')]
    public function refusesADocumentThatIsNotAReceipt(string $document): void
    {
        $signed = (new ValueSigner([self::KEY]))->sign('ab-testing.receipt.v1', $document);

        Assert::null($this->codec()->decode($signed));
    }

    public static function documentProvider(): iterable
    {
        $receipt = [
            'a' => '0f236977b38e5489', 'at' => 1767225599999, 'e' => 'checkout', 'id' => 'event-1',
            'r' => 'assigned', 's' => 'subject-1', 'src' => 'computed', 'v' => 'green',
        ];
        $with = static fn(array $fields): string => json_encode($fields + $receipt, JSON_THROW_ON_ERROR);

        yield 'not JSON' => ['{'];
        yield 'null' => ['null'];
        yield 'a string' => ['"receipt"'];
        yield 'an empty object' => ['{}'];
        yield 'nested deeper than a parser goes' => [str_repeat('[', 600) . str_repeat(']', 600)];
        // what the core says to each of these is its own matter; here it is no receipt
        yield 'a time in microseconds' => [$with(['at' => 1767225599999000])];
        yield 'a time in the year 10000' => [$with(['at' => 253402300800000])];
        yield 'a time no calendar has' => [$with(['at' => PHP_INT_MAX])];
        yield 'a time as a text' => [$with(['at' => '1767225599999'])];
        yield 'a reason nobody gives' => [$with(['r' => 'whatever'])];
        yield 'a subject longer than an id' => [$with(['s' => str_repeat('s', 191)])];
    }

    public function takesAReceiptWithAFieldItDoesNotKnow(): void
    {
        $signed = (new ValueSigner([self::KEY]))->sign(
            'ab-testing.receipt.v1',
            json_encode($this->receipt->toArray() + ['x' => 1], JSON_THROW_ON_ERROR),
        );

        Assert::equals($this->codec()->decode($signed), $this->receipt);
    }

    public function refusesAValueSignedForSomethingElse(): void
    {
        $document = json_encode($this->receipt->toArray(), JSON_THROW_ON_ERROR);
        $cookie = (new ValueSigner([self::KEY]))->sign('ab-testing.assignments.v1:ab_variants', $document);

        Assert::null($this->codec()->decode($cookie));
        Assert::null($this->codec()->decode('nonsense'));
    }

    public function rejectsAnImpossibleMaxAge(): void
    {
        Expect::exception(InvalidArgumentException::class)->withMessage('Receipt max age must be at least 1 second, got 0');

        $this->codec(maxAge: 0);
    }

    private function codec(array $keys = [self::KEY], string $now = '2026-01-01 UTC', int $maxAge = 3600): ReceiptCodec
    {
        return new ReceiptCodec(
            signer: new ValueSigner($keys),
            maxAge: $maxAge,
            clock: new FrozenClock(new DateTimeImmutable($now)),
        );
    }
}
