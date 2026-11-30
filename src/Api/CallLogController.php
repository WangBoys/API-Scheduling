<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Api;

use AX\ApiScheduling\Common\ErrorCode;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\RequestMapping;
use Hyperf\HttpServer\Contract\RequestInterface;

/**
 * Call-record query API for the page (troubleshooting / audit).
 *
 * @Controller(prefix="/api-scheduling/call-logs")
 */
class CallLogController extends BaseController
{
    /**
     * @Inject
     * @var RequestInterface
     */
    protected $request;

    /** @RequestMapping(path="", methods="get") */
    public function index()
    {
        return $this->guard(function () {
            $page = max(1, (int) $this->request->input('page', 1));
            $pageSize = min(200, max(1, (int) $this->request->input('page_size', 20)));

            $query = Db::table('api_scheduling_call_log');
            foreach (['trace_id', 'registration_name', 'provider_name', 'task_id', 'error_code'] as $field) {
                $value = $this->request->input($field, null);
                if ($value !== null && $value !== '') {
                    $query->where($field, $value);
                }
            }
            $success = $this->request->input('success', null);
            if ($success !== null && $success !== '') {
                $query->where('success', (int) $success);
            }
            $from = $this->request->input('from', null);
            if ($from) {
                $query->where('created_at', '>=', $from);
            }
            $to = $this->request->input('to', null);
            if ($to) {
                $query->where('created_at', '<=', $to);
            }

            $total = (int) (clone $query)->count();
            $items = $query->orderBy('id', 'desc')
                ->forPage($page, $pageSize)
                ->get()
                ->toArray();
            return $this->success([
                'total' => $total,
                'page' => $page,
                'page_size' => $pageSize,
                'items' => array_map(static function ($row) {
                    return (array) $row;
                }, $items),
            ]);
        });
    }

    /** @RequestMapping(path="/{id}", methods="get") */
    public function show(int $id)
    {
        return $this->guard(function () use ($id) {
            $row = Db::table('api_scheduling_call_log')->where('id', $id)->first();
            if (!$row) {
                // 调用记录不是任务：用专属错误码，避免页面把 6002 当成"任务不存在"处理。
                return $this->fail(ErrorCode::RECORD_NOT_FOUND, 'call log not found');
            }
            return $this->success((array) $row);
        });
    }
}
