<?php

declare(strict_types=1);

/*
 * A shop on plain PSR-15, from the page to the refund. There is no server: the
 * script plays the browser and the payment provider, so you see the cookies and
 * the events.
 */

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;
use Rasuvaeff\AbTesting\AbTesting;
use Rasuvaeff\AbTesting\AssignmentContext;
use Rasuvaeff\AbTesting\ConfigExperimentProvider;
use Rasuvaeff\AbTesting\Event\ConversionValue;
use Rasuvaeff\AbTesting\Tracking\LoggerTracker;
use Rasuvaeff\AbTesting\Web\AbTestingMiddleware;
use Rasuvaeff\AbTesting\Web\AssignmentCookie;
use Rasuvaeff\AbTesting\Web\ConsentPolicy;
use Rasuvaeff\AbTesting\Web\ContextProvider;
use Rasuvaeff\AbTesting\Web\Experiments;
use Rasuvaeff\AbTesting\Web\ReceiptCodec;
use Rasuvaeff\AbTesting\Web\ValueSigner;

require __DIR__ . '/../vendor/autoload.php';

$logger = new class extends AbstractLogger {
    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        printf("  %s: %s\n", $message, json_encode($context['event'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
};

// What targeting may look at, and whether this visitor allowed cookies.
$visitor = new class implements ConsentPolicy, ContextProvider {
    #[\Override]
    public function getContext(ServerRequestInterface $request): AssignmentContext
    {
        $mobile = preg_match('/Mobi|Android/i', $request->getHeaderLine('User-Agent')) === 1;

        return new AssignmentContext(environment: 'web', attributes: ['device' => $mobile ? 'mobile' : 'desktop']);
    }

    #[\Override]
    public function allowsCookies(ServerRequestInterface $request): bool
    {
        return ($request->getCookieParams()['cookies_allowed'] ?? '') === 'yes';
    }
};

$abTesting = new AbTesting(
    experiments: new ConfigExperimentProvider([
        'checkout' => [
            'variants' => ['control' => 50, 'green' => 50],
            'fallbackVariant' => 'control',
            'targeting' => ['type' => 'attribute', 'attribute' => 'device', 'value' => 'mobile'],
        ],
    ]),
    tracker: new LoggerTracker($logger),
);
$signer = new ValueSigner([random_bytes(32)]); // yours is constant and comes from the environment
$receipts = new ReceiptCodec($signer);
$middleware = new AbTestingMiddleware(
    abTesting: $abTesting,
    signer: $signer,
    assignmentCookie: new AssignmentCookie($signer),
    context: $visitor,
    consent: $visitor,
);

// The page shows a button and keeps the receipt in the order form.
$cart = new class ($receipts) implements RequestHandlerInterface {
    public function __construct(private readonly ReceiptCodec $receipts) {}

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $experiments = Experiments::of($request);
        $assignment = $experiments->assign('checkout');
        $exposure = $experiments->expose($assignment);

        return new Response(200, ['X-Button' => $assignment->variant], $exposure === null
            ? ''
            : $this->receipts->encode($exposure->receipt()));
    }
};

$phone = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 16) Mobile'];
$open = static fn(array $cookies): ResponseInterface => $middleware->process(
    (new ServerRequest('GET', 'https://shop.example/cart', $phone))->withCookieParams($cookies),
    $cart,
);

echo "1. The first visit\n";
$response = $open(['cookies_allowed' => 'yes']);
$cookies = ['cookies_allowed' => 'yes'];

foreach ($response->getHeader('Set-Cookie') as $header) {
    [$name, $value] = explode('=', explode(';', $header)[0], 2);
    $cookies[$name] = $value;
    printf("  cookie %s, %d bytes\n", $name, strlen($value));
}

printf("  button: %s\n", $response->getHeaderLine('X-Button'));

echo "2. The next visit: the same button, no new cookies\n";
$next = $open($cookies);
printf("  button: %s, cookies set: %d\n", $next->getHeaderLine('X-Button'), count($next->getHeader('Set-Cookie')));

echo "3. The order keeps the receipt that came with the form\n";
$order = [
    'number' => 'order-1001',
    'total' => 4990,
    'currency' => 'EUR',
    'paidAt' => new DateTimeImmutable(),
    'receipt' => (string) $response->getBody(),
];
printf("  receipt, %d bytes\n", strlen($order['receipt']));

echo "4. The payment webhook, delivered twice: the same event id\n";

foreach ([1, 2] as $_) {
    $receipt = $receipts->decode($order['receipt']);

    if ($receipt !== null) {
        $abTesting->convert(
            source: $receipt,
            goal: 'purchase',
            key: $order['number'],
            value: new ConversionValue(minor: $order['total'], currency: $order['currency']),
            occurredAt: $order['paidAt'],
        );
    }
}

echo "5. A part of the money goes back\n";
$abTesting->refund(
    conversionKey: $order['number'],
    refundKey: 'refund-1',
    value: new ConversionValue(minor: 1000, currency: 'EUR'),
);

echo "6. A visitor who did not allow cookies: the usual button, no cookies, no events\n";
$response = $open([]);
printf("  button: %s, cookies set: %d\n", $response->getHeaderLine('X-Button'), count($response->getHeader('Set-Cookie')));
