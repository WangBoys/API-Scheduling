-- 鉴权归属模型：凭据从"全部挂在 provider"拆成可统一 / endpoint 自带两种形态。
-- create_tables.sql 用的是 CREATE TABLE IF NOT EXISTS，对已存在的表不会加列，
-- 必须单独发 ALTER 迁移（P-014：publish 项要在 ConfigProvider 登记 destination）。

-- provider：是否启用鉴权 / 是否统一鉴权（所有 endpoint 共用 provider.credentials）。
ALTER TABLE `api_scheduling_provider`
  ADD COLUMN `auth_enabled` TINYINT NOT NULL DEFAULT 1 COMMENT '是否启用鉴权',
  ADD COLUMN `auth_unified` TINYINT NOT NULL DEFAULT 1 COMMENT '是否统一鉴权：1=用 provider.credentials';

-- endpoint：是否启用鉴权 / endpoint 自有凭据 JSON（auth_unified=0 时生效）。
ALTER TABLE `api_scheduling_endpoint`
  ADD COLUMN `auth_enabled` TINYINT NOT NULL DEFAULT 1 COMMENT '是否启用鉴权',
  ADD COLUMN `credentials` TEXT NULL COMMENT 'endpoint 凭据配置 JSON（明文，按产品决策）';

-- 存量回填：保持改造前行为不变——所有 provider 既有鉴权且统一使用 provider.credentials；
-- endpoint 默认鉴权开启但无自有凭据，决策树会走 provider 统一凭据（见 AuthContext）。
UPDATE `api_scheduling_provider` SET `auth_enabled` = 1, `auth_unified` = 1;
UPDATE `api_scheduling_endpoint` SET `auth_enabled` = 1;
