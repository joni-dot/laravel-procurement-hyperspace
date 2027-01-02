<?php

namespace App\Modules\Ppr\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Ppr\Api\FindsPickedProjects;
use App\Modules\Ppr\Http\Requests\Api\V1\ListProjectsRequest;
use App\Modules\Ppr\Http\Resources\Api\V1\ProjectResource;
use App\Modules\Ppr\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProjectController extends Controller
{
    use FindsPickedProjects;

    /**
     * Ordered by id with a cursor, so a system reading page after page never skips or repeats a project.
     */
    public function index(ListProjectsRequest $request): JsonResponse
    {
        $projects = $this->pickedProjects($request)
            ->select(ProjectResource::COLUMNS)
            ->with(ProjectResource::relations())
            ->orderBy('id')
            ->cursorPaginate($request->perPage());

        return response()->json([
            'data' => $projects->getCollection()->map(fn (Project $project) => new ProjectResource($project)),
            'next_cursor' => $projects->nextCursor()?->encode(),
        ]);
    }

    public function show(Request $request, int $project): ProjectResource
    {
        return new ProjectResource($this->pickedProject($request, $project)->load(ProjectResource::relations()));
    }
}
