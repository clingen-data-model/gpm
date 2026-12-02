<?php

namespace Tests\Feature\End2End\Groups;

use Tests\TestCase;
use App\DataExchange\Contracts\MessagePusher;
use App\DataExchange\Models\StreamMessage;
use App\Models\DocumentType;
use App\Modules\ExpertPanel\Models\ExpertPanel;
use App\Modules\Group\Actions\{ApplicationSubmissionAssignNextAction, GroupStatusUpdate, InactivationReview, InactivationReviewers};
use App\Modules\Group\Models\{Group, GroupMember, ExpertPanelInactivationRequest};
use App\Modules\Group\Notifications\InactivationRequestNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Notification, Storage};
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;

class InactivationReviewTest extends TestCase
{
    private $panel;
    private $coordinator;
    private $core;
    private $chair;
    private array $reviewGroups;
    private string $url;
    private array $pushed = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->setupForGroupTest();
        $this->setupRoles(['chair', 'grant-liaison'], 'group');
        $this->setupRoles(['super-user', 'super-admin']);
        foreach (['groups-manage', 'ep-applications-manage', 'ep-applications-comment', 'ep-applications-approve'] as $permission) $this->setupPermission($permission);
        foreach (config('inactivation.core_groups') as $type => $uuid) $this->reviewGroups[$type] = Group::where('uuid', $uuid)->first() ?? Group::factory()->create(['uuid' => $uuid]);
        $this->panel = ExpertPanel::factory()->gcep()->create();
        $this->panel->group->update(['group_status_id' => config('groups.statuses.active.id')]);
        $this->coordinator = $this->member($this->panel->group, 'coordinator');
        $this->core = $this->member($this->reviewGroups['gcep']);
        $this->core->givePermissionTo(['ep-applications-comment', 'ep-applications-manage']);
        $this->chair = $this->member($this->reviewGroups['vcep'], 'chair');
        $this->chair->givePermissionTo('ep-applications-approve');
        $this->url = '/api/groups/'.$this->panel->group->uuid.'/inactivation-request';
        DocumentType::firstOrCreate(['id' => 100], ['name' => 'miscellaneous', 'long_name' => 'miscellaneous', 'is_versioned' => false, 'application_document' => false]);
        Storage::fake('local');
        Notification::fake();
        $this->mock(MessagePusher::class, function ($mock) {
            $mock->shouldReceive('topic')->andReturnSelf();
            $mock->shouldReceive('push')->andReturnUsing(function ($message) { $this->pushed[] = json_decode($message, true); });
        });
        Sanctum::actingAs($this->coordinator);
    }

    private function member(Group $group, ?string $role = null)
    {
        $user = $this->setupUserWithPerson();
        $member = GroupMember::factory()->create(['group_id' => $group->id, 'person_id' => $user->person->id]);
        if ($role) $member->assignRole($role);
        return $user;
    }

    private function submitted(): array
    {
        $data = $this->postJson($this->url)->assertSuccessful()->json('data');
        $receiver = Group::factory()->gcep()->create(['group_status_id' => config('groups.statuses.active.id')]);
        $liaison = GroupMember::where('person_id', $this->coordinator->person->id)->first();
        $receivingLiaison = GroupMember::factory()->create(['group_id' => $receiver->id]);
        $answers = array_replace($data['answers'], [
            'liaisons' => [['member_id' => $liaison->id]], 'publications_acknowledged' => true,
            'receiving_group_id' => $receiver->id, 'receiving_liaisons' => [['member_id' => $receivingLiaison->id]],
            'transfer_attestation' => true, 'public_text' => 'Completed scope.',
        ]);
        $this->putJson($this->url, ['version' => 1, 'answers' => $answers])->assertOk();
        $this->postJson($this->url.'/documents', ['version' => 2, 'file' => UploadedFile::fake()->create('final.pdf', 10, 'application/pdf')])->assertOk();
        return $this->postJson($this->url.'/submit', ['version' => 3])->assertOk()->json('data');
    }

    private function review($actor, string $action, int $version, ?string $comment = null)
    {
        Sanctum::actingAs($actor);
        return $this->postJson($this->url.'/review', compact('action', 'version', 'comment'));
    }

    private function judge($actor, string $action, int $version, ?string $decision = null, ?string $comment = null)
    {
        Sanctum::actingAs($actor);
        return $this->postJson($this->url.'/judgements', compact('action', 'version', 'decision', 'comment'));
    }

    #[Test]
    public function oc_judgements_are_recommendations_with_edit_withdraw_and_duplicate_protection(): void
    {
        $this->submitted();
        $this->review($this->core, 'forward', 4)->assertOk();
        Notification::fake();
        \Illuminate\Support\Facades\Event::fake([\App\Modules\Group\Events\GroupStatusUpdated::class]);
        $this->judge($this->chair, 'create', 5, 'approve', 'Initial opinion')->assertOk()->assertJsonPath('data.status', 'pending_oc_review')->assertJsonPath('data.review_actions', []);
        $this->judge($this->chair, 'create', 5, 'approve')->assertStatus(409);
        $this->judge($this->chair, 'create', 6, 'approve')->assertStatus(409);
        $this->judge($this->chair, 'update', 6, 'approve-after-revisions', 'Clarify')->assertOk();
        $this->judge($this->chair, 'update', 7, 'request-revisions', 'More work')->assertOk();
        $response = $this->judge($this->chair, 'withdraw', 8)->assertOk()->assertJsonCount(0, 'data.judgements');
        $this->assertSame(['judgement_withdrawn', 'judgement_updated', 'judgement_updated', 'judgement_created'], array_slice(array_column($response->json('data.history'), 'action'), 0, 4));
        $this->judge($this->chair, 'withdraw', 9)->assertStatus(409);
        $this->judge($this->chair, 'create', 9, 'approve')->assertOk();
        $item = ExpertPanelInactivationRequest::first();
        $this->assertSame(1, $item->judgements()->count());
        $this->assertNull($item->approved_at);
        $this->assertSame(config('groups.statuses.active.id'), $this->panel->group->fresh()->group_status_id);
        $this->assertCount(0, $this->pushed);
        $this->assertSame(0, StreamMessage::count());
        \Illuminate\Support\Facades\Event::assertNotDispatched(\App\Modules\Group\Events\GroupStatusUpdated::class);
        foreach (['judgement_created', 'judgement_updated', 'judgement_withdrawn'] as $action) {
            Notification::assertSentOnDemand(InactivationRequestNotification::class, fn ($n, $channels, $recipient) => $n->action === $action && $recipient->routes['mail'] === strtolower($this->core->person->email));
        }
        $this->assertCount(0, Notification::sent(new \Illuminate\Notifications\AnonymousNotifiable(), InactivationRequestNotification::class, fn ($n) => $n->action === 'approved'));
        $previous = $item->history()->where('properties->action', 'judgement_updated')->orderBy('id')->first()->properties['previous_judgement'];
        $this->assertSame('approve', $previous['decision']);
        $this->assertSame('Initial opinion', $previous['comment']);
    }

    #[Test]
    public function multiple_reviewers_and_rounds_preserve_history_until_core_final_approval(): void
    {
        $this->submitted();
        $this->review($this->core, 'forward', 4)->assertOk();
        $other = $this->member($this->reviewGroups['vcep'], 'chair');
        $other->givePermissionTo('ep-applications-approve');
        $this->judge($this->chair, 'create', 5, 'approve')->assertOk();
        $this->judge($other, 'update', 6, 'request-revisions')->assertStatus(409);
        $this->judge($other, 'create', 6, 'request-revisions')->assertOk()->assertJsonCount(2, 'data.judgements');
        $this->review($this->core, 'request_revision', 7, 'Please update the report.')->assertOk();
        $this->judge($this->chair, 'update', 8, 'approve')->assertForbidden();
        Sanctum::actingAs($this->coordinator);
        $this->postJson($this->url.'/submit', ['version' => 8])->assertOk()->assertJsonPath('data.review_round', 2)->assertJsonPath('data.status', 'pending_oc_review')->assertJsonCount(2, 'data.judgements');
        $this->judge($this->chair, 'update', 9, 'approve')->assertStatus(409);
        $this->judge($this->chair, 'create', 9, 'approve-after-revisions')->assertOk()->assertJsonCount(3, 'data.judgements');
        $this->review($this->chair, 'approve', 10)->assertForbidden();
        $this->review($this->core, 'approve', 9)->assertStatus(409);
        $this->review($this->core, 'approve', 10)->assertOk()->assertJsonPath('data.can_judge', false)->assertJsonPath('data.status', 'approved');
        $this->assertCount(1, $this->pushed);
        $before = ExpertPanelInactivationRequest::first()->getAttributes();
        $this->judge($this->chair, 'create', 11, 'approve')->assertForbidden();
        $this->review($this->core, 'approve', 11)->assertForbidden();
        $this->assertSame($before, ExpertPanelInactivationRequest::first()->getAttributes());
    }

    #[Test]
    public function judgement_stage_permissions_and_dual_role_actions_stay_separate(): void
    {
        $this->submitted();
        $this->judge($this->chair, 'create', 4, 'approve')->assertForbidden();
        $this->review($this->core, 'forward', 4)->assertOk();
        $this->judge($this->coordinator, 'create', 5, 'approve')->assertForbidden();
        $this->judge($this->core, 'create', 5, 'approve')->assertForbidden();
        $outsider = $this->setupUserWithPerson();
        $outsider->givePermissionTo('ep-applications-approve');
        $this->judge($outsider, 'create', 5, 'approve')->assertForbidden();
        $this->judge($this->chair, 'create', 5, 'invalid')->assertUnprocessable();
        GroupMember::factory()->create(['group_id' => $this->reviewGroups['vcep']->id, 'person_id' => $this->core->person->id])->assignRole('chair');
        $this->core->givePermissionTo('ep-applications-approve');
        \Illuminate\Support\Facades\Cache::forget('user-'.$this->core->id.'-allPermissions');
        $both = $this->core->fresh();
        $this->judge($both, 'create', 5, 'approve')->assertOk()->assertJsonPath('data.status', 'pending_oc_review')->assertJsonCount(2, 'data.review_actions');
        $this->assertCount(0, $this->pushed);
        $this->review($both, 'approve', 6)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertCount(1, $this->pushed);
    }

    #[Test]
    public function judgement_rollback_does_not_send_notifications_or_persist_votes(): void
    {
        $this->submitted();
        $this->review($this->core, 'forward', 4)->assertOk();
        Notification::fake();
        DB::beginTransaction();
        try {
            app(\App\Modules\Group\Actions\InactivationJudgementSave::class)->handle($this->panel->group, $this->chair, ['action' => 'create', 'version' => 5, 'decision' => 'approve']);
            Notification::assertNothingSent();
        } finally { DB::rollBack(); }
        $item = ExpertPanelInactivationRequest::first();
        $this->assertSame(5, $item->version);
        $this->assertSame(0, $item->judgements()->count());
        $this->assertSame(2, $item->history()->count());
        Notification::assertNothingSent();
    }

    #[Test]
    public function migration_preserves_legacy_approvals_and_accepts_existing_pending_requests(): void
    {
        $this->submitted();
        $item = ExpertPanelInactivationRequest::first();
        $item->update(['status' => 'approved', 'review_stage' => 'oc', 'approved_by_id' => $this->chair->id, 'approved_at' => now()]);
        $this->panel->group->update(['group_status_id' => config('groups.statuses.inactive.id')]);
        $before = (array) DB::table('expert_panel_inactivation_requests')->where('id', $item->id)->first();
        unset($before['review_round']);
        $groupBefore = $this->panel->group->fresh()->getAttributes();
        $migration = require database_path('migrations/2026_12_01_000001_add_inactivation_judgements.php');
        $migration->down();
        $migration->up();
        $after = (array) DB::table('expert_panel_inactivation_requests')->where('id', $item->id)->first();
        $this->assertSame(1, $after['review_round']);
        unset($after['review_round']);
        $this->assertSame($before, $after);
        $this->assertSame($groupBefore, $this->panel->group->fresh()->getAttributes());
        $this->assertSame(0, $item->judgements()->count());
        $this->review($this->core, 'approve', 4)->assertForbidden();
        // A pre-existing forwarded request needs no fabricated judgements to work.
        $pendingGroup = ExpertPanel::factory()->gcep()->create()->group;
        $pending = ExpertPanelInactivationRequest::create(['group_id' => $pendingGroup->id, 'status' => 'pending_oc_review', 'review_stage' => 'oc', 'answers' => []])->fresh();
        $this->assertTrue($this->core->can('review', $pending));
        $this->assertTrue($this->chair->can('judge', $pending));
        $this->assertSame(1, $pending->review_round);
        $this->assertSame(0, $pending->judgements()->count());
    }

    #[Test]
    public function database_rejects_duplicate_reviewer_judgements_in_the_same_round(): void
    {
        $this->submitted();
        $this->review($this->core, 'forward', 4)->assertOk();
        $this->judge($this->chair, 'create', 5, 'approve')->assertOk();
        $item = ExpertPanelInactivationRequest::first();
        $this->expectException(\Illuminate\Database\QueryException::class);
        $item->judgements()->create(['person_id' => $this->chair->person->id, 'review_round' => 1, 'decision' => 'approve']);
    }

    #[Test]
    public function core_routing_is_independent_of_unchanged_application_assignees(): void
    {
        $resolver = app(InactivationReviewers::class);
        foreach (['gcep' => 'gene-curation-core-group', 'vcep' => 'cdwg-oc', 'scvcep' => 'somatic-curation-core-group'] as $type => $key) {
            $panel = ExpertPanel::factory()->create(['expert_panel_type_id' => config("expert_panels.types.$type.id"), 'group_id' => Group::factory()->create(['group_type_id' => config("groups.types.$type.id")])->id]);
            $this->assertSame((int) config("next_actions.assignees.$key.id"), app(ApplicationSubmissionAssignNextAction::class)->resolveAssignedGroup($panel->group));
            $this->assertTrue($resolver->group($panel->group, 'core')->is($this->reviewGroups[$type]));
            $reviewer = $this->member($this->reviewGroups[$type]);
            $reviewer->givePermissionTo('ep-applications-manage');
            $this->assertTrue($resolver->allows($reviewer, $panel->group, 'core', true, true));
            foreach (array_diff(['gcep', 'vcep', 'scvcep'], [$type]) as $other) {
                $outsider = $this->member($this->reviewGroups[$other]);
                $outsider->givePermissionTo('ep-applications-manage');
                $this->assertSame($this->reviewGroups[$other]->is($this->reviewGroups[$type]), $resolver->allows($outsider, $panel->group, 'core', true, true));
            }
        }
    }

    #[Test]
    public function scvcep_uses_vcep_core_for_submission_notifications_and_final_decisions(): void
    {
        $this->panel->update(['expert_panel_type_id' => config('expert_panels.types.scvcep.id')]);
        $this->panel->group->update(['group_type_id' => config('groups.types.scvcep.id'), 'affiliation_id' => '50001']);
        $this->core = $this->member($this->reviewGroups['vcep']);
        $this->core->givePermissionTo('ep-applications-manage');
        $somatic = Group::factory()->create(['uuid' => '2b1c9857-7cc9-46c2-910f-47d9706da267']);
        $wrongCore = $this->member($somatic);
        $wrongCore->givePermissionTo('ep-applications-manage');
        $commenter = $this->member($this->reviewGroups['vcep']);
        $commenter->givePermissionTo('ep-applications-comment');
        $retired = $this->member($this->reviewGroups['vcep']);
        $retired->givePermissionTo('ep-applications-manage');
        GroupMember::where('person_id', $retired->person->id)->update(['end_date' => now()->subDay()]);
        $this->assertSame('8baa9374-6445-4cfd-b518-5f8d7f0a351c', app(InactivationReviewers::class)->group($this->panel->group, 'core')->uuid);
        $data = $this->postJson($this->url)->assertSuccessful()->json('data');
        $liaison = GroupMember::where('person_id', $this->coordinator->person->id)->first();
        $answers = array_replace($data['answers'], ['liaisons' => [['member_id' => $liaison->id]],
            'public_text' => 'Completed scope.', 'publications_acknowledged' => true,
            'transfer_planned' => 'no', 'no_transfer_attestation' => true]);
        $this->putJson($this->url, ['version' => 1, 'answers' => $answers])->assertOk();
        $this->postJson($this->url.'/documents', ['version' => 2, 'file' => UploadedFile::fake()->create('final.pdf', 10, 'application/pdf')])->assertOk();
        $this->postJson($this->url.'/submit', ['version' => 3])->assertOk();
        Notification::assertSentOnDemandTimes(InactivationRequestNotification::class, 1);
        Notification::assertSentOnDemand(InactivationRequestNotification::class, fn ($n, $channels, $recipient) => $n->action === 'submitted' && $recipient->routes['mail'] === strtolower($this->core->person->email));
        foreach ([$wrongCore, $commenter, $this->chair, $retired] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/groups/applications')->assertOk()->assertJsonCount(0, 'data');
            $this->review($user, 'approve', 4)->assertForbidden();
        }
        Sanctum::actingAs($wrongCore);
        $this->getJson($this->url)->assertForbidden();
        Sanctum::actingAs($this->core);
        $this->getJson('/api/groups/applications')->assertJsonCount(1, 'data');
        $this->getJson($this->url)->assertOk()->assertJsonCount(3, 'data.review_actions');
        $this->review($this->core, 'forward', 4)->assertOk();
        Notification::assertSentOnDemand(InactivationRequestNotification::class, fn ($n, $channels, $recipient) => $n->action === 'forwarded' && $recipient->routes['mail'] === strtolower($this->chair->person->email));
        $this->judge($this->chair, 'create', 5, 'approve')->assertOk()->assertJsonPath('data.status', 'pending_oc_review');
        $this->assertSame(config('groups.statuses.active.id'), $this->panel->group->fresh()->group_status_id);
        $this->assertCount(0, $this->pushed);
        Notification::assertSentOnDemand(InactivationRequestNotification::class, fn ($n, $channels, $recipient) => $n->action === 'judgement_created' && $recipient->routes['mail'] === strtolower($this->core->person->email));
        $this->review($this->chair, 'approve', 6)->assertForbidden();
        $this->review($this->core, 'approve', 6)->assertOk()->assertJsonPath('data.status', 'approved');
    }

    #[Test]
    public function nonmember_review_access_requires_the_correct_group_and_action_permission(): void
    {
        $data = $this->submitted();
        Sanctum::actingAs($this->core);
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.can_edit', false)->assertJsonCount(3, 'data.review_actions');
        $this->get($data['documents'][0]['download_url'])->assertOk();
        $this->putJson($this->url, ['version' => 4, 'answers' => $data['answers']])->assertForbidden();
        $this->deleteJson($this->url.'/documents/'.$data['documents'][0]['uuid'], ['version' => 4])->assertForbidden();
        $this->review($this->coordinator, 'approve', 4)->assertForbidden();
        $outsider = $this->setupUserWithPerson();
        $outsider->givePermissionTo(['ep-applications-comment', 'ep-applications-manage', 'ep-applications-approve']);
        $this->review($outsider, 'approve', 4)->assertForbidden();
        $this->getJson($this->url)->assertForbidden();
        $this->get($data['documents'][0]['download_url'])->assertForbidden();
        $reader = $this->member($this->reviewGroups['gcep']);
        $reader->givePermissionTo('ep-applications-comment');
        $this->review($reader, 'approve', 4)->assertForbidden();
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.review_actions', []);
        $this->review($this->chair, 'approve', 4)->assertForbidden();
        GroupMember::where('person_id', $this->core->person->id)->update(['end_date' => now()->subDay()]);
        $this->review($this->core, 'approve', 4)->assertForbidden();
        $this->getJson($this->url)->assertForbidden();
    }

    #[Test]
    public function revisions_require_comments_preserve_data_and_return_to_core_then_oc(): void
    {
        $data = $this->submitted();
        $this->review($this->core, 'request_revision', 4, '   ')->assertUnprocessable()->assertJsonValidationErrors('comment');
        $this->review($this->core, 'request_revision', 3, 'Clarify')->assertStatus(409);
        $this->review($this->core, 'request_revision', 4, 'Clarify the transfer.')->assertOk()->assertJsonPath('data.status', 'revision_requested');
        $this->assertSame(config('groups.statuses.active.id'), $this->panel->group->fresh()->group_status_id);
        Sanctum::actingAs($this->coordinator);
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.can_edit', true)->assertJsonPath('data.can_delete', false);
        $this->postJson($this->url.'/submit', ['version' => 5])->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->review($this->core, 'forward', 6, 'Ready for chairs.')->assertOk()->assertJsonPath('data.status', 'pending_oc_review');
        $this->review($this->chair, 'approve', 7)->assertForbidden();
        $this->review($this->core, 'forward', 7)->assertUnprocessable();
        $this->review($this->core, 'request_revision', 7, 'Clarify the report.')->assertOk();
        Sanctum::actingAs($this->coordinator);
        $this->postJson($this->url.'/submit', ['version' => 8])->assertOk()->assertJsonPath('data.status', 'pending_oc_review')->assertJsonPath('data.review_stage', 'oc');
        $response = $this->review($this->core, 'approve', 9, 'Core final approval.')->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame(['approved', 'resubmitted', 'revision_requested', 'forwarded', 'resubmitted', 'revision_requested', 'submitted'], array_column($response->json('data.history'), 'action'));
        $this->assertSame('Clarify the report.', $response->json('data.history.2.comment'));
        $this->assertSame($data['answers'], $response->json('data.answers'));
        $this->assertSame($data['documents'], $response->json('data.documents'));
        foreach (['submitted', 'resubmitted', 'revision_requested', 'forwarded', 'approved'] as $action) {
            $url = url('/groups/'.$this->panel->group->uuid).'?tab=inactivation+request';
            Notification::assertSentOnDemand(InactivationRequestNotification::class, fn ($n, $channels, $recipient) =>
                $n->action === $action && $n->url === $url && $n->toMail($recipient)->actionUrl === $url);
        }
        Notification::assertSentOnDemand(InactivationRequestNotification::class, fn ($n, $channels, $recipient) => $n->action === 'revision_requested' && $n->comment === 'Clarify the transfer.' && $recipient->routes['mail'] === strtolower($this->coordinator->person->email));
        Notification::assertSentOnDemand(InactivationRequestNotification::class, fn ($n, $channels, $recipient) => $n->action === 'forwarded' && $recipient->routes['mail'] === strtolower($this->chair->person->email));
        Notification::assertSentOnDemand(InactivationRequestNotification::class, fn ($n, $channels, $recipient) => $n->action === 'resubmitted' && $recipient->routes['mail'] === strtolower($this->chair->person->email));
    }

    #[Test]
    public function core_approval_is_final_publishes_standard_status_once_and_blocks_reactivation(): void
    {
        $data = $this->submitted();
        $before = $this->panel->fresh()->getAttributes();
        $members = GroupMember::count();
        $this->assertCount(0, $this->pushed);
        $response = $this->review($this->core, 'approve', 4, 'Scope completed.')->assertOk();
        $this->assertSame($data['answers'], $response->json('data.answers'));
        $this->assertSame(config('groups.statuses.inactive.id'), $this->panel->group->fresh()->group_status_id);
        $this->assertSame($this->core->id, $response->json('data.approver.id'));
        $this->assertNotNull($response->json('data.approved_at'));
        $this->assertSame($before, $this->panel->fresh()->getAttributes());
        $this->assertSame($members, GroupMember::count());
        $item = ExpertPanelInactivationRequest::first();
        $this->assertSame(config('groups.statuses.active.id'), $item->receivingGroup->group_status_id);
        $this->review($this->core, 'approve', 4)->assertForbidden();
        $this->review($this->core, 'approve', 5)->assertForbidden();
        app(\App\Modules\Group\Actions\GroupAttributesUpdate::class)->asListener(new \App\Modules\ExpertPanel\Events\ApplicationCompleted($this->panel));
        $this->assertSame(config('groups.statuses.inactive.id'), $this->panel->group->fresh()->group_status_id);
        $messages = StreamMessage::all()->filter(fn ($m) => data_get($m->message, 'event_type') === 'group_status_updated');
        $this->assertCount(1, $messages);
        $this->assertCount(1, $this->pushed);
        $this->assertSame('group_status_updated', $this->pushed[0]['event_type']);
        $this->assertSame($this->panel->group->uuid, data_get($this->pushed[0], 'data.group.uuid'));
        $this->assertSame('inactive', strtolower(data_get($this->pushed[0], 'data.group.status')));
        $this->assertSame($this->panel->group->affiliation_id, data_get($this->pushed[0], 'data.group.affiliation_id'));
        $this->assertNotNull(data_get($this->pushed[0], 'data.group.expert_panel.inactive_date'));
    }

    #[Test]
    public function notifications_and_dx_wait_for_commit_and_rollback_leaves_no_decision(): void
    {
        $this->submitted();
        Notification::assertSentOnDemand(InactivationRequestNotification::class, fn ($n, $channels, $recipient) => $recipient->routes['mail'] === strtolower($this->core->person->email));
        Notification::fake();
        DB::beginTransaction();
        try {
            app(InactivationReview::class)->handle($this->panel->group, $this->core, ['version' => 4, 'action' => 'approve']);
            Notification::assertNothingSent();
            $this->assertCount(0, $this->pushed);
        } finally {
            DB::rollBack();
        }
        $this->assertSame('submitted', ExpertPanelInactivationRequest::first()->status);
        $this->assertSame(1, ExpertPanelInactivationRequest::first()->history()->count());
        $this->assertSame(config('groups.statuses.active.id'), $this->panel->group->fresh()->group_status_id);
        $this->assertSame(0, StreamMessage::count());
        Notification::assertNothingSent();
        $this->review($this->core, 'approve', 4)->assertOk();
        Notification::assertSentOnDemand(InactivationRequestNotification::class, fn ($n, $channels, $recipient) => $recipient->routes['mail'] === strtolower($this->coordinator->person->email));
        // Coordinator is also the Section A liaison: one email, not two.
        $sent = Notification::sent(new \Illuminate\Notifications\AnonymousNotifiable(), InactivationRequestNotification::class, fn ($n, $channels, $recipient) => $recipient->routes['mail'] === strtolower($this->coordinator->person->email));
        $this->assertCount(1, $sent);
        $this->assertCount(1, $this->pushed);
    }

    #[Test]
    public function administrators_still_obey_stages_and_normal_applications_can_activate(): void
    {
        $this->postJson($this->url)->assertSuccessful();
        $this->coordinator->assignRole('super-admin');
        $this->review($this->coordinator, 'approve', 1)->assertForbidden();
        $this->panel->group->update(['group_status_id' => config('groups.statuses.inactive.id')]);
        app(\App\Modules\Group\Actions\GroupAttributesUpdate::class)->asListener(new \App\Modules\ExpertPanel\Events\ApplicationCompleted($this->panel));
        $this->assertSame(config('groups.statuses.active.id'), $this->panel->group->fresh()->group_status_id);
    }

    #[Test]
    public function approval_notifies_both_panels_roles_and_contacts_without_duplicates(): void
    {
        $this->submitted();
        $item = ExpertPanelInactivationRequest::first();
        $expected = [$this->coordinator->person->email];
        foreach ([$item->group, $item->receivingGroup] as $group) {
            foreach (['chair', 'grant-liaison', 'coordinator'] as $role) $expected[] = $this->member($group, $role)->person->email;
        }
        $expected[] = $item->answers['receiving_liaisons'][0]['email'];
        Notification::fake();
        $this->review($this->core, 'approve', 4)->assertOk();
        Notification::assertSentOnDemandTimes(InactivationRequestNotification::class, count(array_unique($expected)));
        foreach ($expected as $email) {
            Notification::assertSentOnDemand(InactivationRequestNotification::class, fn ($n, $channels, $recipient) => $n->action === 'approved' && $recipient->routes['mail'] === strtolower($email));
        }
    }
}
