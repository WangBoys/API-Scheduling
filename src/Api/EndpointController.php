<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Api;

use AX\ApiScheduling\Common\ApiException;
use AX\ApiScheduling\Common\AuditLogger;
use AX\ApiScheduling\Registry\RegistryInterface;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\RequestMapping;
use Hyperf\HttpServer\Contract\RequestInterface;

/**
 * Endpoint registration management (page configuration).
 *
 * @Controller(prefix="/api-scheduling/endpoints")
 */
class EndpointController extends BaseController
{
    /**
     * @Inject
     * @var RequestInterface
     */
    protected $request;

    /** @var RegistryInterface */
    private $registry;

    /** @var AuditLogger */
    private $audit;

    public function __construct(RegistryInterface $registry, AuditLogger $audit)
    {
        $this->registry = $registry;
        $this->audit = $audit;
    }

    /** @RequestMapping(path="", method="get") */
    public function index()
    {
        return $this->guard(function () {
            return $this->success($this->registry->listEndpoints([
                'provider_id' => $this->request->input('provider_id', null),
                'enabled' => $this->request->input('enabled', null),
            ]));
        });
    }

    /** @RequestMapping(path="/{id}", method="get") */
    public function show(int $id)
    {
        return $this->guard(function () use ($id) {
            $row = $this->registry->findEndpoint($id);
            if (!$row) {
                throw ApiException::validation('endpoint not found', ['id' => $id]);
            }
            return $this->success($row);
        });
    }

    /** @RequestMapping(path="", method="post") */
    public function store()
    {
        return $this->guard(function () {
            $data = $this->request->all();
            $id = $this->registry->saveEndpoint($data);
            $this->audit->log('endpoint', 'create', $id, [], $data);
            return $this->success(['id' => $id], 'created');
        });
    }

    /** @RequestMapping(path="/{id}", method="put") */
    public function update(int $id)
    {
        return $this->guard(function () use ($id) {
            $before = $this->registry->findEndpoint($id) ?? [];
            $data = $this->request->all();
            $data['id'] = $id;
            $newId = $this->registry->saveEndpoint($data);
            $this->audit->log('endpoint', 'update', $newId, $before, $data);
            return $this->success(['id' => $newId], 'updated');
        });
    }

    /** @RequestMapping(path="/{id}/enabled", method="put") */
    public function setEnabled(int $id)
    {
        return $this->guard(function () use ($id) {
            $enabled = (bool) $this->request->input('enabled', true);
            $ok = $this->registry->setEndpointEnabled($id, $enabled);
            if (!$ok) {
                throw ApiException::validation('endpoint not found', ['id' => $id]);
            }
            $this->audit->log('endpoint', $enabled ? 'enable' : 'disable', $id, [], ['enabled' => $enabled]);
            return $this->success(['id' => $id, 'enabled' => $enabled], 'updated');
        });
    }

    /** @RequestMapping(path="/{id}", method="delete") */
    public function destroy(int $id)
    {
        return $this->guard(function () use ($id) {
            $before = $this->registry->findEndpoint($id) ?? [];
            $ok = $this->registry->deleteEndpoint($id);
            if (!$ok) {
                throw ApiException::validation('endpoint not found', ['id' => $id]);
            }
            $this->audit->log('endpoint', 'delete', $id, $before, []);
            return $this->success(['id' => $id], 'deleted');
        });
    }
}
