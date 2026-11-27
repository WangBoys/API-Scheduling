<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Tests\Unit;

use AX\ApiScheduling\Client\HttpTransport;
use AX\ApiScheduling\Common\ApiException;
use AX\ApiScheduling\Common\ErrorCode;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Hyperf\Guzzle\ClientFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * Exercises the transport with Guzzle MockHandler (no real network). Requires
 * `composer install` so Hyperf + Guzzle classes are available.
 */
class HttpTransportTest extends TestCase
{
    private function transport(array $responses, array &$history = []): HttpTransport
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'http_errors' => false]);

        $factory = $this->createMock(ClientFactory::class);
        $factory->method('create')->willReturn($client);
        return new HttpTransport($factory);
    }

    public function testReturnsStatusHeadersAndBody(): void
    {
        $transport = $this->transport([
            new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}'),
        ]);
        [$status, $headers, $body] = $transport->request('GET', 'https://example.test/x', []);
        $this->assertSame(200, $status);
        $this->assertSame('{"ok":true}', $body);
    }

    public function test4xxIsPassedThroughAsResponse(): void
    {
        $transport = $this->transport([new Response(404, [], 'not found')]);
        [$status] = $transport->request('GET', 'https://example.test/missing', []);
        $this->assertSame(404, $status);
    }

    public function testHistoryCapturesRequest(): void
    {
        $history = [];
        $transport = $this->transport([new Response(200, [], 'ok')], $history);
        $transport->request('POST', 'https://example.test/create', ['json' => ['a' => 1]]);
        $this->assertCount(1, $history);
        /** @var RequestInterface $request */
        $request = $history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('example.test', $request->getUri()->getHost());
    }
}
