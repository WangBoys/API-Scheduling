-- 异步任务失败原因扩列：把 api_scheduling_task.last_error 从 VARCHAR(500) 扩为 TEXT，
-- 让 W-05 的业务失败能把含 code/message/响应摘要的详细原因完整落库。
-- create_tables.sql 用的是 CREATE TABLE IF NOT EXISTS，对已存在的表不会改列类型，
-- 所以必须单独发一条 ALTER 迁移（P-014：publish 项要在 ConfigProvider 登记 destination）。
-- MySQL 的 VARCHAR -> TEXT 是加宽转换，存量数据原样保留（不会截断、不需要回填）。

ALTER TABLE `api_scheduling_task`
  MODIFY COLUMN `last_error` TEXT NULL COMMENT '最近一次失败的详细原因（业务失败含 code/message/响应摘要）';
