<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Client\Auth;

use AX\ApiScheduling\Common\ApiException;
use AX\ApiScheduling\Common\ErrorCode;

/**
 * Placeholder for HMAC signature auth. The SPI slot is reserved; first release
 * does not implement a concrete signing scheme (per decision Q8).
 */
class HmacSignatureAuth implements AuthInterface
{
    public function supports(): string
    {
        return 'hmac_signature';
    }

    public function apply(AuthContext $context, array &$options): void
    {
        throw new ApiException(ErrorCode::AUTH_FAILED, 'hmac_signature auth is not implemented in this release');
    }
}
