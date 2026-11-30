<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Common;

use AX\ApiScheduling\Constants;
use Hyperf\DbConnection\Db;
use Throwable;

/**
 * Configuration change audit trail. Writes to api_scheduling_audit_log.
 * A logging failure never blocks the configuration change itself.
 */
class AuditLogger
{
    public function log(string $entity, string $action, $entityId, array $before = [], array $after = []): void
    {
        try {
            Db::table('api_scheduling_audit_log')->insert([
                'entity' => $entity,
                'action' => $action,
                'entity_id' => (string) $entityId,
                'before_json' => $before ? json_encode($before, JSON_UNESCAPED_UNICODE) : null,
                'after_json' => $after ? json_encode($after, JSON_UNESCAPED_UNICODE) : null,
                'operator' => '', // reserved for host-injected operator identity
                'tenant_id' => Constants::DEFAULT_TENANT_ID,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            Log::warning('audit log write failed', ['error' => $e->getMessage()]);
        }
    }
}
