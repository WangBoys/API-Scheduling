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
            // 多选筛选：前端 client.js 的 qs() 用 URLSearchParams.append 发「无 [] 的重复 key」
            // （?provider_name=a&provider_name=b）。Hyperf 的 input() 底层走 PHP query 解析，
            // 无 [] 时 parse_str 只保留最后一个值——实测 parse_str 该场景返回 'b'，
            // 所以不能只靠 input() 再包数组，那会静默丢掉除最后一项外的所有选中值（组内 OR 失效）。
            // 标准「带 [] 数组」（?provider_name[]=a&provider_name[]=b）input() 能拿到数组，
            // 单值老调用方也能拿到标量。三种形态统一收敛：拿不到数组时，逐对解析原始 query string
            // 取该字段的全部值（兼容有无 [] 两种写法），再退回 [$value]；最后统一 whereIn。
            // 取 query string 优先用 PSR-7 的 getUri()->getQuery()：Swoole/Hyperf 下 getServerParams()
            // 的 key 是小写 query_string，大写 QUERY_STRING 恒 NULL（WSL 真机实测，P-048 同类坑），
            // 所以只取大写会让逐对解析分支永远不进；保留两级小写/大写回落兼容非 Swoole 容器。
            $serverParams = $this->request->getServerParams();
            $rawQuery = $this->request->getUri()->getQuery() ?: (string) (
                $serverParams['query_string'] ?? $serverParams['QUERY_STRING'] ?? ''
            );
            foreach (['provider_name', 'endpoint_name'] as $field) {
                $value = $this->request->input($field, null);
                if ($value === null || $value === '') {
                    continue;
                }
                if (is_array($value)) {
                    // 带 [] 的标准数组：直接用 input() 结果。
                    $values = array_values($value);
                } else {
                    // 标量：可能来自无 [] 重复 key（input 只给了最后一个值）。
                    // 逐对解析原始 query string 取该字段的全部值，避免组内多选被吞。
                    $values = [];
                    if ($rawQuery !== '') {
                        foreach (explode('&', $rawQuery) as $pair) {
                            if ($pair === '') {
                                continue;
                            }
                            [$key, $val] = array_pad(explode('=', $pair, 2), 2, '');
                            $key = urldecode($key);
                            if (substr($key, -2) === '[]') {
                                $key = substr($key, 0, -2);
                            }
                            if ($key === $field) {
                                $values[] = urldecode($val);
                            }
                        }
                    }
                    if (!$values) {
                        // 单值老调用方兜底。
                        $values = [$value];
                    }
                }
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
