<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Client;

use AX\ApiScheduling\Common\Log;
use AX\ApiScheduling\Common\Redactor;
use AX\ApiScheduling\Constants;

/**
 * 每次 attempt 写一行调用明细，经 Log::enqueue('call', ...) 走 WAL 旁路写
 * api_scheduling_call_log：业务调用不等 DB insert。请求/响应摘要（纯内存脱敏）仍同步计算。
 * 写库失败/异常由 Log 内部吞掉并转死信，绝不打断调用。
 */
class CallLogger
{
    public function log(array $record): void
    {
        try {
            $now = date('Y-m-d H:i:s');
            $row = [
                'trace_id' => $record['trace_id'] ?? '',
                'registration_name' => $record['registration_name'] ?? '',
                'provider_name' => $record['provider_name'] ?? '',
                'endpoint_name' => $record['endpoint_name'] ?? '',
                'task_id' => isset($record['task_id']) ? (int) $record['task_id'] : null,
                'tenant_id' => Constants::DEFAULT_TENANT_ID,
                'status_code' => $record['status_code'] ?? 0,
                'error_code' => $record['error_code'] ?? 0,
                'duration_ms' => $record['duration_ms'] ?? 0,
                'attempt' => $record['attempt'] ?? 1,
                'request_summary' => $record['request_summary'] ?? '',
                'response_summary' => $record['response_summary'] ?? '',
                'success' => !empty($record['success']) ? 1 : 0,
                'created_at' => $now,
                'expires_at' => date('Y-m-d H:i:s', time() + Constants::LOG_RETENTION_DAYS * 86400),
            ];
            Log::enqueue('call', ['table' => 'api_scheduling_call_log', 'row' => $row]);
        } catch (\Throwable $e) {
            // 旁路铁律（P-005/C-5）：构造 row 的极端异常也不冒泡到业务调用。
            Log::warning('call log enqueue failed', ['error' => $e->getMessage()]);
        }
    }

    public function requestSummary(array $snapshotArray, array $envelope, bool $logBody): string
    {
        if (!$logBody) {
            return Redactor::summary([
                'path' => $envelope['path'] ?? [],
                'query' => $envelope['query'] ?? [],
                'header' => Redactor::sanitize($envelope['header'] ?? []),
            ]);
        }
        return Redactor::summary($envelope);
    }

    public function responseSummary($body): string
    {
        return Redactor::summary($body);
    }
}
