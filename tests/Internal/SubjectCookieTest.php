<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web\Tests\Internal;

use InvalidArgumentException;
use Rasuvaeff\AbTesting\Web\Internal\SubjectCookie;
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
#[Covers(SubjectCookie::class)]
final class SubjectCookieTest
{
    private const string KEY = 'key-one-key-one-key-one-key-one-';

    private const string ID = '0123456789abcdef0123456789abcdef';

    private const string PURPOSE = 'ab-testing.subject.v1:ab_id';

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
        ['name' => $name, 'document' => $document, 'signed' => $signed, 'signedWithOldKey' => $old] = $reference['subjectCookie'];
        $cookie = new SubjectCookie(new ValueSigner([$reference['keys']['current'], $reference['keys']['old']]), $name);

        Assert::same($cookie->name, 'ab_id');
        Assert::same($cookie->write($document['id']), $signed);
        Assert::same($cookie->read($signed), $document['id']);
        Assert::same($cookie->read($old), $document['id']);
    }

    /**
     * Even a signed document gives back only an id of the form that is issued.
     */
    #[Property(runs: 200)]
    public function givesBackAnIdOfTheIssuedFormOnly(string $id): void
    {
        $cookie = $this->cookie();
        $issued = preg_match('/^[0-9a-f]{32}\z/', $id) === 1;

        Classify::cover($issued, 'of the issued form', 20.0);
        Classify::cover(!$issued, 'of another form', 20.0);

        Assert::same($cookie->read($cookie->write($id)), $issued ? $id : null);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function givesBackAnIdOfTheIssuedFormOnlyGenerators(): array
    {
        return ['id' => Gen::frequency([
            [1, Gen::regex('[0-9a-f]{32}')],
            [1, Gen::stringFrom("0123456789abcdefAFg-\n", minLength: 30, maxLength: 34)],
        ])];
    }

    public static function givesBackAnIdOfTheIssuedFormOnlyExamples(): iterable
    {
        yield 'issued' => [self::ID];
        yield 'empty' => [''];
        yield 'one short' => [substr(self::ID, 1)];
        yield 'one long' => [self::ID . '0'];
        yield 'upper case' => [strtoupper(self::ID)];
        yield 'trailing newline' => [self::ID . "\n"];
        yield 'a user id' => ['user-1'];
    }

    /**
     * Whatever is not a value written here is as good as absent, never an error.
     */
    #[DataProvider('foreignProvider')]
    public function takesNoIdItDidNotWrite(string $value): void
    {
        Assert::null($this->cookie()->read($value));
    }

    public static function foreignProvider(): iterable
    {
        $signer = new ValueSigner([self::KEY]);
        $sign = static fn(mixed $document, string $purpose = self::PURPOSE): string
            => $signer->sign($purpose, json_encode($document, JSON_THROW_ON_ERROR));

        yield 'empty' => [''];
        yield 'the id alone, as before the cookie was signed' => [self::ID];
        yield 'of another key' => [(new ValueSigner([str_repeat('k', 32)]))->sign(self::PURPOSE, '{"id":"' . self::ID . '"}')];
        yield 'of another name' => [$sign(['id' => self::ID], 'ab-testing.subject.v1:visitor')];
        yield 'without a name' => [$sign(['id' => self::ID], 'ab-testing.subject.v1:')];
        yield 'an assignment cookie' => [$sign(['id' => self::ID], 'ab-testing.assignments.v1:ab_id')];
        yield 'a receipt' => [$sign(['id' => self::ID], 'ab-testing.receipt.v1')];
        yield 'not JSON' => [$signer->sign(self::PURPOSE, '{')];
        yield 'null' => [$sign(null)];
        yield 'the id as the whole document' => [$sign(self::ID)];
        yield 'a list' => [$sign([self::ID])];
        yield 'no id' => [$sign(['s' => self::ID])];
        yield 'id as a number' => [$sign(['id' => 7])];
        yield 'id as a list' => [$sign(['id' => [self::ID]])];
        yield 'id of a user' => [$sign(['id' => 'user-1'])];
        yield 'id too short' => [$sign(['id' => substr(self::ID, 1)])];
        yield 'id too long' => [$sign(['id' => self::ID . '0'])];
        yield 'id in upper case' => [$sign(['id' => strtoupper(self::ID)])];
        yield 'id with a trailing newline' => [$sign(['id' => self::ID . "\n"])];
        yield 'id after something else' => [$sign(['id' => 'x' . self::ID])];
    }

    #[DataProvider('invalidNameProvider')]
    public function rejectsACookieName(string $name): void
    {
        Expect::exception(InvalidArgumentException::class)
            ->withMessage(sprintf('Invalid cookie name "%s": letters, digits, "_" and "-" only', $name));

        new SubjectCookie(new ValueSigner([self::KEY]), $name);
    }

    public static function invalidNameProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'dot, which PHP turns into an underscore' => ['ab.id'];
        yield 'trailing newline' => ["ab_id\n"];
    }

    private function cookie(): SubjectCookie
    {
        return new SubjectCookie(new ValueSigner([self::KEY]), 'ab_id');
    }
}
