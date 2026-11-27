<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Client\Auth;

use AX\ApiScheduling\Registry\Model\RegistrationSnapshot;

final class AuthContext
{
    /** @var RegistrationSnapshot */
    public $snapshot;

    /** @var array */
    public $options;

    /** @var string */
    public $traceId;

    public function __construct(RegistrationSnapshot $snapshot, array $options, string $traceId)
    {
        $this->snapshot = $snapshot;
        $this->options = $options;
        $this->traceId = $traceId;
    }
}
