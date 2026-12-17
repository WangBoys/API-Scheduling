-- 异步任务结果回调：给 api_scheduling_task 增加三列，
-- 让调用方可以显式指定结果处理器键（handler_key）、携带宿主业务上下文（context_json），
-- 并在任务成功终态落库完整响应结果（result_json）作为终态回调的业务数据源。
-- create_tables.sql 用的是 CREATE TABLE IF NOT EXISTS，对已存在的表不会补列，
-- 所以必须单独发一条 ALTER 迁移（P-014：publish 项要在 ConfigProvider 登记 destination）。
-- 三列均带默认值或可空，存量任务行无需回填。

ALTER TABLE `api_scheduling_task`
  ADD COLUMN `handler_key` VARCHAR(128) NOT NULL DEFAULT '' COMMENT '调用方显式指定的结果处理器键（业务.动作）' AFTER `idempotency_key`,
  ADD COLUMN `context_json` TEXT NULL COMMENT '宿主业务上下文 JSON（回调时通过 TaskResult::context 原样带回）' AFTER `handler_key`,
  ADD COLUMN `result_json` MEDIUMTEXT NULL COMMENT '成功响应完整结果 JSON（终态回调的业务数据源）；失败时也可记录归一结果' AFTER `last_error`;
