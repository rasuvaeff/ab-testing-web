<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web\Tests\Support;

use Closure;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rasuvaeff\AbTesting\Web\AbTestingMiddleware;
use Rasuvaeff\AbTesting\Web\Experiments;

/**
 * As much of a browser as these tests need: it keeps the cookies between
 * requests, and drops a Secure one that comes over plain HTTP.
 */
final class Browser
{
    /** @var array<string, string> */
    public array $cookies = [];

    /** @var list<string> `Set-Cookie` headers of the last response */
    public array $received = [];

    public function __construct(private readonly string $scheme = 'https') {}

    /**
     * @param Closure(Experiments): mixed $page
     * @param array<string, string> $headers
     *
     * @return mixed what the page returns
     */
    public function open(AbTestingMiddleware $middleware, Closure $page, array $headers = []): mixed
    {
        $handler = new class ($page) implements RequestHandlerInterface {
            public mixed $result = null;

            public function __construct(private readonly Closure $page) {}

            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->result = ($this->page)(Experiments::of($request));

                return new Response(200, ['Set-Cookie' => 'theirs=1']);
            }
        };

        $response = $middleware->process(
            (new ServerRequest('GET', $this->scheme . '://shop.example/cart', $headers))->withCookieParams($this->cookies),
            $handler,
        );
        $this->received = array_values(array_diff($response->getHeader('Set-Cookie'), ['theirs=1']));

        foreach ($this->received as $header) {
            [$name, $value] = explode('=', explode(';', $header)[0], 2);

            if (str_contains($header, '; Secure') && $this->scheme !== 'https') {
                continue;
            }

            if (str_contains($header, 'Max-Age=0')) {
                unset($this->cookies[$name]);

                continue;
            }

            $this->cookies[$name] = $value;
        }

        return $handler->result;
    }
}
