<?php

namespace App\Http\Controllers;

use App\Domain\Remote\RemoteConsolidationInterventions;
use App\Domain\Remote\RemoteFuzzyIdentityReview;
use App\Domain\Remote\RemoteIdentityReview;
use App\Exceptions\RemoteAgentUnavailable;
use App\Exceptions\ToolOperationBlocked;
use App\Models\Conflict;
use App\Models\Execution;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class IdentityReviewController extends Controller
{
    private function authorizeReview(Project $project, Execution $execution, Conflict $conflict): void
    {
        abort_unless($execution->project_id === $project->id && $conflict->execution_id === $execution->id
            && (RemoteIdentityReview::supports($conflict) || $conflict->type === RemoteConsolidationInterventions::IDENTITY), 404);
        Gate::authorize('control', $execution);
    }

    public function show(Request $request, Project $project, Execution $execution, Conflict $conflict, RemoteIdentityReview $review): JsonResponse
    {
        $this->authorizeReview($project, $execution, $conflict);
        $input = $request->validate(['offset' => ['sometimes', 'integer', 'min:0', 'max:1000000'], 'view' => ['sometimes', Rule::in(['all', 'blocking', 'pending'])]]);
        try {
            $page = $conflict->type === RemoteConsolidationInterventions::IDENTITY
                ? app(RemoteFuzzyIdentityReview::class)->page($execution, $conflict, (int) ($input['offset'] ?? 0))
                : $review->page($execution, $conflict, (int) ($input['offset'] ?? 0), (string) ($input['view'] ?? 'blocking'));

            return response()->json($page)
                ->header('Cache-Control', 'private, no-store');
        } catch (ToolOperationBlocked|RemoteAgentUnavailable $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function prepare(Request $request, Project $project, Execution $execution, Conflict $conflict, RemoteIdentityReview $review): RedirectResponse
    {
        $this->authorizeReview($project, $execution, $conflict);
        $input = $request->validate(['conflict_version' => ['required', 'integer', 'min:1']]);
        try {
            if ($conflict->type === RemoteConsolidationInterventions::IDENTITY) {
                app(RemoteFuzzyIdentityReview::class)->prepare($execution, $conflict, $request->user(), (int) $input['conflict_version']);
            } else {
                $review->prepare($execution, $conflict, $request->user(), (int) $input['conflict_version']);
            }
        } catch (ToolOperationBlocked|RemoteAgentUnavailable $exception) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $exception->getMessage()]);
        }

        return to_route('projects.executions.show', [$project->uuid, $execution->uuid]);
    }
}
