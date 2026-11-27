<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Client\Auth;

/**
 * Authentication SPI. Hosts can register additional strategies by binding an
 * implementation into AuthManager.
 */
interface AuthInterface
{
    public function supports(): string;

    /**
     * Apply credentials to the outgoing request options.
     *
     * @param array $options Guzzle-style request options (headers/query/etc.)
     */
    public function apply(AuthContext $context, array &$options): void;
}
