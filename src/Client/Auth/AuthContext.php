<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Client\Auth;

use DG\ApiScheduling\Registry\Model\RegistrationSnapshot;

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
