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
        foreach (config('inactivation.core_groups') as $type => $uuid) $this->reviewGroups[$type] = Group::factory()->create(['uuid' => $uuid]);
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

    #[Test]
    public function core_routing_reuses_application_assignees_for_all_three_types(): void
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
                $this->assertFalse($resolver->allows($outsider, $panel->group, 'core', true, true));
            }
        }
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
        $this->review($this->core, 'approve', 7)->assertForbidden();
        $this->review($this->chair, 'forward', 7)->assertUnprocessable();
        $this->review($this->chair, 'request_revision', 7, 'Clarify the report.')->assertOk();
        Sanctum::actingAs($this->coordinator);
        $this->postJson($this->url.'/submit', ['version' => 8])->assertOk()->assertJsonPath('data.status', 'pending_oc_review')->assertJsonPath('data.review_stage', 'oc');
        $response = $this->review($this->chair, 'approve', 9, 'Approved by chairs.')->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame(['approved', 'resubmitted', 'revision_requested', 'forwarded', 'resubmitted', 'revision_requested', 'submitted'], array_column($response->json('data.history'), 'action'));
        $this->assertSame('Clarify the report.', $response->json('data.history.2.comment'));
        $this->assertSame($data['answers'], $response->json('data.answers'));
        $this->assertSame($data['documents'], $response->json('data.documents'));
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
