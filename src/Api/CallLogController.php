<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Api;

use AX\ApiScheduling\Common\ErrorCode;
use AX\ApiScheduling\Constants;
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
            // 单值精确筛选项。provider_name / endpoint_name 已改为多选，见下方 whereIn 分支。
            foreach (['trace_id', 'registration_name', 'task_id', 'error_code'] as $field) {
                $value = $this->request->input($field, null);
                if ($value !== null && $value !== '') {
                    $query->where($field, $value);
                }
            }
            // 多选筛选：入参为重复 key 数组（如 ?provider_name=a&provider_name=b），用 whereIn。
            // 非数组入参（单值）包成数组，兼容老调用方。
            foreach (['provider_name', 'endpoint_name'] as $field) {
                $value = $this->request->input($field, null);
                if ($value === null || $value === '') {
                    continue;
                }
                $values = is_array($value) ? array_values($value) : [$value];
                $values = array_values(array_filter($values, static function ($v) {
                    return $v !== null && $v !== '';
                }));
                if ($values) {
                    $query->whereIn($field, $values);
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

    /**
     * 调用记录表里出现过的 provider / endpoint 去重列表，供筛选下拉使用。
     *
     * 注册在 show() 之前：同为 GET，静态 path=filters 必须先于动态 path={id}，
     * 否则 /call-logs/filters 会被 {id} 路由吃掉（Hyperf 按声明顺序匹配）。
     *
     * @RequestMapping(path="filters", methods="get")
     */
    public function filters()
    {
        return $this->guard(function () {
            // distinct() 去重后取单列，转一维数组；空表时返回空数组。
            $providers = Db::table('api_scheduling_call_log')
                ->where('tenant_id', Constants::DEFAULT_TENANT_ID)
                ->distinct()
                ->pluck('provider_name')
                ->toArray();
            $endpoints = Db::table('api_scheduling_call_log')
                ->where('tenant_id', Constants::DEFAULT_TENANT_ID)
                ->distinct()
                ->pluck('endpoint_name')
                ->toArray();
            return $this->success([
                'providers' => array_values(array_filter($providers)),
                'endpoints' => array_values(array_filter($endpoints)),
            ]);
        });
    }

    /** @RequestMapping(path="{id}", methods="get") */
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
