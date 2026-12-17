-- API 调度中间件表结构（MySQL 5.7+/8.0）
-- 由 composer 包随包发布；所有表预留 tenant_id（当前默认 'default'，代码不传播租户上下文）。

CREATE TABLE IF NOT EXISTS `api_scheduling_provider` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` VARCHAR(64) NOT NULL DEFAULT 'default' COMMENT '租户预留，当前固定 default',
  `name` VARCHAR(128) NOT NULL COMMENT '供应商注册名',
  `base_url` VARCHAR(512) NOT NULL COMMENT '供应商根地址',
  `credentials` TEXT NULL COMMENT '凭据配置 JSON（明文，按产品决策）',
  `policies` TEXT NULL COMMENT '全局策略 JSON（超时/重试/限流/熔断/并发等）',
  `default_headers` TEXT NULL COMMENT '默认请求头 JSON',
  `enabled` TINYINT NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tenant_name` (`tenant_id`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='API 调度-供应商注册';

CREATE TABLE IF NOT EXISTS `api_scheduling_endpoint` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` VARCHAR(64) NOT NULL DEFAULT 'default',
  `provider_id` BIGINT UNSIGNED NOT NULL,
  `name` VARCHAR(128) NOT NULL COMMENT 'endpoint 注册名，与 provider.name 组成注册名',
  `method` VARCHAR(16) NOT NULL DEFAULT 'GET',
  `path` VARCHAR(512) NOT NULL DEFAULT '/' COMMENT '相对 base_url 的路径，可含 {key} 占位符',
  `policies` TEXT NULL COMMENT 'endpoint 个性策略 JSON，覆盖 provider 同名项',
  `log_body` TINYINT NOT NULL DEFAULT 0 COMMENT '是否记录请求/响应 body 摘要',
  `schema_validation` TINYINT NOT NULL DEFAULT 0,
  `schema` TEXT NULL COMMENT '可选 JSON Schema(draft-07 子集)',
  `enabled` TINYINT NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_provider_name` (`tenant_id`, `provider_id`, `name`),
  KEY `idx_enabled` (`tenant_id`, `enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='API 调度-endpoint 注册';

CREATE TABLE IF NOT EXISTS `api_scheduling_task` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` VARCHAR(64) NOT NULL DEFAULT 'default',
  `registration_name` VARCHAR(256) NOT NULL COMMENT 'provider/endpoint 注册名',
  `provider_name` VARCHAR(128) NOT NULL DEFAULT '',
  `endpoint_id` BIGINT UNSIGNED NOT NULL,
  `idempotency_key` VARCHAR(256) NOT NULL,
  `handler_key` VARCHAR(128) NOT NULL DEFAULT '' COMMENT '调用方显式指定的结果处理器键（业务.动作）',
  `context_json` TEXT NULL COMMENT '宿主业务上下文 JSON（回调时通过 TaskResult::context 原样带回）',
  `payload` TEXT NOT NULL COMMENT '调用入参 envelope 快照 JSON',
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT 'pending/running/success/failed',
  `priority` INT NOT NULL DEFAULT 100 COMMENT '数值越小优先级越高',
  `retry_count` INT NOT NULL DEFAULT 0,
  `max_retry` INT NOT NULL DEFAULT 3,
  `next_execute_at` DATETIME NOT NULL COMMENT '下次可执行时间（失败退避）',
  `last_error` TEXT NULL COMMENT '最近一次失败的详细原因（业务失败含 code/message/响应摘要）',
  `result_json` MEDIUMTEXT NULL COMMENT '成功响应完整结果 JSON（终态回调的业务数据源）；失败时也可记录归一结果',
  `trace_id` VARCHAR(64) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_idempotency` (`endpoint_id`, `idempotency_key`),
  KEY `idx_due_scan` (`status`, `next_execute_at`, `priority`, `id`) COMMENT '失败退避取数',
  KEY `idx_status` (`tenant_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='API 调度-任务事实源';

CREATE TABLE IF NOT EXISTS `api_scheduling_call_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` VARCHAR(64) NOT NULL DEFAULT 'default',
  `trace_id` VARCHAR(64) NOT NULL DEFAULT '',
  `registration_name` VARCHAR(256) NOT NULL DEFAULT '',
  `provider_name` VARCHAR(128) NOT NULL DEFAULT '',
  `task_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `status_code` INT NOT NULL DEFAULT 0 COMMENT '供应商 HTTP 状态码，0 表示未收到响应',
  `error_code` INT NOT NULL DEFAULT 0 COMMENT '标准错误码',
  `duration_ms` INT NOT NULL DEFAULT 0,
  `attempt` INT NOT NULL DEFAULT 1 COMMENT '第几次尝试',
  `success` TINYINT NOT NULL DEFAULT 0,
  `request_summary` TEXT NULL COMMENT '脱敏截断的请求摘要（约 4KB）',
  `response_summary` TEXT NULL COMMENT '脱敏截断的响应摘要（约 4KB）',
  `expires_at` DATETIME NOT NULL COMMENT '保留期到期时间（默认 365 天）',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_call_idem` (`tenant_id`, `trace_id`, `attempt`) COMMENT '幂等：一次调用的一次 attempt 只记一行',
  KEY `idx_trace` (`trace_id`),
  KEY `idx_registration` (`registration_name`, `created_at`),
  KEY `idx_task` (`task_id`),
  KEY `idx_expires` (`expires_at`) COMMENT '定期清理过期记录'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='API 调度-调用记录';

CREATE TABLE IF NOT EXISTS `api_scheduling_audit_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` VARCHAR(64) NOT NULL DEFAULT 'default',
  `entity` VARCHAR(32) NOT NULL COMMENT 'provider/endpoint/task',
  `action` VARCHAR(32) NOT NULL COMMENT 'create/update/delete/enable/disable/retry',
  `entity_id` VARCHAR(64) NOT NULL DEFAULT '',
  `before_json` TEXT NULL,
  `after_json` TEXT NULL,
  `operator` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '操作人，预留宿主注入',
  `event_key` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '幂等键：业务侧生成的唯一事件标识',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_audit_event` (`tenant_id`, `event_key`) COMMENT '幂等：同一事件只记一行',
  KEY `idx_entity` (`entity`, `entity_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='API 调度-配置变更审计';
