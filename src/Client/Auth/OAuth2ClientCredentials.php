<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Client\Auth;

use AX\ApiScheduling\Common\ApiException;
use AX\ApiScheduling\Common\ErrorCode;
use AX\ApiScheduling\Common\Log;
use AX\ApiScheduling\Constants;
use Hyperf\Guzzle\ClientFactory;
use Hyperf\Redis\RedisFactory;
use Throwable;

/**
 * OAuth2 client_credentials grant with automatic fetch/refresh. Tokens are
 * cached in Redis (never in call logs).
 */
class OAuth2ClientCredentials implements AuthInterface
{
    /** @var RedisFactory */
    private $redisFactory;

    /** @var ClientFactory */
    private $clientFactory;

    public function __construct(RedisFactory $redisFactory, ClientFactory $clientFactory)
    {
        $this->redisFactory = $redisFactory;
        $this->clientFactory = $clientFactory;
    }

    public function supports(): string
    {
        return 'oauth2_client_credentials';
    }

    public function apply(AuthContext $context, array &$options): void
    {
        // 凭据按归属决策树取有效凭据（统一=provider，非统一=endpoint 自有），不再固定读 provider。
        $creds = $context->effectiveCredentials();
        $token = $this->token($creds);
        $headerName = (string) ($creds['token_header'] ?? 'Authorization');
        $options['headers'][$headerName] = 'Bearer ' . $token;
    }

    private function token(array $creds): string
    {
        $tokenUrl = (string) ($creds['token_url'] ?? '');
        $clientId = (string) ($creds['client_id'] ?? '');
        $clientSecret = (string) ($creds['client_secret'] ?? '');
        if ($tokenUrl === '' || $clientId === '' || $clientSecret === '') {
            throw new ApiException(ErrorCode::AUTH_TOKEN_ERROR, 'oauth2 token_url/client_id/client_secret are required');
        }

        $scope = (string) ($creds['scope'] ?? '');
        $cacheKey = Constants::OAUTH_TOKEN_PREFIX . md5($tokenUrl . '|' . $clientId . '|' . $scope);
        $redis = $this->redis();
        if ($redis !== null) {
            try {
                $cached = $redis->get($cacheKey);
                if (is_string($cached) && $cached !== '') {
                    return $cached;
                }
            } catch (Throwable $e) {
                Log::warning('oauth token cache read failed', ['error' => $e->getMessage()]);
            }
        }

        try {
            $response = $this->clientFactory->create()->post($tokenUrl, [
                'form_params' => array_filter([
                    'grant_type' => 'client_credentials',
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'scope' => $scope,
                ]),
                'timeout' => 5.0,
            ]);
            $body = json_decode((string) $response->getBody(), true);
            $token = (string) ($body['access_token'] ?? '');
            if ($token === '') {
                throw new ApiException(ErrorCode::AUTH_TOKEN_ERROR, 'oauth2 response missing access_token');
            }
            $ttl = max(1, (int) ($body['expires_in'] ?? 3600) - 60);
            if ($redis !== null) {
                try {
                    $redis->setex($cacheKey, $ttl, $token);
                } catch (Throwable $e) {
                    Log::warning('oauth token cache write failed', ['error' => $e->getMessage()]);
                }
            }
            return $token;
        } catch (ApiException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ApiException(ErrorCode::AUTH_TOKEN_ERROR, 'oauth2 token request failed: ' . $e->getMessage(), [], $e);
        }
    }

    private function redis()
    {
        try {
            return $this->redisFactory->get('default');
        } catch (Throwable $e) {
            Log::warning('redis unavailable for oauth token cache', ['error' => $e->getMessage()]);
            return null;
        }
    }
}
