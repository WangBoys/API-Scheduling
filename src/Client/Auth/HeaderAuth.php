<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Client\Auth;

use AX\ApiScheduling\Common\ApiException;
use AX\ApiScheduling\Common\ErrorCode;

/**
 * API Key / Bearer token sent as a header. Credential field names are
 * configurable in the provider's credentials map.
 */
class HeaderAuth implements AuthInterface
{
    public function supports(): string
    {
        return 'header';
    }

    public function apply(AuthContext $context, array &$options): void
    {
        // 凭据按归属决策树取有效凭据（统一=provider，非统一=endpoint 自有），不再固定读 provider。
        $creds = $context->effectiveCredentials();
        $type = strtolower((string) ($creds['type'] ?? 'api_key'));

        $headerName = (string) ($creds['header'] ?? ($type === 'bearer' ? 'Authorization' : 'X-API-Key'));
        $value = (string) ($creds['value'] ?? $creds['token'] ?? $creds['api_key'] ?? '');

        if ($value === '') {
            throw new ApiException(ErrorCode::AUTH_FAILED, 'header credential value is empty');
        }
        if ($type === 'bearer' && stripos($headerName, 'authorization') !== false) {
            if (stripos($value, 'bearer ') !== 0) {
                $value = 'Bearer ' . $value;
            }
        }
        $options['headers'][$headerName] = $value;
    }
}
