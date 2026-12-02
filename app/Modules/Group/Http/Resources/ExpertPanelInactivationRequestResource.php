<?php

namespace App\Modules\Group\Http\Resources;

use App\Modules\Group\Actions\InactivationContacts;
use Illuminate\Http\Resources\Json\JsonResource;

class ExpertPanelInactivationRequestResource extends JsonResource
{
    public function toArray($request): array
    {
        $answers = app(InactivationContacts::class)->normalize($this->answers);
        if (in_array($this->status, ['draft', 'revision_requested'], true)) $answers = app(\App\Modules\Group\Actions\InactivationPublications::class)->normalizeDraft($this->group, $answers);
        return [
            // Live display data is separate from saved answers; historical requests use their snapshot.
            'group_summary' => in_array($this->status, ['draft', 'revision_requested'], true)
                ? \App\Modules\Group\Actions\InactivationParent::summary($this->group) : null,
            'receiving_summary' => in_array($this->status, ['draft', 'revision_requested'], true)
                && ($receiver = \App\Modules\Group\Models\Group::find($answers['receiving_group_id'] ?? null))
                ? \App\Modules\Group\Actions\InactivationParent::summary($receiver) + ['id' => $receiver->id] : null,
            'uuid' => $this->uuid, 'status' => $this->status, 'version' => $this->version,
            'answers' => $answers, 'receiving_group_id' => $this->receiving_group_id,
            'review_stage' => $this->review_stage,
            'review_round' => $this->review_round,
            'can_judge' => $request->user()->can('judge', $this->resource),
            'judgements' => $this->judgements()->with('person')->orderByDesc('review_round')->orderBy('id')->get()->map(fn ($judgement) => [
                'id' => $judgement->id, 'review_round' => $judgement->review_round,
                'reviewer' => $judgement->person?->name, 'decision' => $judgement->decision, 'comment' => $judgement->comment,
                'is_mine' => $judgement->person_id === $request->user()->person?->id,
                'created_at' => $judgement->created_at, 'updated_at' => $judgement->updated_at,
            ]),
            'submitter' => $this->submitter ? ['id' => $this->submitter->id, 'name' => $this->submitter->name] : null,
            'approver' => $this->approver ? ['id' => $this->approver->id, 'name' => $this->approver->name] : null,
            'group_status_id' => $this->group->group_status_id,
            'review_actions' => $request->user()->can('review', $this->resource)
                ? ($this->status === 'submitted' ? ['request_revision', 'forward', 'approve'] : ['request_revision', 'approve']) : [],
            'history' => $this->history()->with('causer')->orderByDesc('created_at')->orderByDesc('id')->get()->map(fn ($entry) => [
                'id' => $entry->id, 'action' => $entry->properties['action'], 'comment' => $entry->properties['comment'] ?? null,
                'reviewer' => $entry->properties['reviewer_name'] ?? $entry->causer?->name, 'created_at' => $entry->created_at,
                'from_status' => $entry->properties['from_status'], 'to_status' => $entry->properties['to_status'],
                'review_stage' => $entry->properties['review_stage'],
                'review_round' => $entry->properties['review_round'] ?? null,
                'decision' => $entry->properties['decision'] ?? null,
            ]),
            'submitted_at' => $this->submitted_at, 'approved_at' => $this->approved_at,
            'created_at' => $this->created_at, 'updated_at' => $this->updated_at,
            'can_edit' => $request->user()->can('update', $this->resource),
            'can_delete' => $request->user()->can('delete', $this->resource),
            'upload_max_kb' => \App\Modules\Group\Actions\InactivationUploadLimit::kilobytes(),
            'documents' => $this->documents->map(fn ($doc) => [
                'uuid' => $doc->uuid, 'filename' => $doc->filename, 'download_url' => $doc->download_url,
            ]),
        ];
    }
}
