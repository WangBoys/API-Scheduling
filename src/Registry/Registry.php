<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Registry;

use AX\ApiScheduling\Common\ApiException;
use AX\ApiScheduling\Common\BooleanValue;
use AX\ApiScheduling\Common\ErrorCode;
use AX\ApiScheduling\Constants;
use AX\ApiScheduling\Registry\Cache\ConfigCache;
use AX\ApiScheduling\Registry\Model\EndpointConfig;
use AX\ApiScheduling\Registry\Model\ProviderConfig;
use AX\ApiScheduling\Registry\Model\RegistrationSnapshot;
use Hyperf\DbConnection\Db;

class Registry implements RegistryInterface
{
    /** @var ConfigCache */
    private $cache;

    public function __construct(ConfigCache $cache)
    {
        $this->cache = $cache;
    }

    public function resolve(string $name): ?RegistrationSnapshot
    {
        if (strpos($name, '/') === false) {
            return null;
        }
        [$providerName, $endpointName] = explode('/', $name, 2);
        $key = md5($name);

        $data = $this->cache->get($key, function () use ($providerName, $endpointName) {
            $providerRow = Db::table('api_scheduling_provider')
                ->where('name', $providerName)
                ->where('tenant_id', Constants::DEFAULT_TENANT_ID)
                ->first();
            if (!$providerRow) {
                return null;
            }
            $endpointRow = Db::table('api_scheduling_endpoint')
                ->where('provider_id', $providerRow->id)
                ->where('name', $endpointName)
                ->where('tenant_id', Constants::DEFAULT_TENANT_ID)
                ->first();
            if (!$endpointRow) {
                return null;
            }
            return [
                'provider' => (array) $providerRow,
                'endpoint' => (array) $endpointRow,
                'name' => $providerName . '/' . $endpointName,
            ];
        });

        if (!is_array($data)) {
            return null;
        }

        $provider = ProviderConfig::fromArray($data['provider'] ?? []);
        $endpoint = EndpointConfig::fromArray($data['endpoint'] ?? []);
        if (!$provider->enabled || !$endpoint->enabled) {
            return null;
        }
        $snapshot = new RegistrationSnapshot($provider, $endpoint);
        $snapshot->name = $name;
        return $snapshot;
    }

    public function listProviders(array $filters = []): array
    {
        $query = Db::table('api_scheduling_provider')
            ->where('tenant_id', Constants::DEFAULT_TENANT_ID);
        if (isset($filters['enabled'])) {
            $query->where('enabled', (int) $filters['enabled']);
        }
        if (!empty($filters['keyword'])) {
            $query->where('name', 'like', '%' . $filters['keyword'] . '%');
        }
        $rows = $query->orderBy('id', 'desc')->get();
        // P-022: decode all JSON columns in one place; patching call sites one by
        // one let policies/default_headers leak to the API as raw "[]" strings.
        return array_map(static function ($row) {
            return ProviderConfig::toApiArray((array) $row);
        }, $rows->toArray());
    }

    public function listEndpoints(array $filters = []): array
    {
        $query = Db::table('api_scheduling_endpoint')
            ->where('tenant_id', Constants::DEFAULT_TENANT_ID);
        if (isset($filters['provider_id'])) {
            $query->where('provider_id', (int) $filters['provider_id']);
        }
        if (isset($filters['enabled'])) {
            $query->where('enabled', (int) $filters['enabled']);
        }
        $rows = $query->orderBy('id', 'desc')->get();
        // 与 provider 对称：DB JSON 列（policies/credentials）统一经 toApiArray decode（C-19）。
        return array_map(static function ($row) {
            return EndpointConfig::toApiArray((array) $row);
        }, $rows->toArray());
    }

    public function findProvider(int $id): ?array
    {
        $row = Db::table('api_scheduling_provider')
            ->where('id', $id)
            ->where('tenant_id', Constants::DEFAULT_TENANT_ID)
            ->first();
        if (!$row) {
            return null;
        }
        return ProviderConfig::toApiArray((array) $row);
    }

    public function findEndpoint(int $id): ?array
    {
        $row = Db::table('api_scheduling_endpoint')
            ->where('id', $id)
            ->where('tenant_id', Constants::DEFAULT_TENANT_ID)
            ->first();
        if (!$row) {
            return null;
        }
        return EndpointConfig::toApiArray((array) $row);
    }

    public function saveProvider(array $data): int
    {
        $payload = [
            'name' => (string) ($data['name'] ?? ''),
            'base_url' => rtrim((string) ($data['base_url'] ?? ''), '/'),
            'credentials' => json_encode($data['credentials'] ?? [], JSON_UNESCAPED_UNICODE),
            'policies' => json_encode($data['policies'] ?? [], JSON_UNESCAPED_UNICODE),
            'default_headers' => json_encode($data['default_headers'] ?? [], JSON_UNESCAPED_UNICODE),
            // 布尔字段走 BooleanValue，禁止 (int)/(bool) 强转（P-018 / C-18）。
            'auth_enabled' => $this->toFlag($data['auth_enabled'] ?? null, 1),
            'auth_unified' => $this->toFlag($data['auth_unified'] ?? null, 1),
            'enabled' => $this->toFlag($data['enabled'] ?? null, 1),
            'tenant_id' => Constants::DEFAULT_TENANT_ID,
        ];
        if ($payload['name'] === '' || $payload['base_url'] === '') {
            throw new ApiException(ErrorCode::CONFIG_INVALID, 'name and base_url are required');
        }
        $id = (int) ($data['id'] ?? 0);
        if ($id > 0) {
            $old = $this->findProvider($id);
            $oldNames = $old ? $this->endpointNames((int) $old['id']) : [];
            $payload['updated_at'] = date('Y-m-d H:i:s');
            Db::table('api_scheduling_provider')->where('id', $id)->update($payload);
            $this->flushNames($old['name'] ?? '', $oldNames);
        } else {
            $payload['created_at'] = date('Y-m-d H:i:s');
            $payload['updated_at'] = $payload['created_at'];
            $id = (int) Db::table('api_scheduling_provider')->insertGetId($payload);
        }
        return $id;
    }

    public function saveEndpoint(array $data): int
    {
        $payload = [
            'provider_id' => (int) ($data['provider_id'] ?? 0),
            'name' => (string) ($data['name'] ?? ''),
            'method' => strtoupper((string) ($data['method'] ?? 'GET')),
            'path' => (string) ($data['path'] ?? '/'),
            'policies' => json_encode($data['policies'] ?? [], JSON_UNESCAPED_UNICODE),
            'auth_enabled' => $this->toFlag($data['auth_enabled'] ?? null, 1),
            'credentials' => json_encode($data['credentials'] ?? [], JSON_UNESCAPED_UNICODE),
            'log_body' => $this->toFlag($data['log_body'] ?? null, 0),
            'schema_validation' => $this->toFlag($data['schema_validation'] ?? null, 0),
            'schema' => $data['schema'] ?? null,
            'enabled' => $this->toFlag($data['enabled'] ?? null, 1),
            'tenant_id' => Constants::DEFAULT_TENANT_ID,
        ];
        if ($payload['provider_id'] <= 0 || $payload['name'] === '' || $payload['path'] === '') {
            throw new ApiException(ErrorCode::CONFIG_INVALID, 'provider_id, name and path are required');
        }
        // P-022: provider_id > 0 is not enough — an orphan endpoint resolves to
        // nothing at call time and can never be reached. Reject it at write time.
        $provider = Db::table('api_scheduling_provider')
            ->where('id', $payload['provider_id'])
            ->where('tenant_id', Constants::DEFAULT_TENANT_ID)
            ->first();
        if (!$provider) {
            throw new ApiException(ErrorCode::CONFIG_INVALID, 'provider_id does not exist');
        }
        $id = (int) ($data['id'] ?? 0);
        if ($id > 0) {
            $old = $this->findEndpoint($id);
            $payload['updated_at'] = date('Y-m-d H:i:s');
            Db::table('api_scheduling_endpoint')->where('id', $id)->update($payload);
            $this->flushEndpointCache($old ?? []);
        } else {
            $payload['created_at'] = date('Y-m-d H:i:s');
            $payload['updated_at'] = $payload['created_at'];
            $id = (int) Db::table('api_scheduling_endpoint')->insertGetId($payload);
        }
        return $id;
    }

    public function deleteProvider(int $id): bool
    {
        $old = $this->findProvider($id);
        if (!$old) {
            return false;
        }
        $oldNames = $this->endpointNames($id);
        Db::table('api_scheduling_provider')->where('id', $id)->delete();
        Db::table('api_scheduling_endpoint')->where('provider_id', $id)->delete();
        $this->flushNames($old['name'], $oldNames);
        return true;
    }

    public function deleteEndpoint(int $id): bool
    {
        $old = $this->findEndpoint($id);
        if (!$old) {
            return false;
        }
        Db::table('api_scheduling_endpoint')->where('id', $id)->delete();
        $this->flushEndpointCache($old);
        return true;
    }

    public function setProviderEnabled(int $id, bool $enabled): bool
    {
        $old = $this->findProvider($id);
        if (!$old) {
            return false;
        }
        Db::table('api_scheduling_provider')->where('id', $id)->update([
            'enabled' => $enabled ? 1 : 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->flushNames($old['name'], $this->endpointNames($id));
        return true;
    }

    public function setEndpointEnabled(int $id, bool $enabled): bool
    {
        $old = $this->findEndpoint($id);
        if (!$old) {
            return false;
        }
        Db::table('api_scheduling_endpoint')->where('id', $id)->update([
            'enabled' => $enabled ? 1 : 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->flushEndpointCache($old);
        return true;
    }

    private function endpointNames(int $providerId): array
    {
        $rows = Db::table('api_scheduling_endpoint')->where('provider_id', $providerId)->get(['name']);
        $names = [];
        foreach ($rows as $row) {
            $names[] = $row->name;
        }
        return $names;
    }

    private function flushNames(string $providerName, array $endpointNames): void
    {
        if ($providerName === '') {
            return;
        }
        foreach ($endpointNames as $endpointName) {
            $this->cache->delete(md5($providerName . '/' . $endpointName));
        }
    }

    private function flushEndpointCache(array $endpoint): void
    {
        if (empty($endpoint['provider_id']) || empty($endpoint['name'])) {
            return;
        }
        $provider = $this->findProvider((int) $endpoint['provider_id']);
        if ($provider) {
            $this->cache->delete(md5($provider['name'] . '/' . $endpoint['name']));
        }
    }

    /**
     * Normalizes a request-supplied boolean flag into the DB's 0/1 integer.
     *
     * See Common\BooleanValue: `(bool) 'false'` is true, so casting is not
     * safe for values that may arrive as strings from a form or string JSON.
     *
     * @param mixed $value
     */
    private function toFlag($value, int $default): int
    {
        return BooleanValue::toFlag($value, $default);
    }
}
