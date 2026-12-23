<?php

/**
 * Guzzle Retry Middleware Library
 *
 * @license http://opensource.org/licenses/MIT
 * @link https://github.com/caseyamcl/guzzle_retry_middleware
 * @version 2.0
 * @package caseyamcl/guzzle_retry_middleware
 * @author Casey McLaughlin <caseyamcl@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * ------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GuzzleRetry;

 use DateTime;
use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * GuzzleRetryMiddlewareTest
 *
 * @author Casey McLaughlin <caseyamcl@gmail.com>
 */
class GuzzleRetryMiddlewareTest extends TestCase
{
    /**
     * Simple instantiation test provides immediate feedback on syntax errors
     */
    public function testInstantiation(): void
    {
        $handler = new MockHandler();
        $obj = new GuzzleRetryMiddleware($handler);
        $this->assertInstanceOf(GuzzleRetryMiddleware::class, $obj);
    }

    /**
     * Test retry occurs when status codes match or do not match
     *
     * @dataProvider providerForRetryOccursWhenStatusCodeMatches
     * @param Response $response
     * @param bool $retryShouldOccur
     * @throws GuzzleException
     */
    public function testRetryOccursWhenStatusCodeMatches(Response $response, bool $retryShouldOccur): void
    {
        $retryOccurred = false;

        $stack = HandlerStack::create(new MockHandler([
            $response,
            new Response(200, [], 'All Good')
        ]));

        $stack->push(GuzzleRetryMiddleware::factory([
            'default_retry_multiplier' => 0,
            'on_retry_callback' => function () use (&$retryOccurred) {
                $retryOccurred = true;
            }
        ]));

        $client = new Client(['handler' => $stack]);
        $response = $client->request('GET', '/');

        $this->assertEquals($retryShouldOccur, $retryOccurred);
        $this->assertEquals('All Good', (string)$response->getBody());
    }

    /**
     * Provides data for test above
     *
     * @return array<int,mixed>
     */
    public function providerForRetryOccursWhenStatusCodeMatches(): array
    {
        return [
            [new Response(429, [], 'back off'), true],
            [new Response(503, [], 'back off buddy'), true],
            [new Response(200, [], 'All Good'), false]
        ];
    }

    /**
     * Test that the max_retry_attempts parameter is respected
     *
     * @dataProvider retriesFailAfterSpecifiedLimitProvider
     * @param array<int,Response> $responses
     * @throws GuzzleException
     */
    public function testRetriesFailAfterSpecifiedLimit(array $responses): void
    {
        $retryCount = 0;

        $stack = HandlerStack::create(new MockHandler($responses));

        $stack->push(GuzzleRetryMiddleware::factory([
            'max_retry_attempts' => 5, // Allow only 5 attempts
            'retry_on_timeout' => true,
            'default_retry_multiplier' => 0,
            'on_retry_callback' => function ($num) use (&$retryCount) {
                $retryCount = $num;
            }
        ]));

        $client = new Client(['handler' => $stack]);

        try {
            $client->request('GET', '/');
        } catch (TransferException $e) {
            $this->assertEquals(5, $retryCount);
        }
    }

    /**
     * Returns Data sets for testRetriesFailAfterSpecifiedLimit
     *
     * #0 is a collection of 10 429 exceptions, and data-set
     * #1 is a collection of 10 connect timeouts
     *
     * @return array<int,mixed>
     */
    public function retriesFailAfterSpecifiedLimitProvider(): array
    {
        $http429Response = new Response(429, [], 'Wait');
        $connectException = new ConnectException(
            'Connect Timeout',
            new Request('GET', '/')
        );

        return [
            [array_fill(0, 10, $http429Response)],
            [array_fill(0, 10, $connectException)]
        ];
    }

    /**
     * Test that setting options in the Guzzle client constructor works
     */
    public function testDefaultOptionsCanBeSetInGuzzleClientConstructor(): void
    {
        $numRetries = 0;

        // Build 2 responses with 429 headers and one good one
        $responses = [
            new Response(429, [], 'Wait'),
            new Response(429, [], 'Wait...'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory());

        $client = new Client([
            'handler' => $stack,

            // set some defaults in Guzzle..
            'default_retry_multiplier' => 0,
            'max_retry_attempts' => 2,
            'on_retry_callback' => function ($retryCount) use (&$numRetries) {
                $numRetries = $retryCount;
            }
        ]);

        $response = $client->request('GET', '/');
        $this->assertEquals(2, $numRetries);
        $this->assertEquals('Good', (string)$response->getBody());
    }

    /**
     * Test that the X header is injected when requested
     */
    public function testHeaderIsInjectedWhenRequested(): void
    {
        // Build 2 responses with 429 headers and one good one
        $responses = [
            new Response(429, [], 'Wait'),
            new Response(429, [], 'Wait...'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory());

        $client = new Client([
            'handler' => $stack,

            // set some defaults in Guzzle..
            'default_retry_multiplier' => 0,
            'max_retry_attempts' => 2,
            'expose_retry_header' => true
        ]);

        $response = $client->request('GET', '/');
        $this->assertTrue($response->hasHeader(GuzzleRetryMiddleware::RETRY_HEADER));
        $this->assertEquals([2], $response->getHeader(GuzzleRetryMiddleware::RETRY_HEADER));
        $this->assertEquals('Good', (string)$response->getBody());
    }

    public function testTimestampsAreAppliedToAllRequests(): void
    {
        // Build some responses with 429 headers and one good one
        $responses = [
            new Response(429, [], 'Wait'),
            new Response(429, [], 'Wait...'),
            new Response(200, [], 'Good')
        ];

        $trackingArr = [];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory());

        $client = new Client([
            'handler' => $stack,

            // set some defaults in Guzzle...
            'default_retry_multiplier' => 1,
            'on_retry_callback' => function ($numRetries, $delay, $request, $options) use (&$trackingArr) {
                $trackingArr[] = $options['request_timestamp'];
            }
        ]);

        $client->request('GET', '/');
        $this->assertCount(2, array_unique($trackingArr));
    }

    /**
     * Test that the X header is injected when requested
     */
    public function testFirstRequestTimestampAddedOnlyOnFirstRetry(): void
    {
        // Build some responses with 429 headers and one good one
        $responses = [
            new Response(429, [], 'Wait'),
            new Response(429, [], 'Wait...'),
            new Response(200, [], 'Good')
        ];

        $trackingArr = [];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory());

        $client = new Client([
            'handler' => $stack,

            // set some defaults in Guzzle...
            'default_retry_multiplier' => 1,
            'on_retry_callback' => function ($numRetries, $delay, $request, $options) use (&$trackingArr) {
                $trackingArr[] = $options['first_request_timestamp'];
            }
        ]);

        $client->request('GET', '/');
        $this->assertCount(1, array_unique($trackingArr));
    }

    /**
     * Test that the X header is not injected when no retries occurred
     */
    public function testHeaderIsNotInjectedWhenNoRetriesOccurred(): void
    {
        $responses = [
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory());

        $client = new Client([
            'handler' => $stack,

            // set some defaults in Guzzle..
            'default_retry_multiplier' => 0,
            'max_retry_attempts' => 2,
            'expose_retry_header' => true
        ]);

        $response = $client->request('GET', '/');
        $this->assertFalse($response->hasHeader(GuzzleRetryMiddleware::RETRY_HEADER));
        $this->assertEquals('Good', (string)$response->getBody());
    }

    /**
     * Test that setting options per request overrides other options correctly
     */
    public function testOptionsCanBeSetInRequest(): void
    {
        $numRetries = 0;

        // Build 2 responses with 429 headers and one good one
        $responses = [
            new Response(429, [], 'Wait'),
            new Response(429, [], 'Wait...'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'max_retry_attempts' => 1
        ]));

        $client = new Client(['handler' => $stack]);

        // Override default settings in request
        $response = $client->request('GET', '/', [
            'default_retry_multiplier' => 0,
            'max_retry_attempts' => 2,
            'on_retry_callback' => function ($retryCount) use (&$numRetries) {
                $numRetries = $retryCount;
            }
        ]);

        $this->assertEquals(2, $numRetries);
        $this->assertEquals('Good', (string)$response->getBody());
    }

    /**
     * Test delay is set correctly when server provides `Retry-After` header in date form
     */
    public function testDelayDerivedFromDateIfServerProvidesValidRetryAfterDateHeader(): void
    {
        $calculatedDelay = null;

        $retryAfter = (new DateTimeImmutable())
            ->modify('+2 seconds')
            ->format(GuzzleRetryMiddleware::RETRY_AFTER_DATE_FORMAT);

        $responses = [
            new Response(429, ['Retry-After' => $retryAfter], 'Wait'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'on_retry_callback' => function ($numRetries, $delay) use (&$calculatedDelay) {
                $calculatedDelay = $delay;
            }
        ]));

        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/');

        $this->assertTrue($calculatedDelay > 1 && $calculatedDelay < 3);
    }

    /**
     * Test delay is set correctly when server provides `Retry-After` header in integer form
     */
    public function testDelayDerivedFromSecondsIfServerProvidesValidRetryAfterSecsHeader(): void
    {
        $calculatedDelay = null;

        $responses = [
            new Response(429, ['Retry-After' => '3'], 'Wait'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'on_retry_callback' => function ($numRetries, $delay) use (&$calculatedDelay) {
                $calculatedDelay = $delay;
            }
        ]));

        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/');

        $this->assertEquals(3, $calculatedDelay);
    }

    /**
     * Test default delay is used if server provides a malformed `Retry-After` header
     */
    public function testDefaultDelayOccursIfServerProvidesInvalidRetryAfterHeader(): void
    {
        $calculatedDelay = null;

        $responses = [
            new Response(429, ['Retry-After' => 'nope-lol3'], 'Wait'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'default_retry_multiplier' => 1.5,
            'on_retry_callback' => function ($numRetries, $delay) use (&$calculatedDelay) {
                $calculatedDelay = $delay;
            }
        ]));

        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/');

        $this->assertEquals(1.5, $calculatedDelay);
    }

    /**
     * Test that retry does not occur if no `Retry-After` header and option is set
     */
    public function testDelayDoesNotOccurIfNoRetryAfterHeaderAndOptionSetToIgnore(): void
    {
        $retryOccurred = false;

        $responses = [
            new Response(429, [], 'Wait'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'retry_only_if_retry_after_header' => true,
            'on_retry_callback' => function () use (&$retryOccurred) {
                $retryOccurred = true;
            }
        ]));

        $client = new Client(['handler' => $stack]);

        try {
            $client->request('GET', '/');
        } catch (BadResponseException $e) {
            // pass..
        }

        $this->assertFalse($retryOccurred);
    }

    /**
     * Test that the retry multiplier works as predicted
     */
    public function testRetryMultiplierWorksAsExpected(): void
    {
        $delayTimes = [];

        $responses = [
            new Response(429, [], 'Wait'),
            new Response(429, [], 'Wait'),
            new Response(429, [], 'Wait'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'default_retry_multiplier' => 0.5,
            'on_retry_callback' => function ($numRetries, $delay) use (&$delayTimes) {
                $delayTimes[] = $delay;
            }
        ]));

        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/');

        $this->assertEquals([0.5 * 1, 0.5 * 2, 0.5 * 3], $delayTimes);
    }

    public function testGiveUpAfterWorksOnConnectTimeouts(): void
    {
        $this->expectException(ConnectException::class);
        $this->expectExceptionMessage('Connection timed out');

        $responses = [
            new ConnectException(
                'Connection timed out',
                new Request('get', '/')
            ),

            new ConnectException(
                'Connection timed out',
                new Request('get', '/')
            ),

            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'default_retry_multiplier' => 5,
            'retry_on_timeout' => true,
            'give_up_after_secs' => 1
        ]));

        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/');
    }

    public function testDelayTakesIntoAccountGiveUpAfterTime(): void
    {
        $delayTimes = [];

        $responses = [
            new Response(429, ['Retry-After' => '3'], 'Wait'),
            new Response(429, ['Retry-After' => '10'], 'Wait'),
            new Response(429, [], 'Wait'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'give_up_after_secs' => 10,
            'on_retry_callback' => function ($numRetries, $delay) use (&$delayTimes) {
                $delayTimes[] = $delay;
            }
        ]));

        try {
            $client = new Client(['handler' => $stack]);
            $client->request('GET', '/');
            $this->fail('Should have timed out');
        } catch (ClientException $e) {
            $this->assertEquals([3.0, 10.0], $delayTimes);
        }
    }

    /**
     * Test that the retry after header override retrieves proper custom header
     */
    public function testCustomRetryAfterHeaderWorksAsExpected(): void
    {
        $delayTimes = [];

        $responses = [
            new Response(429, ['X-Custom-Retry-After' => '2'], 'Wait'),
            new Response(429, ['X-Custom-Retry-After' => '1'], 'Wait'),
            new Response(200, [], 'Good'),
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'retry_after_header' => 'X-Custom-Retry-After',
            'on_retry_callback' => function ($numRetries, $delay) use (&$delayTimes) {
                $delayTimes[] = $delay;
            }
        ]));

        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/');

        $this->assertEquals([2, 1], $delayTimes);
    }

    public function testRetryMultiplierWorksAsCallback(): void
    {
        $programmedDelays = [0.5, 0.1, 0.3];
        $actualDelays = [];

        $responses = [
            new Response(429, [], 'Wait'),
            new Response(429, [], 'Wait'),
            new Response(429, [], 'Wait'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'default_retry_multiplier' => function (int $num) use (&$programmedDelays) {
                return $programmedDelays[$num - 1];
            },
            'on_retry_callback' => function ($numRetries, $delay) use (&$actualDelays) {
                $actualDelays[] = $delay;
            }
        ]));
        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/');

        $this->assertEquals($programmedDelays, $actualDelays);
    }

    /**
     * Test that BadResponseException and child classes are caught and handled
     */
    public function testBadResponseExceptionIsHandled(): void
    {
        $numberOfRetries = 0;
        $request = new Request('GET', '/');

        $responses = [
            new BadResponseException('Test', $request, new Response(429, [], 'Wait 1')),
            new ServerException('Test', $request, new Response(503, [], 'Wait 2')),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'on_retry_callback' => function ($numRetries) use (&$numberOfRetries) {
                $numberOfRetries = $numRetries;
            }
        ]));

        $client = new Client(['handler' => $stack]);
        $client->send($request);

        $this->assertEquals(2, $numberOfRetries);
    }

    /**
     * Test that other exceptions (non-BadResponseException) are not caught or handled
     */
    public function testNonBadResponseExceptionIsNotHandled(): void
    {
        $this->expectException(TransferException::class);
        $this->expectExceptionMessage('Something terrible happened');

        $responses = [new TransferException('Something terrible happened', new Request('GET', '/'))];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([]));

        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/');
    }

    /**
     * Test edge-case where negative multiplier calculated or used
     */
    public function testNegativeMultiplierActuallyWorks(): void
    {
        $delayTimes = [];

        $responses = [
            new Response(429, [], 'Wait'),
            new Response(429, [], 'Wait'),
            new Response(429, [], 'Wait'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'default_retry_multiplier' => -0.5,
            'on_retry_callback' => function ($numRetries, $delay) use (&$delayTimes) {
                $delayTimes[] = $delay;
            }
        ]));

        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/');

        $this->assertEquals([0.5 * 1, 0.5 * 2, 0.5 * 3], $delayTimes);
    }

    public function testConnectTimeoutIsHandledWhenOptionIsSetToTrue(): void
    {
        // Send connect timeout (cURL error 28) then a good response
        $responses = [
            new ConnectException(
                'Connection timed out',
                new Request('get', '/')
            ),

            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory(['retry_on_timeout' => true])); // Enable connect timeout

        $client = new Client(['handler' => $stack]);
        $response = $client->request('GET', '/');

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function testConnectTimeoutIncludesExceptionInCallbackHandler(): void
    {
        // Send connect timeout (cURL error 28) then a good response
        $responses = [
            new ConnectException(
                'Connection timed out',
                new Request('GET', '/')
            ),
            new Response(200, [], 'Good')
        ];

        $excTest = null;

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'retry_on_timeout' => true, // Enable connect timeout
            'on_retry_callback' => function ($nr, $d, $req, $o, $resp, $exception) use (&$excTest) {
                $excTest = $exception;
            }
        ]));

        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/');

        $this->assertInstanceOf(\Throwable::class, $excTest);
    }

    public function testConnectTimeoutIsNotHandledWhenOptionIsSetToFalse(): void
    {
        $this->expectException(ConnectException::class);
        $this->expectExceptionMessage('Connection timed out');

        // Send connect timeout then a good response
        $responses = [
            new ConnectException(
                'Connection timed out',
                new Request('get', '/')
            ),

            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory(['retry_on_timeout' => false]));

        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/');
    }

    public function testConnectionResetIsHandledWhenOptionIsSetToTrue(): void
    {
        // Send connection reset by peer (cURL error 104) then a good response
        $responses = [
            new NetworkException(
                'Connection reset by peer',
                new Request('get', '/')
            ),

            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory(['retry_on_timeout' => true])); // Enable connect timeout

        $client = new Client(['handler' => $stack]);
        $response = $client->request('GET', '/');

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function testConnectResetIsNotHandledWhenOptionIsSetToFalse(): void
    {
        $this->expectException(NetworkException::class);
        $this->expectExceptionMessage('Connection reset by peer');

        // Send connection reset by peer then a good response
        $responses = [
            new NetworkException(
                'Connection reset by peer',
                new Request('get', '/')
            ),

            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory(['retry_on_timeout' => false]));

        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/');
    }

    /**
     * Ensure retry callback accepts expected arguments
     */
    public function testRetryCallbackReceivesExpectedArguments(): void
    {
        $callback = function ($retryCount, $delayTimeout, $request, $options, $response) {
            $this->assertIsInt($retryCount);
            $this->assertIsFloat($delayTimeout);
            $this->assertInstanceOf(RequestInterface::class, $request);
            $this->assertIsArray($options);
            $this->assertInstanceOf(ResponseInterface::class, $response);
        };

        $responses = [
            new Response(429, [], 'Wait'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'default_retry_multiplier' => 0,
            'on_retry_callback' => $callback
        ]));

        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/');
    }

    public function testGiveUpAfterSecsFailsWhenTimeLimitExceeded(): void
    {
        $this->expectException(ClientException::class);
        $this->expectExceptionMessage('429');

        $responses = [
            new Response(429, [], 'Wait 1'),
            new Response(429, [], 'Wait 2'),
            new Response(503, [], 'Wait 3'),
            new Response(429, [], 'Wait 4'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'default_retry_multiplier' => 1.5,
            'give_up_after_secs' => 1
        ]));

        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/');
    }

    public function testRespectGiveUpAfterSecs(): void
    {
        $responses = [
            new Response(503, ['Retry-After' => '1'], 'Resp 1'),
            new Response(503, ['Retry-After' => '1'], 'Resp 2'),
            new Response(503, ['Retry-After' => '1'], 'Resp 3'),
            new Response(503, ['Retry-After' => '360'], 'Resp 4'),
            new Response(503, ['Retry-After' => '10'], 'Resp 5'),
            new Response(200, [], 'Good')
        ];

        $numRetries = 0;

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'default_retry_multiplier' => 2,
            'give_up_after_secs' => 5,
            'on_retry_callback' => function ($retryCount) use (&$numRetries) {
                $numRetries = $retryCount;
            }
        ]));

        $respBody = null;

        try {
            $client = new Client(['handler' => $stack]);
            $client->request('GET', '/');
        } catch (ServerException $e) {
            $respBody = $e->getResponse()->getBody()->getContents();
        }

        $this->assertEquals(3, $numRetries);
        $this->assertEquals('Resp 4', $respBody);
    }

    public function testGiveUpAfterSecsSucceedsWhenTimeLimitNotExceeded(): void
    {
        $responses = [
            new Response(429, [], 'Wait 1'),
            new Response(429, [], 'Wait 2'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'default_retry_multiplier' => 1.1,
            'give_up_after_secs' => 5
        ]));

        $client = new Client(['handler' => $stack]);
        $response = $client->request('GET', '/');
        $this->assertEquals(200, $response->getStatusCode());
    }

    /**
     * @dataProvider connectionIssueRetryConfigurationProvider
     * @param class-string<ConnectException|NetworkException> $exceptionClass
     * @param array<string,mixed> $middlewareOptions
     * @param array<string,mixed> $requestOptions
     */
    public function testConnectionIssueRetryConfiguration(
        string $exceptionClass,
        array $middlewareOptions,
        array $requestOptions,
        bool $retryShouldOccur
    ): void {
        $responses = [
            new $exceptionClass('Non-timeout connection issue', new Request('GET', '/')),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory($middlewareOptions));

        $client = new Client(['handler' => $stack]);

        try {
            $response = $client->get('/', $requestOptions);
        } catch (TransferException $exception) {
            $this->assertFalse($retryShouldOccur);
            $this->assertInstanceOf($exceptionClass, $exception);
            return;
        }

        $this->assertTrue($retryShouldOccur);
        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * @return array<string,array{class-string<ConnectException|NetworkException>,array<string,mixed>,array<string,mixed>,bool}>
     */
    public function connectionIssueRetryConfigurationProvider(): array
    {
        return [
            'disabled by default' => [ConnectException::class, [], [], false],
            'new option retries connect exceptions' => [
                ConnectException::class,
                ['retry_on_connection_issue' => true],
                [],
                true
            ],
            'new option retries network exceptions' => [
                NetworkException::class,
                ['retry_on_connection_issue' => true],
                [],
                true
            ],
            'legacy option remains supported' => [
                ConnectException::class,
                ['retry_on_timeout' => true],
                [],
                true
            ],
            'legacy true is not disabled by new option false' => [
                NetworkException::class,
                ['retry_on_timeout' => true, 'retry_on_connection_issue' => false],
                [],
                true
            ],
            'request option enables retries' => [
                NetworkException::class,
                [],
                ['retry_on_connection_issue' => true],
                true
            ],
            'request option disables retries' => [
                ConnectException::class,
                ['retry_on_connection_issue' => true],
                ['retry_on_connection_issue' => false],
                false
            ],
            'retry enabled guard is respected' => [
                NetworkException::class,
                ['retry_on_connection_issue' => true],
                ['retry_enabled' => false],
                false
            ],
            'retry limit guard is respected' => [
                ConnectException::class,
                ['retry_on_connection_issue' => true, 'max_retry_attempts' => 0],
                [],
                false
            ],
            'method guard is respected' => [
                NetworkException::class,
                ['retry_on_connection_issue' => true, 'retry_on_methods' => ['POST']],
                [],
                false
            ]
        ];
    }

    /**
     * Test that setting `retry_enabled` to FALSE on an individual request actually disables retries
     */
    public function testRetryEnableSettingOverridesDefaultConfigurationPerRequest(): void
    {
        $responses = [
            new Response(429, [], 'Wait'), // Queue for request with retry enabled
            new Response(200, [], 'Good'),

            new Response(429, [], 'Wait'), // Queue for request with retry disabled
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory());
        $client = new Client(['handler' => $stack]);

        // Default should retry and get the response with 200
        $response = $client->get('/');
        $this->assertEquals(200, $response->getStatusCode());

        // Now we disable retry and we should get the 429

        try {
            $response = $client->get('/', ['retry_enabled' => false]);
            $code = $response->getStatusCode();
        } catch (ClientException $e) {
            $code = $e->getResponse()->getStatusCode();
        }

        $this->assertEquals(429, $code); // should be the first response queued
    }

    /**
     * Test that modifying request and options inside the retry callback works
     */
    public function testRetryCallbackReferenceModification(): void
    {
        // Build one response with 429 headers and one good one
        $responses = [
            new Response(429, [], 'Wait'),
            new Response(200, [], 'Good')
        ];

        $testRequest = null;
        $testOptions = null;

        // Use a middleware to grab the request and options arguments to store
        // them for validation. This gets executed after GuzzleRetryMiddleware.
        $middleware = function ($handler) use (&$testRequest, &$testOptions) {
            return function ($request, $options) use ($handler, &$testRequest, &$testOptions) {
                $testRequest = $request;
                $testOptions = $options;
                return $handler($request, $options);
            };
        };

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory());
        $stack->push($middleware);

        $client = new Client([
            'handler' => $stack,

            // set some defaults in Guzzle...
            'default_retry_multiplier' => 0,
            'on_retry_callback'        => function ($attemptNumber, $delay, &$request, &$options) {
                $request = $request->withHeader('TestHeader', 'GoodHeader');
                $options['TestOption'] = 'GoodOption';
            }
        ]);

        $client->request('GET', '/');

        $this->assertEquals('GoodHeader', $testRequest->getHeaderLine('TestHeader'));
        $this->assertArrayHasKey('TestOption', $testOptions ?? []);
        $this->assertEquals('GoodOption', $testOptions['TestOption']);
    }

    public function testNonIntegerRetryAfterHeader(): void
    {
        $calculatedDelay = null;

        $responses = [
            new Response(429, ['Retry-After' => '3.2'], 'Wait'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'on_retry_callback' => function ($numRetries, $delay) use (&$calculatedDelay) {
                $calculatedDelay = $delay;
            }
        ]));

        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/');

        $this->assertEquals(3.2, $calculatedDelay);
    }

    public function testCustomDateFormatInRetryAfterHeader(): void
    {
        $calculatedDelay = null;

        $responses = [
            new Response(
                429,
                ['Retry-After' => (new DateTimeImmutable())->modify('+2 seconds')->format(DateTime::ATOM)],
                'Wait'
            ),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'retry_after_date_format' => DateTime::ATOM,
            'on_retry_callback' => function ($numRetries, $delay) use (&$calculatedDelay) {
                $calculatedDelay = $delay;
            }
        ]));

        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/');
        $this->assertSame(2.0, $calculatedDelay);
    }

    public function testMaxAllowableTimeoutSecs(): void
    {
        $calculatedDelays = [];

        $responses = [
            new Response(429, [], 'Wait'),
            new Response(429, [], 'Wait'),
            new Response(429, [], 'Wait'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'max_allowable_timeout_secs' => 2,
            'on_retry_callback' => function ($numRetries, $delay) use (&$calculatedDelays) {
                $calculatedDelays[$numRetries] = $delay;
            }
        ]));

        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/');
        $this->assertSame([1 => 1.5, 2 => 2.0, 3 => 2.0], $calculatedDelays);
    }

    public function testDecideCallback(): void
    {
        $numTotalRetries = 0;
        $responses = [
            new Response(429, [], 'Wait'),
            new Response(201, [], 'Erroneous content'),
            new Response(202, [], 'More erroneous content'),
            new Response(200, [], 'Good content')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'max_allowable_timeout_secs' => 2,
            'should_retry_callback' =>
                function (array $options, ?ResponseInterface $response, RequestInterface $request) {
                    return $response
                        && $response->getStatusCode() !== 200
                        && $request->hasHeader('x-header')
                    ;
                },
            'on_retry_callback' => function () use (&$numTotalRetries) {
                $numTotalRetries++;
            }
        ]));

        $client = new Client(['handler' => $stack]);
        $client->request('GET', '/', [RequestOptions::HEADERS => ['x-header' => '123']]);
        $this->assertSame(3, $numTotalRetries);
    }

    public function testNoRetryIfMethodSpecifiedAndDoesNotMatch(): void
    {
        $this->expectException(ClientException::class);
        $this->expectExceptionMessage('429');

        $responses = [
            new Response(429, [], 'Wait'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'retry_on_methods' => ['GET', 'POST']
        ]));
        $client = new Client(['handler' => $stack]);
        $client->request('PATCH', '/');
    }

    public function testRetryIfMethodSpecifiedAndMatches(): void
    {
        $responses = [
            new Response(429, [], 'Wait'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'retry_on_methods' => ['GET', 'POST']
        ]));
        $client = new Client(['handler' => $stack]);
        $response = $client->request('GET', '/');

        $this->assertEquals('Good', (string) $response->getBody());
    }

    public function testRetryIfMethodNotSpecified(): void
    {
        $responses = [
            new Response(429, [], 'Wait'),
            new Response(200, [], 'Good')
        ];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory());
        $client = new Client(['handler' => $stack]);
        $response = $client->request('PATCH', '/');

        $this->assertEquals('Good', (string) $response->getBody());
    }

    /**
     * @dataProvider providerForStackedMiddlewareKeepsItsOwnRules
     * @param array<int,array<string,mixed>> $middlewareOptions
     */
    public function testStackedMiddlewareKeepsItsOwnRules(
        string $method,
        int $statusCode,
        bool $shouldRetry,
        array $middlewareOptions
    ): void {
        $retryCounts = [0, 0];
        $responses = [
            new Response($statusCode, [], 'Initial response'),
            new Response(200, [], 'Retried response')
        ];
        $stack = HandlerStack::create(new MockHandler($responses));

        foreach ($middlewareOptions as $index => $options) {
            $options['on_retry_callback'] = function () use (&$retryCounts, $index): void {
                ++$retryCounts[$index];
            };
            $stack->push(GuzzleRetryMiddleware::factory($options));
        }

        $client = new Client(['handler' => $stack, 'http_errors' => false]);
        $response = $client->request($method, '/');

        $this->assertSame($shouldRetry ? 200 : $statusCode, $response->getStatusCode());
        $this->assertSame($shouldRetry ? 1 : 0, array_sum($retryCounts));
    }

    /**
     * @return array<int,array{string,int,bool,array<int,array<string,mixed>>}>
     */
    public function providerForStackedMiddlewareKeepsItsOwnRules(): array
    {
        $rateLimitPolicy = [
            'retry_on_status' => [429],
            'retry_on_methods' => '*',
            'max_retry_attempts' => 1,
            'default_retry_multiplier' => 0
        ];
        $serverErrorPolicy = [
            'retry_on_status' => [500, 503, 504],
            'retry_on_methods' => ['GET'],
            'max_retry_attempts' => 1,
            'default_retry_multiplier' => 0
        ];
        $middlewareOrders = [
            [$rateLimitPolicy, $serverErrorPolicy],
            [$serverErrorPolicy, $rateLimitPolicy]
        ];
        $cases = [
            ['GET', 429, true],
            ['POST', 429, true],
            ['GET', 500, true],
            ['GET', 503, true],
            ['GET', 504, true],
            ['POST', 500, false]
        ];
        $data = [];

        foreach ($middlewareOrders as $middlewareOptions) {
            foreach ($cases as [$method, $statusCode, $shouldRetry]) {
                $data[] = [$method, $statusCode, $shouldRetry, $middlewareOptions];
            }
        }

        return $data;
    }

    public function testStackedMiddlewareKeepIndependentRetryLimits(): void
    {
        $retryCounts = [0, 0];
        $responses = [
            new Response(429),
            new Response(429),
            new Response(429),
            new Response(429),
            new Response(200)
        ];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'retry_on_status' => [429],
            'max_retry_attempts' => 3,
            'default_retry_multiplier' => 0,
            'on_retry_callback' => function () use (&$retryCounts): void {
                ++$retryCounts[0];
            }
        ]));
        $stack->push(GuzzleRetryMiddleware::factory([
            'retry_on_status' => [429],
            'max_retry_attempts' => 1,
            'default_retry_multiplier' => 0,
            'on_retry_callback' => function () use (&$retryCounts): void {
                ++$retryCounts[1];
            }
        ]));

        $client = new Client(['handler' => $stack, 'http_errors' => false]);
        $response = $client->request('GET', '/');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([3, 1], $retryCounts);
    }

    public function testClientAndRequestOptionsOverrideEachMiddlewareConfiguration(): void
    {
        $responses = [
            new Response(503),
            new Response(200),
            new Response(504),
            new Response(200)
        ];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'retry_on_status' => [429],
            'default_retry_multiplier' => 0
        ]));
        $stack->push(GuzzleRetryMiddleware::factory([
            'retry_on_status' => [500],
            'default_retry_multiplier' => 0
        ]));

        $client = new Client([
            'handler' => $stack,
            'http_errors' => false,
            'retry_on_status' => [503]
        ]);
        $clientResponse = $client->request('GET', '/client-option');
        $requestResponse = $client->request('GET', '/request-option', ['retry_on_status' => [504]]);

        $this->assertSame(200, $clientResponse->getStatusCode());
        $this->assertSame(200, $requestResponse->getStatusCode());
    }

    public function testRetryCallbackChangesStayLocalToTheirMiddleware(): void
    {
        $retryCounts = [0, 0];
        $responses = [
            new Response(429),
            new Response(503),
            new Response(200)
        ];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleRetryMiddleware::factory([
            'retry_on_status' => [429],
            'default_retry_multiplier' => 0,
            'on_retry_callback' => function ($count, $delay, &$request, &$options) use (&$retryCounts): void {
                ++$retryCounts[0];
                $options['retry_on_status'] = [503];
            }
        ]));
        $stack->push(GuzzleRetryMiddleware::factory([
            'retry_on_status' => [500],
            'default_retry_multiplier' => 0,
            'on_retry_callback' => function () use (&$retryCounts): void {
                ++$retryCounts[1];
            }
        ]));

        $client = new Client(['handler' => $stack, 'http_errors' => false]);
        $response = $client->request('GET', '/');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([2, 0], $retryCounts);
    }

    public function testRejectedRequestUsesTheMatchingMiddlewarePolicy(): void
    {
        $retryCounts = [0, 0];
        $stack = HandlerStack::create(new MockHandler([
            new ConnectException('timeout', new Request('GET', '/')),
            new Response(200)
        ]));
        $stack->push(GuzzleRetryMiddleware::factory([
            'retry_on_timeout' => true,
            'max_retry_attempts' => 1,
            'default_retry_multiplier' => 0,
            'on_retry_callback' => function () use (&$retryCounts): void {
                ++$retryCounts[0];
            }
        ]));
        $stack->push(GuzzleRetryMiddleware::factory([
            'retry_on_timeout' => false,
            'max_retry_attempts' => 1,
            'default_retry_multiplier' => 0,
            'on_retry_callback' => function () use (&$retryCounts): void {
                ++$retryCounts[1];
            }
        ]));

        $client = new Client(['handler' => $stack, 'http_errors' => false]);
        $response = $client->request('GET', '/');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([1, 0], $retryCounts);
    }

    public function testConcurrentRequestsKeepRetryStateSeparate(): void
    {
        $retryCounts = [0, 0];
        $stack = HandlerStack::create(new MockHandler([
            new Response(429),
            new Response(200),
            new Response(500),
            new Response(200)
        ]));
        $stack->push(GuzzleRetryMiddleware::factory([
            'retry_on_status' => [429],
            'default_retry_multiplier' => 0,
            'on_retry_callback' => function () use (&$retryCounts): void {
                ++$retryCounts[0];
            }
        ]));
        $stack->push(GuzzleRetryMiddleware::factory([
            'retry_on_status' => [500],
            'default_retry_multiplier' => 0,
            'on_retry_callback' => function () use (&$retryCounts): void {
                ++$retryCounts[1];
            }
        ]));

        $client = new Client(['handler' => $stack, 'http_errors' => false]);
        $rateLimitPromise = $client->requestAsync('GET', '/rate-limit');
        $serverErrorPromise = $client->requestAsync('GET', '/server-error');

        $this->assertSame(200, $rateLimitPromise->wait()->getStatusCode());
        $this->assertSame(200, $serverErrorPromise->wait()->getStatusCode());
        $this->assertSame([1, 1], $retryCounts);
    }
}
