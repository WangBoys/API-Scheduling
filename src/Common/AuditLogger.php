<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Common;

use AX\ApiScheduling\Constants;

/**
 * Configuration change audit trail. 经 Log::enqueue('audit', ...) 走 WAL 旁路写
 * api_scheduling_audit_log：业务调用只 append 一行即返回，不等 DB insert；非协程环境
 * 由 Log 内部降级同步写。任何异常都不冒泡到配置变更本身。
 */
class AuditLogger
{
    public function log(string $entity, string $action, $entityId, array $before = [], array $after = []): void
    {
        try {
            $row = [
                'entity' => $entity,
                'action' => $action,
                'entity_id' => (string) $entityId,
                'before_json' => $before ? json_encode($before, JSON_UNESCAPED_UNICODE) : null,
                'after_json' => $after ? json_encode($after, JSON_UNESCAPED_UNICODE) : null,
                'operator' => '', // reserved for host-injected operator identity
                'tenant_id' => Constants::DEFAULT_TENANT_ID,
                'created_at' => date('Y-m-d H:i:s'),
                // 幂等键：前缀可读（entity/action/entityId），尾部 16 位随机保证唯一；
                // 总长严格 ≤64（47 + 1 + 16），不超 event_key VARCHAR(64)。
                'event_key' => self::eventKey($entity, $action, $entityId),
            ];
            Log::enqueue('audit', ['table' => 'api_scheduling_audit_log', 'row' => $row]);
        } catch (\Throwable $e) {
            // 旁路铁律（P-005/C-5）：构造 row/random_bytes 的极端异常也不冒泡。
            Log::warning('audit log enqueue failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * 生成幂等 event_key：entity_action_entityId + 随机后缀，严格 ≤64 字符。
     * random_bytes 不可用时回退等长 md5 片段（仍含唯一随机源 uniqid），不抛异常。
     */
    private static function eventKey(string $entity, string $action, $entityId): string
    {
        try {
            $suffix = bin2hex(random_bytes(8));
        } catch (\Throwable $e) {
            $suffix = substr(md5(uniqid('', true)), 0, 16);
        }
        return substr($entity . '_' . $action . '_' . (string) $entityId, 0, 47) . '_' . $suffix;
    }
}
