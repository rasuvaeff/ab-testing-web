<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web\Tests\Internal;

use InvalidArgumentException;
use Rasuvaeff\AbTesting\StoredAssignment;
use Rasuvaeff\AbTesting\Web\AssignmentCookie;
use Rasuvaeff\AbTesting\Web\Internal\CookieAssignmentStore;
use Rasuvaeff\AbTesting\Web\Internal\CookieName;
use Rasuvaeff\AbTesting\Web\ValueSigner;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(CookieAssignmentStore::class)]
#[Covers(AssignmentCookie::class)]
#[Covers(CookieName::class)]
final class CookieAssignmentStoreTest
{
    private const string KEY = 'key-one-key-one-key-one-key-one-';

    public function isEmptyAndUnchangedWithoutACookie(): void
    {
        $store = $this->open(null);

        Assert::null($store->get('checkout', 'user-1'));
        Assert::null($store->value());
    }

    /**
     * Against a value computed without this code, see fixtures/generate.py.
     */
    public function readsAndWritesTheReferenceValue(): void
    {
        $reference = json_decode(
            (string) file_get_contents(__DIR__ . '/../../fixtures/signed-values.json'),
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );
        ['subject' => $subject, 'document' => $document, 'signed' => $signed, 'name' => $name] = $reference['cookie'];
        $cookie = new AssignmentCookie(new ValueSigner([$reference['keys']['current']]), $name);
        $read = $cookie->open($signed);
        $written = $cookie->open(null);

        foreach ($document['x'] as [$experiment, $variant, $saltFingerprint, $allocationId]) {
            $assignment = new StoredAssignment($variant, $saltFingerprint, $allocationId);

            Assert::equals($read->get($experiment, $subject), $assignment);
            $written->put($experiment, $subject, $assignment);
        }

        Assert::same($written->value(), $signed);
        Assert::null($read->value());
    }

    /**
     * T2.
     */
    public function belongsToOneSubject(): void
    {
        $store = $this->open($this->written(['checkout' => 'green', 'pricing' => 'new'], 'user-1'));

        Assert::same($store->get('checkout', 'user-1')?->variant, 'green');
        Assert::null($store->get('checkout', 'user-2'));

        $store->put('checkout', 'user-2', $this->assignment('control'));

        Assert::same($store->get('checkout', 'user-2')?->variant, 'control');
        Assert::null($store->get('checkout', 'user-1'));

        $next = $this->open($store->value());

        Assert::same($next->get('checkout', 'user-2')?->variant, 'control');
        Assert::null($next->get('pricing', 'user-2'));
    }

    public function changesHandsAsAWhole(): void
    {
        $store = $this->open($this->written(['checkout' => 'green'], 'visitor'));
        $store->transfer('visitor', 'user-1');
        $next = $this->open($store->value());

        Assert::same($next->get('checkout', 'user-1')?->variant, 'green');
        Assert::null($next->get('checkout', 'visitor'));
    }

    public function doesNotChangeHandsForAStranger(): void
    {
        $store = $this->open($this->written(['checkout' => 'green'], 'user-1'));
        $store->transfer('visitor', 'user-2');

        Assert::null($store->get('checkout', 'user-2'));
        Assert::same($store->get('checkout', 'user-1')?->variant, 'green');
        Assert::null($store->value());
    }

    public function transferToNobodyOutOfAnEmptyCookieChangesNothing(): void
    {
        $store = $this->open(null);
        $store->transfer('visitor', 'user-1');

        Assert::null($store->value());
    }

    #[DataProvider('foreignProvider')]
    public function ignoresACookieThatIsNotOurs(string $value): void
    {
        $store = $this->open($value);

        Assert::null($store->get('checkout', 'user-1'));
        Assert::null($store->value());
    }

    public static function foreignProvider(): iterable
    {
        $signer = new ValueSigner([self::KEY]);
        $entry = ['checkout', 'green', 'salt', 'allocation'];
        $subject = substr(hash('sha256', 'user-1'), 0, 16);
        $sign = static fn(mixed $document, string $purpose = 'ab-testing.assignments.v1:ab_variants'): string
            => $signer->sign($purpose, json_encode($document, JSON_THROW_ON_ERROR));

        yield 'nonsense' => ['nonsense'];
        yield 'of another name' => [$sign(['s' => $subject, 'x' => [$entry]], 'ab-testing.assignments.v1:other')];
        yield 'a receipt' => [$sign(['s' => $subject, 'x' => [$entry]], 'ab-testing.receipt.v1')];
        yield 'not JSON' => [$signer->sign('ab-testing.assignments.v1:ab_variants', '{')];
        yield 'a string' => [$sign('x')];
        yield 'no subject' => [$sign(['x' => [$entry]])];
        yield 'no entries' => [$sign(['s' => $subject])];
        yield 'subject as a number' => [$sign(['s' => 7, 'x' => [$entry]])];
        yield 'entries as a string' => [$sign(['s' => $subject, 'x' => 'checkout'])];
        yield 'entry as a string' => [$sign(['s' => $subject, 'x' => ['checkout']])];
        yield 'entry too short' => [$sign(['s' => $subject, 'x' => [['checkout', 'green', 'salt']]])];
        yield 'entry too long' => [$sign(['s' => $subject, 'x' => [[...$entry, 'more']]])];
        yield 'entry with a number' => [$sign(['s' => $subject, 'x' => [['checkout', 'green', 'salt', 7]]])];
        yield 'entry as a map' => [$sign(['s' => $subject, 'x' => [['e' => 'checkout', 'v' => 'green', 's' => 'salt', 'a' => 'b']]])];
    }

    public function keepsTheGoodEntriesNextToABrokenOne(): void
    {
        $value = (new ValueSigner([self::KEY]))->sign('ab-testing.assignments.v1:ab_variants', json_encode([
            's' => substr(hash('sha256', 'user-1'), 0, 16),
            'x' => [['broken'], ['checkout', 'green', 'salt', 'allocation']],
        ], JSON_THROW_ON_ERROR));

        Assert::same($this->open($value)->get('checkout', 'user-1')?->variant, 'green');
    }

    /**
     * Whatever the names, the cookie fits a browser and what goes is the oldest.
     *
     * @param non-empty-list<string> $experiments
     */
    #[Property(runs: 100)]
    public function fitsABrowserAndForgetsTheOldestFirst(array $experiments, string $variant): void
    {
        $store = $this->open(null);

        foreach ($experiments as $experiment) {
            $store->put($experiment, 'user-1', $this->assignment($variant));
        }

        $value = (string) $store->value();
        $next = $this->open($value);
        $kept = array_values(array_filter($experiments, static fn(string $name): bool => $next->get($name, 'user-1') instanceof \Rasuvaeff\AbTesting\StoredAssignment));

        Classify::cover(\count($kept) < \count($experiments), 'some had to go', 10.0);
        Classify::cover(\count($kept) === \count($experiments), 'all fit', 10.0);

        Assert::true(\strlen($value) <= 3800);
        Assert::same($kept, \array_slice($experiments, -\count($kept)));
        // nothing is dropped without need: one more of the longest entries would not fit
        Assert::true(\count($kept) === \count($experiments) || \strlen($value) > 3800 - 250);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function fitsABrowserAndForgetsTheOldestFirstGenerators(): array
    {
        return [
            'experiments' => Gen::uniqueArrayOf(
                Gen::stringFrom('abcdefghij', minLength: 4, maxLength: 64),
                minSize: 1,
                maxSize: 60,
            ),
            'variant' => Gen::stringFrom('abc', minLength: 1, maxLength: 64),
        ];
    }

    public function usesTheRoomToTheLastByte(): void
    {
        $write = function (int $length): string {
            $store = $this->open(null);
            $store->put('checkout', 'user-1', $this->assignment(str_repeat('v', $length)));

            return (string) $store->value();
        };
        // 3756 characters of the document, a dot, 43 characters of the signature
        $fits = 1 + intdiv(3756 * 3, 4) - \strlen(base64_decode(explode('.', $write(1))[0], strict: false));

        Assert::same(\strlen($write($fits)), 3800);
        Assert::notNull($this->open($write($fits))->get('checkout', 'user-1'));
        Assert::null($this->open($write($fits + 1))->get('checkout', 'user-1'));
    }

    public function anExperimentStoredAgainBecomesTheNewest(): void
    {
        $store = $this->open(null);
        $name = static fn(int $n): string => str_pad('e' . $n, 64, 'x');

        foreach ([...range(1, 10), 1, ...range(11, 24)] as $n) {
            $store->put($name($n), 'user-1', $this->assignment(str_repeat('v', 64)));
        }

        $next = $this->open($store->value());

        Assert::null($next->get($name(5), 'user-1'));
        Assert::notNull($next->get($name(1), 'user-1'));
    }

    #[DataProvider('invalidNameProvider')]
    public function rejectsACookieName(string $name): void
    {
        Expect::exception(InvalidArgumentException::class)
            ->withMessage(sprintf('Invalid cookie name "%s": letters, digits, "_" and "-" only', $name));

        new AssignmentCookie(new ValueSigner([self::KEY]), $name);
    }

    public static function invalidNameProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'dot, which PHP turns into an underscore' => ['ab.variants'];
        yield 'separator' => ['ab=variants'];
        yield 'trailing newline' => ["ab_variants\n"];
        yield 'leading space' => [' ab_variants'];
    }

    /**
     * @param array<string, string> $variants
     */
    private function written(array $variants, string $subject): string
    {
        $store = $this->open(null);

        foreach ($variants as $experiment => $variant) {
            $store->put($experiment, $subject, $this->assignment($variant));
        }

        return (string) $store->value();
    }

    private function open(?string $value): CookieAssignmentStore
    {
        return (new AssignmentCookie(new ValueSigner([self::KEY])))->open($value);
    }

    private function assignment(string $variant): StoredAssignment
    {
        return new StoredAssignment(variant: $variant, saltFingerprint: '0123456789abcdef', allocationId: 'fedcba9876543210');
    }
}
