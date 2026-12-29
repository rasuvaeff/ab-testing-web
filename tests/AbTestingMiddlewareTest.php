<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web\Tests;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rasuvaeff\AbTesting\AbTesting;
use Rasuvaeff\AbTesting\Assignment;
use Rasuvaeff\AbTesting\AssignmentContext;
use Rasuvaeff\AbTesting\AssignmentSource;
use Rasuvaeff\AbTesting\AssignmentStore;
use Rasuvaeff\AbTesting\DecisionReason;
use Rasuvaeff\AbTesting\Event\ConversionValue;
use Rasuvaeff\AbTesting\Exception\UnknownExperimentException;
use Rasuvaeff\AbTesting\InMemoryAssignmentStore;
use Rasuvaeff\AbTesting\Web\AbTestingMiddleware;
use Rasuvaeff\AbTesting\Web\AssignmentCookie;
use Rasuvaeff\AbTesting\Web\CookieSettings;
use Rasuvaeff\AbTesting\Web\Experiments;
use Rasuvaeff\AbTesting\Web\Internal\Visit;
use Rasuvaeff\AbTesting\Web\Tests\Support\Browser;
use Rasuvaeff\AbTesting\Web\Tests\Support\MutableProvider;
use Rasuvaeff\AbTesting\Web\Tests\Support\Providers;
use Rasuvaeff\AbTesting\Web\Tests\Support\RecordingTracker;
use Rasuvaeff\AbTesting\Web\ValueSigner;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(AbTestingMiddleware::class)]
#[Covers(Experiments::class)]
#[Covers(Visit::class)]
final class AbTestingMiddlewareTest
{
    private const string KEY = 'key-one-key-one-key-one-key-one-';

    private MutableProvider $definitions;

    private RecordingTracker $tracker;

    private Providers $providers;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->definitions = new MutableProvider([
            'checkout' => ['variants' => ['control' => 50, 'green' => 50], 'fallbackVariant' => 'control'],
            'pricing' => ['variants' => ['old' => 50, 'new' => 50], 'fallbackVariant' => 'old'],
        ]);
        $this->tracker = new RecordingTracker();
        $this->providers = new Providers();
    }

    public function aPageWithoutExperimentsAsksNothingAndSetsNoCookie(): void
    {
        $browser = new Browser();
        $browser->open(
            new AbTestingMiddleware(
                abTesting: $this->abTesting(),
                assignmentCookie: $this->cookie(),
                context: $this->providers,
                userId: $this->providers,
                consent: $this->providers,
            ),
            static fn(): null => null,
        );

        Assert::same($browser->received, []);
        Assert::same([$this->providers->contextCalls, $this->providers->userCalls, $this->providers->consentCalls], [0, 0, 0]);
    }

    public function aNewVisitorGetsAnIdAndKeepsIt(): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware($this->abTesting());
        $subject = static fn(Experiments $experiments): ?string => $experiments->assign('checkout')->subjectId;

        $first = $browser->open($middleware, $subject);

        Assert::string((string) $first)->matchesRegex('/^[0-9a-f]{32}\z/');
        Assert::same($browser->received, [(new CookieSettings())->set('ab_id', (string) $first)]);

        Assert::same($browser->open($middleware, $subject), $first);
        Assert::same($browser->received, []);
        Assert::notSame((new Browser())->open($middleware, $subject), $first);
    }

    public function asksEachQuestionOncePerRequest(): void
    {
        (new Browser())->open(
            new AbTestingMiddleware(
                abTesting: $this->abTesting(),
                assignmentCookie: $this->cookie(),
                context: $this->providers,
                userId: $this->providers,
                consent: $this->providers,
            ),
            static function (Experiments $experiments): void {
                $experiments->assign('checkout');
                $experiments->assign('pricing');
                $experiments->subjectId();
                $experiments->context();
            },
        );

        Assert::same([$this->providers->contextCalls, $this->providers->userCalls, $this->providers->consentCalls], [1, 1, 1]);
    }

    /**
     * T3.
     */
    public function worksWithoutHttpsWhenToldSo(): void
    {
        $subject = static fn(Experiments $experiments): ?string => $experiments->assign('checkout')->subjectId;
        $plain = new Browser('http');
        $secure = new AbTestingMiddleware($this->abTesting());
        $local = new AbTestingMiddleware(
            abTesting: $this->abTesting(),
            assignmentCookie: $this->cookie(),
            cookies: new CookieSettings(secure: false),
        );

        Assert::notSame($plain->open($secure, $subject), $plain->open($secure, $subject));

        $first = $plain->open($local, $subject);

        Assert::same($plain->open($local, $subject), $first);
        Assert::same(array_keys($plain->cookies), ['ab_id', 'ab_variants']);
    }

    public function theVariantStaysWhenTheWeightsChange(): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware($this->abTesting(), $this->cookie());
        $assign = static fn(Experiments $experiments): Assignment => $experiments->assign('checkout');
        $before = $browser->open($middleware, $assign);
        $other = $before->variant === 'green' ? 'control' : 'green';

        $this->definitions->definitions['checkout']['variants'] = [$before->variant => 1, $other => 999_999];
        $after = $browser->open($middleware, $assign);

        Assert::same($after->variant, $before->variant);
        Assert::same($after->source, AssignmentSource::CarriedOver);
        Assert::notSame($after->allocationId, $before->allocationId);
    }

    /**
     * A worker serves many requests with one object.
     */
    public function anExperimentSwitchedOffIsOffFromTheNextRequest(): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware($this->abTesting());
        $reason = static fn(Experiments $experiments): DecisionReason => $experiments->assign('checkout')->reason;

        Assert::same($browser->open($middleware, $reason), DecisionReason::Assigned);

        $this->definitions->definitions['checkout']['enabled'] = false;

        Assert::same($browser->open($middleware, $reason), DecisionReason::FallbackDisabled);
    }

    /**
     * T2.
     */
    public function twoUsersOfOneBrowserDoNotShareVariants(): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware(
            abTesting: $this->abTesting(),
            assignmentCookie: $this->cookie(),
            userId: $this->providers,
        );
        $assign = static fn(Experiments $experiments): Assignment => $experiments->assign('checkout');
        [$green, $control] = [$this->userWith('green'), $this->userWith('control')];

        Assert::same($browser->open($middleware, $assign, ['X-User' => $green])->variant, 'green');

        $second = $browser->open($middleware, $assign, ['X-User' => $control]);

        Assert::same($second->variant, 'control');
        Assert::same($second->subjectId, $control);
        Assert::same($second->source, AssignmentSource::Computed);
        Assert::same(array_keys($browser->cookies), ['ab_variants']);
    }

    public function withoutAUserIdProviderTheBrowserIsTheSubject(): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware($this->abTesting());
        $subject = static fn(Experiments $experiments): ?string => $experiments->subjectId();

        Assert::same($browser->open($middleware, $subject), $browser->open($middleware, $subject, ['X-User' => 'user-1']));
    }

    #[DataProvider('storeProvider')]
    public function aVisitorKeepsTheVariantsAfterSigningIn(bool $inCookie): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware(
            abTesting: $this->abTesting($inCookie ? null : new InMemoryAssignmentStore()),
            assignmentCookie: $inCookie ? $this->cookie() : null,
            userId: $this->providers,
            transferOnSignIn: true,
        );
        $assign = static fn(Experiments $experiments): Assignment => $experiments->assign('checkout');

        $guest = $browser->open($middleware, $assign);
        $user = $this->userWith($guest->variant === 'green' ? 'control' : 'green');
        $signedIn = $browser->open($middleware, $assign, ['X-User' => $user]);

        Assert::same($signedIn->subjectId, $user);
        Assert::same($signedIn->variant, $guest->variant);
        Assert::same($signedIn->source, AssignmentSource::Store);
        Assert::false(isset($browser->cookies['ab_id']));
        Assert::same($browser->open($middleware, $assign, ['X-User' => $user])->variant, $guest->variant);

        // the next one to sign in here inherits nothing
        $next = $this->userWith($guest->variant === 'green' ? 'control' : 'green', after: $user);

        Assert::notSame($browser->open($middleware, $assign, ['X-User' => $next])->variant, $guest->variant);
    }

    public static function storeProvider(): iterable
    {
        yield 'cookie' => [true];
        yield 'shared store' => [false];
    }

    public function signingInWithoutTransferDrawsAgainAndKeepsTheVisitorId(): void
    {
        $browser = new Browser();
        $store = new InMemoryAssignmentStore();
        $middleware = new AbTestingMiddleware(abTesting: $this->abTesting($store), userId: $this->providers);
        $assign = static fn(Experiments $experiments): Assignment => $experiments->assign('checkout');

        $guest = $browser->open($middleware, $assign);
        $user = $this->userWith($guest->variant === 'green' ? 'control' : 'green');

        Assert::notSame($browser->open($middleware, $assign, ['X-User' => $user])->variant, $guest->variant);
        Assert::same($browser->received, []);
        Assert::same($browser->open($middleware, $assign)->subjectId, $guest->subjectId);
    }

    public function withoutConsentAGuestGetsTheFallbackAndLeavesNoTrace(): void
    {
        $browser = new Browser();
        $middleware = $this->withConsent();

        $browser->open($middleware, static function (Experiments $experiments): void {
            $assignment = $experiments->assign('checkout');

            Assert::same($assignment->reason, DecisionReason::FallbackNoSubject);
            Assert::same($assignment->variant, 'control');
            Assert::null($experiments->subjectId());
            Assert::null($experiments->expose($assignment));
            Assert::null($experiments->convert($assignment, 'purchase'));
        }, ['X-No-Cookies' => '1']);

        Assert::same($browser->received, []);
        Assert::same($this->tracker->exposures, []);
        Assert::same($this->tracker->conversions, []);
    }

    public function withdrawnConsentRemovesBothCookies(): void
    {
        $browser = new Browser();
        $middleware = $this->withConsent();
        $browser->open($middleware, static fn(Experiments $experiments): Assignment => $experiments->assign('checkout'));

        Assert::same(array_keys($browser->cookies), ['ab_id', 'ab_variants']);

        // even on a page without experiments
        $browser->open($middleware, static fn(): null => null, ['X-No-Cookies' => '1']);

        Assert::same($browser->received, [(new CookieSettings())->remove('ab_id'), (new CookieSettings())->remove('ab_variants')]);
        Assert::same($browser->cookies, []);
    }

    public function withoutConsentTheCookiesAreNotReadEither(): void
    {
        $browser = new Browser();
        $middleware = $this->withConsent();
        $assign = static fn(Experiments $experiments): Assignment => $experiments->assign('checkout');
        $browser->open($middleware, $assign);
        $signedIn = $browser->open($middleware, $assign, ['X-No-Cookies' => '1', 'X-User' => 'user-1']);

        Assert::same($signedIn->subjectId, 'user-1');
        Assert::same($signedIn->source, AssignmentSource::Computed);
        Assert::same($browser->cookies, []);
    }

    /**
     * What the browser sends goes into the events, so only an id of ours is taken.
     */
    #[DataProvider('foreignIdProvider')]
    public function replacesAnIdItDidNotIssue(mixed $value): void
    {
        $browser = new Browser();
        $browser->cookies = ['ab_id' => $value];
        $subject = $browser->open(
            new AbTestingMiddleware($this->abTesting()),
            static fn(Experiments $experiments): ?string => $experiments->subjectId(),
        );

        Assert::string((string) $subject)->matchesRegex('/^[0-9a-f]{32}\z/');
        Assert::notSame($subject, $value);
        Assert::same(\count($browser->received), 1);
    }

    public static function foreignIdProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'an email' => ['someone@example.com'];
        yield 'too short' => [str_repeat('a', 31)];
        yield 'too long' => [str_repeat('a', 33)];
        yield 'upper case' => [str_repeat('A', 32)];
        yield 'trailing newline' => [str_repeat('a', 32) . "\n"];
        yield 'an array, as ab_id[]=x gives' => [['x']];
    }

    public function targetingSeesTheContextOfTheRequest(): void
    {
        $this->definitions->definitions['checkout']['targeting'] = [
            'type' => 'attribute', 'attribute' => 'device', 'value' => 'mobile',
        ];
        $middleware = new AbTestingMiddleware(abTesting: $this->abTesting(), context: $this->providers);
        $reason = static fn(Experiments $experiments): DecisionReason => $experiments->assign('checkout')->reason;

        Assert::same((new Browser())->open($middleware, $reason, ['X-Device' => 'mobile']), DecisionReason::Assigned);
        Assert::same((new Browser())->open($middleware, $reason, ['X-Device' => 'desktop']), DecisionReason::FallbackTargetingMismatch);

        // given on the spot, it replaces the one of the request
        $context = new AssignmentContext(attributes: ['device' => 'mobile']);

        Assert::same(
            (new Browser())->open(
                $middleware,
                static fn(Experiments $experiments): array => [
                    $experiments->assign('checkout', context: $context)->reason,
                    $experiments->tryAssign('checkout', context: $context)?->reason,
                ],
                ['X-Device' => 'desktop'],
            ),
            [DecisionReason::Assigned, DecisionReason::Assigned],
        );
    }

    public function withoutAContextProviderTheContextIsEmpty(): void
    {
        $context = (new Browser())->open(
            new AbTestingMiddleware($this->abTesting()),
            static fn(Experiments $experiments): AssignmentContext => $experiments->context(),
        );

        Assert::equals($context, new AssignmentContext());
    }

    public function passesAForcedVariant(): void
    {
        $variants = (new Browser())->open(
            new AbTestingMiddleware($this->abTesting()),
            static fn(Experiments $experiments): array => [
                $experiments->assign('checkout', forcedVariant: 'green')->variant,
                $experiments->assign('checkout', 'control')->variant,
                $experiments->tryAssign('checkout', forcedVariant: 'green')?->variant,
                $experiments->tryAssign('checkout', 'control')?->variant,
            ],
        );

        Assert::same($variants, ['green', 'control', 'green', 'control']);
    }

    public function recordsAnExposureAndAConversionOfTheRequest(): void
    {
        $value = new ConversionValue(1999, 'EUR');
        $at = new DateTimeImmutable('2026-01-02 UTC');

        (new Browser())->open(
            new AbTestingMiddleware(abTesting: $this->abTesting(), context: $this->providers),
            static function (Experiments $experiments) use ($value, $at): void {
                $assignment = $experiments->assign('checkout');
                $exposure = $experiments->expose($assignment);

                Assert::notNull($exposure);
                $experiments->convert($assignment, 'signup');
                $experiments->convert(source: $exposure, goal: 'purchase', key: 'order-1', value: $value, occurredAt: $at);
                $experiments->convert($exposure->receipt(), 'visit');
                $experiments->convert($exposure->receipt(), 'visit', context: new AssignmentContext(environment: 'worker'));
                $experiments->convert($assignment, 'visit', context: new AssignmentContext(environment: 'worker'));
            },
        );

        Assert::same(\count($this->tracker->exposures), 1);
        [$signup, $purchase, $fromReceipt, $elsewhere, $overridden] = $this->tracker->conversions;

        Assert::same([$signup->goal, $signup->environment], ['signup', 'web']);
        Assert::same([$purchase->goal, $purchase->key, $purchase->value], ['purchase', 'order-1', $value]);
        Assert::equals($purchase->occurredAt, $at);
        Assert::same($purchase->exposureEventId, $this->tracker->exposures[0]->eventId);
        // a receipt knows no context, the request does
        Assert::same($fromReceipt->environment, 'web');
        Assert::same($elsewhere->environment, 'worker');
        Assert::same($overridden->environment, 'worker');
    }

    public function anExposureIsRecordedOncePerRequest(): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware($this->abTesting());
        $page = static function (Experiments $experiments): void {
            $experiments->expose($experiments->assign('checkout'));
            $experiments->expose($experiments->assign('checkout'));
        };

        $browser->open($middleware, $page);
        Assert::same(\count($this->tracker->exposures), 1);

        $browser->open($middleware, $page);
        Assert::same(\count($this->tracker->exposures), 2);
    }

    public function anUnknownExperimentIsNullOrAnError(): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware($this->abTesting());

        Assert::null($browser->open($middleware, static fn(Experiments $experiments): ?Assignment => $experiments->tryAssign('gone')));
        Assert::same($browser->received, []);

        Expect::exception(UnknownExperimentException::class);

        $browser->open($middleware, static fn(Experiments $experiments): Assignment => $experiments->assign('gone'));
    }

    /**
     * A template rendered after the middleware: the headers are gone.
     */
    public function issuesNoIdOnceTheResponseHasLeft(): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware($this->abTesting(), $this->cookie());
        $late = $browser->open($middleware, static fn(Experiments $experiments): Experiments => $experiments);

        Assert::same($late->assign('checkout')->reason, DecisionReason::FallbackNoSubject);

        // whoever came with an id is still known
        $id = $browser->open($middleware, static fn(Experiments $experiments): ?string => $experiments->subjectId());
        $late = $browser->open($middleware, static fn(Experiments $experiments): Experiments => $experiments);

        Assert::same($late->assign('checkout')->subjectId, $id);
    }

    public function keepsTheCookiesOfTheApplication(): void
    {
        $middleware = new AbTestingMiddleware($this->abTesting());
        $handler = new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                Experiments::of($request)->subjectId();

                return new Response(200, ['Set-Cookie' => 'session=1']);
            }
        };

        $cookies = $middleware->process(new ServerRequest('GET', '/'), $handler)->getHeader('Set-Cookie');

        Assert::same(\count($cookies), 2);
        Assert::same($cookies[0], 'session=1');
    }

    public function namesTheCookiesAsTold(): void
    {
        $browser = new Browser();
        $browser->open(
            new AbTestingMiddleware(
                abTesting: $this->abTesting(),
                assignmentCookie: new AssignmentCookie(new ValueSigner([self::KEY]), 'shop_variants'),
                subjectCookieName: 'shop_id',
            ),
            static fn(Experiments $experiments): Assignment => $experiments->assign('checkout'),
        );

        Assert::same(array_keys($browser->cookies), ['shop_id', 'shop_variants']);
    }

    public function saysThatTheMiddlewareIsMissing(): void
    {
        Expect::exception(LogicException::class)
            ->withMessage('No experiments in the request: AbTestingMiddleware must run before this handler');

        Experiments::of(new ServerRequest('GET', '/'));
    }

    /**
     * @param Closure(AbTesting, Providers): AbTestingMiddleware $create
     */
    #[DataProvider('invalidProvider')]
    public function rejects(Closure $create, string $message): void
    {
        Expect::exception(InvalidArgumentException::class)->withMessage($message);

        $create($this->abTesting(), $this->providers);
    }

    public static function invalidProvider(): iterable
    {
        yield 'cookie name' => [
            static fn(AbTesting $abTesting): AbTestingMiddleware => new AbTestingMiddleware($abTesting, subjectCookieName: 'ab.id'),
            'Invalid cookie name "ab.id": letters, digits, "_" and "-" only',
        ];
        yield 'one name for both' => [
            static fn(AbTesting $abTesting): AbTestingMiddleware => new AbTestingMiddleware(
                $abTesting,
                new AssignmentCookie(new ValueSigner([self::KEY]), 'ab_id'),
            ),
            'Both cookies are named "ab_id"',
        ];
        yield 'transfer without users' => [
            static fn(AbTesting $abTesting): AbTestingMiddleware => new AbTestingMiddleware(
                abTesting: $abTesting,
                assignmentCookie: new AssignmentCookie(new ValueSigner([self::KEY])),
                transferOnSignIn: true,
            ),
            'Transfer on sign-in needs a UserIdProvider',
        ];
        yield 'transfer without a store' => [
            static fn(AbTesting $abTesting, Providers $providers): AbTestingMiddleware => new AbTestingMiddleware(
                abTesting: $abTesting,
                userId: $providers,
                transferOnSignIn: true,
            ),
            'Transfer on sign-in needs an AssignmentCookie or a store that implements TransferableAssignmentStore',
        ];
    }

    private function withConsent(): AbTestingMiddleware
    {
        return new AbTestingMiddleware(
            abTesting: $this->abTesting(),
            assignmentCookie: $this->cookie(),
            userId: $this->providers,
            consent: $this->providers,
        );
    }

    private function abTesting(?AssignmentStore $store = null): AbTesting
    {
        return new AbTesting(experiments: $this->definitions, tracker: $this->tracker, store: $store);
    }

    private function cookie(): AssignmentCookie
    {
        return new AssignmentCookie(new ValueSigner([self::KEY]));
    }

    /**
     * A user whom the draw gives the variant.
     */
    private function userWith(string $variant, string $after = 'user-0'): string
    {
        $abTesting = $this->abTesting();
        $n = (int) substr($after, 5);

        do {
            $user = 'user-' . ++$n;
        } while ($abTesting->assign('checkout', $user)->variant !== $variant);

        return $user;
    }
}
