<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Api;

use AX\ApiScheduling\Common\ApiException;
use AX\ApiScheduling\Common\BooleanValue;
use AX\ApiScheduling\Common\ErrorCode;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Contract\ResponseInterface;
use Psr\Http\Message\ResponseInterface as PsrResponseInterface;
use Throwable;

/**
 * Shared JSON response helpers for the management API. All responses use the
 * same Result envelope as the SDK so the page has one shape to handle.
 */
abstract class BaseController
{
    /**
     * @Inject
     * @var ResponseInterface
     */
    protected $response;

    /**
     * @param mixed $data
     */
    protected function success($data, string $message = 'ok'): PsrResponseInterface
    {
        return $this->json([
            'success' => true,
            'code' => ErrorCode::OK,
            'message' => $message,
            'data' => $data,
        ]);
    }

    protected function fail(int $code, string $message = ''): PsrResponseInterface
    {
        if ($message === '') {
            $message = ErrorCode::message($code);
        }
        return $this->json([
            'success' => false,
            'code' => $code,
            'message' => $message,
            'data' => null,
        ]);
    }

    /**
     * Runs $fn and converts thrown ApiException / Throwable into the uniform
     * error envelope. Management API never leaks raw exceptions to the page.
     */
    protected function guard(callable $fn): PsrResponseInterface
    {
        try {
            return $fn();
        } catch (ApiException $e) {
            return $this->fail($e->getCode(), $e->getMessage());
        } catch (Throwable $e) {
            return $this->fail(ErrorCode::INTERNAL_ERROR, $e->getMessage());
        }
    }

    protected function json(array $payload): PsrResponseInterface
    {
        /** @var ResponseInterface $response */
        $response = $this->response;
        return $response->json($payload);
    }

    /**
     * Parses a boolean request field without PHP's cast trap.
     *
     * `(bool) 'false'` is true, so a form-encoded or string JSON value would
     * silently enable something the caller asked to disable. See
     * Common\BooleanValue for the accepted spellings.
     *
     * @param mixed $value
     */
    protected function toBool($value, bool $default): bool
    {
        return BooleanValue::parse($value, $default);
    }
}
