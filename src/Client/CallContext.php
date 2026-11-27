<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Client;

use DG\ApiScheduling\Registry\Model\RegistrationSnapshot;

final class CallContext
{
    /** @var RegistrationSnapshot */
    public $snapshot;

    /** @var string */
    public $traceId;

    /** @var bool page-click synchronous call */
    public $interactive;

    /** @var array unified envelope: path/query/body/header */
    public $envelope;

    /** @var string|null task id when invoked from worker */
    public $taskId;

    public function __construct(
        RegistrationSnapshot $snapshot,
        string $traceId,
        bool $interactive,
        array $envelope,
        ?string $taskId = null
    ) {
        $this->snapshot = $snapshot;
        $this->traceId = $traceId;
        $this->interactive = $interactive;
        $this->envelope = $envelope;
        $this->taskId = $taskId;
    }
}
