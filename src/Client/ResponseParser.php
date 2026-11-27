<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Client;

use AX\ApiScheduling\Common\ApiException;
use AX\ApiScheduling\Common\ErrorCode;

final class ResponseParser
{
    /**
     * @return mixed decoded JSON (or raw string)
     */
    public static function parse(string $body, string $contentType)
    {
        if ($body === '') {
            return null;
        }
        if (stripos($contentType, 'json') !== false) {
            $decoded = json_decode($body, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new ApiException(ErrorCode::UPSTREAM_BAD_RESPONSE, 'upstream returned invalid JSON');
            }
            return $decoded;
        }
        return $body;
    }
}
