<?php

namespace App\Modules\Ppr\Http\Controllers\Api\V1;

use App\Models\ApiClient;
use App\Modules\Ppr\Models\Project;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * An API client reaches a project only through the projects an admin picked for it. Any other id, also
 * another company's, is "not found", the same as an id that doesn't exist.
 */
trait FindsPickedProjects
{
    /**
     * @return Builder<Project>
     */
    private function pickedProjects(Request $request): Builder
    {
        // Set by AuthenticateApiClient; without it, nothing is readable.
        $client = $request->attributes->get(ApiClient::class);

        if (! $client instanceof ApiClient) {
            throw new AuthenticationException;
        }

        return Project::query()->readableByApiClient($client);
    }

    private function pickedProject(Request $request, int $projectId): Project
    {
        return $this->pickedProjects($request)->findOrFail($projectId);
    }
}
