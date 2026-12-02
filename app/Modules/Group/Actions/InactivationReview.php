<?php

namespace App\Modules\Group\Actions;

use App\Modules\Group\Models\{Group, GroupStatus, ExpertPanelInactivationRequest};
use App\Modules\User\Models\User;
use Illuminate\Support\Facades\{DB, Gate, Validator};
use Illuminate\Validation\Rule;

class InactivationReview
{
    public function handle(Group $group, User $actor, array $input): ExpertPanelInactivationRequest
    {
        return DB::transaction(function () use ($group, $actor, $input) {
            $group = Group::whereKey($group->id)->lockForUpdate()->firstOrFail();
            $item = ExpertPanelInactivationRequest::where('group_id', $group->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('review', $item);
            $data = Validator::make($input, [
                'version' => 'required|integer|min:1',
                'action' => ['required', Rule::in(['request_revision', 'forward', 'approve'])],
                'comment' => ['nullable', 'string', 'max:10000', 'required_if:action,request_revision'],
            ])->validate();
            abort_if((int) $data['version'] !== $item->version, 409, 'This request changed. Reload it before reviewing.');
            abort_if($data['action'] === 'forward' && $item->status !== ExpertPanelInactivationRequest::SUBMITTED, 422, 'Only Core review can forward to OC Chairs.');
            $from = $item->status;
            $comment = trim($data['comment'] ?? '');
            if ($data['action'] === 'request_revision' && $comment === '') {
                throw \Illuminate\Validation\ValidationException::withMessages(['comment' => 'Explain the revisions required.']);
            }
            $action = match ($data['action']) { 'request_revision' => 'revision_requested', 'forward' => 'forwarded', default => 'approved' };
            if ($action === 'revision_requested') {
                $item->status = ExpertPanelInactivationRequest::REVISION_REQUESTED;
                $item->revision_requested_at = now();
            } elseif ($action === 'forwarded') {
                if ($item->forwarded_at) $item->review_round++;
                $item->status = ExpertPanelInactivationRequest::PENDING_OC_REVIEW;
                $item->review_stage = 'oc';
                $item->forwarded_at = now();
            } else {
                $item->status = ExpertPanelInactivationRequest::APPROVED;
                $item->approved_by_id = $actor->id;
                $item->approved_at = now();
            }
            $item->version++;
            $item->save();
            app(InactivationHistory::class)->record($item, $actor, $action, $from, $comment ?: null);
            if ($action === 'approved') app(GroupStatusUpdate::class)->handle($group, GroupStatus::findOrFail(config('groups.statuses.inactive.id')));
            app(InactivationNotify::class)->schedule($item, $action, $comment ?: null);
            return $item->fresh();
        });
    }
}
