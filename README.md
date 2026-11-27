# ax/api-scheduling

服务内 **API 注册与通用管理中间件**（进程内 composer 包 / SDK）。**不是反向代理、不是 Sidecar、不是独立网关**：只在宿主 Hyperf 服务内部提供服务内可调用的 SDK 与页面可用的管理 REST API，统一处理鉴权、限流、并发、熔断、重试与调用记录。

宿主环境：PHP 7.4 + Hyperf 2.2。设计依据见 [DESIGN.md](DESIGN.md)。

## 1. 安装

包托管在**内网 GitLab**（非 Packagist）。宿主项目 `composer.json` 增加 VCS 仓库并 require：

```json
{
  "repositories": [
    {
      "type": "vcs",
      "url": "http://dfxcsaas.secxun.com:82/dg-unityguard-platform/tool/api-scheduling/api-scheduling-service.git",
      "no-api": true
    }
  ],
  "require": {
    "ax/api-scheduling": "dev-dev"
  }
}
```

> `no-api: true` 让 Composer 走纯 git clone 而不调用 GitLab API（内网地址 API 通常不可用）。当前代码在 `dev` 分支、尚无正式 tag，故用 `dev-dev` 引用该分支；正式发版打 tag 后可改为 `^1.0`。

鉴权：仓库走 HTTP，在宿主 `auth.json`（项目根目录或 `~/.composer/auth.json`）用个人访问令牌（PAT）配置 `http-basic`，host 需带端口：

```json
{
  "http-basic": {
    "dfxcsaas.secxun.com:82": {
      "username": "oauth2",
      "password": "<PAT>"
    }
  }
}
```

无需 Packagist、无需公开仓库。

包通过 `extra.hyperf.config` 自动加载 `DG\ApiScheduling\ConfigProvider`，完成接口绑定、注解路由扫描（`src/Api`、`src/Task`）、迁移发布。

初始化数据库：

```bash
php bin/hyperf.php vendor:publish ax/api-scheduling
# 生成 migrations/api_scheduling_create_tables.sql 后执行迁移
```

> 凭据按产品决策 **明文存储** 于 `api_scheduling_provider.credentials`，请勿写入调用记录或日志（脱敏见 `Redactor`）。

> 连接配置全部复用宿主 Hyperf `default`：`config/autoload/db.php`、`redis.php`、`amqp.php`；组件不自带连接配置。多个服务共用同一套 MySQL / Redis / RabbitMQ 即可实现统一管理与并发控制。

## 2. 注册配置（页面通过管理 API 完成）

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

所有写操作写 `api_scheduling_audit_log` 审计日志。写库后同步清理 Redis 配置缓存，调用开始时取配置快照，在途调用不受配置变更影响。

## 3. SDK 使用（宿主业务代码）

注入 `ApiClientInterface`，按注册名调用：

```php
use DG\ApiScheduling\Client\ApiClientInterface;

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
use DG\ApiScheduling\Task\IdempotencyKey;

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

## 4. 统一出站管道（每次调用按快照执行）

1. 可选 Schema 校验 → 2. 两级 Redis 令牌桶限流（provider + endpoint，Redis 故障降级本地桶） → 3. **Redis 分布式全局并发槽**（provider/endpoint 粒度，预留槽 + 共享池 + 软抢占，Sorted Set 公平队列 + Lua 原子发放，Redis 故障 fail-open） → 4. 熔断（provider 维度连续失败 5 次打开、冷却 30 秒、半开 1 次探测，Redis 故障 fail-open） → 5. HTTP（Hyperf Guzzle 协程客户端）→ 6. 结果归一（Result + 标准错误码）→ 7. 调用记录（脱敏摘要，约 4KB，保留 365 天）。

- 重试：网络错误/超时/5xx/坏响应重试，4xx 不重试；指数退避 + 抖动；次数上限可配。
- 鉴权 SPI：`api_key` / `bearer` Header、`oauth2_client_credentials`（自动获取/刷新，token 缓存 Redis）；HMAC 签名留接口未实现；宿主可 `AuthManager::register()` 扩展。
- 调用开始取配置快照，执行期间配置变更不影响在途调用。
- 等待一律用 `Coroutine::sleep`，不阻塞 Swoole worker。

## 5. 策略项（policies，provider 与 endpoint 同名项 endpoint 优先）

| key | 含义 | 默认 |
|---|---|---|
| `timeout_sec` | 调用超时 | 10 |
| `retry_enabled` / `retry_max_attempts` | 重试开关 / 最大尝试 | 1 / 3 |
| `retry_base_ms` / `retry_max_ms` | 退避基数 / 上限 | 200 / 5000 |
| `rate_limit_provider` / `rate_limit_endpoint` | 两级 QPS（0=不限） | 0 |
| `concurrency_scope` | `provider` 或 `endpoint` | provider |
| `concurrency_total` / `concurrency_reserved` | 全局总并发 / 页面预留（Redis 全局共享） | 按需配置 |
| `circuit_fail_threshold` / `circuit_cooldown_sec` | 熔断阈值 / 冷却 | 5 / 30 |
| `log_body` | 是否记录 body 摘要 | endpoint 列配置 |

## 6. RabbitMQ

复用宿主 Hyperf amqp 连接配置；独立 exchange `third-api-scheduling.exchange`，主队列前缀 `third-api-scheduling.queue.*`，死信队列 `third-api-scheduling.dlq`。任务耗尽重试后投死信，可在页面查询并手动重投。

失败重试通过 **DLX + 分级固定 TTL 队列** 唤醒：延迟级别 1/5/30/300/3600 秒，退避秒数向上取整到最近级别；每级一个队列设置 `x-message-ttl` 与 `x-dead-letter-exchange/routing-key`，过期后回到主队列等待按优先级取数；同级 TTL 相同，无队头阻塞。延迟队列的声明由 `DelayQueueSetup` 通过 php-amqplib 原生 API 完成（Hyperf 2.2 的 QueueBuilder 无 setArguments）。

多服务共用时，两个服务都跑 consumer 竞争同一主队列；DB 任务表乐观锁 `pending→running` 抢占保证一个任务只被执行一次。

## 7. 测试

```bash
composer install
vendor/bin/phpunit --testsuite Unit     # 纯逻辑 + Guzzle MockHandler，无需外部服务

docker compose up -d                    # MySQL / Redis / RabbitMQ
vendor/bin/phpunit --testsuite Integration
```

- 单元测试：幂等键、Result 信封、重试策略、脱敏截断、Guzzle MockHandler 传输。
- 集成测试：SQL 迁移建表验证（可后续扩展 Registry/Task 的 DB 用例）。

## 8. 明确不做

反向代理 / Sidecar / 独立网关；工作流编排；定时调用（由业务方自行实现）；多租户运行时上下文传播（仅预留列）；声明式注解绑定 endpoint；强制 JSON Schema；HMAC 签名实现；AES 加密凭据。
