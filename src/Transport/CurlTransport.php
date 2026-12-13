<?php

declare(strict_types=1);

namespace SthAI\Transport;

use SthAI\Exception\InputException;
use SthAI\Exception\TransportException;

/**
 * Default transport built on ext-curl. Deliberately thin: it contains no
 * logic beyond curl plumbing, so everything above it can be tested offline
 * against a mock transport.
 */
final class CurlTransport implements TransportInterface
{
    public const DEFAULT_TIMEOUT = 120.0;

    public const DEFAULT_CONNECT_TIMEOUT = 10.0;

    /** About 24.8 days: the largest value a 32-bit C long, as curl takes, can hold */
    private const MAX_MILLISECONDS = 2147483647;

    private float $timeout;

    private float $connectTimeout;

    /**
     * @param float $timeout        total time allowed for each request, in seconds
     * @param float $connectTimeout time allowed to establish a connection, in seconds
     *
     * @throws InputException when either timeout is not a positive, finite number
     */
    public function __construct(
        float $timeout = self::DEFAULT_TIMEOUT,
        float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT
    ) {
        $this->timeout = self::checkTimeout('timeout', $timeout);
        $this->connectTimeout = self::checkTimeout('connectTimeout', $connectTimeout);
    }

    /**
     * The total time allowed for each request, in seconds.
     */
    public function timeout(): float
    {
        return $this->timeout;
    }

    /**
     * The time allowed to establish a connection, in seconds.
     */
    public function connectTimeout(): float
    {
        return $this->connectTimeout;
    }

    private static function checkTimeout(string $name, float $seconds): float
    {
        if (!is_finite($seconds) || $seconds <= 0) {
            throw new InputException("{$name} must be a positive, finite number of seconds");
        }

        return $seconds;
    }

    /**
     * Seconds to whole milliseconds, never below 1 (curl treats 0 as "no
     * timeout", so a tiny positive value must not truncate to it) and never
     * above MAX_MILLISECONDS, so a huge value such as PHP_INT_MAX means "a
     * very long time" rather than overflowing the int cast.
     */
    private static function milliseconds(float $seconds): int
    {
        return (int) max(1, min(self::MAX_MILLISECONDS, ceil($seconds * 1000)));
    }

    /**
     * @param non-empty-string      $method
     * @param array<string, string> $headers
     */
    public function send(string $method, string $url, array $headers, ?string $body): HttpResponse
    {
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $handle = curl_init($url);
        if ($handle === false) {
            throw new TransportException('failed to initialize curl');
        }

        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_TIMEOUT_MS => self::milliseconds($this->timeout),
            CURLOPT_CONNECTTIMEOUT_MS => self::milliseconds($this->connectTimeout),
            // Signals must be off for sub-second timeouts and in threaded
            // SAPIs. Trade-off: a curl built with the plain synchronous
            // resolver (most builds use the threaded one) then cannot time
            // out a hung DNS lookup.
            CURLOPT_NOSIGNAL => true,
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $responseBody = curl_exec($handle);
        if ($responseBody === false) {
            $error = curl_error($handle);
            $errno = curl_errno($handle);
            self::close($handle);

            throw new TransportException(sprintf('curl error %d: %s', $errno, $error));
        }

        $statusCode = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        self::close($handle);

        // CURLOPT_RETURNTRANSFER makes curl_exec return the body string
        return new HttpResponse($statusCode, (string) $responseBody);
    }

    /**
     * Free a curl handle on PHP 7, where curl_close() is needed. From PHP 8
     * the handle is an object freed when it goes out of scope, curl_close()
     * does nothing, and from 8.5 calling it emits a deprecation notice.
     *
     * @param resource $handle a CurlHandle object on PHP 8, which this never closes
     */
    private static function close($handle): void
    {
        if (PHP_VERSION_ID < 80000) {
            curl_close($handle);
        }
    }
}
