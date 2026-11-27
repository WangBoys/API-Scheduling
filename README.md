# ax/api-scheduling

服务内 **API 注册与通用管理中间件**（进程内 composer 包 / SDK）。**不是反向代理、不是 Sidecar、不是独立网关**：只在宿主 Hyperf 服务内部提供服务内可调用的 SDK 与页面可用的管理 REST API，统一处理鉴权、限流、并发、熔断、重试与调用记录。

宿主环境：PHP 7.4 + Hyperf 2.2。设计依据见 [DESIGN.md](DESIGN.md)。

## 1. 安装

包托管在**内网 GitLab**（非 Packagist，项目为 Public 公开可见，无需鉴权）。

**注意：宿主构建容器里没有 `git` 命令，因此不能用 `type=vcs` 引入**（自建 GitLab 的 VCS driver 只能靠 git clone，`no-api: true` 反而是强制走 git）。改用 Composer 原生的 **`package` repository + GitLab archive zip**：Composer 直接 HTTP 下载 zip，全程不调用 git。此方案已实测通过，无需任何插件、无需 SSH key / PAT、无需 Packagist。

宿主项目 `composer.json` 增加：

```json
{
  "repositories": [
    {
      "type": "package",
      "package": {
        "name": "ax/api-scheduling",
        "version": "1.0.2",
        "type": "library",
        "dist": {
          "url": "http://dfxcsaas.secxun.com:82/dg-unityguard-platform/tool/api-scheduling/api-scheduling-service/-/archive/v1.0.2/api-scheduling-service-v1.0.2.zip",
          "type": "zip"
        },
        "require": {
          "hyperf/di": "~2.2.0",
          "hyperf/http-server": "~2.2.0",
          "hyperf/db-connection": "~2.2.0",
          "hyperf/redis": "~2.2.0",
          "hyperf/guzzle": "~2.2.0",
          "hyperf/amqp": "~2.2.0",
          "hyperf/logger": "~2.2.0",
          "hyperf/utils": "~2.2.0",
          "guzzlehttp/guzzle": "^6.5 || ^7.0",
          "psr/log": "^1.1"
        },
        "autoload": {
          "psr-4": { "AX\\ApiScheduling\\": "src/" }
        },
        "extra": {
          "hyperf": { "config": "AX\\ApiScheduling\\ConfigProvider" }
        }
      }
    }
  ],
  "require": {
    "ax/api-scheduling": "^1.0"
  },
  "config": {
    "secure-http": false
  }
}
```

关键说明：

- **`package` 仓库完全不读 zip 内的 `composer.json`**：上面的 `require` / `autoload` / `extra` 都是手工内联的元数据，必须与库保持一致，缺一不可。库的 `extra.hyperf.config` 靠这里内联才会写入 `installed.json`，Hyperf 才能自动加载 `ConfigProvider`。
- **`version` 手工维护**：Composer 不会自动感知新 tag。发新版时要同时改 `version` 和 `dist.url` 两处的版本号（例如都改成 `1.0.3` / `v1.0.3`），再 `composer update ax/api-scheduling`。`require` 写 `^1.0` 可继续沿用，无需跟着改。
- **`secure-http: false`**：内网 GitLab 是 `http`（`:82` 非 HTTPS），Composer 2.2 默认禁止 http 下载，需此开关。它是全局配置；若宿主无法接受，需在内网配 HTTPS 反向代理后把 `dist.url` 换成 https 并去掉此开关。
- 当前最新稳定版为 `v1.0.2`（`v1.0.0`/`v1.0.1` 为早期版本，建议直接用 `1.0.2`）。
- GitLab archive 顶层是单一目录，Composer 下载器会自动剥离，`vendor/ax/api-scheduling/` 下直接是 `src/`、`migrations/` 等。

包通过内联的 `extra.hyperf.config` 自动加载 `AX\ApiScheduling\ConfigProvider`，完成接口绑定、注解扫描（`@Controller`/`@RequestMapping`/`@Inject`/`@Consumer`，见 2.4）、日志兜底绑定与迁移发布。**管理 API 路由用 `@Controller` 注解自动注册，外层无需改 `config/routes.php`（见 3.1）**。

初始化数据库（发布建表 SQL；日志 channel 配置为可选发布）：

```bash
php bin/hyperf.php vendor:publish ax/api-scheduling
# 默认发布：migrations/api_scheduling_create_tables.sql —— 建表 SQL，执行迁移
# 可选发布（id=api-scheduling-logger）：config/api_scheduling_logger.php —— 自定义日志 channel

# 只发布某一项时：
php bin/hyperf.php vendor:publish ax/api-scheduling --id=api-scheduling-logger
# 注意：Hyperf 只从 config/autoload/logger.php 读取 logger 配置，仅 publish 不会自动生效。
# 若要自定义 handler，需把发布文件里的 'api-scheduling' 项合并进 config/autoload/logger.php 的 channels 数组；
# 零配置场景下无需发布——ConfigProvider 的兜底绑定会自动创建带 handler 的 channel。
```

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
| Logger | **组件自给自足，默认无需宿主配置**：`ConfigProvider` 为 `LoggerInterface` 提供兜底绑定，创建 `api-scheduling` channel（输出到 `php://stdout`，带 handler），日志上下文统一带 `component=api-scheduling`。宿主若已绑定 `LoggerInterface`（`config/autoload/dependencies.php` 同名绑定优先于包绑定）或已配置 `logger.api-scheduling` channel，则**以宿主为准**；需要自定义 handler（如写独立文件）时可发布 `api-scheduling-logger` 配置并合并进 `config/autoload/logger.php`（见第 1 节） |
| Metrics | `MetricsInterface` 默认绑定 `NullMetrics`（不上报）；可替换为宿主实现接收 `outbound.success` / `outbound.failure` / `outbound.duration_ms` |
| 协程 HTTP | 出站与 OAuth2 token 请求均用 `Hyperf\Guzzle\ClientFactory` 协程客户端（生产依赖已内置）；等待一律 `Coroutine::sleep`，需在 Swoole 协程环境运行 |
| 延迟队列声明 | `DelayQueueSetup::ensureDeclared()` 在首次投递延迟/死信消息时自动调用（幂等），外层无需手动 setup；只有主 exchange 由 `@Consumer` 启动时声明 |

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
  4. 日志、Metrics 等均已库内自给自足（见 2.4），**无需**外层绑定或配置；若外层已配置，则以外部为准。

## 4. SDK 使用（宿主业务代码）

注入 `ApiClientInterface`，按注册名调用：

```php
use AX\ApiScheduling\Client\ApiClientInterface;

class OrderService
{
    /** @Inject */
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
- 标准错误码：`1001` 配置不存在、`1002` 配置非法、`2001` 参数校验、`3001/3002` 鉴权/取 token、`4001` 限流、`4002` 并发上限、`4003` 熔断打开、`5001` 网络、`5002` 超时、`5003` 5xx、`5004` 4xx、`5005` 坏响应、`5006` 重试耗尽、`6001~6004` 任务类、`9999` 内部错误。供应商原始异常不会外泄。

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

## 9. 明确不做

反向代理 / Sidecar / 独立网关；工作流编排；定时调用（由业务方自行实现）；多租户运行时上下文传播（仅预留列）；声明式注解绑定 endpoint；强制 JSON Schema；HMAC 签名实现；AES 加密凭据；自动清理过期调用记录（由业务方定时任务负责）。
