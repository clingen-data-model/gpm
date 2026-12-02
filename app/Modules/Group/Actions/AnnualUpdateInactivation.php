<?php

namespace App\Modules\Group\Actions;

use App\Models\AnnualUpdate;
use App\Modules\Group\Models\ExpertPanelInactivationRequest;
use App\Modules\User\Models\User;

class AnnualUpdateInactivation
{
    public function afterSave(AnnualUpdate $update, ?User $actor): void
    {
        $group = $update->expertPanel->group;
        if (($update->data['ep_activity'] ?? null) === 'inactive' && $actor?->can('create', [ExpertPanelInactivationRequest::class, $group])) {
            app(InactivationRequestStart::class)->handle($group, $actor);
        }
    }

    public function response(AnnualUpdate $update, ?User $actor): array
    {
        $group = $update->expertPanel->group;
        $canCreate = $actor?->can('create', [ExpertPanelInactivationRequest::class, $group]) ?? false;
        $canView = $actor?->can('viewGroup', [ExpertPanelInactivationRequest::class, $group]) ?? false;
        $item = $canView ? $group->inactivationRequest()->first() : null;
        $group->unsetRelation('inactivationRequest');
        return array_merge($update->toArray(), ['inactivation' => [
            'can_create' => $canCreate,
            'status' => $item?->status,
            'url' => $item ? '/groups/'.$group->uuid.'?'.http_build_query(['tab' => 'inactivation request']) : null,
        ]]);
    }
}
