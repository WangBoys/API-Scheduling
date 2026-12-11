<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Client\Auth;

use AX\ApiScheduling\Registry\Model\RegistrationSnapshot;

final class AuthContext
{
    /** @var RegistrationSnapshot */
    public $snapshot;

    /** @var array */
    public $options;

    /** @var string */
    public $traceId;

    public function __construct(RegistrationSnapshot $snapshot, array $options, string $traceId)
    {
        $this->snapshot = $snapshot;
        $this->options = $options;
        $this->traceId = $traceId;
    }

    /**
     * 取本次调用的有效凭据（鉴权归属决策树）：
     *   (a) provider.auth_unified=1（统一鉴权）→ 用 provider.credentials；
     *   (b) 否则 provider 不统一管理，看 endpoint.auth_enabled=1 → 用 endpoint.credentials；
     *   (c) endpoint 未启用鉴权 → 返回空数组，表示本次调用不带鉴权头。
     *
     * 注意：auth_unified=1 时不看 provider.auth_enabled —— 改造前所有 provider 都带鉴权，
     * 存量回填 auth_enabled=1/auth_unified=1 保持旧行为；是否真正下发鉴权头仍由策略决定。
     *
     * @return array
     */
    public function effectiveCredentials(): array
    {
        $provider = $this->snapshot->provider;
        $endpoint = $this->snapshot->endpoint;
        if ($provider->authUnified) {
            return $provider->credentials;
        }
        if ($endpoint->authEnabled) {
            return $endpoint->credentials;
        }
        // endpoint 显式关闭鉴权：返回空数组，OutboundPipeline 据此跳过 auth。
        return [];
    }
}
