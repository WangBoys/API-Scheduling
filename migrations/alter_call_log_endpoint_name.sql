-- 调用记录拆分：api_scheduling_call_log 新增 endpoint_name 列并回填存量。
-- create_tables.sql 用的是 CREATE TABLE IF NOT EXISTS，对已存在的表不会加列，
-- 所以必须单独发一条 ALTER 迁移（P-014：publish 项要在 ConfigProvider 登记 destination）。

ALTER TABLE `api_scheduling_call_log`
  ADD COLUMN `endpoint_name` VARCHAR(256) NOT NULL DEFAULT '' COMMENT 'endpoint 注册名' AFTER `provider_name`;

-- 存量回填：registration_name 形如 provider/endpoint，取最后一段作为 endpoint_name。
-- SUBSTRING_INDEX(..., '/', -1) 兼容 endpoint 名里含 '/' 的情况（按最后一段切）。
UPDATE `api_scheduling_call_log`
SET `endpoint_name` = SUBSTRING_INDEX(`registration_name`, '/', -1)
WHERE `registration_name` <> '';

-- 与既有 provider_name 筛选对齐，支持按 endpoint_name 过滤/聚合。
ALTER TABLE `api_scheduling_call_log`
  ADD KEY `idx_endpoint_name` (`endpoint_name`, `created_at`);
