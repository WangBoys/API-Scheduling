<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Client;

use AX\ApiScheduling\Common\ApiException;
use AX\ApiScheduling\Common\ErrorCode;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use Hyperf\Guzzle\ClientFactory;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Coroutine HTTP transport built on Hyperf\Guzzle\ClientFactory.
 */
class HttpTransport
{
    /** @var ClientFactory */
    private $clientFactory;

    public function __construct(ClientFactory $clientFactory)
    {
        $this->clientFactory = $clientFactory;
    }

    /**
     * Returns [statusCode, headers, body].
     */
    public function request(string $method, string $url, array $options): array
    {
        try {
            $client = $this->clientFactory->create();
            /** @var ResponseInterface $response */
            $response = $client->request($method, $url, $options);
            return [
                'status' => $response->getStatusCode(),
                'headers' => $response->getHeaders(),
                'body' => (string) $response->getBody(),
            ];
        } catch (ConnectException $e) {
            throw new ApiException(ErrorCode::NETWORK_ERROR, 'network error: ' . $e->getMessage(), [], $e);
        } catch (RequestException $e) {
            if ($e->hasResponse()) {
                $response = $e->getResponse();
                return [
                    'status' => $response->getStatusCode(),
                    'headers' => $response->getHeaders(),
                    'body' => (string) $response->getBody(),
                ];
            }
            throw new ApiException(ErrorCode::NETWORK_ERROR, 'request failed: ' . $e->getMessage(), [], $e);
        } catch (TransferException $e) {
            throw new ApiException(ErrorCode::NETWORK_ERROR, 'transfer failed: ' . $e->getMessage(), [], $e);
        } catch (Throwable $e) {
            throw ApiException::fromThrowable($e);
        }
    }
}
