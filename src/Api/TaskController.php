<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Api;

use AX\ApiScheduling\Common\AuditLogger;
use AX\ApiScheduling\Common\ErrorCode;
use AX\ApiScheduling\Task\TaskDispatcherInterface;
use AX\ApiScheduling\Task\TaskRepository;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\RequestMapping;
use Hyperf\HttpServer\Contract\RequestInterface;

/**
 * Task query and manual re-dispatch API for the page.
 *
 * @Controller(prefix="/api-scheduling/tasks")
 */
class TaskController extends BaseController
{
    /**
     * @Inject
     * @var RequestInterface
     */
    protected $request;

    /** @var TaskRepository */
    private $tasks;

    /** @var TaskDispatcherInterface */
    private $dispatcher;

    /** @var AuditLogger */
    private $audit;

    public function __construct(TaskRepository $tasks, TaskDispatcherInterface $dispatcher, AuditLogger $audit)
    {
        $this->tasks = $tasks;
        $this->dispatcher = $dispatcher;
        $this->audit = $audit;
    }

    /** @RequestMapping(path="", methods="get") */
    public function index()
    {
        return $this->guard(function () {
            $page = max(1, (int) $this->request->input('page', 1));
            $pageSize = min(200, max(1, (int) $this->request->input('page_size', 20)));
            $result = $this->tasks->list([
                'status' => $this->request->input('status', null),
                'registration_name' => $this->request->input('registration_name', null),
                'idempotency_key' => $this->request->input('idempotency_key', null),
            ], $page, $pageSize);
            return $this->success(array_merge($result, ['page' => $page, 'page_size' => $pageSize]));
        });
    }

    /** @RequestMapping(path="/{id}", methods="get") */
    public function show(string $id)
    {
        return $this->guard(function () use ($id) {
            $row = $this->tasks->findById($id);
            if (!$row) {
                return $this->fail(ErrorCode::TASK_NOT_FOUND, 'task not found');
            }
            return $this->success($row);
        });
    }

    /** @RequestMapping(path="/{id}/retry", methods="post") */
    public function retry(string $id)
    {
        return $this->guard(function () use ($id) {
            if (!$this->tasks->resetForRetry($id)) {
                return $this->fail(ErrorCode::TASK_STATE_CONFLICT, 'task not in retryable state');
            }
            $this->dispatcher->publish($id);
            $this->audit->log('task', 'retry', $id);
            return $this->success(['id' => $id], 're-dispatched');
        });
    }
}
