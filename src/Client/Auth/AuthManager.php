<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Client\Auth;

use DG\ApiScheduling\Common\ApiException;
use DG\ApiScheduling\Common\ErrorCode;

/**
 * Auth SPI registry. Default strategies are registered in the constructor;
 * hosts can add their own via register().
 */
class AuthManager
{
    /** @var array<string,AuthInterface> */
    private $strategies = [];

    public function __construct(
        HeaderAuth $headerAuth,
        OAuth2ClientCredentials $oauth,
        HmacSignatureAuth $hmac
    ) {
        $this->register($headerAuth);
        $this->register($oauth);
        $this->register($hmac);
    }

    public function register(AuthInterface $strategy): void
    {
        $this->strategies[$strategy->supports()] = $strategy;
    }

    /**
     * @param array $options Guzzle-style request options; modified in place
     */
    public function apply(string $type, AuthContext $context, array &$options): void
    {
        $strategy = $this->strategies[$type] ?? null;
        if (!$strategy) {
            throw new ApiException(ErrorCode::AUTH_FAILED, "auth strategy [{$type}] not registered");
        }
        $strategy->apply($context, $options);
    }
}
