<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Client;

use AX\ApiScheduling\Common\Log;
use AX\ApiScheduling\Common\Redactor;
use AX\ApiScheduling\Constants;
use Hyperf\DbConnection\Db;
use Throwable;

/**
 * Writes one call log row per attempt. Logging failures never break a call.
 */
class CallLogger
{
    public function log(array $record): void
    {
        try {
            $now = date('Y-m-d H:i:s');
            Db::table('api_scheduling_call_log')->insert([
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
            ]);
        } catch (Throwable $e) {
            Log::warning('call log write failed', ['error' => $e->getMessage()]);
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
