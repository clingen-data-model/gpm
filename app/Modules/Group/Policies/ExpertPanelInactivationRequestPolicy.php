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
            && app(InactivationReviewers::class)->allows($user, $request->group, $stage, true, true);
    }

    public function delete(User $user, ExpertPanelInactivationRequest $request): bool
    {
        return $request->status === ExpertPanelInactivationRequest::DRAFT && $this->create($user, $request->group);
    }
}
