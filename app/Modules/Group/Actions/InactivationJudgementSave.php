<?php

namespace App\Modules\Group\Actions;

use App\Modules\Group\Models\{Group, ExpertPanelInactivationRequest, InactivationJudgement};
use App\Modules\User\Models\User;
use Illuminate\Support\Facades\{DB, Gate, Validator};
use Illuminate\Validation\Rule;

class InactivationJudgementSave
{
    public function handle(Group $group, User $actor, array $input): ExpertPanelInactivationRequest
    {
        return DB::transaction(function () use ($group, $actor, $input) {
            Group::whereKey($group->id)->lockForUpdate()->firstOrFail();
            $item = ExpertPanelInactivationRequest::where('group_id', $group->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('judge', $item);
            $data = Validator::make($input, [
                'version' => 'required|integer|min:1',
                'action' => ['required', Rule::in(['create', 'update', 'withdraw'])],
                'decision' => ['required_unless:action,withdraw', 'nullable', Rule::in(InactivationJudgement::DECISIONS)],
                'comment' => 'nullable|string|max:10000',
            ])->validate();
            abort_if((int) $data['version'] !== $item->version, 409, 'This request changed. Reload it before recording a judgement.');
            // The reviewer is always the authenticated person, never a client-supplied ID.
            $judgement = $item->judgements()->where('review_round', $item->review_round)->where('person_id', $actor->person->id)->first();
            abort_if($data['action'] === 'create' ? $judgement !== null : $judgement === null, 409, 'Your judgement changed. Reload the request.');
            $previous = $judgement ? $judgement->only('decision', 'comment') : null;
            if ($data['action'] === 'withdraw') {
                $decision = $judgement->decision;
                $comment = $judgement->comment;
                $judgement->delete();
            } else {
                $decision = $data['decision'];
                $comment = trim($data['comment'] ?? '') ?: null;
                if ($judgement) $judgement->update(compact('decision', 'comment'));
                else $judgement = $item->judgements()->create([
                    'person_id' => $actor->person->id, 'review_round' => $item->review_round,
                    'decision' => $decision, 'comment' => $comment,
                ]);
            }
            $action = match ($data['action']) { 'create' => 'judgement_created', 'update' => 'judgement_updated', default => 'judgement_withdrawn' };
            $item->increment('version');
            app(InactivationHistory::class)->record($item, $actor, $action, $item->status, $comment, [
                'decision' => $decision, 'previous_judgement' => $previous, 'judgement_id' => $judgement->id,
            ]);
            app(InactivationNotify::class)->schedule($item, $action, $actor->name.': '.$decision.($comment ? "\n".$comment : ''));
            return $item->fresh();
        });
    }
}
