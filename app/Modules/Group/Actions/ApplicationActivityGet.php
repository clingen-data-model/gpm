<?php

namespace App\Modules\Group\Actions;

use App\Modules\User\Models\User;
use App\Modules\Group\Models\Group;
use Lorisleiva\Actions\ActionRequest;
use Lorisleiva\Actions\Concerns\AsController;
use App\Http\Resources\ApplicationActivityResource;
use App\Modules\Group\Models\ExpertPanelInactivationRequest;

class ApplicationActivityGet
{
    use AsController;

    public function handle(ActionRequest $request)
    {
        $user = $request->user();

        $query = Group::query()
                    ->whereHas('latestSubmission', function ($q) use ($user) {
                        $q->withStatus($this->getSubmissionStatusesForUser($user));
                    })
                    ->whereHas('expertPanel', function ($q) {
                        $q->applying();
                    })
                    ->with([
                        'type',
                        'latestSubmission',
                        'latestSubmission.judgements',
                        'latestSubmission.judgements.person' => function ($q) {
                            $q->select('first_name', 'last_name', 'email', 'id');
                        },
                        'expertPanel' => function ($q) {
                            $q->select(['id', 'uuid', 'long_base_name', 'short_base_name', 'group_id', 'current_step']);
                        }
                    ]);

        $applications = $user->hasAnyPermission(['ep-applications-manage', 'ep-applications-comment', 'ep-applications-approve'])
            ? ApplicationActivityResource::collection($query->get())->resolve($request) : [];
        $inactivations = ExpertPanelInactivationRequest::with('group.type', 'group.expertPanel')
            ->whereIn('status', ['submitted', 'pending_oc_review', 'revision_requested'])->get()
            ->filter(fn ($item) => $user->can('viewActivity', $item))
            ->map(fn ($item) => [
                'id' => 'inactivation:'.$item->uuid, 'activity_type' => 'inactivation', 'activity_id' => 'inactivation:'.$item->uuid,
                'uuid' => $item->group->uuid, 'name' => $item->group->display_name, 'type' => $item->group->type,
                'last_submission_date' => $item->submitted_at,
                'submission' => ['type' => ['name' => 'Inactivation Request'], 'status' => ['name' => match ($item->status) {
                    'submitted' => 'Submitted', 'pending_oc_review' => 'Pending OC Review', default => 'Revision Requested',
                }]],
            ])->values()->all();
        return response()->json(['data' => array_merge($applications, $inactivations)]);
        
    }

    public function authorize(ActionRequest $request):bool
    {
        return $request->user()->hasAnyRole(['super-user', 'super-admin']) || $request->user()->hasAnyPermission(['ep-applications-manage', 'ep-applications-comment', 'ep-applications-approve']);
    }

    private function getSubmissionStatusesForUser(User $user): array
    {
        if ($user->hasPermissionTo('ep-applications-approve')) {
            return [config('submissions.statuses.under-chair-review.id')];
        }

        $statuses = [config('submissions.statuses.under-chair-review.id')];

        if (
            $user->hasAnyPermission(['ep-applications-manage', 'ep-applications-comment'])
        ) {
            $statuses[] = config('submissions.statuses.pending.id');
        }
        if ($user->hasPermissionTo('ep-applications-manage')) {
            $statuses[] = config('submissions.statuses.revisions-requested.id');
        }
        
        return $statuses;
    }
    

}
