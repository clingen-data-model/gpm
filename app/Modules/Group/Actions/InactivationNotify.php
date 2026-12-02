<?php

namespace App\Modules\Group\Actions;

use App\Modules\Group\Models\{Group, ExpertPanelInactivationRequest};
use App\Modules\Group\Notifications\InactivationRequestNotification;
use Illuminate\Support\Facades\{DB, Notification};

class InactivationNotify
{
    public function schedule(ExpertPanelInactivationRequest $item, string $action, ?string $comment = null): void
    {
        $group = $item->group;
        if (in_array($action, ['judgement_created', 'judgement_updated', 'judgement_withdrawn'])) {
            $emails = app(InactivationReviewers::class)->recipients($group, 'core');
        } elseif (in_array($action, ['submitted', 'resubmitted', 'forwarded'])) {
            $emails = app(InactivationReviewers::class)->recipients($group, $item->review_stage);
            if ($action === 'resubmitted' && $item->review_stage === 'oc') $emails = $emails->merge(app(InactivationReviewers::class)->recipients($group, 'core'));
        } else {
            $emails = $this->contacts($group, $action === 'approved' ? ['coordinator', 'chair', 'grant-liaison'] : ['coordinator']);
            $emails = $emails->merge(collect($item->answers['liaisons'] ?? [])->pluck('email'));
            if ($action === 'approved' && $item->receiving_group_id) {
                if ($receiver = $item->receivingGroup) $emails = $emails->merge($this->contacts($receiver, ['coordinator', 'chair', 'grant-liaison']));
                $emails = $emails->merge(collect($item->answers['receiving_liaisons'] ?? [])->pluck('email'));
            }
        }
        $emails = $emails->filter(fn ($email) => is_string($email) && filter_var(trim($email), FILTER_VALIDATE_EMAIL))
            ->map(fn ($email) => strtolower(trim($email)))->unique()->values()->all();
        $notification = new InactivationRequestNotification($group->display_name,
            url('/groups/'.$group->uuid).'?'.http_build_query(['tab' => 'inactivation request']), $action, $comment);
        DB::afterCommit(function () use ($emails, $notification) {
            foreach ($emails as $email) Notification::route('mail', $email)->notify(clone $notification);
        });
    }

    private function contacts(Group $group, array $roles)
    {
        return $group->members()->isActive()->whereHas('roles', fn ($q) => $q->whereIn('name', $roles))
            ->with('person')->get()->pluck('person.email');
    }
}
