<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

use AX\ApiScheduling\Common\ErrorCode;
use AX\ApiScheduling\Common\Result;

/**
 * W-05 失败分流判定 + 详细原因格式化（纯函数，可脱离 Hyperf 单测）。
 *
 * 分流口径：
 *   - 业务失败 = 归一化码 UPSTREAM_4XX（Q9 已定 4xx 不重试）→ 直接 failed，
 *     不重投 MQ；详细原因含 code/message/status/response 摘要；
 *   - 调用类失败 = 其余非成功码（网络/超时/5xx/坏响应/鉴权/限流/熔断/配置）
 *     → 沿用现有退避 + DLQ 语义。
 *
 * 说明：现有 OutboundPipeline 只按 HTTP status 归一化，4xx → UPSTREAM_4XX，
 * HTTP 2xx 一律 Result::ok（不解析 body 内业务码）。因此这里的"业务失败"
 * 以 Result 的归一化码为准，不额外猜测 body 语义。
 */
final class TaskFailureDetail
{
    private function __construct()
    {
    }

    /**
     * 是否为业务失败（应直接 failed、不重投）。
     */
    public static function isBusinessFailure(Result $result): bool
    {
        return !$result->isSuccess() && $result->getCode() === ErrorCode::UPSTREAM_4XX;
    }

    /**
     * 把失败 Result 格式化为结构化详细原因（JSON），供 last_error 落库。
     *
     * 必含 code/message；有 HTTP status、脱敏响应摘要、注册名、尝试次数时一并记录。
     * response_summary 由 OutboundPipeline 注入 meta，且已过 Redactor 脱敏 +
     * ~4KB 截断，不会再带凭据原文（P-024 / 2.5 脱敏约定）。
     */
    public static function build(Result $result): string
    {
        $meta = $result->getMeta();
        $detail = [
            'code' => $result->getCode(),
            'message' => $result->getMessage(),
        ];
        $status = (int) ($meta['status'] ?? 0);
        if ($status > 0) {
            $detail['status'] = $status;
        }
        $response = (string) ($meta['response_summary'] ?? '');
        if ($response !== '') {
            $detail['response_summary'] = $response;
        }
        $registration = (string) ($meta['registration'] ?? '');
        if ($registration !== '') {
            $detail['registration'] = $registration;
        }
        $attempt = (int) ($meta['attempt'] ?? 0);
        if ($attempt > 0) {
            $detail['attempt'] = $attempt;
        }
        $json = json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? $result->getMessage() : $json;
    }
}
