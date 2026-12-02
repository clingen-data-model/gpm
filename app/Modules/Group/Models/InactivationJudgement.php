<?php

namespace App\Modules\Group\Models;

use Illuminate\Database\Eloquent\Model;
use App\Modules\Person\Models\Person;

class InactivationJudgement extends Model
{
    public const DECISIONS = ['approve', 'approve-after-revisions', 'request-revisions'];
    protected $guarded = ['id'];
    protected $casts = ['request_id' => 'integer', 'person_id' => 'integer', 'review_round' => 'integer'];
    public function request() { return $this->belongsTo(ExpertPanelInactivationRequest::class, 'request_id'); }
    public function person() { return $this->belongsTo(Person::class); }
}
