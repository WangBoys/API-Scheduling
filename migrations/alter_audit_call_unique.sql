-- ============================================================================
-- API 调度：审计 / 调用记录幂等唯一键存量迁移（MySQL 5.7+ / utf8mb4）
-- ----------------------------------------------------------------------------
-- !!! 警告：本脚本包含 DELETE 删数据，不可逆 !!!
--   1. 执行前务必在测试库演练，并确认第 1 步备份表已生成且行数符合预期；
--   2. 必须经运维人工确认后再在生产执行，本组件只交付脚本，不自动执行；
--   3. 两个唯一键若已存在，先手工 DROP 对应索引再执行（MySQL 5.7 无 ADD IF NOT EXISTS）。
--   4. 建议在业务低峰/停写窗口执行：先备份 → 删重复 → 加唯一键 → 回填 event_key。
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 1) 备份 call_log 中 (tenant_id, trace_id, attempt) 重复的整行到备份表。
--    用 LIKE 复制表结构（含主键/索引/列类型），再 INSERT SELECT，避免
--    CREATE TABLE ... AS SELECT 丢主键/默认值/索引的标准坑。
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `api_scheduling_call_log_dup_bak` LIKE `api_scheduling_call_log`;

INSERT INTO `api_scheduling_call_log_dup_bak`
SELECT c.*
FROM `api_scheduling_call_log` c
JOIN (
    SELECT `tenant_id`, `trace_id`, `attempt`, COUNT(*) AS cnt
    FROM `api_scheduling_call_log`
    GROUP BY `tenant_id`, `trace_id`, `attempt`
    HAVING cnt > 1
) d
  ON c.`tenant_id` = d.`tenant_id`
 AND c.`trace_id` = d.`trace_id`
 AND c.`attempt` = d.`attempt`;

-- 执行后人工核对备份行数：SELECT COUNT(*) FROM api_scheduling_call_log_dup_bak;

-- ----------------------------------------------------------------------------
-- 2) 删重复：每组 (tenant_id, trace_id, attempt) 只保留 id 最小的一条。
--    !!! 不可逆，确认第 1 步备份无误后再执行 !!!
-- ----------------------------------------------------------------------------
DELETE c
FROM `api_scheduling_call_log` c
JOIN (
    SELECT `tenant_id`, `trace_id`, `attempt`, MIN(`id`) AS keep_id
    FROM `api_scheduling_call_log`
    GROUP BY `tenant_id`, `trace_id`, `attempt`
    HAVING COUNT(*) > 1
) d
  ON c.`tenant_id` = d.`tenant_id`
 AND c.`trace_id` = d.`trace_id`
 AND c.`attempt` = d.`attempt`
WHERE c.`id` <> d.keep_id;

-- ----------------------------------------------------------------------------
-- 3) call_log 加唯一键。tenant_id(64)+trace_id(64)+attempt(4) utf8mb4 ≈ 516 字节 < 767，
--    MySQL 5.7 默认行格式可容纳。
-- ----------------------------------------------------------------------------
ALTER TABLE `api_scheduling_call_log`
  ADD UNIQUE KEY `uk_call_idem` (`tenant_id`, `trace_id`, `attempt`)
  COMMENT '幂等：一次调用的一次 attempt 只记一行';

-- ----------------------------------------------------------------------------
-- 4) audit_log：新增 event_key 列 → 用 id 回填保证存量唯一 → 加唯一键。
--    回填串 = 可读前缀(entity_action_entity_id，截 42 字符) + '_' + id，
--    总长 ≤ 42 + 1 + 20(BIGINT 上限) = 63 ≤ 64，不超 VARCHAR(64)；
--    id 唯一保证回填后的 event_key 全局唯一。
-- ----------------------------------------------------------------------------
ALTER TABLE `api_scheduling_audit_log`
  ADD COLUMN `event_key` VARCHAR(64) NOT NULL DEFAULT ''
  COMMENT '幂等键：业务侧生成的唯一事件标识' AFTER `operator`;

UPDATE `api_scheduling_audit_log`
SET `event_key` = CONCAT(
    LEFT(CONCAT(`entity`, '_', `action`, '_', `entity_id`), 42),
    '_',
    `id`
)
WHERE `event_key` = '';

ALTER TABLE `api_scheduling_audit_log`
  ADD UNIQUE KEY `uk_audit_event` (`tenant_id`, `event_key`)
  COMMENT '幂等：同一事件只记一行';
