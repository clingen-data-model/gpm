<?php

namespace App\Modules\Group\Actions;

use App\Modules\Group\Models\ExpertPanelInactivationRequest;
use App\Modules\User\Models\User;

class InactivationHistory
{
    public function record(ExpertPanelInactivationRequest $item, User $actor, string $action, string $from, ?string $comment = null, array $details = []): void
    {
        // Request-owned entries cannot leak through the group's generic activity-log endpoint.
        // These are shared decisions, not internal application comments.
        activity('inactivation-requests')->performedOn($item)->causedBy($actor)->withProperties(array_merge($details, [
            'activity_type' => 'inactivation-'.$action, 'action' => $action,
            'from_status' => $from, 'to_status' => $item->status, 'review_stage' => $item->review_stage,
            'comment' => $comment, 'reviewer_name' => $actor->name,
            'review_round' => $item->review_round,
        ]))->log('Inactivation request: '.str_replace('_', ' ', $action));
    }
}
