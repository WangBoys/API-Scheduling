# API 调度中间件 — 设计方案

> 状态：已确认，编码完成（含去定时化与多服务共用改造）
> 决策来源：多轮 grilling 最终答复——优先级与交付范围、去定时化（失败退避改用 RabbitMQ DLX 分级 TTL 队列）、多服务共用（共用 MySQL/Redis/RabbitMQ、Redis 分布式全局并发、内网 GitLab VCS 引入）。

## 1. 定位与边界

- **定位**：嵌入宿主服务的 composer 包（进程内库/SDK），做 API 注册、通用管理、统一出站调用管道。宿主是 PHP 7.4 + Hyperf 2.2。
- **硬约束**：不是反向代理、不是 Sidecar、不是独立网关——不出 net 层做转发，只提供服务内可调用的 SDK + 管理 API。
- **部署**：多个宿主服务部署在不同服务器，共用同一套 MySQL / Redis / RabbitMQ（复用宿主 Hyperf `default` 连接配置）；缓存、限流计数、并发计数与队列消息均跨服务共享。
- **租户**：核心表预留 `tenant_id` 默认 `"default"`，代码层当前不传播租户上下文。

## 2. 总体架构

```
调用方（宿主业务代码）
  ├─ 同步 invoke()（页面点击 - 最高优先级）──┐
  └─ 异步 enqueue()（业务方独立进程调用）───┴─→ 统一出站管道 ─→ 供应商 HTTP API
                                                   │
                     ↑                                ├─ 注册配置读取（Redis→MySQL）
        RabbitMQ 唤醒 + consumer 回表按 priority 拉取   ├─ 鉴权 / 限流 / 并发 / 熔断
                                                       ├─ 重试 / 超时
                                                       └─ 调用记录（脱敏摘要）
   管理 REST API（页面配置用）──→ MySQL（事实源）+ Redis（缓存同步更新）
```

两条执行路径：

| 路径      | 入口                          | 是否进 MQ | 优先级    | 并发控制               |
| ------- | --------------------------- | ------ | ------ | ------------------ |
| 页面点击    | `$apiClient->invoke()` 同步直连 | 否      | 最高（天然） | 预留槽位保底，不足时软抢占共享池队首 |
| 业务方调用   | `$apiClient->enqueue()` 异步   | 是      | 常规     | 共享并发池（Redis 全局） |

定时调用逻辑由业务方自行负责，本组件不提供。

## 3. 注册模型（两级）

- **供应商（provider）**：`base_url`、凭据配置、全局策略（超时、重试、限流、熔断、默认 header）。
- **endpoint**：归属 provider，`path`、`method`、个性策略覆盖、是否记录 body、可选 JSON Schema 校验开关。
- 注册名格式 `provider/endpoint`，调用方按注册名引用，例如 `$apiClient->invoke('payment/createOrder', $params)`。
- **入参管理（Q49=A / Q50=C / Q51=C）**：统一 envelope `['path'=>[], 'query'=>[], 'body'=>[], 'header'=>[]]`，位置写在每次调用的入参结构里，注册端不感知参数位置；注册端**不维护参数定义**（纯透传，仅保留可选 JSON Schema 开关），**不提供固定参数/默认值**，参数全由调用方传入。示例：
  
  ```php
  invoke('order/get', [
      'path'   => ['orderId' => 123],
      'query'  => ['page' => 1, 'size' => 20],
      'header' => ['X-Channel' => 'app'],
  ]);
  ```
  
  位置信息在调用结构中显式表达，可无歧义支持混合位置（path + query + body + header 并存）。
- **配置存储**：MySQL 为事实源；Redis 缓存 TTL 5 分钟；写 API 同步更新 Redis；调用开始时取配置快照，执行期间配置变更不影响在途调用。
- **缓存降级**：Redis 异常 → 读 MySQL（告警，不阻断）；写库成功但 Redis 更新失败 → 不回滚，依赖 TTL 兜底。

## 4. 统一出站管道（client 层）

按调用开始时的配置快照执行：

1. **鉴权 SPI**：第一版 `api_key` / `bearer` header + `oauth2_client_credentials`（自动获取与刷新）；HMAC 签名留接口不实现。
2. **限流**：Redis 令牌桶（Lua 原子），供应商 + endpoint 两级；Redis 故障降级本地桶。
3. **并发控制（Redis 分布式全局，跨服务共享）**：`concurrency_scope = provider|endpoint`（默认 provider），总并发/预留数从 provider 策略读取（DB + Redis 缓存）。等待队列用 Redis Sorted Set（score 编码优先级 + FIFO 序号），发放/释放用 Lua 保证原子：
   - **预留槽位**：全局固定数量，专供页面点击保底，其他任务不可用。
   - **共享槽位**：供业务方调用使用。
   - **软抢占（Q48=A）**：页面点击先用预留槽位；预留满则进入共享池**等待队列队首**，下一个释放的共享槽位立即给它；不中断任何运行中的调用。共享池也满时等待下一个完成，用调用超时上限兜住。
   - Redis 故障 fail-open（不阻断调用）；等待用 `Coroutine::sleep` 协程安全。
4. **熔断**：供应商维度 Redis 计数，连续失败 5 次打开、冷却 30 秒、半开放行 1 次探测；熔断期快速失败。
5. **重试**：网络错误/超时/5xx 重试，4xx 不重试；指数退避 + 抖动；次数上限按配置。
6. **HTTP 客户端**：`Hyperf\Guzzle\ClientFactory` 协程客户端。
7. **结果归一**：统一 `Result` 包装；异常归一为自定义异常 + 标准错误码，不直抛供应商原始错误；无强制 JSON Schema（endpoint 可选开启）。
8. **调用记录**：写 MySQL，字段含注册名/供应商/耗时/状态码/错误码/`tenant_id`/traceId/脱敏截断约 4KB 请求响应摘要；是否记录 body 按 endpoint 可配；保留期 365 天。

凭据明文存库（用户明确选择 Q18=B）。

## 5. 任务队列（task 层）

- **事实源**：DB 任务表；RabbitMQ 消息只带 `taskId`，consumer 回表加锁执行，状态与重试次数落库。
- **MQ**：复用宿主 Hyperf amqp 连接，组件独立 exchange/queue，前缀 `third-api-scheduling.*`。
- **入队**：业务方调用立即投递 MQ；失败重试由 DLX + 分级固定 TTL 队列（1/5/30/300/3600 秒）唤醒。
- **取数**：MQ 仅作唤醒通知，consumer 回表按 `priority` 排序拉取（Q41=C），不做通道隔离/优先级队列。
- **延迟队列**：每级一个队列，设置 `x-message-ttl` 与 `x-dead-letter-exchange/routing-key`，过期后回到主队列；同级消息 TTL 相同，无队头阻塞。业务方若需延迟调用，自行定时到点后 enqueue。
- **并发执行**：MQ 使用单一任务队列仅做唤醒，多个服务的 consumer 共同竞争消费；实际并发度由 Redis 分布式并发控制（见第 4 节）在管道层按 `concurrency_scope` 粒度全局限制。
- **幂等**：调用方提交业务幂等键，DB 唯一索引 `(endpoint_id, idempotency_key)`；worker 执行前乐观锁 `pending→running` 抢占，MQ 重复消息跳过。
- **幂等 helper**：`IdempotencyKey::build(string $businessType, string|int $businessId, string $action, ?string $suffix = null): string`，规范分隔符拼接 + trim + 小写 + sha256。

## 6. 失败处理

- 失败按指数退避（1/5/30/300/3600 秒向上取整）投递 DLX 延迟队列唤醒，更新 `next_execute_at`、递增 `retry_count`。
- 超 `max_retry` 标记 `failed`，可选投死信交换供人工介入。
- 管理 API 支持任务查询与手动重投。

## 7. 管理 REST API（供页面配置）

- 供应商 CRUD + 启停 + 策略配置 + 变更审计日志。
- endpoint CRUD + 启停 + 策略配置 + 变更审计日志。
- 调用记录分页 / 过滤 / 详情。
- 任务查询 / 手动重投。
- Hyperf 注解路由自动注册。

## 8. 模块划分与交付物

```
src/
  Config/       # 配置与缓存
  Registry/     # 两级注册模型与读写
  Client/       # 统一出站管道 + SDK + Redis 分布式并发 (ApiClientInterface)
  Task/         # RabbitMQ 队列、worker、DLX 延迟唤醒、幂等 helper
  Api/          # 管理 REST API + 调用记录 API
  Common/       # Result、异常、错误码、结构化日志、指标
```

一次性全交付（Q44=C / Q47=A）：

- composer 包（config + registry + client 管道 + 管理 API + 调用记录 API + SDK + 幂等 helper + RabbitMQ 任务队列与 worker）
- SQL 迁移随包
- Hyperf 注解路由自动注册
- README
- 测试：PHPUnit 单测 + Guzzle MockHandler + docker-compose 集成测试（MySQL / Redis / RabbitMQ）

## 9. 多服务共用与引入

- 两个宿主服务部署在不同服务器，共用同一套 MySQL / Redis / RabbitMQ，均复用宿主 Hyperf `default` 连接配置（`config/autoload/{db,redis,amqp}.php`），组件不自带连接配置。
- **并发、限流、熔断、配置缓存均走 Redis 全局共享**：并发用 Sorted Set 公平等待队列 + Lua 原子发放，预留槽位全局一份；因此跨服务的总体并发上限精确受控。
- 两个服务都跑 consumer，共同竞争同一任务队列；DB 任务表为事实源，乐观锁 `pending→running` 抢占天然防重复执行。
- 命名空间统一 `tenant_id='default'`；注册名 `provider/endpoint` 是调用方引用名，不是数据库主键。
- **引入方式**：宿主 CI 构建容器无 `git` 命令，VCS 引入不可行。改用 Composer 原生 `type=package` repository（`dist.url` 指向内网 GitLab archive zip，`http://…/-/archive/v1.0.2/api-scheduling-service-v1.0.2.zip`），全程 HTTP 下载、不调用 git；`require ax/api-scheduling:^1.0`，`config.secure-http=false`（内网 GitLab 为 http:82）。package 仓库不读 zip 内 `composer.json`，`require`/`autoload`/`extra.hyperf.config` 需手工内联且与库一致，`version` 随发版手工维护（详见 README 第 1 节）。无需 Packagist、SSH key、PAT 或任何插件。

## 10. 明确不做

- 反向代理 / Sidecar / 独立网关
- 工作流编排（任务 = 一次 API 调用，含参数快照）
- 多租户运行时上下文传播（仅预留列）
- 声明式注解绑定 endpoint（与配置热更新冲突）
- 强制 JSON Schema、HMAC 签名实现、AES 加密凭据
