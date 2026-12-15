<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Client;

use AX\ApiScheduling\Client\Auth\AuthContext;
use AX\ApiScheduling\Client\Auth\AuthManager;
use AX\ApiScheduling\Common\ApiException;
use AX\ApiScheduling\Common\BooleanValue;
use AX\ApiScheduling\Common\ErrorCode;
use AX\ApiScheduling\Common\MetricsInterface;
use AX\ApiScheduling\Common\Result;
use AX\ApiScheduling\Common\Trace;
use Hyperf\Utils\Coroutine;

/**
 * The single outbound pipeline shared by synchronous invoke and async worker.
 * Steps: validate -> rate limit -> concurrency slot -> auth -> HTTP ->
 * parse -> retry/circuit accounting -> call log. Errors are normalized to a
 * Result; supplier exceptions never escape.
 */
class OutboundPipeline
{
    /** @var HttpTransport */
    private $transport;

    /** @var AuthManager */
    private $auth;

    /** @var RateLimiter */
    private $rateLimiter;

    /** @var ConcurrencyLimiterInterface */
    private $concurrency;

    /** @var CircuitBreaker */
    private $circuit;

    /** @var CallLogger */
    private $logger;

    /** @var MetricsInterface */
    private $metrics;

    public function __construct(
        HttpTransport $transport,
        AuthManager $auth,
        RateLimiter $rateLimiter,
        ConcurrencyLimiterInterface $concurrency,
        CircuitBreaker $circuit,
        CallLogger $logger,
        MetricsInterface $metrics
    ) {
        $this->transport = $transport;
        $this->auth = $auth;
        $this->rateLimiter = $rateLimiter;
        $this->concurrency = $concurrency;
        $this->circuit = $circuit;
        $this->logger = $logger;
        $this->metrics = $metrics;
    }

    public function execute(CallContext $context): Result
    {
        $snapshot = $context->snapshot;
        $policies = $snapshot->provider->policies;
        // Endpoint policies override provider policies for per-call settings (Q2/Q33).
        $mergedPolicies = array_merge($snapshot->provider->policies, $snapshot->endpoint->policies);
        $timeout = (float) ($snapshot->policy('timeout_sec', 10));
        $traceId = $context->traceId !== '' ? $context->traceId : Trace::newId();
        $started = microtime(true);
        $lease = null;
        $lastError = null;
        $lastResponseBody = null; // W-05：失败 Result 要带脱敏响应摘要供业务失败诊断
        $lastStatus = 0;          // W-05：失败 Result 带上最后一次 HTTP 状态码
        $attempt = 0;

        try {
            // 1) optional schema validation
            SchemaValidator::validate($snapshot, $context->envelope);

            // 2) two-level rate limit
            $this->rateLimiter->acquire($snapshot);

            // 3) concurrency slot (reserved pool for interactive, soft preemption)
            $lease = $this->concurrency->acquire($snapshot, $context->interactive, $timeout);

            // 4) circuit breaker (provider scope)
            $this->circuit->beforeCall($snapshot->provider->name, $policies);

            $maxAttempts = RetryPolicy::maxAttempts($mergedPolicies);

            // 5..7) HTTP + parse + retry
            while ($attempt < $maxAttempts) {
                $attempt++;
                $attemptStart = microtime(true);
                $status = 0;
                $responseBody = null;
                $requestOptions = [];
                try {
                    $requestOptions = $this->buildRequest($context, $traceId, $timeout);
                    [$status, $headers, $body] = $this->transport->request(
                        $requestOptions['_method'],
                        $requestOptions['_url'],
                        $requestOptions['options']
                    );
                    $responseBody = ResponseParser::parse($body, $this->headerValue($headers, 'Content-Type'));

                    if ($status >= 500) {
                        throw new ApiException(ErrorCode::UPSTREAM_5XX, 'upstream returned ' . $status);
                    }
                    if ($status >= 400) {
                        throw new ApiException(ErrorCode::UPSTREAM_4XX, 'upstream returned ' . $status);
                    }

                    $this->circuit->onSuccess($snapshot->provider->name);
                    $this->logAttempt($context, $traceId, $attempt, $requestOptions, $status, $responseBody, true, 0,
                        (int) ((microtime(true) - $attemptStart) * 1000));
                    $durationMs = (int) ((microtime(true) - $started) * 1000);
                    $this->metrics->increment('outbound.success', 1.0, ['provider' => $snapshot->provider->name]);
                    $this->metrics->timing('outbound.duration_ms', $durationMs, ['provider' => $snapshot->provider->name]);
                    return Result::ok($responseBody, $traceId, [
                        'status' => $status,
                        'attempt' => $attempt,
                        'registration' => $snapshot->name,
                    ]);
                } catch (ApiException $e) {
                    $lastError = $e;
                    $lastResponseBody = $responseBody; // 保留最后一次失败响应体（可能已被 parse）
                    $lastStatus = $status;              // http_errors=false，status 在抛 4xx/5xx 前已赋值
                    $durationMs = (int) ((microtime(true) - $attemptStart) * 1000);
                    $this->logAttempt($context, $traceId, $attempt, $requestOptions, $status, $responseBody, false,
                        $e->getCode(), $durationMs);
                    $this->circuit->onFailure($snapshot->provider->name, $policies);

                    if (!RetryPolicy::shouldRetry($e->getCode(), $mergedPolicies)
                        || $attempt >= $maxAttempts) {
                        break;
                    }
                    // Coroutine-safe backoff: yielding lets other requests (and
                    // lease releases) proceed instead of freezing the worker.
                    Coroutine::sleep(RetryPolicy::backoffMs($attempt, $mergedPolicies) / 1000);
                }
            }

            $code = $lastError ? $lastError->getCode() : ErrorCode::INTERNAL_ERROR;
            $message = $lastError ? $lastError->getMessage() : 'call failed';
            // W-05：失败 Result meta 注入脱敏响应摘要，业务失败落 last_error 时带上它。
            // 只补诊断数据，不改 code/message，也不影响成功路径的 meta。
            $failMeta = [
                'attempt' => $attempt,
                'registration' => $snapshot->name,
                'status' => $lastStatus,
            ];
            if ($lastResponseBody !== null) {
                $failMeta['response_summary'] = $this->logger->responseSummary($lastResponseBody);
            }
            $this->metrics->increment('outbound.failure', 1.0, ['provider' => $snapshot->provider->name, 'code' => (string) $code]);
            return Result::fail($code, $message, $traceId, $failMeta);
        } catch (ApiException $e) {
            $this->logAttempt($context, $traceId, $attempt, [], 0, null, false, $e->getCode(),
                (int) ((microtime(true) - $started) * 1000));
            $this->metrics->increment('outbound.failure', 1.0, ['provider' => $snapshot->provider->name, 'code' => (string) $e->getCode()]);
            return Result::fail($e->getCode(), $e->getMessage(), $traceId, ['registration' => $snapshot->name]);
        } finally {
            if ($lease) {
                $lease->release();
            }
        }
    }

    private function buildRequest(CallContext $context, string $traceId, float $timeout): array
    {
        $snapshot = $context->snapshot;
        $envelope = $context->envelope;
        $pathParams = $envelope['path'] ?? [];
        $path = $snapshot->endpoint->path;
        foreach ($pathParams as $key => $value) {
            $path = str_replace('{' . $key . '}', rawurlencode((string) $value), $path);
        }
        $url = $snapshot->provider->baseUrl . '/' . ltrim($path, '/');

        $options = [
            'headers' => array_merge($snapshot->provider->defaultHeaders, $envelope['header'] ?? []),
            'query' => $envelope['query'] ?? [],
            'timeout' => $timeout,
            'http_errors' => false,
        ];
        if (!empty($envelope['body'])) {
            $options['json'] = $envelope['body'];
        }
        $options['headers']['X-Trace-Id'] = $traceId;

        $authContext = new AuthContext($snapshot, $context->envelope, $traceId);
        // 按鉴权归属决策树取有效凭据；空数组表示不带鉴权头，直接跳过 auth。
        $credentials = $authContext->effectiveCredentials();
        if ($credentials) {
            $authType = (string) ($credentials['type'] ?? 'api_key');
            $this->auth->apply($authType, $authContext, $options);
        }

        return [
            '_method' => $snapshot->endpoint->method,
            '_url' => $url,
            'options' => $options,
        ];
    }

    private function logAttempt(
        CallContext $context,
        string $traceId,
        int $attempt,
        array $requestOptions,
        int $status,
        $responseBody,
        bool $success,
        int $errorCode,
        int $durationMs
    ): void {
        $snapshot = $context->snapshot;
        $this->logger->log([
            'trace_id' => $traceId,
            'registration_name' => $snapshot->name,
            'provider_name' => $snapshot->provider->name,
            // 调用记录按 provider/endpoint 拆分，endpoint_name 单独落库便于筛选与聚合。
            'endpoint_name' => $snapshot->endpoint->name,
            'task_id' => $context->taskId,
            'status_code' => $status,
            'error_code' => $errorCode,
            'duration_ms' => $durationMs,
            'attempt' => $attempt,
            'request_summary' => $this->logger->requestSummary(
                $snapshot->toArray(),
                $context->envelope,
                // 策略可能来自页面填的字符串（"false"），(bool) 强转会变成 true（P-018）。
                BooleanValue::parse($snapshot->policy('log_body', $snapshot->endpoint->logBody), false)
            ),
            'response_summary' => $responseBody === null ? '' : $this->logger->responseSummary($responseBody),
            'success' => $success,
        ]);
    }

    private function headerValue(array $headers, string $name): string
    {
        foreach ($headers as $key => $values) {
            if (strcasecmp($key, $name) === 0) {
                return is_array($values) ? (string) reset($values) : (string) $values;
            }
        }
        return '';
    }
}
