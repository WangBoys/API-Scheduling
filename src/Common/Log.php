<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Common;

use AX\ApiScheduling\Constants;
use Hyperf\Utils\ApplicationContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\DbConnection\Db;
use Hyperf\Logger\LoggerFactory;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * 结构化日志门面（旁路写入 + WAL 不丢）。
 *
 * logger 解析顺序：
 *   1. setLogger() 显式注入（测试/宿主主动接管，最高优先级）；
 *   2. 组件私有 logger：容器里有 LoggerFactory 时按 group 取（复用 ConfigProvider 声明的
 *      api-scheduling group 与宿主日志风格），否则回退自建 stdout Monolog（此时
 *      api_scheduling.logger 可覆盖 stream/channel 等）；
 *   3. NullLogger 兜底。
 *
 * 隔离：不占用宿主全局 LoggerInterface 键、不新增容器绑定、不写宿主 config（只读）。
 * 旁路：业务调用只往 WAL 顺序 append 一行 JSONL 后立即返回，不等格式化/目标 handler；
 *      非协程环境（单测/CLI）降级为同步写，仍吞异常。
 * 死信：目标 handler 抛 \Throwable 时把该条原始 JSONL 行转存死信 WAL（不自动消费），
 *      主流位点照常推进——既不让坏 handler 卡死日志流，也不丢这一条。
 * 类型分发：WAL 行带 kind（log/audit/call，缺省兼容旧行的 log）。消费者按 kind 分发：
 *      log → emit() 写 logger；audit/call → writeDbRow() 用 insertOrIgnore 幂等写表。
 *      审计与调用记录因此与日志共用一套 WAL / 消费者 / offset / 死信，不新建第二套。
 * 所有记录带 component=api-scheduling；任何异常都不冒泡到业务。
 */
final class Log
{
    /** @var LoggerInterface|null setLogger 注入的实例，优先于一切自动解析 */
    private static $logger;

    /** @var LoggerInterface|null 组件私有 logger 缓存，避免每条日志都重新构造 Monolog */
    private static $privateLogger;

    /** @var bool 消费者是否已启动（静态标记，防重复 go） */
    private static $consumerStarted = false;

    /** @var int 消费者当前 WAL 读取位点（内存 offset） */
    private static $walOffset = 0;

    /** WAL 默认上限 100MB，超过则轮转；可被 api_scheduling.logger 的 wal_max_bytes 覆盖 */
    private const WAL_MAX_BYTES = 104857600;

    /** WAL 轮转保留份数（.1/.2/.3），超过最老的直接删除 */
    private const WAL_KEEP = 3;

    /** WAL 文件名 */
    private const WAL_FILE = 'api-scheduling-log.wal';

    /** 死信 WAL：handler 故障的原始行转存于此，不自动消费，供运维查看/重放 */
    private const DEAD_WAL_FILE = 'api-scheduling-log.dead.wal';

    /** 消费者轮询间隔（秒）：WAL 是追加写，短轮询即可，无需信号/管道 */
    private const CONSUME_INTERVAL = 0.05;

    public static function setLogger(?LoggerInterface $logger): void
    {
        self::$logger = $logger;
    }

    public static function logger(): LoggerInterface
    {
        if (self::$logger !== null) {
            return self::$logger;
        }
        if (self::$privateLogger === null) {
            self::$privateLogger = self::buildPrivateLogger();
        }
        return self::$privateLogger;
    }

    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    public static function debug(string $message, array $context = []): void
    {
        self::write('debug', $message, $context);
    }

    /**
     * 业务侧唯一入口：只做一次 WAL append 就返回，绝不在这里调用目标 handler。
     * 任何异常都在此吞掉——日志是旁路，永远不能成为业务失败的原因。
     */
    private static function write(string $level, string $message, array $context): void
    {
        // facade 签名与行为不变：日志只是 kind=log 的一种旁路记录，统一走 enqueue。
        self::enqueue('log', [
            'level' => $level,
            'message' => $message,
            'context' => self::normalize($context),
        ]);
    }

    /**
     * 旁路统一入口：把任意 kind 的记录 append 到 WAL 后立即返回（协程）；非协程降级为同步 dispatch。
     *
     * $record 与 WAL 行 payload 一一对应（不含 kind/ts，由本方法补齐）：
     *   - log：['level'=>..., 'message'=>..., 'context'=>...]
     *   - audit/call：['table'=>..., 'row'=>...]
     * 任何异常都在此吞掉——旁路永远不能成为业务失败的原因（P-005 / C-5）。
     */
    public static function enqueue(string $kind, array $record): void
    {
        try {
            $payload = array_merge(['kind' => $kind, 'ts' => date('Y-m-d H:i:s')], $record);
            $line = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($line === false && $kind === 'log') {
                // context 里混进资源/闭包：换成安全占位重试，仍失败就放弃这一条（旁路可丢单条，不可阻塞）。
                $payload['context'] = ['component' => Constants::LOG_CHANNEL, '_unserializable' => true];
                $line = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            if ($line === false) {
                return;
            }
            $line .= "\n";

            if (!self::coroutineEnvironment()) {
                // 非协程（单测/CLI）没有 WAL 也没有消费者：同步 dispatch 并吞异常，
                // 保证纯逻辑测试可跑；写出故障同样转死信，不产生主 WAL。
                if (!self::dispatch($kind, $record)) {
                    self::appendDeadLetter($line);
                }
                return;
            }

            // 协程环境：顺序 append 后立即返回，实际写出交给独立消费者协程（旁路成立）。
            self::appendWal($line);
            self::ensureConsumer();
        } catch (\Throwable $e) {
            // swallow：WAL 目录不可写、json 异常等都不能冒泡到业务调用栈。
        }
    }

    /**
     * WAL 行分发：按 kind 写目标；成功 true / 失败 false（调用方转死信、位点照常推进）。
     * log → 现有 emit()；audit/call → writeDbRow()。未知 kind 与旧 WAL 行（无 kind）按 log 处理。
     *
     * @param array $decoded WAL 行解码后的 payload
     */
    private static function dispatch(string $kind, array $decoded): bool
    {
        if ($kind === 'audit' || $kind === 'call') {
            $table = (isset($decoded['table']) && is_string($decoded['table'])) ? $decoded['table'] : '';
            $row = (isset($decoded['row']) && is_array($decoded['row'])) ? $decoded['row'] : [];
            return self::writeDbRow($table, $row);
        }
        // log（缺省兼容）：旧 WAL 行没有 kind 字段，也走这里。
        $level = (isset($decoded['level']) && is_string($decoded['level'])) ? $decoded['level'] : 'info';
        $message = (isset($decoded['message']) && is_string($decoded['message'])) ? $decoded['message'] : '';
        $ctx = (isset($decoded['context']) && is_array($decoded['context'])) ? $decoded['context'] : [];
        return self::emit($level, $message, $ctx);
    }

    /**
     * 幂等写 audit/call 表：Query Builder insertOrIgnore → MySQL INSERT IGNORE，唯一键冲突静默跳过，
     * 保证 at-least-once 的 WAL 重放不产生重复行。异常吞掉返回 false，由调用方转死信。
     */
    private static function writeDbRow(string $table, array $row): bool
    {
        if ($table === '' || $row === []) {
            // 结构不完整（理论上不会发生）：不写也算成功，避免坏行卡住位点推进。
            return true;
        }
        try {
            Db::table($table)->insertOrIgnore($row);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 构建组件私有 logger。
     * 优先级（用户拍板）：LoggerFactory group 优先，api_scheduling.logger 仅用于非容器兜底。
     *   1) 容器里有 LoggerFactory 时，按 group 取（name/group 都传 Constants::LOG_CHANNEL，
     *      P-004/C-4 要求两个参数都传），复用 ConfigProvider 启动期声明的 api-scheduling
     *      group——宿主零配置即复用宿主日志风格（按 group 分目录 + 按天轮转）。写前只读
     *      配置拿到 filename 并自建父目录（0775），失败就降级 stdout，绝不冒泡（P-051）。
     *   2) 非 Hyperf / 容器无 LoggerFactory / 取 logger 或建目录异常：回退原有自建 stdout
     *      Monolog 逻辑，此时 api_scheduling.logger 的 stream/channel/format 仍可覆盖。
     *   3) Monolog 类缺失或配置非法：NullLogger。
     * 不占用全局 LoggerInterface 键、不 set 任何配置：隔离约束不变（P-051）。
     */
    private static function buildPrivateLogger(): LoggerInterface
    {
        // 1) 容器可用：优先走 LoggerFactory 的具名 group。
        try {
            if (ApplicationContext::hasContainer()) {
                $container = ApplicationContext::getContainer();
                if ($container->has(LoggerFactory::class) && self::ensureDeclaredLogDir($container)) {
                    /** @var LoggerFactory $factory */
                    $factory = $container->get(LoggerFactory::class);
                    $channel = Constants::LOG_CHANNEL;
                    return $factory->get($channel, $channel); // name = group = 'api-scheduling'
                }
            }
        } catch (\Throwable $e) {
            // group 未声明 / LoggerFactory 构造失败 / 容器异常：吞掉，落到下面的 stdout 兜底。
        }

        // 2) 非 Hyperf / LoggerFactory 不可用：自建 stdout Monolog（原有逻辑保留）。
        try {
            $opts = self::loggerOptions();

            $channel = Constants::LOG_CHANNEL;
            if (isset($opts['channel']) && is_scalar($opts['channel']) && (string) $opts['channel'] !== '') {
                $channel = (string) $opts['channel'];
            }

            $stream = 'php://stdout';
            if (isset($opts['stream']) && is_string($opts['stream']) && $opts['stream'] !== '') {
                $stream = $opts['stream'];
            }

            $level = self::normalizeLevel($opts['level'] ?? null);

            $format = "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n";
            if (isset($opts['format']) && is_string($opts['format']) && $opts['format'] !== '') {
                $format = $opts['format'];
            }
            $dateFormat = 'Y-m-d H:i:s';
            if (isset($opts['date_format']) && is_string($opts['date_format']) && $opts['date_format'] !== '') {
                $dateFormat = $opts['date_format'];
            }

            $logger = new Logger($channel);
            $handler = new StreamHandler($stream, $level);
            // allowInlineLineBreaks / ignoreEmptyContextAndExtra 均为 true：与旧 publish 配置行为一致。
            $handler->setFormatter(new LineFormatter($format, $dateFormat, true, true));
            $logger->pushHandler($handler);
            return $logger;
        } catch (\Throwable $e) {
            // Monolog 类缺失或配置非法：最终兜底，绝不冒泡。
            return new NullLogger();
        }
    }

    /**
     * 写日志前确保 ConfigProvider 声明的 group 日志目录存在。
     * 只读 ConfigInterface::get（不 set），取的是本包自己声明的
     * logger.api-scheduling.handler.constructor.filename，取不到路径就把建目录交给 Monolog 自己处理。
     * /data/storage/{APP_NAME} 在宿主上默认不存在，故递归 mkdir 0775；失败返回 false 让调用方
     * 降级 stdout，异常一律吞掉（日志不能影响业务，P-005/P-051）。
     *
     * @param object $container ApplicationContext::getContainer() 的容器实例
     */
    private static function ensureDeclaredLogDir($container): bool
    {
        try {
            if (!$container->has(ConfigInterface::class)) {
                return true;
            }
            /** @var ConfigInterface $config */
            $config = $container->get(ConfigInterface::class);
            $filename = $config->get('logger.' . Constants::LOG_CHANNEL . '.handler.constructor.filename');
            if (!is_string($filename) || $filename === '') {
                return true;
            }
            $dir = dirname($filename);
            if (is_dir($dir)) {
                return true;
            }
            return @mkdir($dir, 0775, true) || is_dir($dir);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 只读组件私有配置；返回空数组表示宿主未配置或容器不可用。
     * 只调用 ConfigInterface::has/get，绝不 set —— 这是隔离约束的硬边界。
     */
    private static function loggerOptions(): array
    {
        if (!ApplicationContext::hasContainer()) {
            return [];
        }
        try {
            $container = ApplicationContext::getContainer();
            if (!$container->has(ConfigInterface::class)) {
                return [];
            }
            /** @var ConfigInterface $config */
            $config = $container->get(ConfigInterface::class);
            if (!$config->has('api_scheduling.logger')) {
                return [];
            }
            $opts = $config->get('api_scheduling.logger');
            return is_array($opts) ? $opts : [];
        } catch (\Throwable $e) {
            // 配置读取失败等同未配置，用默认 stdout logger 兜底。
            return [];
        }
    }

    /** level 接受 Monolog 整数或级别名字符串，无法识别回落 DEBUG */
    private static function normalizeLevel($level): int
    {
        if (is_int($level)) {
            return $level;
        }
        if (is_string($level)) {
            $map = [
                'debug' => Logger::DEBUG,
                'info' => Logger::INFO,
                'notice' => Logger::NOTICE,
                'warning' => Logger::WARNING,
                'error' => Logger::ERROR,
                'critical' => Logger::CRITICAL,
                'alert' => Logger::ALERT,
                'emergency' => Logger::EMERGENCY,
            ];
            return $map[strtolower($level)] ?? Logger::DEBUG;
        }
        return Logger::DEBUG;
    }

    /**
     * 真正调用目标 logger；成功返回 true、handler 抛 \Throwable 返回 false。
     * 为什么返回状态而不直接吞掉：调用方要把失败的那条原始行转存死信，
     * 既不让坏 handler 卡死整条日志流（位点照常推进），也不让这一条悄悄丢失。
     */
    private static function emit(string $level, string $message, array $context): bool
    {
        try {
            self::logger()->{$level}($message, $context);
            return true;
        } catch (\Throwable $e) {
            // swallow：目标 handler 故障不冒泡到业务，由调用方决定转死信。
            return false;
        }
    }

    /**
     * 把失败的那条原始 JSONL 行 append 到死信 WAL（不重新 json_encode，原样保留现场）。
     * 死信不自动消费：坏 handler 会一直失败，自动重放只会死循环；留给运维查看/重放。
     * 死信写入本身也吞异常，绝不能反过来影响业务或主流消费。
     */
    private static function appendDeadLetter(string $rawLine): void
    {
        try {
            $path = self::deadWalPath();
            $fh = @fopen($path, 'ab');
            if ($fh === false) {
                return;
            }
            try {
                fwrite($fh, rtrim($rawLine, "\r\n") . "\n");
            } finally {
                fclose($fh);
            }
        } catch (\Throwable $e) {
            // swallow：死信目录不可写也不能冒泡。
        }
    }

    /** WAL 追加一行；先检查阈值再轮转，用 'ab' 保证多写入者单行追加不互相覆盖 */
    private static function appendWal(string $line): void
    {
        $path = self::walPath();
        clearstatcache(true, $path);
        if (is_file($path) && filesize($path) >= self::walMaxBytes()) {
            self::rotateWal($path);
        }
        $fh = @fopen($path, 'ab');
        if ($fh === false) {
            return;
        }
        try {
            fwrite($fh, $line);
        } finally {
            fclose($fh);
        }
    }

    /** 主 WAL 路径 */
    private static function walPath(): string
    {
        return self::walDir() . DIRECTORY_SEPARATOR . self::WAL_FILE;
    }

    /** 死信 WAL 路径：与主 WAL 同目录规则，只是文件名不同 */
    private static function deadWalPath(): string
    {
        return self::walDir() . DIRECTORY_SEPARATOR . self::DEAD_WAL_FILE;
    }

    /**
     * WAL 目录：优先宿主 runtime（与 Hyperf 日志同处，便于运维统一清理）；
     * 纯测试无 BASE_PATH 时回退系统临时目录，保证单测不 fatal。主 WAL 与死信共用。
     */
    private static function walDir(): string
    {
        $dir = null;
        if (defined('BASE_PATH') && is_string(BASE_PATH) && BASE_PATH !== '') {
            $runtime = rtrim(BASE_PATH, '/\\') . '/runtime';
            if (!is_dir($runtime)) {
                @mkdir($runtime, 0775, true);
            }
            if (is_dir($runtime) && is_writable($runtime)) {
                $dir = $runtime;
            }
        }
        if ($dir === null) {
            $dir = sys_get_temp_dir();
        }
        return rtrim($dir, '/\\');
    }

    /** WAL 上限：配置 wal_max_bytes 可覆盖默认 100MB */
    private static function walMaxBytes(): int
    {
        $opts = self::loggerOptions();
        $value = $opts['wal_max_bytes'] ?? null;
        if ((is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value > 0) {
            return (int) $value;
        }
        return self::WAL_MAX_BYTES;
    }

    /** 轮转保留份数：配置 wal_keep 可覆盖默认 3 */
    private static function walKeep(): int
    {
        $opts = self::loggerOptions();
        $value = $opts['wal_keep'] ?? null;
        if ((is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value >= 1) {
            return (int) $value;
        }
        return self::WAL_KEEP;
    }

    /** 轮转：.wal → .1 → .2 → .3，最老的删除；新文件位点归零 */
    private static function rotateWal(string $path): void
    {
        $keep = self::walKeep();
        // 先删最老，再从老到新依次后移，避免把待保留文件覆盖掉。
        @unlink($path . '.' . $keep);
        for ($i = $keep - 1; $i >= 1; --$i) {
            $src = $path . '.' . $i;
            if (is_file($src)) {
                @rename($src, $path . '.' . ($i + 1));
            }
        }
        @rename($path, $path . '.1');
        // 新 WAL 从 0 开始：内存位点与 .offset 都归零。
        // 已持有旧文件句柄的消费者仍会读完旧内容，不会漏日志（最坏重复几条）。
        self::$walOffset = 0;
        @unlink($path . '.offset');
    }

    /**
     * 协程环境判定：以真实类为准。
     * 为什么不用 go() 作必要条件：宿主按 P-034 关闭短名时 go() 不存在，
     * 但仍可用 Swoole\Coroutine::create() 启动消费者；用不存在短名做门槛会让旁路悄悄退化成同步写。
     */
    private static function coroutineEnvironment(): bool
    {
        return class_exists('Swoole\Coroutine\Channel');
    }

    /** 懒启动消费者：首次 write 时触发，静态标记防重复 */
    private static function ensureConsumer(): void
    {
        if (self::$consumerStarted || !self::coroutineEnvironment()) {
            return;
        }
        $callback = static function (): void {
            self::consumeLoop();
        };
        try {
            if (function_exists('go')) {
                go($callback);
            } elseif (class_exists('Swoole\Coroutine')) {
                \Swoole\Coroutine::create($callback);
            } else {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }
        self::$consumerStarted = true;
    }

    /** 消费者主循环：崩溃后从 .offset 续写；任何异常都不让协程退出 */
    private static function consumeLoop(): void
    {
        $path = self::walPath();
        // 崩溃恢复：从 .offset 续读，之后的日志会重放 —— at-least-once（最多重复几条，绝不丢）。
        $offsetPath = $path . '.offset';
        if (is_file($offsetPath)) {
            $saved = @file_get_contents($offsetPath);
            if ($saved !== false && ctype_digit(trim($saved))) {
                self::$walOffset = (int) trim($saved);
            }
        }
        while (true) {
            try {
                self::consumeOnce($path);
            } catch (\Throwable $e) {
                // 消费异常不能让协程死掉：短暂 sleep 后继续。
            }
            self::yieldSleep();
        }
    }

    /** 每轮 tail：从内存位点逐行解析 → 写目标 logger（失败转死信）→ 位点覆写进 .offset */
    private static function consumeOnce(string $path): void
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            // WAL 尚未建立（消费者比第一条 write 先跑）：下一轮再试。
            return;
        }
        try {
            fseek($fh, self::$walOffset);
            while (($line = fgets($fh)) !== false) {
                $len = strlen($line);
                if ($len === 0) {
                    break;
                }
                if ($line[$len - 1] !== "\n") {
                    // 末行无换行 = writer 正在追加的半行，等它写完再读，避免解析出半条 JSON。
                    break;
                }
                $rawLine = substr($line, 0, $len - 1); // 原始行（不含换行），死信原样转存
                $decoded = json_decode($rawLine, true);
                if (is_array($decoded)) {
                    // 缺省 kind=log：兼容改造前的旧 WAL 行（没有 kind 字段）。
                    $kind = (isset($decoded['kind']) && is_string($decoded['kind'])) ? $decoded['kind'] : 'log';
                    if ($kind === 'audit' || $kind === 'call') {
                        $processable = isset($decoded['table'], $decoded['row'])
                            && is_string($decoded['table']) && is_array($decoded['row']);
                    } else {
                        $processable = isset($decoded['level'], $decoded['message'])
                            && is_string($decoded['level']) && is_string($decoded['message']);
                    }
                    if ($processable && !self::dispatch($kind, $decoded)) {
                        // 写出故障（handler/DB）：该条转死信，主流位点照常推进（不卡死、不丢）。
                        self::appendDeadLetter($rawLine);
                    }
                }
                // 位点推进在写日志之后：崩溃若发生在两者之间，下轮从旧位点重读 —— 重复但不丢。
                self::$walOffset += $len;
                self::persistOffset($path . '.offset', self::$walOffset);
            }
        } finally {
            fclose($fh);
        }
    }

    /** 覆写位点（非追加）：先写临时文件再 rename，避免崩溃时读到半个数字 */
    private static function persistOffset(string $offsetPath, int $offset): void
    {
        $tmp = $offsetPath . '.tmp';
        $fh = @fopen($tmp, 'wb');
        if ($fh === false) {
            return;
        }
        try {
            fwrite($fh, (string) $offset);
        } finally {
            fclose($fh);
        }
        @rename($tmp, $offsetPath);
    }

    /** 消费者只跑在协程环境，用协程 sleep 避免阻塞整个 worker */
    private static function yieldSleep(): void
    {
        try {
            if (class_exists('Swoole\Coroutine')) {
                \Swoole\Coroutine::sleep(self::CONSUME_INTERVAL);
                return;
            }
        } catch (\Throwable $e) {
            // 落到此处说明环境异常，退回原生 sleep。
        }
        usleep((int) (self::CONSUME_INTERVAL * 1000000));
    }

    /** 上下文保持：所有记录都带 component=api-scheduling，调用点无需重复传 */
    private static function normalize(array $context): array
    {
        $context['component'] = Constants::LOG_CHANNEL;
        return $context;
    }

    private function __construct()
    {
    }
}
