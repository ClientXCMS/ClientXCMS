<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\Http\Controllers\Admin\Provisioning;

use App\Core\NoneProductType;
use App\Exceptions\CustomTargetRequiresCredentialsException;
use App\Http\Controllers\Admin\AbstractCrudController;
use App\Http\Requests\Provisioning\StoreServerRequest;
use App\Http\Requests\Provisioning\UpdateServerRequest;
use App\Models\Provisioning\Server;
use App\Services\Domain\DomainRegistrarManager;
use App\Services\Provisioning\ServerConnectionTestPayload;
use DB;
use Illuminate\Http\Request;

class ServerController extends AbstractCrudController
{
    protected string $model = 'App\Models\Provisioning\Server';

    protected string $routePath = 'admin.servers';

    protected string $viewPath = 'admin.provisioning.servers';

    protected string $translatePrefix = 'provisioning.admin.servers';

    protected ?string $managedPermission = 'admin.manage_servers';

    protected array $labels = [
        'pterodactyl' => ['Client API', 'Application API'],
        'pelican' => ['Application API', 'Client API'],
        'wisp' => ['Client API', 'Application API'],
        'plesk' => ['Username', 'Password'],
        'virtualizor' => ['Key', 'Password'],
        'virtualizor_cloud' => ['Key', 'Password'],
        'proxmox' => ['Token Id', 'Secret'],
        'cpanel' => ['Username', 'Password'],
        'domain' => ['Registrar env key', 'Secret env key'],
    ];

    public function config()
    {
        $this->checkPermission('create');

        return $this->index(request());
    }

    public function index(Request $request)
    {
        $this->checkPermission('showAny');
        $items = $this->model::orderBy('created_at', 'desc')->paginate($this->perPage);

        return view($this->viewPath.'.index', $this->getIndexParams($items, $this->translatePrefix ?? $this->viewPath));
    }

    public function show(Server $server)
    {
        $this->checkPermission('show', $server);
        $params['item'] = $server;
        $params['types'] = app('extension')->getProductTypes()->filter(function ($k) {
            return $k->server() != null;
        })->mapWithKeys(function ($k, $v) {
            return [$k->uuid() => $k->title()];
        });
        $params['labels'] = $this->labels;
        $params['registrars'] = app(DomainRegistrarManager::class)->all()->mapWithKeys(fn ($registrar) => [$registrar->uuid() => $registrar->title()]);

        return $this->showView($params);
    }

    public function create(Request $request)
    {
        $this->checkPermission('create');
        $params['types'] = app('extension')->getProductTypes()->filter(function ($k) {
            return $k->server() != null;
        })->mapWithKeys(function ($k, $v) {
            return [$k->uuid() => $k->title()];
        });
        $params['labels'] = $this->labels;
        $params['registrars'] = app(DomainRegistrarManager::class)->all()->mapWithKeys(fn ($registrar) => [$registrar->uuid() => $registrar->title()]);

        return $this->createView($params);
    }

    public function store(StoreServerRequest $request)
    {
        $this->checkPermission('create');
        $data = $request->only(['name', 'address', 'port', 'type', 'username', 'password', 'hostname', 'maxaccounts', 'status']);
        if (($data['type'] ?? null) === 'domain' && empty($data['address'])) {
            $data['address'] = $data['hostname'];
        }
        $server = new Server;
        $server->fill($data);
        $server->save();
        if ($server->type === 'domain') {
            $server->attachMetadata(Server::TEST_MODE_METADATA_KEY, $request->boolean('test_mode') ? 'true' : 'false');
        }
        if ($request->filled(Server::UNVERIFIED_CERTIFICATE_METADATA_KEY)) {
            $server->acceptUnverifiedCertificate($request->boolean(Server::UNVERIFIED_CERTIFICATE_METADATA_KEY));
        }

        return $this->storeRedirect($server);
    }

    public function update(UpdateServerRequest $request, Server $server)
    {
        $this->checkPermission('update');
        $data = $request->validated();
        $addressWasProvided = array_key_exists('address', $data);
        $data = array_filter($data, function ($value) {
            return $value !== null;
        });
        if ($addressWasProvided && ($data['type'] ?? $server->type) === 'domain' && empty($data['address'])) {
            $data['address'] = $data['hostname'] ?? $server->hostname;
        }
        $server->fill($data);
        if ($server->type === 'domain') {
            $server->port = 443;
        }
        $server->save();
        if ($server->type === 'domain') {
            $server->attachMetadata(Server::TEST_MODE_METADATA_KEY, $request->boolean('test_mode') ? 'true' : 'false');
        } else {
            $server->detachMetadata(Server::TEST_MODE_METADATA_KEY);
        }
        if ($request->filled(Server::UNVERIFIED_CERTIFICATE_METADATA_KEY)) {
            $server->acceptUnverifiedCertificate($request->boolean(Server::UNVERIFIED_CERTIFICATE_METADATA_KEY));
        }

        return $this->updateRedirect($server);
    }

    public function test(Request $request, ServerConnectionTestPayload $payload)
    {
        $this->checkPermission('create');
        // This GET handler connects to the requested host: it must only be reachable from the page's own fetch().
        $fetchDest = $request->header('Sec-Fetch-Dest');
        $fetchSite = $request->header('Sec-Fetch-Site');
        abort_if(($fetchDest !== null && $fetchDest !== 'empty') || ($fetchSite !== null && ! in_array($fetchSite, ['same-origin', 'none'], true)), 403);
        $data = $request->only(['address', 'port', 'type', 'username', 'password', 'hostname', 'test_mode']);
        $copy = new Server;
        $server = null;
        if ($request->has('server_id')) {
            $server = Server::find($request->server_id);
            if ($server == null) {
                return response()->json(['success' => false, 'message' => 'Server not found'], 422);
            }
            if (! $request->has('test_mode')) {
                $data['test_mode'] = $server->isTestMode();
            }
        }

        try {
            $data = $payload->resolve($data, $server);
        } catch (CustomTargetRequiresCredentialsException $e) {
            return response()->json(['success' => false, 'status' => 422, 'message' => $e->getMessage()], 422);
        }

        $copy->fill($data);
        $type = $data['type'] ?? 'none';
        $serverType = app('extension')->getProductTypes()->merge(['none' => new NoneProductType])->filter(function ($k) use ($type) {
            return $k->server() != null && $k->server()->uuid() == $type;
        })->first();
        if ($serverType == null) {
            return response()->json(['success' => false, 'message' => 'Server type not found']);
        }
        try {
            $validator = \Validator::make($data, $serverType->server()->validate());
            $validator->addRules(ServerConnectionTestPayload::targetRules($serverType->server()));
            if ($validator->fails()) {
                $errors = collect($validator->errors())->map(function ($item) {
                    return $item[0];
                })->implode(', ');

                return response()->json(['success' => false, 'status' => 500, 'message' => $errors]);
            }
            // The driver rebuilds a Server from this payload, so it needs the credentials that $hidden keeps out of every other serialization.
            $result = ServerConnectionTestPayload::withoutRedirects($serverType->server(), fn () => $serverType->server()->testConnection(array_merge($copy->makeVisible(['username', 'password'])->toArray(), [
                'test_mode' => filter_var($data['test_mode'] ?? false, FILTER_VALIDATE_BOOL),
            ], ServerConnectionTestPayload::settings($request, $server))));
            if ($result->successful()) {
                return response()->json(['success' => true, 'status' => $result->status(), 'message' => $result->toString()]);
            }

            return response()->json(['success' => false, 'status' => $result->status(), 'message' => $result->toString()]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'status' => 500, 'message' => $e->getMessage()]);
        }

    }

    public function destroy(Server $server)
    {
        $this->checkPermission('delete', $server);
        DB::transaction(fn () => $server->delete());

        return $this->deleteRedirect($server);
    }
}
