<?php

declare(strict_types=1);

namespace SthAI\Tests;

use PHPUnit\Framework\TestCase;
use SthAI\Exception\ApiException;
use SthAI\Exception\ApiStatusException;
use SthAI\Exception\ClientException;
use SthAI\Exception\InputException;
use SthAI\Exception\ResponseException;
use SthAI\Exception\ResponseParseException;
use SthAI\Exception\SthAIException;
use SthAI\Exception\TransportException;
use SthAI\Transport\CurlTransport;
use SthAI\Transport\HttpResponse;

final class TransportTest extends TestCase
{
    public function testHttpResponseIsOkBelow400(): void
    {
        $this->assertTrue((new HttpResponse(200, ''))->isOk());
        $this->assertTrue((new HttpResponse(204, ''))->isOk());
        $this->assertTrue((new HttpResponse(399, ''))->isOk());
        $this->assertFalse((new HttpResponse(400, ''))->isOk());
        $this->assertFalse((new HttpResponse(500, ''))->isOk());
    }

    public function testHttpResponseExposesStatusAndBody(): void
    {
        $response = new HttpResponse(404, '{"error":"nope"}');
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('{"error":"nope"}', $response->getBody());
    }

    public function testEveryExceptionImplementsTheMarkerInterface(): void
    {
        $this->assertInstanceOf(SthAIException::class, new InputException('bad'));
        $this->assertInstanceOf(SthAIException::class, new TransportException('down'));
        $this->assertInstanceOf(SthAIException::class, new ClientException(400, ''));
        $this->assertInstanceOf(SthAIException::class, new ApiException(500, ''));
        $this->assertInstanceOf(SthAIException::class, new ResponseException('bad body'));
        $this->assertInstanceOf(SthAIException::class, new ResponseParseException('cut off'));
    }

    public function testExceptionHierarchy(): void
    {
        // catch (ApiStatusException) handles 4xx and 5xx together; parse
        // failures are catchable as the broader ResponseException
        $this->assertInstanceOf(ApiStatusException::class, new ClientException(400, ''));
        $this->assertInstanceOf(ApiStatusException::class, new ApiException(500, ''));
        $this->assertInstanceOf(ResponseException::class, new ResponseParseException('cut off'));
    }

    public function testInputExceptionIsCatchableAsSpl(): void
    {
        $this->assertInstanceOf(\InvalidArgumentException::class, new InputException('bad'));
    }

    public function testCurlTransportDefaultTimeouts(): void
    {
        $transport = new CurlTransport();
        $this->assertSame(120.0, $transport->timeout());
        $this->assertSame(10.0, $transport->connectTimeout());
    }

    public function testCurlTransportAcceptsIntsAndFractions(): void
    {
        $transport = new CurlTransport(30, 0.25);
        $this->assertSame(30.0, $transport->timeout());
        $this->assertSame(0.25, $transport->connectTimeout());
    }

    /**
     * @dataProvider millisecondsProvider
     */
    public function testCurlTransportConvertsSecondsToMilliseconds(float $seconds, int $expected): void
    {
        $method = new \ReflectionMethod(CurlTransport::class, 'milliseconds');
        // Needed before PHP 8.1; deprecated from 8.5
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $this->assertSame($expected, $method->invoke(null, $seconds));
    }

    /**
     * @return array<string, array{float, int}>
     */
    public static function millisecondsProvider(): array
    {
        return [
            'below 1 ms rounds up to 1' => [0.0001, 1],
            'fractions round up' => [0.0015, 2],
            'whole seconds' => [120.0, 120000],
            'PHP_INT_MAX is capped' => [(float) PHP_INT_MAX, 2147483647],
            'just above the cap is capped' => [2147483.648, 2147483647],
        ];
    }

    /**
     * @dataProvider invalidTimeoutProvider
     */
    public function testCurlTransportRejectsInvalidTimeouts(float $timeout, float $connectTimeout, string $name): void
    {
        $this->expectException(InputException::class);
        $this->expectExceptionMessage("{$name} must be a positive, finite number of seconds");
        new CurlTransport($timeout, $connectTimeout);
    }

    /**
     * @return array<string, array{float, float, string}>
     */
    public static function invalidTimeoutProvider(): array
    {
        return [
            'zero timeout' => [0.0, 10.0, 'timeout'],
            'negative timeout' => [-1.0, 10.0, 'timeout'],
            'NAN timeout' => [NAN, 10.0, 'timeout'],
            'INF timeout' => [INF, 10.0, 'timeout'],
            'zero connect' => [120.0, 0.0, 'connectTimeout'],
            'negative connect' => [120.0, -0.5, 'connectTimeout'],
        ];
    }
}
