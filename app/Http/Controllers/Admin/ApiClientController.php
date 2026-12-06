<?php

namespace App\Http\Controllers\Admin;

use App\Actions\ApiClients\CreateApiClient;
use App\Actions\ApiClients\UpdateApiClient;
use App\Api\ApiScope;
use App\Api\ApiScopes;
use App\Companies\CurrentCompany;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ApiClientRequest;
use App\Models\ApiClient;
use App\Models\Company;
use App\Models\User;
use App\Providers\ApiServiceProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

class ApiClientController extends Controller
{
    public function __construct(private readonly CurrentCompany $currentCompany) {}

    public function index(ApiScopes $apiScopes): Response
    {
        $clients = ApiClient::query()
            ->ofCompany($this->company())
            ->with('responsibleUser:id,name')
            ->orderBy('revoked')
            ->orderBy('name')
            ->get(['id', 'name', 'scopes', 'responsible_user_id', 'revoked', 'last_used_at', 'created_at']);
        $chosen = $this->chosenRecords($apiScopes, $clients);

        return Inertia::render('admin/api-clients/Index', [
            'apiClients' => $clients->map(fn (ApiClient $client) => [
                'id' => $client->id,
                'name' => $client->name,
                'scopes' => $client->scopes,
                'records' => array_map(fn (array $byClient) => $byClient[$client->id] ?? [], $chosen),
                'responsible_user_id' => $client->responsible_user_id,
                'responsible_user_name' => $client->responsibleUser?->name,
                'revoked' => $client->revoked,
                'last_used_at' => $client->last_used_at?->toIso8601String(),
                'created_at' => $client->created_at->toIso8601String(),
            ]),
            'scopes' => array_map(fn (ApiScope $scope) => [
                'value' => $scope->value,
                'label' => $scope->label(),
                'description' => $scope->description(),
                'restricted' => $scope->restricted,
                'requires' => $scope->requires,
                'records' => $scope->records === null ? null : [
                    'key' => $scope->records->key(),
                    'label' => $scope->records->label(),
                    'options' => $scope->records->options(),
                ],
            ], $apiScopes->all()),
            'responsibleUsers' => User::query()->activeBuyersAndAdmins()->orderBy('name')->get(['id', 'name']),
            'tokenUrl' => route('api.oauth.token'),
            'accessTokenMinutes' => ApiServiceProvider::ACCESS_TOKEN_MINUTES,
        ]);
    }

    public function store(ApiClientRequest $request, CreateApiClient $createApiClient): RedirectResponse
    {
        $client = $createApiClient->handle($this->company(), $request->validated('name'), $request->scopes(), $request->integer('responsible_user_id'), $request->records());

        // Flash data reaches the page once and is not kept in the browser history, so the secret is shown only now.
        Inertia::flash('apiClientSecret', ['client_id' => $client->id, 'name' => $client->name, 'secret' => $client->plainSecret]);

        return back();
    }

    public function update(ApiClientRequest $request, ApiClient $apiClient, UpdateApiClient $updateApiClient): RedirectResponse
    {
        $updateApiClient->handle($apiClient, $request->validated('name'), $request->scopes(), $request->integer('responsible_user_id'), $request->records());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('API client updated.')]);

        return back();
    }

    /**
     * The records picked for every client, for each scope limited to picked records: one query per such scope.
     *
     * @param  Collection<int, ApiClient>  $clients
     * @return array<string, array<string, list<int>>> record ids by client id, by the records' key
     */
    private function chosenRecords(ApiScopes $apiScopes, Collection $clients): array
    {
        $chosen = [];

        foreach ($apiScopes->records() as $records) {
            $chosen[$records->key()] = $records->chosenFor($clients);
        }

        return $chosen;
    }

    private function company(): Company
    {
        return $this->currentCompany->get() ?? throw new LogicException('API clients are managed inside a company.');
    }
}
