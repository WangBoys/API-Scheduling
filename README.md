# ax-unityguard/api-scheduling

服务内 **API 注册与通用管理中间件**（进程内 composer 包 / SDK）。**不是反向代理、不是 Sidecar、不是独立网关**：只在宿主 Hyperf 服务内部提供服务内可调用的 SDK 与页面可用的管理 REST API，统一处理鉴权、限流、并发、熔断、重试与调用记录。

宿主环境：PHP 7.4 + Hyperf 2.2。设计依据见 [DESIGN.md](DESIGN.md)。

> **踩坑库**：本项目所有已发生问题的根因与防复发检查记录在 [`../docs/pitfalls.md`](../docs/pitfalls.md)（编号 P-0NN），硬性约定见 [`../docs/conventions.md`](../docs/conventions.md)。改动本包前请先读这两份；修完任何问题必须按 [`../docs/README.md`](../docs/README.md) 的工作流入库并写 IMA 记忆。

## 1. 安装

包已发布到 **Packagist**（公网公开仓库：https://github.com/WangBoys/API-Scheduling）。Packagist 是 Composer 的默认仓库，宿主**零额外配置**：无需 `repositories`、无需 git、无需 SSH key / PAT、无需 `secure-http` 开关。安装默认走 dist zip 下载，构建容器里没有 git 也能装上。

```bash
composer require ax-unityguard/api-scheduling:^1.0
```

或宿主 `composer.json` 里：

```json
{
  "require": {
    "ax-unityguard/api-scheduling": "^1.0"
  }
}
```

关键说明：

- **包通过 `extra.hyperf.config` 自动加载 `AX\ApiScheduling\ConfigProvider`**，完成接口绑定、注解扫描（`@Controller`/`@RequestMapping`/`@Inject`/`@Consumer`，见 2.4）与迁移发布；日志启动期经 `ConfigProvider` 声明式注入一个 `api-scheduling` group（RotatingFileHandler 按天轮转，路径 `/data/storage/{APP_NAME}/logs/api-scheduling/`），宿主零配置即生效，不占用全局 `LoggerInterface` 绑定、也不写宿主磁盘配置（见 2.4）。**管理 API 路由用 `@Controller` 注解自动注册，外层无需改 `config/routes.php`（见 3.1）**。
- **命名空间是 `AX\ApiScheduling\`**，与 composer 包名解耦（包名改过但命名空间保持不变），业务代码 `use` 时用命名空间。
- **升级**：库发新 tag 后宿主只需 `composer update ax-unityguard/api-scheduling`，composer.json 不用改。若装后没拿到最新版本，检查 Packagist 是否已同步到新 tag（发布与 webhook 见第 10 节）。
- **版本约束**：`^1.0` = `>=1.0.0 <2.0.0`，覆盖整个 1.x；`composer install` 只按 `composer.lock` 安装，要升级必须先 `composer update`。

初始化数据库（发布建表 SQL）：

```bash
php bin/hyperf.php vendor:publish ax-unityguard/api-scheduling
# 发布 migrations/ 下的建表与 ALTER SQL，按顺序执行迁移
```

日志**无需发布任何配置文件**：组件启动期经 `ConfigProvider` 往内存配置声明一个 `api-scheduling` logger group（Monolog 自带 `RotatingFileHandler` 按天轮转、保留 30 天，路径 `/data/storage/{APP_NAME}/logs/api-scheduling/`），与宿主日志按 group 分目录的放法一致，宿主零配置即生效；不占用全局 `LoggerInterface` 绑定，也不写宿主的磁盘配置文件。宿主可在 `config/autoload/logger.php` 配同名 group 覆盖（配置会递归合并，同名标量宿主值优先）。私有键 `api_scheduling.logger` 仅用于非 Hyperf 兜底（见 2.4）；需要完全接管时调用 `Log::setLogger()` 注入自己的 PSR-3 实例。

目标 handler 故障时，该条日志的**原始行**会转存到 `BASE_PATH/runtime/api-scheduling-log.dead.wal`（路径规则与主 WAL 一致，无 `BASE_PATH` 则用系统临时目录）。死信文件**不自动消费**，供运维查看/重放；主流位点照常推进，既不卡死也不丢这条。

管理 API 路由由注解自动注册，外层**无需**改 `config/routes.php`，见 3.1。

## 2. 外部依赖与连接配置（重要）

本组件**依赖 MySQL、Redis、RabbitMQ 三种外部中间件**，且**不自带任何连接配置**：全部复用宿主 Hyperf 的 `default` 连接池/连接配置（`config/autoload/db.php`、`config/autoload/redis.php`、`config/autoload/amqp.php`）。宿主必须先把这三份配置配好，组件才能工作；多个宿主服务**必须指向同一套** MySQL / Redis / RabbitMQ，才能实现统一管理、全局限流/并发与队列消费。

```php
// 组件内部固定按以下方式取连接，宿主配置里必须存在名为 default 的连接/池：
//   MySQL     : Hyperf\DbConnection\Db::table(...)
//   Redis     : Hyperf\Redis\RedisFactory::get('default')
//   RabbitMQ  : Hyperf\Amqp\ConnectionFactory::getConnection('default') / Hyperf\Amqp\Producer
```

> 没有独立于宿主的配置文件，不要去找 `api_scheduling.php` 之类的连接配置——不存在。所有可调策略（超时/重试/限流/并发/熔断等）存在 MySQL 注册表的 `policies` 字段里，由管理 API 维护，见第 6 节。

### 2.1 MySQL

- **版本**：MySQL 5.7+ / 8.0，表引擎 `ENGINE=InnoDB`、字符集 `utf8mb4`（事务 + `SELECT ... FOR UPDATE` 乐观/悲观锁依赖 InnoDB）。
- **建表**：执行 `vendor:publish` 生成的 `migrations/api_scheduling_create_tables.sql`，共 5 张表：

  | 表 | 用途 |
  |---|---|
  | `api_scheduling_provider` | 供应商注册（含明文凭据、策略） |
  | `api_scheduling_endpoint` | endpoint 注册（含策略覆盖、Schema） |
  | `api_scheduling_task` | 异步任务事实源 |
  | `api_scheduling_call_log` | 每次调用尝试的脱敏摘要记录 |
  | `api_scheduling_audit_log` | 配置变更审计 |

- **关键约束**：
  - `uk_tenant_name (tenant_id, name)`：provider 名唯一；`uk_provider_name (tenant_id, provider_id, name)`：endpoint 名唯一。
  - `uk_idempotency (endpoint_id, idempotency_key)`：`enqueue()` 去重依赖此唯一索引，重复键直接返回已有任务 ID（不会二次投递）。
  - `idx_due_scan`、`idx_expires` 等索引用于失败退避取数与过期记录清理，请勿删除。
- **时区一致性**：所有时间字段是 `DATETIME`（无时区），写入用宿主 PHP 的 `date()`；请确保宿主机 PHP 时区（`date.timezone`）与 MySQL `time_zone` 一致，否则 `next_execute_at` 的比较与调用记录过期判断会偏移。
- **DB 是唯一事实源**：注册配置、任务状态、调用记录都在 MySQL；Redis 只是缓存，RabbitMQ 只做唤醒通知。
- **调用记录清理**：调用记录写入时带 `expires_at = 创建时间 + LOG_RETENTION_DAYS(365) 天`，但**组件不提供自动清理任务**，需业务方自行定时 `DELETE FROM api_scheduling_call_log WHERE expires_at < NOW()`（否则表会持续增长）。
- **凭据明文存储**：`provider.credentials` 按产品决策**明文存 JSON**（含 `client_secret` 等）。请从数据库权限、备份、网络传输层面保护该表；凭据**不会**写进调用记录/日志（见 2.5 脱敏）。

### 2.2 Redis

- **连接**：`RedisFactory->get('default')`，需宿主 `config/autoload/redis.php` 配置 `default` 池。所有读写都通过 `EVAL` 执行 Lua 脚本，Redis 版本需 **≥ 2.6**（建议 5.x / 6.x）。
- **全局共享语义**：配置缓存、限流计数、全局并发槽/等待队列、熔断状态、OAuth token 缓存**全部存在 Redis**。多服务共用时，这些计数是**跨进程、跨服务全局**的——这也是"全局并发上限精确受控"的前提。如果各服务指向不同 Redis，则限流/并发/熔断退化为各自进程局部，失去全局意义。
- **Key 前缀与 TTL**（均带 `api_sched:` 前缀，请勿手动 `FLUSHDB`/批量清除，虽然有 TTL 自愈）：

  | 前缀 | 用途 | 结构 | TTL |
  |---|---|---|---|
  | `api_sched:cfg:` | 注册配置缓存 | String(JSON) | `CACHE_TTL = 300` 秒（5 分钟） |
  | `api_sched:rl:` | 令牌桶限流计数 | Hash(tokens,ts) | 60 秒 |
  | `api_sched:cc:wait:` | 并发公平等待队列 | Sorted Set（score=优先级+FIFO 序号） | 3600 秒 |
  | `api_sched:cc:state:` | 并发槽位计数 | Hash(reserved,shared) | 3600 秒 |
  | `api_sched:cc:seq:` | FIFO 序号 | INCR | 3600 秒 |
  | `api_sched:cb:` | 熔断状态（provider 粒度） | Hash(state,fails,opened_at,probe) | 86400 秒 |
  | `api_sched:oauth:` | OAuth2 access_token 缓存 | String | `expires_in - 60` 秒（最小 1 秒） |

  配置 key 中的 `$key`/scope 均经 `md5()` 处理，因此 Redis 里看到的是哈希串，不是可读的注册名。

- **Redis 故障时的降级行为**（不会阻断调用，但语义会弱化，务必知晓）：

  | 功能 | Redis 故障表现 | 影响 |
  |---|---|---|
  | 配置缓存 | 读失败→回源 MySQL；写失败→不回滚，依赖 TTL 兜底 | 不阻断，仅多查库 |
  | 限流 | 降级为**本进程**令牌桶 | 单实例有效；**多实例部署时限流阈值被放大 N 倍**（每进程各自计数） |
  | 全局并发 | fail-open，直接放行 | 不再限制并发总量，可能压垮供应商 |
  | 熔断 | fail-open，放行 | 熔断失效，失败会持续打到供应商 |
  | OAuth token 缓存 | 每次调用都重新获取 token | 增加 token endpoint 压力，不阻断 |

  因此 Redis 高可用是该组件稳定运行的强依赖；发生 Redis 故障时应尽快恢复，避免限流/并发/熔断保护同时失效。

### 2.3 RabbitMQ

- **连接**：复用宿主 Hyperf `amqp.php` 的 `default` 连接。组件只使用自己独立的 exchange/queue，前缀 `third-api-scheduling.*`，不会动宿主其他队列。
- **拓扑**（ exchange 类型 `topic`，durable）：

  | 对象 | 名称 | 说明 |
  |---|---|---|
  | Exchange | `third-api-scheduling.exchange` | 组件专用 topic exchange |
  | 主队列 | `third-api-scheduling.queue.task` | routing key `task`；MQ 消息**只带 `task_id`**，consumer 回 MySQL 拉取执行 |
  | 延迟队列 | `third-api-scheduling.delay.{1,5,30,300,3600}` | routing key `delay.N`；每级 `x-message-ttl = N*1000`，`x-dead-letter-exchange` 指回主 exchange，`x-dead-letter-routing-key = task` |
  | 死信队列 | `third-api-scheduling.dlq` | routing key `dlq`；**无消费者**，仅人工/页面手动重投 |

- **延迟重试机制**：失败任务按指数退避计算秒数，`DelayLevel::pick()` **向上取整**到最近的固定级别（1/5/30/300/3600 秒）后投递对应延迟队列；到期后由 DLX 自动回主队列，consumer 按 priority 取数。同级消息 TTL 相同，无队头阻塞。
- **声明方式**：延迟队列及参数由 `DelayQueueSetup` 通过 php-amqplib 原生 API 声明（Hyperf 2.2 的 `QueueBuilder` 没有 `setArguments()`）。首次投递延迟/死信消息时才声明；主 exchange 与 `@Consumer` 注解由 Hyperf 启动声明。
  > 注意：RabbitMQ **不允许修改已存在 queue 的 arguments**。若以后调整了 TTL 级别或 DLX 参数，必须先删除旧延迟队列再重启，否则声明会因 `PRECONDITION_FAILED` 失败。
- **消费者**：`TaskConsumer` 通过 `@Consumer(nums=1)` 注解注册，`ConfigProvider` 已把 `src/Task` 加入注解扫描路径。**宿主必须运行 Hyperf consumer 进程**（`php bin/hyperf.php start` 且 AMQP consumer 启用），否则异步任务只入库、无人执行。
- **多服务共用**：多个宿主服务可同时跑 consumer 竞争同一主队列；DB 任务表用 `lockForUpdate()` + `pending→running` 乐观抢占保证一个任务只被执行一次。实际并发上限由 Redis 全局并发槽控制，**不是**由 consumer 数量控制。
- **死信与人工介入**：任务耗尽 `max_retry` 后置 `failed` 并投递 DLQ。DLQ 本身**无消费者、不会自动重投**，消息会一直堆积在其中。重试请走管理 API `POST /api-scheduling/tasks/{id}/retry`：它会把 DB 任务行 `retry_count` 清零、状态置回 `pending`，并**重新投递一条唤醒消息到主队列**（只依赖 DB 任务行，不消费 DLQ 里的旧消息）。因此 DLQ 中的旧消息需要另行清理，避免队列无限增长。

### 2.4 组件依赖的宿主能力清单

| 能力 | 要求 |
|---|---|
| Hyperf DI | 通过 `ConfigProvider` 绑定接口（`ApiClientInterface`、`RegistryInterface`、`TaskDispatcherInterface`、`ConcurrencyLimiterInterface` 等）；如需替换实现（如接入真实 Metrics/Auth），在宿主 `dependencies` 中覆盖同名接口绑定 |
| 注解扫描 | `src/Api` 的 `@Controller`/`@RequestMapping` 与 `src/Task` 的 `@Consumer` 均在 `ConfigProvider` 的 `annotations.scan.paths` 中，宿主须启用 Hyperf 注解扫描（标准骨架默认开启）。管理 API 路由随组件自动注册（见 3.1） |
| Logger | **宿主零配置即复用宿主日志风格**：`ConfigProvider` 启动期声明式往内存配置新增 `api-scheduling` group（不写宿主磁盘文件、不占全局 `LoggerInterface` 键）：Monolog 自带 `RotatingFileHandler` 按天轮转、`maxFiles=30`，文件名 `/data/storage/{APP_NAME}/logs/api-scheduling/{APP_NAME}-api-scheduling.log`，`LineFormatter(format=null, dateFormat='Y-m-d H:i:s', allowInlineLineBreaks=true, ignoreEmptyContextAndExtra=true)`，与宿主按 group 分目录 + 按天轮转的放法一致。写前只读取该 group 的 filename 递归建目录（0775），失败降级 stdout。宿主可在 `config/autoload/logger.php` 配同名 group 覆盖（配置递归合并，同名标量宿主值优先）。解析顺序：`setLogger()` 注入 → 容器有 `LoggerFactory` 时按 group 取（`get(name, group)` 两参数都传）→ 非 Hyperf 环境自建 stdout Monolog（私有键 `api_scheduling.logger` 仅用于此兜底，可覆盖 stream/channel/format）→ `NullLogger`。写入是旁路：协程环境只往 `BASE_PATH/runtime/api-scheduling-log.wal` 追加一行 JSONL 就返回（`BASE_PATH` 不可用时回退系统临时目录），独立消费者协程 tail WAL 并写出到目标 logger；超过 `wal_max_bytes`（默认 100MB）轮转为 `.1`、保留最近 `wal_keep`（默认 3）份。**不丢与崩溃边界**：写目标 logger（或 handler 故障转死信）成功后才把位点覆写进 `.offset`，进程崩溃（kill -9 / 段错误）重启后从 `.offset` 续写，at-least-once 可能重复几条但绝不丢；机器断电丢未落盘部分（不加 fsync 以保证旁路零等待）。**handler 故障不丢**：目标 handler 抛异常时把该条**原始 JSONL 行**转存 `api-scheduling-log.dead.wal`（与主 WAL 同目录规则），主流位点照常推进；死信不自动消费（坏 handler 重放会死循环），供运维查看/重放。非协程环境（单测 / CLI）无主 WAL，降级为同步写，handler 失败同样转死信。所有记录带 `component=api-scheduling`，任何异常都不冒泡到业务 |
| Metrics | `MetricsInterface` 默认绑定 `NullMetrics`（不上报）；可替换为宿主实现接收 `outbound.success` / `outbound.failure` / `outbound.duration_ms` |
| 协程 HTTP | 出站与 OAuth2 token 请求均用 `Hyperf\Guzzle\ClientFactory` 协程客户端（生产依赖已内置）；等待一律 `Coroutine::sleep`，需在 Swoole 协程环境运行 |
| 延迟队列声明 | `DelayQueueSetup::ensureDeclared()` 在首次投递延迟/死信消息时自动调用（幂等），外层无需手动 setup；只有主 exchange 由 `@Consumer` 启动时声明 |

**审计 / 调用记录也走 WAL 旁路（与日志共用一套）**：`AuditLogger::log()`（配置变更审计，写 `api_scheduling_audit_log`）与 `CallLogger::log()`（每次 attempt 的调用明细，写 `api_scheduling_call_log`）都经 `Log::enqueue(kind, record)` 追加到同一条 WAL。WAL 行带 `kind`（`log`/`audit`/`call`，缺省兼容旧行的 `log`），一个消费者协程按 kind 分发：`log` 写 logger、`audit`/`call` 写对应表；共用同一个 `.offset`、死信 WAL 与轮转策略，不新建第二套。业务调用只 append 一行即返回，**不等 DB insert**；写表失败（含 DB 故障）转死信 WAL、主流位点照常推进；非协程环境（单测/CLI）降级为同步写表（保留可测性），异常同样吞掉。请求/响应摘要 `requestSummary()`/`responseSummary()` 仍是纯内存同步计算，不受影响。三个 facade 签名与全部调用点零改动。

**幂等去重**：WAL 是 at-least-once（崩溃重放可能重复投递），因此写表统一用 `insertOrIgnore()`（MySQL `INSERT IGNORE`），靠唯一键保证表里不产生重复行：`call_log` 唯一键 `(tenant_id, trace_id, attempt)`，`audit_log` 新增 `event_key`（业务侧生成：`entity_action_entityId_` + 16 位随机，严格 ≤64）+ 唯一键 `(tenant_id, event_key)`。存量数据清理**只交付迁移 SQL**（`vendor:publish` 项 `api-scheduling-audit-call-unique` → `api_scheduling_alter_audit_call_unique.sql`，含备份表 → 删重复留 `MIN(id)` → 加唯一键），组件不自动执行删数据；由运维先备份、人工确认后执行，删数据不可逆。

### 2.5 通用注意事项

- **凭据与脱敏**：`provider.credentials` 明文入库。调用记录的 `request_summary`/`response_summary` 经 `Redactor` 按敏感键（`password/secret/token/api_key/authorization/signature` 等）掩码并截断到约 4KB（`LOG_SUMMARY_MAX_BYTES = 4096`）；`log_body=false` 时只记 path/query/脱敏 header。OAuth token 只存 Redis、不进调用记录。**不要**把 `credentials` 原样传给日志或页面非管理员接口。
- **管理 API 无内置鉴权**：`/api-scheduling/*` 由注解路由注册（见 3.1），组件本身**不做鉴权**，请由宿主在网关/中间件层限制访问。
- **租户固定 `default`**：所有表预留 `tenant_id`，但代码常量固定 `DEFAULT_TENANT_ID = 'default'`，**不传播运行时租户上下文**。多租户场景需改造代码，不能仅靠填 `tenant_id` 实现隔离。
- **配置热更新**：写操作成功后同步删除 Redis 配置缓存；调用开始时取配置快照，执行期间配置变更不影响在途调用。缓存最多 5 分钟 TTL 兜底（Redis 写失败时）。
- **注册名**：`provider/endpoint`（如 `payment/createOrder`）只是调用方引用名，**不是数据库主键**；`invoke()`/`enqueue()`、`call_log`、`audit_log` 都记录它。

### 2.6 外层未配置依赖时的行为边界

本组件 `composer.json` 已 `require hyperf/redis` 与 `hyperf/amqp`，正常经 composer 安装时这两个包一定存在。因此下面区分两种层面：**包已安装但没配 `default` 连接**（常见）与 **包被人为排除、类根本不存在**（罕见）。

- **Redis：未配置 `default` 连接时不会崩，全部降级可用**。所有 Redis 使用点都把 `RedisFactory->get('default')` 包在 `try/catch` 内，取不到连接会记 warning 并降级（与 2.2 的"Redis 故障降级"同一路径）：
  - 配置缓存 → 回源 MySQL；限流 → 本进程令牌桶（多实例阈值放大 N 倍）；并发 → fail-open 放行；熔断 → fail-open 放行；OAuth token 缓存 → 每次重新获取。
  - 结论：同步 `invoke()` 在没配 Redis 时**功能可用**，但失去全局限流/并发/熔断语义。要启用全局保护必须配置 `default` 连接（见 2.2）。

- **RabbitMQ：未配置 `default` 连接时，同步不受影响，异步有问题**：
  - 同步 `invoke()` **不受影响**——它不走 dispatcher；`Producer`/`ConnectionFactory` 只在 DI 实例化，不会立即建连。
  - `enqueue()` **会出问题**：任务先写入 MySQL，随后 `producer->produce()` 因无连接抛异常，而 `ApiClient::enqueue()` 未捕获该异常 → 对外抛错，形成"任务已入库但无唤醒消息"的半成功状态；若同时没有 consumer 进程，该任务将永远不被执行。
  - `@Consumer` 未启用时不会主动连 MQ，启动不崩，但异步任务无人执行。
  - 极端情况：若人为在宿主排除 `hyperf/amqp` 导致类缺失，`ApiClient` 构造依赖 `TaskDispatcherInterface → RabbitTaskDispatcher → Producer/ConnectionFactory`，DI 解析会 `Class not found`，连同步调用都不可用——正常 composer 安装不会出现此情况。

- **小结**：MySQL 是唯一硬依赖（配置事实源与任务表）；Redis 是"有则全局、无则降级可用"；AMQP 是异步链路的硬前提——缺它同步调用仍可用，但异步入队会半成功且任务积压。这与第 2 节"三类连接需外层配置"的约定一致，没有引入新的闭环缺口。

## 3. 注册配置（页面通过管理 API 完成）

两级注册：

- **供应商 provider**：`name`、`base_url`、`credentials`（鉴权配置）、`policies`（全局策略）、`default_headers`、`enabled`。
- **endpoint**：归属 provider，`name`、`method`、`path`（支持 `{key}` 占位符）、`policies`（覆盖 provider 同名项）、`log_body`、`schema_validation`、`schema`、`enabled`。
- 注册名：`provider/endpoint`，例如 `payment/createOrder`。调用方在 `invoke()` / `enqueue()` 中引用此名；它会写入任务表、调用记录与审计日志，但它不是 endpoint 的数据库主键。

管理 API（统一返回 `success/code/message/data` 信封）：

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/api-scheduling/providers` | 供应商列表（`enabled`、`keyword` 过滤） |
| GET | `/api-scheduling/providers/{id}` | 供应商详情 |
| POST | `/api-scheduling/providers` | 新建供应商 |
| PUT | `/api-scheduling/providers/{id}` | 更新供应商 |
| PUT | `/api-scheduling/providers/{id}/enabled` | 启停 |
| DELETE | `/api-scheduling/providers/{id}` | 删除（级联 endpoint） |
| GET/POST/PUT/DELETE | `/api-scheduling/endpoints…` | endpoint 同上（`provider_id`、`enabled` 过滤） |
| GET | `/api-scheduling/call-logs` | 调用记录分页/过滤（`trace_id`、`registration_name`、`success`、`from`、`to` 等） |
| GET | `/api-scheduling/call-logs/{id}` | 调用记录详情 |
| GET | `/api-scheduling/tasks` | 任务分页/过滤 |
| GET | `/api-scheduling/tasks/{id}` | 任务详情 |
| POST | `/api-scheduling/tasks/{id}/retry` | 手动重投 |

所有写操作写 `api_scheduling_audit_log` 审计日志（`operator` 字段预留，当前为空，需宿主注入操作人）；写库后同步清理 Redis 配置缓存，调用开始时取配置快照，在途调用不受配置变更影响。

> **布尔字段怎么传**：`enabled`、`log_body`、`schema_validation` 接受真布尔、`1/0`、`"1"/"0"`、`"true"/"false"`、`"on"/"off"`、`"yes"/"no"`，无法识别时回落到默认值（不报错）。**不要**依赖 PHP 的隐式转换：`"false"` 在 PHP 里是真值，早期版本会因此把"禁用"变成"启用"，现已由 `Common\BooleanValue` 统一解析。

### 3.1 控制器与路由（外层项目须知）

- **路由方式**：四个管理控制器（`ProviderController` / `EndpointController` / `CallLogController` / `TaskController`）用 Hyperf 注解 `@Controller(prefix="/api-scheduling/…")` + `@RequestMapping` 注册，共 17 条路由，随组件自动扫描注册。**外层无需修改 `config/routes.php`，无需引入任何路由表文件**。
- **为什么无需操作**：`ConfigProvider` 已把 `src/Api`、`src/Task` 加入 `annotations.scan.paths`；Hyper 标准骨架默认开启注解扫描，组件被加载时路由即自动注册。
- **请求地址变化**：宿主**原有路由完全不变**，只是新增以下 `/api-scheduling/*` 前缀路由，端口/域名沿用宿主 http server 配置：

  | 前缀 | 覆盖资源 |
  |---|---|
  | `/api-scheduling/providers` | 供应商 CRUD / 启停 |
  | `/api-scheduling/endpoints` | endpoint CRUD / 启停 |
  | `/api-scheduling/call-logs` | 调用记录查询 |
  | `/api-scheduling/tasks` | 任务查询 / 手动重投 |

  控制器只声明 `@Controller(prefix=...)`、未指定 `server`，因此路由注册在 **name='http'** 的 server 上（Hyper 标准骨架默认即有 `name => 'http'` 的 server，一般无需改；若宿主 http server 改了名字，需在 `@Controller` 上补 `server="实际名"` 或通过注解扫描配置处理）。
- **外层仍需做的配套配置**（路由注册零操作，其余仍要做）：
  1. 配好 `config/autoload/db.php`、`redis.php`、`amqp.php` 的 **`default`** 连接（见 2.1–2.3）——这三份是唯一必须外层配置的外部依赖。
  2. 管理 API **无内置鉴权**：外层须用网关/中间件对 `/api-scheduling/*` 做访问控制（见 2.5）。
  3. 在 Swoole 协程环境运行，出站 HTTP 与等待均依赖协程（见 2.4）。
   4. 日志由 `ConfigProvider` 启动期声明 `api-scheduling` group，宿主**零配置**即按天轮转写到 `/data/storage/{APP_NAME}/logs/api-scheduling/`（见 2.4）；不占全局 `LoggerInterface`、不读宿主全局 logger 绑定。宿主可在 `logger.php` 覆盖同名 group，或用 `Log::setLogger()` 注入；私有键 `api_scheduling.logger` 只用于非 Hyperf 兜底。Metrics 仍库内自给自足。

> **升级/改动后必须清注解缓存**：Hyperf 会把注解扫描结果缓存到宿主 `runtime/container/scan.cache`（`config/autoload/annotations.php` 里 `scan_cacheable` 为 `true` 时生效）。该缓存存在时扫描器**直接反序列化、不再重新扫描**，所以升级组件或改了注解后，不删缓存就会出现"代码是新的、路由还是旧的"。标准操作：
>
> ```bash
> rm -rf runtime/container && php bin/hyperf.php start
> php bin/hyperf.php describe:routes | grep api-scheduling   # 核对 17 条路由与 HTTP 方法
> ```
>
> 若升级后出现 `Cannot register two routes ...`、路由 404、或注解 `was never imported`，先清缓存再排查代码。

#### 3.1.1 注解书写规范（踩坑记录，宿主扩展本组件时必读）

Hyperf 的注解在 PHP 7.4 下是 **docblock 注释 + Doctrine 注解解析**，不是 PHP 8 的 `#[Attribute]`。因此注释里的任何 `@Xxx` 都会被解析器当作注解处理，写错会直接让注解扫描阶段抛异常、整个路由注册失败。三条硬规则：

1. **`@RequestMapping` 的方法参数名是 `methods`（复数），不是 `method`**。
   Hyperf 2.2 的 `Hyperf\HttpServer\Annotation\RequestMapping` 只有 `methods` 属性（继承自 `Mapping`）。写成 `method="get"` 不会报错，但会被 `AbstractAnnotation::__construct()` **静默忽略**，路由回退成默认的 `methods = ['GET', 'POST']`。后果是同一路径的 GET 与 POST 两个方法都注册 `GET+POST`，触发
   `Cannot register two routes matching "/api-scheduling/providers" for method "GET"`，且 `PUT`/`DELETE` 路由完全不存在。正确写法：

   ```php
   /** @RequestMapping(path="", methods="get") */
   /** @RequestMapping(path="", methods="post") */
   /** @RequestMapping(path="/{id}", methods="put") */
   /** @RequestMapping(path="/{id}", methods="delete") */
   ```

2. **`@Inject` 必须同时写 `@var` 声明目标类型**。
   `Inject::collectProperty()` 先读 PHP 属性类型声明，没有则回退到 `PhpDocReader` 解析 `@var`；两者都拿不到就抛
   `The @Inject value is invalid for {Class}->{property}`（`required=true` 时中断整个注解扫描）。PHP 7.4 属性通常无类型声明，所以 `@var` 是必需的：

   ```php
   /**
    * @Inject
    * @var RequestInterface
    */
   protected $request;
   ```

3. **不要在任何注释里写未 import 的 `@注解名`**。
   Doctrine 解析 docblock 时，遇到形如 `@Producer` 的名字会当作注解类去解析，若该文件没有 `use` 对应类，直接抛
   `The annotation "@Producer" in class ... was never imported`，同样中断扫描。若只是想在注释里描述某个注解，用反引号或去掉 `@`（例如写 `Hyperf 的 producer 注解`、`` `Producer` ``），不要写裸 `@Producer`。

> 这三类问题都属于"语法合法但运行期静默失效或抛异常"，`php -l` 查不出来，只能靠注解解析阶段暴露。宿主若要扩展本组件的控制器，请遵循以上规则；升级组件后若出现 `Cannot register two routes ...` 或 `annotation ... was never imported`，优先检查这三点。

## 4. SDK 使用（宿主业务代码）

注入 `ApiClientInterface`，按注册名调用：

```php
use AX\ApiScheduling\Client\ApiClientInterface;

class OrderService
{
    /**
     * @Inject
     * @var ApiClientInterface
     */
    private $apiClient;

    public function create()
    {
        // 页面点击：同步直连，最高优先级，不进 MQ
        $result = $this->apiClient->invoke('payment/createOrder', [
            'path'   => ['orderId' => 123],   // 替换 path 中的 {orderId}
            'query'  => ['channel' => 'app'],
            'header' => ['X-Tenant' => 'x'],
            'body'   => ['amount' => 100],
        ], ['interactive' => true, 'trace_id' => 't-1']);

        if ($result->isSuccess()) {
            return $result->getData();
        }
        // 错误已归一为标准 code/message，不抛供应商原始异常
        throw new \RuntimeException($result->getMessage(), $result->getCode());
    }
}
```

统一入参 envelope：`['path'=>[], 'query'=>[], 'body'=>[], 'header'=>[]]`，位置写在调用结构里；注册端不维护参数定义，纯透传（endpoint 可选开启 JSON Schema 校验，仅支持 draft-07 子集 `type/properties/required/items`）。

异步任务（业务方独立进程实时调用）：

```php
use AX\ApiScheduling\Task\IdempotencyKey;

$key = IdempotencyKey::build('order', 12345, 'create');
$taskId = $this->apiClient->enqueue('payment/createOrder', $envelope, [
    'idempotency_key' => $key,
    'priority' => 50,       // 数值越小优先级越高；默认 100
    'max_retry' => 3,
]);
```

`enqueue` 依赖唯一索引 `(endpoint_id, idempotency_key)` 去重，任务立即投递 RabbitMQ。MQ 消息只带 `taskId`，consumer 回表加锁执行。**本组件不提供定时调用**：业务方如需延迟/定时调用，请自行定时，到点后再调用 `enqueue()`。

两条执行路径：

| 路径 | 入口 | 进 MQ | 优先级 | 并发 |
|---|---|---|---|---|
| 页面点击 | `invoke()` 同步直连 | 否 | 最高 | 预留槽位保底，不足软抢占共享池队首 |
| 业务方调用 | `enqueue()` | 是 | 常规 | 共享池（Redis 全局） |

> `invoke()` 的 `interactive` 选项默认 `true`（即走预留槽位 + 页面优先级）。业务方在后台代码里调用 `invoke()` 时若不传 `interactive=false`，会被当成页面点击计入最高优先级，请按实际场景设置。

## 5. 统一出站管道（每次调用按快照执行）

1. 可选 Schema 校验 → 2. 两级 Redis 令牌桶限流（provider + endpoint，Redis 故障降级本地桶） → 3. **Redis 分布式全局并发槽**（provider/endpoint 粒度，预留槽 + 共享池 + 软抢占，Sorted Set 公平队列 + Lua 原子发放，Redis 故障 fail-open） → 4. 熔断（provider 维度连续失败 5 次打开、冷却 30 秒、半开 1 次探测，Redis 故障 fail-open） → 5. HTTP（Hyperf Guzzle 协程客户端）→ 6. 结果归一（Result + 标准错误码）→ 7. 调用记录（脱敏摘要，约 4KB，保留 365 天）。

- 重试：网络错误/超时/5xx/坏响应重试，4xx 不重试；指数退避 + 抖动；次数上限可配（最大尝试数被限制在 1–10）。
- 鉴权 SPI：`header`（API Key / Bearer）、`oauth2_client_credentials`（自动获取/刷新，token 缓存 Redis，复用 Hyperf 协程 HTTP 客户端）；`hmac_signature` 仅占位、调用即抛 `AUTH_FAILED`；宿主可 `AuthManager::register()` 扩展自定义策略。

  > **鉴权配置注意事项（务必按实际注册的策略名填写 `credentials.type`）**：`OutboundPipeline` 会把 `credentials.type` 的值**直接**作为策略名传给 `AuthManager::apply()`，而内置注册的策略名只有 `header`、`oauth2_client_credentials`、`hmac_signature` 三个。代码默认值是 `api_key`，但 `api_key` **不是**已注册策略名——直接沿用默认（或写 `type=api_key` / `type=bearer`）会抛 `AUTH_FAILED: auth strategy [...] not registered`。正确做法：
  > - API Key / Bearer 头：设 `credentials.type = "header"`，凭据值放 `credentials.value`（或 `token` / `api_key`），头名可用 `credentials.header` 指定（默认 `X-API-Key`）。
  > - Bearer 场景：`HeaderAuth` 只有在 `credentials.type === "bearer"` 时才自动补 `Bearer ` 前缀，而外层派发又要求 `type=header`，二者冲突；因此请**自行把完整值（含 `Bearer ` 前缀）写进 `credentials.value`**，并把 `credentials.header` 设为 `Authorization`。
  > - OAuth2：设 `credentials.type = "oauth2_client_credentials"`，并提供 `token_url`、`client_id`、`client_secret`（可选 `scope`、`token_header`）。缺项会抛 `AUTH_TOKEN_ERROR`。
  > - 无需鉴权的供应商：当前无 `none` 策略，仍需提供上述一种有效 `type` 与凭据值，否则调用会失败——这是当前版本的限制。
- 调用开始取配置快照，执行期间配置变更不影响在途调用。
- 等待一律用 `Coroutine::sleep`，不阻塞 Swoole worker。
- 标准错误码：`1001` 配置不存在、`1002` 配置非法、`2001` 参数校验、`3001/3002` 鉴权/取 token、`4001` 限流、`4002` 并发上限、`4003` 熔断打开、`5001` 网络、`5002` 超时、`5003` 5xx、`5004` 4xx、`5005` 坏响应、`5006` 重试耗尽、`6001~6004` 任务类、`7001` 记录不存在（调用记录查询）、`9999` 内部错误。供应商原始异常不会外泄。

## 6. 策略项（policies，provider 与 endpoint 同名项 endpoint 优先）

| key | 含义 | 默认 |
|---|---|---|
| `timeout_sec` | 调用超时（同时作为等待并发槽的上限） | 10 |
| `retry_enabled` / `retry_max_attempts` | 重试开关 / 最大尝试（上限 10） | 1 / 3 |
| `retry_base_ms` / `retry_max_ms` | 退避基数 / 上限 | 200 / 5000 |
| `rate_limit_provider` / `rate_limit_endpoint` | 两级 QPS（0=不限） | 0 |
| `concurrency_scope` | `provider` 或 `endpoint` | provider |
| `concurrency_total` / `concurrency_reserved` | 全局总并发 / 页面预留（Redis 全局共享） | 1 / 0 |
| `circuit_enabled` | 熔断开关 | 1 |
| `circuit_fail_threshold` / `circuit_cooldown_sec` | 熔断阈值 / 冷却 | 5 / 30 |
| `log_body` | 是否记录 body 摘要 | endpoint 列配置 |

> 并发参数默认 `concurrency_total=1`、`concurrency_reserved=0`，意味着**不配置策略时所有调用串行**。上线前务必按供应商承载能力设置 `concurrency_total`（及需要的 `concurrency_reserved`）。

> 覆盖规则有一处例外：`circuit_*`（含 `circuit_enabled`）**只读取 provider 级 policies**，endpoint 同名项不会生效；其余策略（超时、重试、限流、并发、`log_body`）均遵循 endpoint 优先。

> 实现说明：限流为包内自实现的 Redis + Lua 令牌桶（不依赖 `hyperf/rate-limiter` 包）；OAuth2 token 请求复用 `Hyperf\Guzzle\ClientFactory` 协程客户端，与出站 HTTP 一致。

> **管理后台不提供手写 JSON 的入口**：上表每一项在页面上都是一个开关或数字框；endpoint 页展示「继承供应商 / 默认 N」，只有改动过的键才会写进该 endpoint 的 `policies`（稀疏覆盖），点「还原」即删掉该键恢复继承。凭据按鉴权方式三选一（API Key / Bearer / OAuth2），请求头是键值行，请求体结构是「字段名 + 类型 + 必填」行编辑器。接口层仍接受 JSON 字符串或对象，便于脚本化调用。

## 7. RabbitMQ 使用补充

复用宿主 Hyperf amqp 连接配置；独立 exchange `third-api-scheduling.exchange`，主队列前缀 `third-api-scheduling.queue.*`，死信队列 `third-api-scheduling.dlq`。任务耗尽重试后投死信，可在页面查询并手动重投。

失败重试通过 **DLX + 分级固定 TTL 队列** 唤醒：延迟级别 1/5/30/300/3600 秒，退避秒数向上取整到最近级别；每级一个队列设置 `x-message-ttl` 与 `x-dead-letter-exchange/routing-key`，过期后回到主队列等待按优先级取数；同级 TTL 相同，无队头阻塞。延迟队列的声明由 `DelayQueueSetup` 通过 php-amqplib 原生 API 完成（Hyperf 2.2 的 QueueBuilder 无 setArguments）。

多服务共用时，两个服务都跑 consumer 竞争同一主队列；DB 任务表乐观锁 `pending→running` 抢占保证一个任务只被执行一次。完整拓扑与注意事项见第 2.3 节。

## 8. 测试

```bash
composer install
vendor/bin/phpunit --testsuite Unit     # 纯逻辑 + Guzzle MockHandler，无需外部服务

docker compose up -d                    # MySQL / Redis / RabbitMQ
vendor/bin/phpunit --testsuite Integration
```

- 单元测试：幂等键、Result 信封、重试策略、脱敏截断、Guzzle MockHandler 传输。
- 集成测试：SQL 迁移建表验证（可后续扩展 Registry/Task 的 DB 用例）。
- 集成测试连接参数可用环境变量覆盖：`API_SCHED_TEST_DSN`（默认 `mysql:host=127.0.0.1;port=3306;dbname=api_scheduling_test;charset=utf8mb4`）、`API_SCHED_TEST_USER`、`API_SCHED_TEST_PASS`（默认 `root`）。仓库自带 `docker-compose.yml` 启动 MySQL 5.7 / Redis 6 / RabbitMQ 3-management。

## 4.1 异步任务结果回调（宿主注册式处理器）

异步任务（`enqueue()`）进入终态后，SDK 会回调宿主注册的处理器，把本次调用的完整结果交给宿主驱动后续业务逻辑。不传 callback_url、不跨进程传闭包：处理器类由宿主自己实现，映射关系写在宿主代码里，随部署走。

### 宿主接入（两步）

1）实现处理器（后续业务写在这里）：

```php
use AX\ApiScheduling\Task\TaskResult;
use AX\ApiScheduling\Task\TaskResultHandlerInterface;

final class OrderResultHandler implements TaskResultHandlerInterface
{
    public function handle(TaskResult $result): void
    {
        if (!$result->isSuccess()) {
            // 失败分支：按 $result->getCode() / getMessage() 决定告警还是忽略
            return;
        }
        $orderId = $result->getContext()['order_id'] ?? null;  // 宿主业务上下文
        $data    = $result->getData();                          // 供应商响应体
        // ... 写回业务表、发通知等
    }
}
```

2）注册映射（`handlers()` 按业务场景 key，`defaults()` 按端点名；支持 `provider/*` 通配）：

```php
use AX\ApiScheduling\Task\TaskResultHandlerProviderInterface;

final class HandlerMap implements TaskResultHandlerProviderInterface
{
    public function handlers(): array
    {
        return ['order.replenish' => ReplenishOrderResultHandler::class];
    }

    public function defaults(): array
    {
        return [
            'payment/createOrder' => OrderResultHandler::class,
            'notify/*'            => GenericNotifyHandler::class,
        ];
    }
}

// config/autoload/dependencies.php
TaskResultHandlerProviderInterface::class => App\Service\HandlerMap::class,
```

调用侧：`enqueue()` 的 options 新增两个可选键——`handler_key`（显式指定业务场景处理器）与 `context`（宿主业务上下文，原样落库并在回调时带回）：

```php
$taskId = $this->apiClient->enqueue('payment/createOrder', $envelope, [
    'idempotency_key' => $key,
    'handler_key'     => 'order.replenish',   // 可选
    'context'         => ['order_id' => 12345, 'scene' => 'replenish'], // 可选
]);
```

### 解析优先级（命中即停）

1. `handler_key` → `handlers()[$handler_key]`
2. `registration_name` → `defaults()` 精确匹配
3. `defaults()` 中 `provider/*` 通配（取 registration_name 第一个 `/` 前的 provider 段）
4. 全部未命中 → 只落库不回调，记 warning

### TaskResult 字段

| 字段 | 类型 | 来源 |
|---|---|---|
| taskId | string | 任务表主键 |
| registrationName | string | 任务表 `registration_name` |
| handlerKey | string | 任务表 `handler_key`（未传为 `''`） |
| idempotencyKey | string | 任务表 `idempotency_key` 原值 |
| traceId | string | 任务表 `trace_id` |
| success | bool | `Result::isSuccess()` |
| code | int | `Result::getCode()` |
| message | string | `Result::getMessage()` |
| data | mixed | `Result::getData()`（仅成功时有值） |
| meta | array | `Result::getMeta()` 原样透传（status/attempt/registration，失败时含 response_summary） |
| payload | array | 任务表 `payload`（原入参 envelope） |
| context | array | 任务表 `context_json`（宿主业务上下文） |

> `meta` 是管道诊断信息，`context` 是宿主业务上下文，两者不混用。失败时 `data` 为 null，`last_error` 不回传。

### 数据列与异常边界

- `api_scheduling_task` 新增三列：`handler_key`、`context_json`、`result_json`（迁移 `migrations/alter_task_result_handler.sql`，需执行）。
- 仅终态触发：成功 / 重试耗尽 failed / 业务失败（4xx）直接 failed；退避中 pending 不触发回调。
- 回调在 consumer 进程的协程池内执行（不是 `enqueue()` 调用进程）；处理器内重活请自行异步化。
- 宿主处理器抛异常：SDK 只记 error 日志、不重试、不改任务终态；补偿由宿主负责。

## 9. 明确不做

反向代理 / Sidecar / 独立网关；工作流编排；定时调用（由业务方自行实现）；多租户运行时上下文传播（仅预留列）；声明式注解绑定 endpoint；强制 JSON Schema；HMAC 签名实现；AES 加密凭据；自动清理过期调用记录（由业务方定时任务负责）。

## 10. 发布与维护（包维护者）

包在 Packagist 的地址：https://packagist.org/packages/ax-unityguard/api-scheduling ，源码：https://github.com/WangBoys/API-Scheduling 。

**发版流程**：

1. 在 `main` 分支改好代码 → 打语义化 tag（带 `v` 前缀，如 `v1.0.3`）并推送到 GitHub：`git tag -a v1.0.3 -m '...' && git push origin v1.0.3`。
2. Packagist 自动感知：若已配好 webhook（见下），tag 推送后几分钟内新版本即出现在 Packagist；否则最长约每周爬取一次。也可手动触发：在 Packagist 包页面点 "Update" 或调 API `POST https://packagist.org/api/update-package?username=<user>&apiToken=<token>`（body：`{"repository":{"url":"https://github.com/WangBoys/API-Scheduling"}}`）。
3. 宿主执行 `composer update ax-unityguard/api-scheduling` 升级。

**配置 GitHub webhook（一次即可，之后自动同步 tag）**：

- Packagist 用 GitHub 账号登录后会自动装 GitHub App；若没自动同步，到 GitHub 仓库 `Settings → Webhooks → Add webhook` 添加：
  - Payload URL：`https://packagist.org/api/github?username=<你的 Packagist 用户名>`
  - Content type：`application/json`
  - Secret：填 Packagist 个人页显示的 API Token
  - 事件：勾选 `Push`（或 `Let me select` → `Pushes`）
- 也可在 Packagist 包页面 "Auto-update" 相关提示里按指引一键启用。

**注意**：composer.json 里**不要写 `version` 字段**，Packagist 用 git tag 推断版本；`minimum-stability: dev` + `prefer-stable: true` 保证默认解析到稳定 tag。
