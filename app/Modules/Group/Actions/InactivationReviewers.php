<?php

namespace App\Modules\Group\Actions;

use App\Modules\Group\Models\Group;
use App\Modules\User\Models\User;
use Illuminate\Support\Collection;

class InactivationReviewers
{
    public function group(Group $panel, string $stage): ?Group
    {
        $assignee = app(ApplicationSubmissionAssignNextAction::class)->resolveAssignedGroup($panel);
        $type = match ($assignee) {
            (int) config('next_actions.assignees.gene-curation-core-group.id') => 'gcep',
            (int) config('next_actions.assignees.somatic-curation-core-group.id') => 'scvcep',
            default => 'vcep',
        };
        $uuid = $stage === 'oc' ? config('inactivation.oc_group') : config("inactivation.core_groups.$type");
        return $uuid ? Group::where('uuid', $uuid)->first() : null;
    }

    public function allows(User $user, Group $panel, string $stage, bool $includeAdmins = true, bool $decision = false): bool
    {
        if ($includeAdmins && $user->hasAnyRole(['super-user', 'super-admin'])) return true;
        $reviewGroup = $this->group($panel, $stage);
        if (!$reviewGroup || !$user->person || !$reviewGroup->memberIsActive($user->person->id)) return false;
        return $stage === 'oc'
            ? $reviewGroup->memberIsChair($user->person->id) && $user->hasPermissionTo('ep-applications-approve')
            : ($decision ? $user->hasPermissionTo('ep-applications-manage') : $user->hasAnyPermission(['ep-applications-comment', 'ep-applications-manage']));
    }

    public function recipients(Group $panel, string $stage): Collection
    {
        $group = $this->group($panel, $stage);
        if (!$group) return collect();
        return $group->members()->isActive()->with('person.user')->get()
            ->filter(fn ($m) => $m->person?->user && $this->allows($m->person->user, $panel, $stage, false))
            ->pluck('person.email');
    }
}
