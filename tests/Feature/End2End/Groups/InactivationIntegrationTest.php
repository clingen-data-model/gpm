<?php

namespace Tests\Feature\End2End\Groups;

use Tests\TestCase;
use App\Models\AnnualUpdate;
use App\Modules\ExpertPanel\Models\ExpertPanel;
use App\Modules\Group\Models\{Group, GroupMember, ExpertPanelInactivationRequest};
use App\Modules\Group\Actions\InactivationRequestStart;
use App\Modules\Group\Events\GroupStatusUpdated;
use Database\Seeders\AnnualUpdateWindowSeeder;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;

class InactivationIntegrationTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->setupForGroupTest();
        $this->runSeeder(AnnualUpdateWindowSeeder::class);
        $this->setupRoles(['super-user', 'super-admin']);
        $this->setupRoles('chair', 'group');
        foreach (['annual-updates-manage', 'ep-applications-comment', 'ep-applications-manage', 'ep-applications-approve'] as $permission) $this->setupPermission($permission);
    }

    private function setupUpdate(string $type = 'gcep', bool $coordinator = true): array
    {
        $group = Group::factory()->create(['group_type_id' => config("groups.types.$type.id")]);
        $panel = ExpertPanel::factory()->create(['group_id' => $group->id, 'expert_panel_type_id' => config("expert_panels.types.$type.id")]);
        $actor = $this->setupUserWithPerson();
        $actor->givePermissionTo('annual-updates-manage');
        if ($coordinator) GroupMember::factory()->create(['group_id' => $group->id, 'person_id' => $actor->person->id])->assignRole('coordinator');
        Sanctum::actingAs($actor);
        $update = AnnualUpdate::create(['expert_panel_id' => $panel->id, 'data' => ['ep_activity' => 'active']]);
        return [$group, $update, '/api/groups/'.$group->uuid.'/expert-panel/annual-updates/'.$update->id, $actor];
    }

    #[Test]
    public function inactive_save_for_each_type_reuses_defaults_without_changing_official_status(): void
    {
        Event::fake([GroupStatusUpdated::class]);
        foreach (['gcep', 'vcep', 'scvcep'] as $type) {
            [$group, $update, $url] = $this->setupUpdate($type);
            $status = $group->group_status_id;
            $this->putJson($url, ['data' => ['ep_activity' => 'active']])->assertOk();
            $this->assertFalse($group->inactivationRequest()->exists());
            $this->putJson($url, ['data' => ['ep_activity' => 'inactive']])->assertOk()->assertJsonPath('inactivation.status', 'draft')->assertJsonPath('inactivation.url', '/groups/'.$group->uuid.'?tab=inactivation+request');
            $item = $group->inactivationRequest()->first();
            $this->assertSame($group->display_name, $item->answers['group_name']);
            $this->assertSame($type === 'gcep' ? 'yes' : null, $item->answers['transfer_planned']);
            $this->assertSame('inactive', $update->fresh()->toCsvArray()['ep_activity']);
            foreach (['draft', 'submitted', 'revision_requested', 'pending_oc_review', 'approved'] as $requestStatus) {
                $item->update(['status' => $requestStatus, 'answers' => ['public_text' => 'Keep me']]);
                $before = $item->fresh()->getAttributes();
                $this->putJson($url, ['data' => ['ep_activity' => 'inactive']])->assertOk();
                $this->assertSame($before, $item->fresh()->getAttributes());
            }
            $this->putJson($url, ['data' => ['ep_activity' => 'active']])->assertOk();
            $this->assertSame('approved', $item->fresh()->status);
            $this->assertSame(1, $group->inactivationRequest()->count());
            $this->assertSame($status, $group->fresh()->group_status_id);
        }
        Event::assertNotDispatched(GroupStatusUpdated::class);
    }

    #[Test]
    public function deletion_can_be_followed_by_a_new_save_and_failure_rolls_back_both_records(): void
    {
        [$group, $update, $url] = $this->setupUpdate();
        $this->putJson($url, ['data' => ['ep_activity' => 'inactive']])->assertOk();
        $item = $group->inactivationRequest()->first();
        $this->deleteJson('/api/groups/'.$group->uuid.'/inactivation-request', ['uuid' => $item->uuid, 'version' => 1])->assertOk();
        $this->putJson($url, ['data' => ['ep_activity' => 'inactive']])->assertOk();
        $this->assertNotSame($item->uuid, $group->inactivationRequest()->first()->uuid);
        [$other, $otherUpdate, $otherUrl] = $this->setupUpdate();
        $this->mock(InactivationRequestStart::class)->shouldReceive('handle')->once()->andThrow(new \RuntimeException('test failure'));
        $this->putJson($otherUrl, ['data' => ['ep_activity' => 'inactive']])->assertUnprocessable()->assertJsonValidationErrors('ep_activity');
        $this->assertSame('active', $otherUpdate->fresh()->data['ep_activity']);
        $this->assertFalse($other->inactivationRequest()->exists());
    }

    #[Test]
    public function annual_editor_cannot_create_or_read_restricted_requests_and_history_is_preserved(): void
    {
        [$group, $update, $url] = $this->setupUpdate('gcep', false);
        $update->update(['data' => ['submitted_inactive_form' => 'yes']]);
        $this->putJson($url, ['data' => ['ep_activity' => 'inactive', 'submitted_inactive_form' => 'no']])->assertOk()->assertJsonPath('inactivation.can_create', false)->assertJsonPath('inactivation.url', null);
        $this->assertFalse($group->inactivationRequest()->exists());
        $this->assertSame('yes', $update->fresh()->data['submitted_inactive_form']);
        $this->putJson($url, ['data' => ['ep_activity' => 'invalid']])->assertUnprocessable()->assertJsonValidationErrors('ep_activity');
        $update->update(['completed_at' => now()]);
        $this->putJson($url, ['data' => ['ep_activity' => 'inactive']])->assertStatus(409);
        $this->assertSame('yes', $update->fresh()->toCsvArray()['submitted_inactive_form']);
    }

    #[Test]
    public function admin_saves_can_create_but_annual_only_editors_cannot_read_request_details(): void
    {
        foreach (['super-user', 'super-admin'] as $role) {
            [$group, , $url, $actor] = $this->setupUpdate('vcep', false);
            $actor->assignRole($role);
            Sanctum::actingAs($actor->fresh());
            $this->putJson($url, ['data' => ['ep_activity' => 'inactive']])->assertOk()->assertJsonPath('inactivation.status', 'draft');
            $group->inactivationRequest()->first()->update(['status' => 'submitted', 'answers' => ['public_text' => 'Restricted request text']]);
            $editor = $this->setupUserWithPerson();
            $editor->givePermissionTo('annual-updates-manage');
            Sanctum::actingAs($editor);
            $response = $this->getJson($url)->assertOk()->assertJsonPath('inactivation.status', null)->assertJsonPath('inactivation.url', null);
            $this->assertStringNotContainsString('Restricted request text', $response->getContent());
        }
    }

    #[Test]
    public function pending_core_activity_requires_decision_authority_not_comment_or_oc_privileges(): void
    {
        $oc = Group::factory()->create(['uuid' => config('inactivation.oc_group')]);
        foreach (['gcep', 'vcep', 'scvcep'] as $type) {
            [$group, , , $coordinator] = $this->setupUpdate($type);
            $item = app(InactivationRequestStart::class)->handle($group, $coordinator);
            $coreGroup = Group::where('uuid', config("inactivation.core_groups.$type"))->first()
                ?? Group::factory()->create(['uuid' => config("inactivation.core_groups.$type")]);
            $actors = [];
            foreach (['core', 'comment', 'oc', 'dual', 'outsider', 'super-user', 'super-admin'] as $role) {
                $user = $this->setupUserWithPerson();
                if (in_array($role, ['super-user', 'super-admin'])) $user->assignRole($role);
                if (in_array($role, ['core', 'dual', 'outsider'])) $user->givePermissionTo('ep-applications-manage');
                if (in_array($role, ['comment', 'oc', 'dual'])) $user->givePermissionTo('ep-applications-comment');
                if (in_array($role, ['core', 'comment', 'dual'])) GroupMember::factory()->create(['group_id' => $coreGroup->id, 'person_id' => $user->person->id]);
                if (in_array($role, ['oc', 'dual'])) {
                    $membership = GroupMember::where('group_id', $oc->id)->where('person_id', $user->person->id)->first()
                        ?? GroupMember::factory()->create(['group_id' => $oc->id, 'person_id' => $user->person->id]);
                    $membership->assignRole('chair');
                    $user->givePermissionTo('ep-applications-approve');
                }
                $actors[$role] = $user;
            }
            foreach (['draft', 'submitted', 'pending_oc_review', 'revision_requested', 'approved'] as $status) {
                $item->update(['status' => $status, 'review_stage' => in_array($status, ['draft', 'submitted']) ? 'core' : 'oc']);
                foreach ($actors as $role => $user) {
                    Sanctum::actingAs($user);
                    $rows = $this->getJson('/api/groups/applications')->assertOk()->json('data');
                    $visible = collect($rows)->contains('activity_id', 'inactivation:'.$item->uuid);
                    $expected = !in_array($status, ['draft', 'approved']) && (
                        in_array($role, ['core', 'dual', 'super-user', 'super-admin'])
                        || ($role === 'oc' && in_array($status, ['pending_oc_review', 'revision_requested']))
                    );
                    $this->assertSame($expected, $visible, "$type / $role / $status");
                    if ($role === 'oc') {
                        $this->assertSame($status === 'pending_oc_review', $user->can('judge', $item->fresh()));
                    }
                }
            }
            $item->update(['status' => 'submitted', 'review_stage' => 'core']);
            $url = '/api/groups/'.$group->uuid.'/inactivation-request';
            foreach (['oc', 'comment', 'outsider'] as $role) {
                Sanctum::actingAs($actors[$role]);
                $this->postJson($url.'/review', ['version' => 1, 'action' => 'approve'])->assertForbidden();
                $this->postJson($url.'/judgements', ['version' => 1, 'action' => 'create', 'decision' => 'approve'])->assertForbidden();
            }
            Sanctum::actingAs($actors['outsider']);
            $this->getJson($url)->assertForbidden();
            $unprivileged = $this->setupUserWithPerson();
            Sanctum::actingAs($unprivileged);
            $this->getJson('/api/groups/applications')->assertForbidden();
            $this->getJson($url)->assertForbidden();
        }
    }

    #[Test]
    public function dashboard_filters_by_existing_reviewer_resolver_and_excludes_completed_requests(): void
    {
        $items = [];
        $reviewers = [];
        foreach (['gcep', 'vcep', 'scvcep'] as $type) {
            [$group, , , $coordinator] = $this->setupUpdate($type);
            $item = app(InactivationRequestStart::class)->handle($group, $coordinator);
            $item->update(['status' => 'submitted', 'review_stage' => 'core', 'submitted_at' => now()]);
            $items[$type] = $item;
            $coreGroup = Group::where('uuid', config("inactivation.core_groups.$type"))->first() ?? Group::factory()->create(['uuid' => config("inactivation.core_groups.$type")]);
            $reviewer = $this->setupUserWithPerson();
            $reviewer->givePermissionTo('ep-applications-manage');
            GroupMember::factory()->create(['group_id' => $coreGroup->id, 'person_id' => $reviewer->person->id]);
            $reviewers[$type] = $reviewer;
        }
        foreach ($reviewers as $type => $reviewer) {
            Sanctum::actingAs($reviewer);
            $rows = $this->getJson('/api/groups/applications')->assertOk()->assertJsonCount($type === 'gcep' ? 1 : 2, 'data')
                ->assertJsonPath('data.0.submission.type.name', 'Inactivation Request')
                ->assertJsonPath('data.0.submission.status.name', 'Submitted')->json('data');
            $this->assertContains('inactivation:'.$items[$type]->uuid, array_column($rows, 'activity_id'));
        }
        $items['gcep']->update(['status' => 'pending_oc_review', 'review_stage' => 'oc']);
        Sanctum::actingAs($reviewers['gcep']);
        $this->getJson('/api/groups/applications')->assertJsonCount(1, 'data');
        $chair = $reviewers['vcep'];
        GroupMember::where('person_id', $chair->person->id)->first()->assignRole('chair');
        $chair->givePermissionTo('ep-applications-approve');
        \Illuminate\Support\Facades\Cache::forget('user-'.$chair->id.'-allPermissions');
        $chair = $chair->fresh();
        $oc = Group::where('uuid', config('inactivation.oc_group'))->first();
        $this->assertTrue($oc->memberIsChair($chair->person->id), 'OC chair membership');
        $this->assertTrue($chair->hasPermissionTo('ep-applications-approve'), 'OC approval permission');
        $this->assertTrue(app(\App\Modules\Group\Actions\InactivationReviewers::class)->allows($chair, $items['gcep']->group, 'oc'), 'OC resolver');
        Sanctum::actingAs($chair);
        $response = $this->getJson('/api/groups/applications');
        $this->assertCount(3, $response->json('data'), json_encode($response->json()));
        $items['gcep']->update(['status' => 'revision_requested']);
        $this->getJson('/api/groups/applications')->assertJsonCount(3, 'data');
        $items['gcep']->update(['status' => 'approved']);
        $this->getJson('/api/groups/applications')->assertJsonCount(2, 'data');
        $outsider = $this->setupUserWithPerson();
        $outsider->givePermissionTo('ep-applications-manage');
        Sanctum::actingAs($outsider);
        $this->getJson('/api/groups/applications')->assertJsonCount(0, 'data');
        $outsider->assignRole('super-user');
        Sanctum::actingAs($outsider->fresh());
        $this->getJson('/api/groups/applications')->assertJsonCount(2, 'data');
        $this->seed(\Database\Seeders\SubmissionTypeAndStatusSeeder::class);
        \App\Modules\Group\Models\Submission::factory()->create(['group_id' => $items['vcep']->group_id]);
        $rows = $this->getJson('/api/groups/applications')->assertJsonCount(3, 'data')->json('data');
        $this->assertCount(3, array_unique(array_column($rows, 'activity_id')));
        $this->assertCount(1, array_filter($rows, fn ($row) => $row['activity_type'] === 'application'));
    }
}
