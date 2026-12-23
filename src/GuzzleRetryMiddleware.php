<?php

/**
 * Guzzle Retry Middleware Library
 *
 * @license https://opensource.org/licenses/MIT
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

use ArrayObject;
use Closure;
use DateTime;
use LogicException;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

use function call_user_func;
use function call_user_func_array;
use function in_array;
use function is_callable;

/**
 * Retry After Middleware
 *
 * Guzzle 8 middleware that retries requests when encountering responses
 * with certain conditions (429 or 503).  This middleware also respects
 * the `RetryAfter` header
 *
 * @author Casey McLaughlin <caseyamcl@gmail.com>
 */
class GuzzleRetryMiddleware
{
    private const INTERNAL_STATE_OPTION = '_guzzle_retry_middleware_state';

    // HTTP date format
    public const RETRY_AFTER_DATE_FORMAT = 'D, d M Y H:i:s T';

    // Default retry counter (off by default; set 'expose_retry_header' to true in the options)
    public const RETRY_HEADER = 'X-Retry-Counter';

    // Default remote retry-after header
    public const RETRY_AFTER_HEADER_NAME = 'Retry-After';

    // Default HTTP methods to retry (all)
    public const REQUEST_METHODS_ALL = '*';

    /**
     * @var array<string,mixed>
     */
    private array $defaultOptions = [
        // Retry enabled.  Toggle retry on or off per request
        'retry_enabled'                    => true,

        // If server doesn't provide a Retry-After header, then set a default back-off delay
        // NOTE: This can either be a float, or it can be a callable that returns a (accepts count and response|null)
        'default_retry_multiplier'         => 1.5,

        // Set a maximum number of attempts per request
        'max_retry_attempts'               => 10,

        // Maximum allowable timeout seconds
        'max_allowable_timeout_secs'       => 300,

        // Give up after seconds
        'give_up_after_secs'               => 1800,

        // Set this to TRUE to retry only if the HTTP Retry-After header is specified
        'retry_only_if_retry_after_header' => false,

        // Only retry when status is equal to these response codes
        'retry_on_status'                  => ['429', '503'],

        // Callback to trigger before delay occurs (accepts count, delay, request, response, options)
        'on_retry_callback'                => null,

        // Retry on connection issues?
        'retry_on_connection_issue'       => false,

        // Legacy option; kept for backwards compatibility
        'retry_on_timeout'                 => false,

        // Add the number of retries to an X-Header
        'expose_retry_header'              => false,

        // The header key
        'retry_header'                     => self::RETRY_HEADER,

        // The retry after header key
        'retry_after_header'               => self::RETRY_AFTER_HEADER_NAME,

        // Date format
        'retry_after_date_format'          => self::RETRY_AFTER_DATE_FORMAT,

        // Request method
        'retry_on_methods'                 => self::REQUEST_METHODS_ALL,

        // Decider callback
        'should_retry_callback'            => null
    ];

    /**
     * @var callable
     */
    private $nextHandler;

    private string $instanceKey;

    /**
     * Provides a closure that can be pushed onto the handler stack
     *
     * Example:
     * <code>$handlerStack->push(GuzzleRetryMiddleware::factory());</code>
     *
     * @param array<string,mixed> $defaultOptions
     * @return Closure
     */
    public static function factory(array $defaultOptions = []): Closure
    {
        return function (callable $handler) use ($defaultOptions): self {
            return new static($handler, $defaultOptions);
        };
    }

    /**
     * GuzzleRetryMiddleware constructor.
     *
     * @param callable $nextHandler
     * @param array<string,mixed> $runtimeDefaultOptions
     */
    final public function __construct(callable $nextHandler, array $runtimeDefaultOptions = [])
    {
        $this->nextHandler = $nextHandler;
        $this->instanceKey = (string) spl_object_id($this);
        $this->defaultOptions = array_replace($this->defaultOptions, $runtimeDefaultOptions);
    }

    /**
     * @param RequestInterface $request
     * @param array<string,mixed> $runtimeOptions
     * @return Promise
     */
    public function __invoke(RequestInterface $request, array $runtimeOptions): Promise
    {
        $state = $runtimeOptions[self::INTERNAL_STATE_OPTION] ?? new ArrayObject();
        unset($runtimeOptions[self::INTERNAL_STATE_OPTION]);

        if (! $state instanceof ArrayObject) {
            $state = new ArrayObject();
        }

        if ($state->offsetExists($this->instanceKey)) {
            $instanceState = $state[$this->instanceKey];
            $options = $instanceState['options'];
            $forwardOptions = $instanceState['forward_options'];
        } else {
            // Combine options with defaults specified by this middleware
            $options = array_replace($this->defaultOptions, $runtimeOptions);
            $forwardOptions = $runtimeOptions;
        }

        // Set the retry counter if not already set
        if (! isset($options['retry_count'])) {
            $options['retry_count'] = 0;
        }

        // First request? Set default values...
        if ($options['retry_count'] === 0) {
            $options['request_timestamp'] = time();
            $options['first_request_timestamp'] = time();
        } else { // ...or, set the request_timestamp
            $delay = (isset($options['delay']) && is_int($options['delay']))
                ? (int) ($options['delay'] / 1000)
                : 0;
            $options['request_timestamp'] = time() + $delay;
        }

        $state[$this->instanceKey] = [
            'options' => $options,
            'forward_options' => $forwardOptions
        ];
        $options[self::INTERNAL_STATE_OPTION] = $state;
        $forwardOptions[self::INTERNAL_STATE_OPTION] = $state;

        $next = $this->nextHandler;
        return $next($request, $forwardOptions)
            ->then(
                $this->onFulfilled($request, $options),
                $this->onRejected($request, $options)
            );
    }

    /**
     * No exceptions were thrown during processing
     *
     * Depending on where this middleware is in the stack, the response could still
     * be unsuccessful (e.g., 429 or 503), so check to see if it should be retried
     *
     * @param RequestInterface $request
     * @param array<string,mixed> $options
     * @return callable
     */
    protected function onFulfilled(RequestInterface $request, array $options): callable
    {
        return function (ResponseInterface $response) use ($request, $options) {
            return $this->shouldRetryHttpResponse($options, $request, $response)
                ? $this->doRetry($request, $options, $response)
                : $this->returnResponse($options, $response);
        };
    }

    /**
     * An exception or error was thrown during processing
     *
     * If the reason is a BadResponseException exception, check to see if
     * the request can be retried.  Otherwise, pass it on.
     *
     * @param RequestInterface $request
     * @param array<string,mixed> $options
     * @return callable
     */
    protected function onRejected(RequestInterface $request, array $options): callable
    {
        return function (Throwable $reason) use ($request, $options): PromiseInterface {
            // If was bad response exception, test if we retry based on the response headers
            if ($reason instanceof BadResponseException) {
                if ($this->shouldRetryHttpResponse($options, $request, $reason->getResponse())) {
                    return $this->doRetry($request, $options, $reason->getResponse(), $reason);
                }
            // If this was a connection exception, test to see if we should retry based on connect timeout rules
            } elseif ($reason instanceof ConnectException) {
                // If was another type of exception, test if we should retry based on timeout rules
                if ($this->shouldRetryConnectException($options, $request)) {
                    return $this->doRetry($request, $options, null, $reason);
                }
            } elseif ($reason instanceof NetworkException) {
                if ($this->shouldRetryConnectException($options, $request)) {
                    return $this->doRetry($request, $options, null, $reason);
                }
            }

            // If made it here, then we have decided not to retry the request
            return Create::rejectionFor($reason);
        };
    }

    /**
     * Decide whether to retry on connection exception
     *
     * @param array<string,mixed> $options
     * @param RequestInterface $request
     * @return bool
     */
    protected function shouldRetryConnectException(array $options, RequestInterface $request): bool
    {
        return $options['retry_enabled']
            && (($options['retry_on_connection_issue'] ?? false) || ($options['retry_on_timeout'] ?? false))
            && $this->hasTimeAvailable($options) !== false
            && $this->countRemainingRetries($options) > 0
            && $this->ensureMethod($options, $request);
    }

    /**
     * @param array<string,mixed> $options
     * @param RequestInterface $request
     * @return bool
     */
    protected function ensureMethod(array $options, RequestInterface $request): bool
    {
        if ($options['retry_on_methods'] === self::REQUEST_METHODS_ALL) {
            return true;
        } else {
            $reqMethods = array_map('strtoupper', (array) $options['retry_on_methods']);
            return in_array(strtoupper($request->getMethod()), $reqMethods);
        }
    }

    /**
     * Check whether to retry a request that received an HTTP response
     *
     * This checks three things:
     *
     * 1. The response status code against the status codes that should be retried
     * 2. The number of attempts made thus far for this request
     * 3. If the 'give_up_after_secs' option is set, time is still available
     *
     * @param array<string,mixed> $options
     * @param RequestInterface $request
     * @param ResponseInterface|null $response
     * @return bool  TRUE if the response should be retried, FALSE if not
     */
    protected function shouldRetryHttpResponse(
        array $options,
        RequestInterface $request,
        ?ResponseInterface $response = null
    ): bool {
        $statuses = array_map('intval', (array) $options['retry_on_status']);
        $hasRetryAfterHeader = $response && $response->hasHeader(self::RETRY_AFTER_HEADER_NAME);

        // Abort if next request time would be greater than the time
        if ((int) $options['give_up_after_secs'] > 0) {
            $delayTimeout = ($this->determineDelayTimeout($options, $response, false));
            $nextRequestTime = (float) $options['first_request_timestamp'] + $delayTimeout;
            $giveUpAfterTime = (float) $options['first_request_timestamp'] + $options['give_up_after_secs'];
            if ($nextRequestTime > $giveUpAfterTime) {
                return false;
            }
        }

        switch (true) {
            case $options['retry_enabled'] === false:
            case $this->hasTimeAvailable($options) === false:
            case $this->countRemainingRetries($options) === 0:
            case (! $this->ensureMethod($options, $request)):
                return false;

            // Has 'should_retry_callback' option?
            case $options['should_retry_callback']:
                $callbackOptions = $options;
                unset($callbackOptions[self::INTERNAL_STATE_OPTION]);
                return (bool) call_user_func(
                    $options['should_retry_callback'],
                    $callbackOptions,
                    $response,
                    $request
                );

            // No Retry-After header, and it is required?  Give up!
            // (note: this must be after the 'should_retry_callback' case)
            case (! $hasRetryAfterHeader && $options['retry_only_if_retry_after_header']):
                return false;

            // Conditions met; see if status code matches one that can be retried
            default:
                $statusCode = $response ? $response->getStatusCode() : 0;
                return in_array($statusCode, $statuses, true);
        }
    }

    /**
     * Count the number of retries remaining.  Always returns 0 or greater.
     *
     * @param array<string,mixed> $options
     * @return int
     */
    protected function countRemainingRetries(array $options): int
    {
        $retryCount = isset($options['retry_count']) ? (int) $options['retry_count'] : 0;

        $numAllowed = isset($options['max_retry_attempts'])
            ? (int) $options['max_retry_attempts']
            : $this->defaultOptions['max_retry_attempts'];

        return (int) max([$numAllowed - $retryCount, 0]);
    }

    /**
     * Retry the request
     *
     * Increments the retry count, determines the delay (timeout), executes callbacks, sleeps, and re-sends the request
     *
     * @param RequestInterface $request
     * @param array<string,mixed> $options
     * @param ResponseInterface|null $response
     * @param Throwable|null $exception If this was called due to a ConnectException, then that is included
     * @return Promise
     */
    protected function doRetry(
        RequestInterface $request,
        array $options,
        ?ResponseInterface $response = null,
        ?Throwable $exception = null
    ): Promise {
        /** @var ArrayObject<string,array{options:array<string,mixed>,forward_options:array<string,mixed>}> $state */
        $state = $options[self::INTERNAL_STATE_OPTION];
        unset($options[self::INTERNAL_STATE_OPTION]);

        // Increment the retry count
        ++$options['retry_count'];

        // Determine the delay timeout
        $delayTimeout = $this->determineDelayTimeout($options, $response);

        // Init delay
        // https://docs.guzzlephp.org/en/stable/request-options.html#delay
        $options['delay'] = (int) ($delayTimeout * 1e3);

        // Callback?
        if ($options['on_retry_callback']) {
            $optionsBeforeCallback = $options;
            call_user_func_array(
                $options['on_retry_callback'],
                [
                    (int) $options['retry_count'],
                    $delayTimeout,
                    &$request,
                    &$options,
                    $response,
                    $exception
                ]
            );

            $instanceState = $this->getInstanceState($state);
            $instanceState['forward_options'] = $this->mergeCallbackOptions(
                $instanceState['forward_options'],
                $optionsBeforeCallback,
                $options
            );
        } else {
            $instanceState = $this->getInstanceState($state);
        }

        $instanceState['forward_options'] = $this->mergeDelayOption($instanceState['forward_options'], $options);
        $instanceState['options'] = $options;
        $state[$this->instanceKey] = $instanceState;
        $options[self::INTERNAL_STATE_OPTION] = $state;

        // Return
        return $this($request, $options);
    }

    /**
     * Apply callback changes to request options without forwarding this middleware's retry configuration.
     *
     * @param array<string,mixed> $forwardOptions
     * @param array<string,mixed> $beforeCallback
     * @param array<string,mixed> $afterCallback
     * @return array<string,mixed>
     */
    private function mergeCallbackOptions(array $forwardOptions, array $beforeCallback, array $afterCallback): array
    {
        $middlewareOptions = array_keys($this->defaultOptions);
        $middlewareOptions[] = 'retry_count';
        $middlewareOptions[] = 'request_timestamp';
        $middlewareOptions[] = 'first_request_timestamp';

        foreach ($beforeCallback as $name => $value) {
            if (in_array($name, $middlewareOptions, true)) {
                continue;
            }

            if (! array_key_exists($name, $afterCallback)) {
                unset($forwardOptions[$name]);
            } elseif ($afterCallback[$name] !== $value) {
                $forwardOptions[$name] = $afterCallback[$name];
            }
        }

        foreach ($afterCallback as $name => $value) {
            if (! array_key_exists($name, $beforeCallback) && ! in_array($name, $middlewareOptions, true)) {
                $forwardOptions[$name] = $value;
            }
        }

        return $forwardOptions;
    }

    /**
     * @param ArrayObject<string,mixed> $state
     * @return array{options:array<string,mixed>,forward_options:array<string,mixed>}
     */
    private function getInstanceState(ArrayObject $state): array
    {
        if (! $state->offsetExists($this->instanceKey)) {
            throw new LogicException('Retry middleware state is missing or invalid.');
        }

        $instanceState = $state->offsetGet($this->instanceKey);

        if (
            ! is_array($instanceState)
            || ! isset($instanceState['options'])
            || ! is_array($instanceState['options'])
            || ! isset($instanceState['forward_options'])
            || ! is_array($instanceState['forward_options'])
        ) {
            throw new LogicException('Retry middleware state is missing or invalid.');
        }

        return $instanceState;
    }

    /**
     * @param array<string,mixed> $forwardOptions
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function mergeDelayOption(array $forwardOptions, array $options): array
    {
        if (array_key_exists('delay', $options)) {
            $forwardOptions['delay'] = $options['delay'];
        } else {
            unset($forwardOptions['delay']);
        }

        return $forwardOptions;
    }

    /**
     * @param array<string,mixed> $options
     * @param ResponseInterface $response
     * @return ResponseInterface
     */
    protected function returnResponse(array $options, ResponseInterface $response): ResponseInterface
    {
        if ($options['expose_retry_header'] === false || $options['retry_count'] === 0) {
            return $response;
        }

        return $response->withHeader($options['retry_header'], (string) $options['retry_count']);
    }

    /**
     * Determine the delay timeout
     *
     * Attempts to read and interpret the configured Retry-After header, or defaults
     * to a built-in incremental back-off algorithm.
     *
     * @param array<string,mixed> $options
     * @param ResponseInterface|null $response
     * @param bool $runRetryMultiplierCallback
     * @return float  The delay timeout, in seconds
     */
    protected function determineDelayTimeout(
        array $options,
        ?ResponseInterface $response = null,
        bool $runRetryMultiplierCallback = true
    ): float {
        $timeoutDerivedFromServer = false;

        // If 'default_retry_multiplier' option is callable, call it to determine the default timeout...
        if (is_callable($options['default_retry_multiplier']) && $runRetryMultiplierCallback) {
            $defaultDelayTimeout = (float) call_user_func(
                $options['default_retry_multiplier'],
                $options['retry_count'],
                $response
            );
        } elseif (! is_numeric($options['default_retry_multiplier'])) {
            $defaultDelayTimeout = 0;
        } else { // ...or if it is a numeric value (default), use that.
            $defaultDelayTimeout = (float) $options['default_retry_multiplier'] * $options['retry_count'];
        }

        // Retry-After can be a delay in seconds or a date
        // (see https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Retry-After)
        if ($response && $response->hasHeader($options['retry_after_header'])) {
            $timeout = $this->deriveTimeoutFromHeader(
                $response->getHeader($options['retry_after_header'])[0],
                $options['retry_after_date_format']
            );
            if ($timeout !== null) {
                $timeoutDerivedFromServer = true;
            } else {
                $timeout = $defaultDelayTimeout;
            }
        } else {
            $timeout = abs($defaultDelayTimeout);
        }

        // If the max_allowable_timeout_secs is set, ensure the timeout value is less than that
        if (! is_null($options['max_allowable_timeout_secs']) && abs($options['max_allowable_timeout_secs']) > 0) {
            $timeout = min(abs($timeout), (float) abs($options['max_allowable_timeout_secs']));
        } else {
            $timeout = abs($timeout);
        }

        // If 'give_up_after_secs' is set, account for it in determining the timeout
        if (! is_null($options['give_up_after_secs']) && ! $timeoutDerivedFromServer) {
            $giveUpAfterSecs = abs((float) $options['give_up_after_secs']);
            $timeSinceFirstReq = $options['request_timestamp'] - $options['first_request_timestamp'];
            $timeout = min($timeout, ($giveUpAfterSecs - $timeSinceFirstReq));
        }

        return $timeout;
    }

    /**
     * @param array<string,mixed> $options
     * @return bool
     */
    protected function hasTimeAvailable(array $options): bool
    {
        // If there is not a 'give_up_after_secs' option, or it is set to a non-truthy value, bail
        if (! $options['give_up_after_secs']) {
            return true;
        }

        $giveUpAfterTimestamp = $options['first_request_timestamp'] + abs(intval($options['give_up_after_secs']));
        return $options['request_timestamp'] < $giveUpAfterTimestamp;
    }

    /**
     * Attempt to derive the timeout from the `Retry-After` (or custom) header value
     *
     * The spec allows the header value to either be a number of seconds or a datetime.
     *
     * @param string $headerValue
     * @param string $dateFormat
     * @return float|null  The number of seconds to wait, or NULL if unsuccessful (invalid header)
     */
    protected function deriveTimeoutFromHeader(
        string $headerValue,
        string $dateFormat = self::RETRY_AFTER_DATE_FORMAT
    ): ?float {
        // The timeout will either be a number of seconds (int) or an HTTP-formatted date
        if (is_numeric($headerValue)) {
            $secs = (float) $headerValue;
            return (! is_finite($secs) || $secs < 0) ? null : (float) $headerValue;
        } elseif (
            $date = DateTime::createFromFormat(
                $dateFormat ?: self::RETRY_AFTER_DATE_FORMAT,
                trim($headerValue)
            )
        ) {
            return (float) $date->format('U') - time();
        }

        return null;
    }
}
