<?php

declare(strict_types=1);

namespace SthAI\Tests;

use SthAI\Client;
use SthAI\Exception\ClientException;
use SthAI\Exception\InputException;
use SthAI\Response\ModelCard;
use SthAI\Tests\Support\ClientTestCase;

final class ClientCoreTest extends ClientTestCase
{
    public function testMissingApiKeyThrows(): void
    {
        // Make sure the constructor cannot fall back to a real environment key
        putenv('STHAI_KEY');

        $this->expectException(InputException::class);
        $this->expectExceptionMessage('apiKey');
        new Client('', 'ai.sitehost.nz', true, null, false, true, $this->transport);
    }

    public function testApiKeyFallsBackToEnvironment(): void
    {
        putenv('STHAI_KEY=env-key');

        try {
            $this->transport->register('health');
            $client = new Client(null, 'ai.sitehost.nz', true, null, false, true, $this->transport);
            $client->healthy();
            $this->assertSame(
                'Bearer env-key',
                $this->transport->lastCall()->headers['Authorization']
            );
        } finally {
            putenv('STHAI_KEY');
        }
    }

    public function testHttpsUrlByDefault(): void
    {
        $this->transport->register('health');
        $this->client()->healthy();
        $this->assertSame('https://ai.sitehost.nz/health', $this->transport->lastCall()->url);
    }

    public function testInsecureUrl(): void
    {
        $this->transport->register('health');
        $this->client(['secure' => false])->healthy();
        $this->assertSame('http://ai.sitehost.nz/health', $this->transport->lastCall()->url);
    }

    public function testAuthorizationHeaderSent(): void
    {
        $this->transport->register('health');
        $this->client()->healthy();
        $this->assertSame('Bearer test-key', $this->transport->lastCall()->headers['Authorization']);
    }

    public function testNoSessionPinByDefault(): void
    {
        $this->transport->register('health');
        $this->client()->healthy();
        $this->assertArrayNotHasKey(Client::SESSION_PIN_HEADER, $this->transport->lastCall()->headers);
    }

    public function testExplicitSessionPinHeader(): void
    {
        $this->transport->register('health');
        $this->client(['sessionPin' => 'my-pin'])->healthy();
        $this->assertSame('my-pin', $this->transport->lastCall()->headers[Client::SESSION_PIN_HEADER]);
    }

    public function testAutoSessionGeneratesPin(): void
    {
        $this->transport->register('health');
        $this->client(['autoSession' => true])->healthy();
        $pin = $this->transport->lastCall()->headers[Client::SESSION_PIN_HEADER];
        $this->assertSame(48, strlen($pin));
        $this->assertTrue(ctype_xdigit($pin));
    }

    public function testSessionPinAccessors(): void
    {
        $this->transport->register('health');
        $client = $this->client();
        $this->assertNull($client->sessionPin());

        $client->setSessionPin('my-pin');
        $this->assertSame('my-pin', $client->sessionPin());
        $client->healthy();
        $this->assertSame('my-pin', $this->transport->lastCall()->headers[Client::SESSION_PIN_HEADER]);

        $client->setSessionPin(null);
        $this->assertNull($client->sessionPin());
        $client->healthy();
        $this->assertArrayNotHasKey(Client::SESSION_PIN_HEADER, $this->transport->lastCall()->headers);
    }

    public function testAutoSessionPinIsReadable(): void
    {
        $pin = $this->client(['autoSession' => true])->sessionPin();
        $this->assertNotNull($pin);
        $this->assertSame(48, strlen($pin));
        $this->assertTrue(ctype_xdigit($pin));
    }

    public function testNewSessionGeneratesAndSendsPin(): void
    {
        $client = $this->client(['sessionPin' => 'old-pin']);
        $pin = $client->newSession();
        $this->assertSame(48, strlen($pin));
        $this->assertTrue(ctype_xdigit($pin));
        $this->assertSame($pin, $client->sessionPin());

        $this->transport->register('health');
        $client->healthy();
        $this->assertSame($pin, $this->transport->lastCall()->headers[Client::SESSION_PIN_HEADER]);
    }

    public function testHealthyTrueOn200(): void
    {
        $this->transport->register('health');
        $this->assertTrue($this->client()->healthy());
    }

    public function testHealthyFalseOn500(): void
    {
        $this->transport->respond('GET', '/health', ['status' => 'down'], 500);
        $this->assertFalse($this->client()->healthy());
    }

    public function testModelsReturnsModelCards(): void
    {
        $fixture = $this->transport->register('models');
        $models = $this->client()->models();

        $this->assertContainsOnlyInstancesOf(ModelCard::class, $models);
        $ids = array_map(static function (ModelCard $card): string {
            return $card->id;
        }, $models);
        $expected = array_map(static function (array $entry): string {
            return $entry['id'];
        }, $fixture['response']['data']);
        $this->assertSame($expected, $ids);
    }

    public function testClientExceptionRaisedOnErrorStatus(): void
    {
        // "error" is a string, not the {"message", "type"} envelope, so the
        // parsed fields stay null and the message falls back
        $this->transport->respond('GET', '/v1/models', ['error' => 'nope'], 401);

        try {
            $this->client()->models();
            $this->fail('expected ClientException');
        } catch (ClientException $exception) {
            $this->assertSame(401, $exception->getStatusCode());
            $this->assertSame('401: HTTP error', $exception->getMessage());
            $this->assertNull($exception->getServerMessage());
            $this->assertNull($exception->getErrorType());
            $this->assertSame('{"error":"nope"}', $exception->getResponseBody());
        }
    }

    public function testDefaultTimeouts(): void
    {
        $client = new Client('test-key');
        $this->assertSame(120.0, $client->timeout());
        $this->assertSame(10.0, $client->connectTimeout());
    }

    public function testCustomTimeouts(): void
    {
        $client = new Client('test-key', 'ai.sitehost.nz', true, null, false, true, null, 300.0, 2.5);
        $this->assertSame(300.0, $client->timeout());
        $this->assertSame(2.5, $client->connectTimeout());
    }

    public function testTimeoutSettersReplaceOneValueEach(): void
    {
        $client = new Client('test-key');
        $client->setTimeout(600.0);
        $this->assertSame(600.0, $client->timeout());
        $this->assertSame(10.0, $client->connectTimeout());
        $client->setConnectTimeout(0.5);
        $this->assertSame(600.0, $client->timeout());
        $this->assertSame(0.5, $client->connectTimeout());
    }

    public function testInvalidTimeoutThrows(): void
    {
        $this->expectException(InputException::class);
        $this->expectExceptionMessage('timeout must be a positive, finite number of seconds');
        new Client('test-key', 'ai.sitehost.nz', true, null, false, true, null, 0.0);
    }

    public function testInvalidTimeoutSetterKeepsPreviousValue(): void
    {
        $client = new Client('test-key');
        try {
            $client->setConnectTimeout(-1.0);
            $this->fail('expected InputException');
        } catch (InputException $exception) {
            $this->assertStringContainsString('connectTimeout', $exception->getMessage());
        }
        $this->assertSame(10.0, $client->connectTimeout());
    }

    public function testTimeoutsWithCustomTransportThrow(): void
    {
        $this->expectException(InputException::class);
        $this->expectExceptionMessage('custom transport');
        new Client('test-key', 'ai.sitehost.nz', true, null, false, true, $this->transport, 30.0);
    }

    public function testTimeoutAccessorsWithCustomTransport(): void
    {
        $client = $this->client();
        $this->assertNull($client->timeout());
        $this->assertNull($client->connectTimeout());

        try {
            $client->setTimeout(30.0);
            $this->fail('expected InputException from setTimeout()');
        } catch (InputException $exception) {
            $this->assertStringContainsString('custom transport', $exception->getMessage());
        }

        $this->expectException(InputException::class);
        $this->expectExceptionMessage('custom transport');
        $client->setConnectTimeout(5.0);
    }
}
