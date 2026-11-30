<?php

namespace App\Modules\Group\Http\Resources;

use App\Modules\Group\Actions\InactivationContacts;
use Illuminate\Http\Resources\Json\JsonResource;

class ExpertPanelInactivationRequestResource extends JsonResource
{
    public function toArray($request): array
    {
        $answers = app(InactivationContacts::class)->normalize($this->answers);
        if ($this->status === 'draft') $answers = app(\App\Modules\Group\Actions\InactivationPublications::class)->normalizeDraft($this->group, $answers);
        return [
            'uuid' => $this->uuid, 'status' => $this->status, 'version' => $this->version,
            'answers' => $answers, 'receiving_group_id' => $this->receiving_group_id,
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
