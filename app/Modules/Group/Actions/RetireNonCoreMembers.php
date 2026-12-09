<?php

namespace App\Modules\Group\Actions;

use App\Modules\Group\Models\Group;
use App\Modules\Group\Models\GroupMember;
use App\Modules\Group\Models\GroupStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class RetireNonCoreMembers
{
    public function __construct(private MemberRetire $retireMember)
    {
    }

    /**
     * Retire all active memberships in the group that do NOT hold any keep-role.
     * @return int number of memberships retired
     */
    public function handle(Group $group, GroupStatus $status, ?Carbon $asOf = null): int
    {
        $asOf = $asOf ?: now();
        $roleIds = $this->keepRoleIds($group);
        $reason = 'group status changed to ' . ucfirst($status->name);

        $members = GroupMember::query()
            ->where('group_id', $group->id)
            ->whereNull('end_date')
            ->whereDoesntHave('roles', fn ($r) => $r->whereIn('roles.id', $roleIds))
            ->get();

        foreach ($members as $member) {
            $this->retireMember->handle($member, $asOf, $reason);
        }

        return $members->count();
    }

    // A misconfigured keep-role list would silently retire coordinators/liaisons too, so refuse to run.
    private function keepRoleIds(Group $group)
    {
        $keep = collect(config('groups.keep_roles_on_inactivation', []))->filter()->unique()->values();

        $roles = Role::query()
            ->where('scope', 'group')
            ->whereIn('name', $keep)
            ->pluck('id', 'name');

        $missing = $keep->diff($roles->keys())->values();

        if ($keep->isEmpty() || $missing->isNotEmpty()) {
            $message = $keep->isEmpty()
                ? 'No roles are configured to remain active when a group is retired or inactivated.'
                : 'Roles configured to remain active when a group is retired or inactivated were not found: ' . $missing->implode(', ') . '.';
            $message .= ' Group status was not changed; please contact an administrator.';

            Log::error('RetireNonCoreMembers: invalid keep_roles_on_inactivation config', [
                'group_id' => $group->id,
                'configured' => $keep->all(),
                'missing' => $missing->all(),
            ]);

            throw ValidationException::withMessages(['group_status_id' => $message]);
        }

        return $roles->values();
    }
}
