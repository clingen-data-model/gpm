<?php

namespace App\Modules\Group\Policies;

use App\Modules\Group\Models\{Group, ExpertPanelInactivationRequest};
use App\Modules\Group\Actions\InactivationReviewers;
use App\Modules\User\Models\User;

class ExpertPanelInactivationRequestPolicy
{
    public function viewGroup(User $user, Group $group): bool
    {
        return ExpertPanelInactivationRequest::eligible($group) && (
            $user->hasAnyRole(['super-user', 'super-admin'])
            || ($user->person && $group->memberIsActive($user->person->id))
            || ($group->inactivationRequest && $group->inactivationRequest->status !== ExpertPanelInactivationRequest::DRAFT
                && (app(InactivationReviewers::class)->allows($user, $group, 'core') || app(InactivationReviewers::class)->allows($user, $group, 'oc')))
        );
    }

    public function create(User $user, Group $group): bool
    {
        return ExpertPanelInactivationRequest::eligible($group) && (
            $user->hasAnyRole(['super-user', 'super-admin'])
            || ($user->person && $group->memberIsCoordinator($user->person->id))
        );
    }

    public function view(User $user, ExpertPanelInactivationRequest $request): bool
    {
        return $this->viewGroup($user, $request->group);
    }

    public function update(User $user, ExpertPanelInactivationRequest $request): bool
    {
        return in_array($request->status, [ExpertPanelInactivationRequest::DRAFT, ExpertPanelInactivationRequest::REVISION_REQUESTED], true) && $this->create($user, $request->group);
    }

    public function review(User $user, ExpertPanelInactivationRequest $request): bool
    {
        $stage = match ($request->status) {
            ExpertPanelInactivationRequest::SUBMITTED => 'core',
            ExpertPanelInactivationRequest::PENDING_OC_REVIEW => 'oc',
            default => null,
        };
        return $stage && $request->review_stage === $stage && ExpertPanelInactivationRequest::eligible($request->group)
            && app(InactivationReviewers::class)->allows($user, $request->group, 'core', true, true);
    }

    public function judge(User $user, ExpertPanelInactivationRequest $request): bool
    {
        return $request->status === ExpertPanelInactivationRequest::PENDING_OC_REVIEW && $request->review_stage === 'oc'
            && $user->person && ExpertPanelInactivationRequest::eligible($request->group)
            && app(InactivationReviewers::class)->allows($user, $request->group, 'oc');
    }

    public function delete(User $user, ExpertPanelInactivationRequest $request): bool
    {
        return $request->status === ExpertPanelInactivationRequest::DRAFT && $this->create($user, $request->group);
    }

    public function viewActivity(User $user, ExpertPanelInactivationRequest $request): bool
    {
        if (!in_array($request->status, ['submitted', 'pending_oc_review', 'revision_requested'], true)) return false;
        $stage = $request->status === 'submitted' ? 'core' : ($request->status === 'pending_oc_review' ? 'oc' : $request->review_stage);
        return in_array($stage, ['core', 'oc'], true) && ExpertPanelInactivationRequest::eligible($request->group)
            // Pending Core work requires decision authority, not general comment access.
            // OC eligibility is unchanged; dual-role reviewers retain their Core access.
            && (app(InactivationReviewers::class)->allows($user, $request->group, $stage, true, true)
                || ($stage === 'oc' && app(InactivationReviewers::class)->allows($user, $request->group, 'core', true, true)));
    }
}
