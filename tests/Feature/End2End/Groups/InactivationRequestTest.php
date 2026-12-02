<?php

namespace Tests\Feature\End2End\Groups;

use Tests\TestCase;
use App\Models\DocumentType;
use App\Modules\Group\Models\{Group, GroupMember, ExpertPanelInactivationRequest};
use App\Modules\ExpertPanel\Models\ExpertPanel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Storage, Event, Notification};
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;

class InactivationRequestTest extends TestCase
{
    private $panel;
    private $actor;
    private string $url;

    public function setUp(): void
    {
        parent::setUp();
        $this->setupForGroupTest();
        $this->setupRoles('chair', 'group');
        $this->setupRoles('grant-liaison', 'group');
        $this->setupRoles(['super-user', 'super-admin']);
        foreach (['groups-manage', 'ep-applications-manage', 'ep-applications-comment', 'ep-applications-approve'] as $permission) {
            $this->setupPermission($permission);
        }
        $this->actor = $this->setupUserWithPerson();
        $this->panel = ExpertPanel::factory()->gcep()->create();
        GroupMember::factory()->create(['group_id' => $this->panel->group_id, 'person_id' => $this->actor->person->id])->assignRole('coordinator');
        $this->url = '/api/groups/'.$this->panel->group->uuid.'/inactivation-request';
        DocumentType::firstOrCreate(['id' => 100], ['name' => 'miscellaneous', 'long_name' => 'miscellaneous', 'is_versioned' => false, 'application_document' => false]);
        Storage::fake('local');
        Sanctum::actingAs($this->actor);
    }

    private function start(): array
    {
        return $this->postJson($this->url)->assertSuccessful()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.can_edit', true)->json('data');
    }

    #[Test]
    public function report_upload_uses_request_ownership_and_preserves_existing_files_on_failure(): void
    {
        $this->postJson($this->url.'/documents', ['version' => 1, 'file' => UploadedFile::fake()->create('report.pdf', 10, 'application/pdf')])->assertNotFound();
        $this->start();
        $this->postJson($this->url.'/documents', ['version' => 1, 'file' => new \stdClass()])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postJson($this->url.'/documents', ['version' => 1, 'file' => UploadedFile::fake()->create('report.pdf', 10, 'application/pdf')])->assertOk();
        $item = ExpertPanelInactivationRequest::first();
        $document = $item->documents()->first();
        $this->assertTrue($document->owner->is($item));
        $this->assertSame(0, $this->panel->group->documents()->count());
        $this->get($document->download_url)->assertOk();
        $this->postJson($this->url.'/documents', ['version' => 2, 'file' => UploadedFile::fake()->create('image.png', 10, 'image/png')])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postJson($this->url.'/documents', ['version' => 2, 'file' => UploadedFile::fake()->create('large.pdf', \App\Modules\Group\Actions\InactivationUploadLimit::kilobytes() + 1, 'application/pdf')])->assertUnprocessable()->assertJsonValidationErrors('file');
        Storage::disk('local')->assertExists($document->storage_path);
        $disk = Storage::disk('local');
        // A storage write failure must not delete any previously uploaded report.
        Storage::shouldReceive('disk')->with('local')->andReturn($failedDisk = \Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class));
        $failedDisk->shouldReceive('putFile')->once()->andThrow(new \RuntimeException('Private storage path details'));
        $this->postJson($this->url.'/documents', ['version' => 2, 'file' => UploadedFile::fake()->create('next.pdf', 10, 'application/pdf')])
            ->assertStatus(500)->assertExactJson(['message' => 'The server was unable to store the report. Please try again.']);
        $this->assertSame(2, $item->fresh()->version);
        $this->assertSame(1, $item->documents()->count());
        $disk->assertExists($document->storage_path);
    }

    #[Test]
    public function report_upload_respects_editable_states_and_coordinator_admin_permissions(): void
    {
        $this->start();
        $item = ExpertPanelInactivationRequest::first();
        foreach (['draft', 'revision_requested'] as $status) {
            $item->update(['status' => $status]);
            foreach (['coordinator', 'super-user', 'super-admin'] as $role) {
                $user = $this->actor;
                if ($role !== 'coordinator') { $user = $this->setupUserWithPerson(); $user->assignRole($role); }
                Sanctum::actingAs($user);
                $this->postJson($this->url.'/documents', ['version' => $item->fresh()->version, 'file' => UploadedFile::fake()->create('report.txt', 1, 'text/plain')])->assertOk();
            }
        }
        $member = $this->setupUserWithPerson();
        GroupMember::factory()->create(['group_id' => $item->group_id, 'person_id' => $member->person->id]);
        $document = $item->documents()->first();
        Sanctum::actingAs($member);
        $this->get($document->download_url)->assertOk();
        $this->postJson($this->url.'/documents', ['version' => $item->fresh()->version, 'file' => UploadedFile::fake()->create('report.pdf', 1, 'application/pdf')])->assertForbidden();
        Sanctum::actingAs($this->setupUserWithPerson());
        $this->get($document->download_url)->assertForbidden();
        $this->postJson($this->url.'/documents', ['version' => $item->fresh()->version, 'file' => UploadedFile::fake()->create('report.pdf', 1, 'application/pdf')])->assertForbidden();
        $this->actor->assignRole('super-admin');
        Sanctum::actingAs($this->actor);
        foreach (['submitted', 'pending_oc_review', 'approved'] as $status) {
            $item->update(['status' => $status]);
            $this->postJson($this->url.'/documents', ['version' => $item->fresh()->version, 'file' => UploadedFile::fake()->create('report.pdf', 1, 'application/pdf')])->assertForbidden();
        }
        $this->assertSame(6, $item->documents()->count());
    }

    private function completeAnswers(array $data): array
    {
        $receiver = Group::factory()->create(['group_type_id' => config('groups.types.gcep.id'), 'group_status_id' => config('groups.statuses.active.id')]);
        $liaison = GroupMember::factory()->create(['group_id' => $this->panel->group_id]);
        $receivingLiaison = GroupMember::factory()->create(['group_id' => $receiver->id]);
        return array_replace($data['answers'], [
            'liaisons' => [['member_id' => $liaison->id]], 'publications_acknowledged' => true,
            'receiving_group_id' => $receiver->id, 'receiving_name' => $receiver->name,
            'receiving_liaisons' => [['member_id' => $receivingLiaison->id]],
            'transfer_attestation' => true, 'public_text' => 'This panel has completed its initial scope.',
        ]);
    }

    #[Test]
    public function coordinator_can_start_and_save_one_snapshot_without_changing_publications(): void
    {
        $publication = $this->panel->group->publications()->create(['source' => 'pmid', 'identifier' => '123', 'meta' => ['title' => 'Original title']]);
        $data = $this->start();
        $this->assertSame($data['uuid'], $this->start()['uuid']);
        $this->assertSame('Original title', $data['answers']['publications'][0]['title']);
        $answers = $data['answers'];
        $answers['publications'][0]['title'] = 'Request-only title';
        $answers['publications'][] = ['title' => 'Missing publication', 'pmid' => null, 'included' => true, 'pmc_compliant' => null];
        $this->putJson($this->url, ['version' => 1, 'answers' => $answers, 'status' => 'approved'])->assertOk()->assertJsonPath('data.status', 'draft');
        $this->assertSame('Original title', $publication->fresh()->meta['title']);
        $this->assertSame(1, $this->panel->group->publications()->count());
        $this->assertSame(1, ExpertPanelInactivationRequest::count());
        $this->putJson($this->url, ['version' => 1, 'answers' => $answers])->assertStatus(409);
    }

    #[Test]
    public function submissions_validate_required_fields_and_reports(): void
    {
        $data = $this->start();
        $this->postJson($this->url.'/submit', ['version' => 1])->assertUnprocessable()->assertJsonValidationErrors(['liaisons', 'receiving_group_id', 'public_text', 'transfer_attestation']);
        $answers = $this->completeAnswers($data);
        $this->putJson($this->url, ['version' => 1, 'answers' => $answers])->assertOk();
        $this->postJson($this->url.'/submit', ['version' => 2])->assertUnprocessable()->assertJsonValidationErrors('final_report');
    }

    #[Test]
    public function submitted_request_and_attachments_are_immutable_without_status_events(): void
    {
        $data = $this->start();
        $answers = $this->completeAnswers($data);
        $this->putJson($this->url, ['version' => 1, 'answers' => $answers])->assertOk();
        $upload = $this->postJson($this->url.'/documents', ['version' => 2, 'file' => UploadedFile::fake()->create('final.pdf', 10, 'application/pdf')])->assertOk();
        $doc = $upload->json('data.documents.0');
        $status = $this->panel->group->group_status_id;
        Event::fake([\App\Modules\Group\Events\GroupStatusUpdated::class, \App\Modules\Group\Events\ApplicationStepSubmitted::class]);
        Notification::fake();
        $this->postJson($this->url.'/submit', ['version' => 3])->assertOk()->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.can_edit', false);
        $this->assertSame($status, $this->panel->group->fresh()->group_status_id);
        Event::assertNotDispatched(\App\Modules\Group\Events\GroupStatusUpdated::class);
        Event::assertNotDispatched(\App\Modules\Group\Events\ApplicationStepSubmitted::class);
        Notification::assertNothingSent();
        $this->assertNotNull(ExpertPanelInactivationRequest::first()->submitted_at);
        $this->get($doc['download_url'])->assertOk();
        $this->actor->assignRole('super-user');
        $this->putJson($this->url, ['version' => 4, 'answers' => $answers])->assertForbidden();
        $this->postJson($this->url.'/submit', ['version' => 4])->assertForbidden();
        $this->deleteJson($this->url.'/documents/'.$doc['uuid'], ['version' => 4])->assertForbidden();
        $this->postJson($this->url.'/documents', ['version' => 4, 'file' => UploadedFile::fake()->create('other.pdf', 10, 'application/pdf')])->assertForbidden();
        $document = \App\Models\Document::where('uuid', $doc['uuid'])->first();
        $this->assertFalse($this->actor->can('update', $document));
        $this->assertFalse($this->actor->can('delete', $document));
        $this->putJson('/api/groups/'.$this->panel->group->uuid.'/documents/'.$doc['uuid'], ['document_type_id' => 100, 'filename' => 'changed'])->assertNotFound();
        $applicationDocument = '/api/applications/'.$this->panel->uuid.'/documents/'.$doc['uuid'];
        $this->putJson($applicationDocument, ['date_received' => '2026-11-10', 'notes' => 'changed'])->assertNotFound();
        $this->postJson($applicationDocument.'/final')->assertNotFound();
        ExpertPanelInactivationRequest::first()->update(['status' => 'approved', 'approved_at' => now()]);
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.can_edit', false);
    }

    #[Test]
    public function unrelated_users_and_application_edit_alone_cannot_manage_requests(): void
    {
        $this->start();
        $user = $this->setupUserWithPerson();
        Sanctum::actingAs($user);
        $this->getJson($this->url)->assertForbidden();
        $this->postJson($this->url)->assertForbidden();
        $member = GroupMember::factory()->create(['group_id' => $this->panel->group_id, 'person_id' => $user->person->id]);
        $this->setupPermission('application-edit', 'group');
        $member->givePermissionTo('application-edit');
        $this->getJson($this->url)->assertOk();
        $this->postJson($this->url)->assertForbidden();
        $this->putJson($this->url, ['version' => 1, 'answers' => []])->assertForbidden();
        $member->assignRole('coordinator');
        $this->postJson($this->url)->assertOk();
        $member->update(['end_date' => now()]);
        $this->postJson($this->url)->assertForbidden();
    }

    #[Test]
    public function only_ep_types_can_start_and_variant_panels_require_no_transfer_acknowledgement(): void
    {
        $this->actor->assignRole('super-user');
        foreach (['vcep', 'scvcep'] as $type) {
            $group = Group::factory()->create(['group_type_id' => config("groups.types.$type.id"), 'affiliation_id' => $type === 'vcep' ? '50048' : '50049']);
            $url = '/api/groups/'.$group->uuid.'/inactivation-request';
            $data = $this->postJson($url)->assertSuccessful()->json('data');
            $liaison = GroupMember::factory()->create(['group_id' => $group->id]);
            $answers = array_replace($data['answers'], ['publications_acknowledged' => true, 'transfer_planned' => 'no', 'liaisons' => [['member_id' => $liaison->id]], 'public_text' => 'Panel is closing.']);
            $this->putJson($url, ['version' => 1, 'answers' => $answers])->assertOk();
            $this->postJson($url.'/submit', ['version' => 2])->assertUnprocessable()->assertJsonValidationErrors('no_transfer_attestation');
            $answers['no_transfer_attestation'] = true;
            $this->putJson($url, ['version' => 2, 'answers' => $answers])->assertOk();
            $this->postJson($url.'/documents', ['version' => 3, 'file' => UploadedFile::fake()->create('final.pdf', 10, 'application/pdf')])->assertOk();
            $this->postJson($url.'/submit', ['version' => 4])->assertOk()->assertJsonPath('data.status', 'submitted');
        }
        $group = Group::factory()->create(['group_type_id' => config('groups.types.wg.id')]);
        $this->postJson('/api/groups/'.$group->uuid.'/inactivation-request')->assertForbidden();
    }

    #[Test]
    public function report_access_and_cross_request_deletion_are_scoped(): void
    {
        $this->start();
        $doc = $this->postJson($this->url.'/documents', ['version' => 1, 'file' => UploadedFile::fake()->create('report.pdf', 10, 'application/pdf')])->assertOk()->json('data.documents.0');
        $this->get($doc['download_url'])->assertOk();
        Sanctum::actingAs($this->setupUserWithPerson());
        $this->get($doc['download_url'])->assertForbidden();
        Sanctum::actingAs($this->actor);
        $this->actor->assignRole('super-user');
        \Illuminate\Support\Facades\Cache::forget('user-'.$this->actor->id.'-allPermissions');
        $this->actor = $this->actor->fresh();
        Sanctum::actingAs($this->actor);
        $other = ExpertPanel::factory()->gcep()->create()->group;
        $url = '/api/groups/'.$other->uuid.'/inactivation-request';
        $this->postJson($url)->assertSuccessful();
        $this->deleteJson($url.'/documents/'.$doc['uuid'], ['version' => 1])->assertNotFound();
        $this->deleteJson($this->url.'/documents/'.$doc['uuid'], ['version' => 2])->assertOk()->assertJsonCount(0, 'data.documents');
    }

    #[Test]
    public function receiving_panel_and_member_references_are_validated(): void
    {
        $data = $this->start();
        $answers = $this->completeAnswers($data);
        $answers['receiving_group_id'] = $this->panel->group_id;
        $answers['liaisons'][0]['member_id'] = GroupMember::factory()->create()->id;
        $this->putJson($this->url, ['version' => 1, 'answers' => $answers])->assertUnprocessable()->assertJsonValidationErrors(['receiving_group_id', 'liaisons.0.member_id']);
        $answers = $this->completeAnswers($data);
        $answers['publications'] = [['title' => 'A paper', 'included' => true, 'pmc_compliant' => null]];
        $this->putJson($this->url, ['version' => 1, 'answers' => $answers])->assertOk();
        $this->postJson($this->url.'/submit', ['version' => 2])->assertUnprocessable()->assertJsonValidationErrors('publications_acknowledged');
    }

    #[Test]
    public function invalid_uploads_and_malformed_answers_do_not_mutate_drafts(): void
    {
        $data = $this->start();
        $this->postJson($this->url.'/documents', ['version' => 1, 'file' => UploadedFile::fake()->create('script.html', 1, 'text/html')])->assertUnprocessable();
        $this->postJson($this->url.'/documents', ['version' => 1, 'file' => UploadedFile::fake()->create('huge.pdf', 20481, 'application/pdf')])->assertUnprocessable();
        $answers = $data['answers'];
        $answers['liaisons'] = [['name' => 'Contact', 'email' => 'invalid-email']];
        $this->putJson($this->url, ['version' => 1, 'answers' => $answers])->assertUnprocessable()->assertJsonValidationErrors('liaisons.0.email');
        $this->assertSame(1, ExpertPanelInactivationRequest::first()->version);
        $this->assertCount(0, Storage::disk('local')->allFiles());
    }

    #[Test]
    public function draft_model_has_relationships_and_database_uniqueness(): void
    {
        $this->start();
        $item = ExpertPanelInactivationRequest::first();
        $this->assertTrue($item->creator->is($this->actor));
        $this->assertTrue($item->group->is($this->panel->group));
        $this->assertTrue($this->panel->group->inactivationRequest->is($item));
        $this->assertIsArray($item->answers);
        $this->expectException(\Illuminate\Database\QueryException::class);
        ExpertPanelInactivationRequest::create(['group_id' => $this->panel->group_id, 'answers' => []]);
    }

    #[Test]
    public function selectors_include_former_liaisons_and_only_compatible_active_receivers(): void
    {
        $former = GroupMember::factory()->create(['group_id' => $this->panel->group_id, 'end_date' => now()]);
        $receiver = Group::factory()->create(['group_type_id' => config('groups.types.gcep.id'), 'group_status_id' => config('groups.statuses.active.id')]);
        $contact = GroupMember::factory()->create(['group_id' => $receiver->id]);
        $incompatible = Group::factory()->create(['group_type_id' => config('groups.types.vcep.id'), 'group_status_id' => config('groups.statuses.active.id')]);
        $data = $this->getJson($this->url.'/options?receiving_group_id='.$receiver->id)->assertOk()->json();
        $this->assertContains($former->id, array_column($data['members'], 'id'));
        $this->assertContains($contact->id, array_column($data['receiving_members'], 'id'));
        $this->assertContains($receiver->id, array_column($data['receiving_groups'], 'id'));
        $this->assertNotContains($incompatible->id, array_column($data['receiving_groups'], 'id'));
        $this->getJson($this->url.'/options?receiving_group_id='.$incompatible->id)->assertUnprocessable();
    }

    #[Test]
    public function only_coordinators_and_super_roles_can_perform_every_draft_mutation(): void
    {
        $data = $this->start();
        $document = $this->postJson($this->url.'/documents', ['version' => 1, 'file' => UploadedFile::fake()->create('final.pdf', 10, 'application/pdf')])->assertOk()->json('data.documents.0');
        foreach (['chair', 'member', 'groups-manage', 'other-coordinator', 'retired-coordinator'] as $kind) {
            $user = $this->setupUserWithPerson();
            $member = GroupMember::factory()->create(['group_id' => $this->panel->group_id, 'person_id' => $user->person->id]);
            if ($kind === 'chair') $member->assignRole('chair');
            if ($kind === 'groups-manage') $user->givePermissionTo('groups-manage');
            if ($kind === 'other-coordinator') GroupMember::factory()->create(['person_id' => $user->person->id])->assignRole('coordinator');
            if ($kind === 'retired-coordinator') { $member->assignRole('coordinator'); $member->update(['end_date' => now()]); }
            Sanctum::actingAs($user);
            if ($kind !== 'retired-coordinator') $this->getJson($this->url)->assertOk()->assertJsonPath('can_start', false)->assertJsonPath('data.can_edit', false);
            $this->postJson($this->url)->assertForbidden();
            $this->putJson($this->url, ['version' => 2, 'answers' => $data['answers']])->assertForbidden();
            $this->postJson($this->url.'/submit', ['version' => 2])->assertForbidden();
            $this->postJson($this->url.'/documents', ['version' => 2, 'file' => UploadedFile::fake()->create('other.pdf', 10, 'application/pdf')])->assertForbidden();
            $this->deleteJson($this->url.'/documents/'.$document['uuid'], ['version' => 2])->assertForbidden();
            $this->getJson($this->url.'/options')->assertForbidden();
            $this->deleteJson($this->url, ['uuid' => $data['uuid'], 'version' => 2])->assertForbidden();
        }
        foreach (['super-user', 'super-admin'] as $role) {
            $user = $this->setupUserWithPerson();
            $user->assignRole($role);
            Sanctum::actingAs($user);
            $group = Group::factory()->gcep()->create();
            $url = '/api/groups/'.$group->uuid.'/inactivation-request';
            $created = $this->postJson($url)->assertSuccessful()->assertJsonPath('data.can_edit', true)->json('data');
            $this->putJson($url, ['version' => 1, 'answers' => $created['answers']])->assertOk();
            $this->getJson($url.'/options')->assertOk();
        }
    }

    #[Test]
    public function active_grant_liaison_defaults_are_initial_suggestions_only(): void
    {
        $this->actor->assignRole('super-user');
        foreach ([0, 1, 2] as $count) {
            $group = Group::factory()->gcep()->create();
            $url = '/api/groups/'.$group->uuid.'/inactivation-request';
            $liaisons = collect();
            for ($i = 0; $i < $count; $i++) $liaisons->push(GroupMember::factory()->create(['group_id' => $group->id])->assignRole('grant-liaison'));
            GroupMember::factory()->create(['group_id' => $group->id, 'end_date' => now()])->assignRole('grant-liaison');
            GroupMember::factory()->create(['group_id' => $group->id])->assignRole('chair');
            $data = $this->postJson($url)->assertSuccessful()->assertJsonCount($count, 'data.answers.liaisons')->json('data');
            foreach ($data['answers']['liaisons'] as $contact) {
                $this->assertSame('Grant Liaison', $contact['role']);
                $this->assertNotNull($contact['person_id']);
            }
            $answers = $data['answers'];
            $answers['liaisons'] = [];
            $this->putJson($url, ['version' => 1, 'answers' => $answers])->assertOk()->assertJsonCount(0, 'data.answers.liaisons');
            $this->getJson($url)->assertOk()->assertJsonCount(0, 'data.answers.liaisons');
            $this->postJson($url)->assertSuccessful()->assertJsonCount(0, 'data.answers.liaisons');
            foreach ($liaisons as $member) $this->assertTrue($member->fresh()->hasRole('grant-liaison'));
        }
    }

    #[Test]
    public function legacy_contact_is_normalized_without_overwriting_saved_choices(): void
    {
        $data = $this->start();
        $answers = $data['answers'];
        unset($answers['liaisons']);
        $answers['liaison'] = ['name' => 'Legacy manual', 'email' => 'legacy@example.org'];
        $item = ExpertPanelInactivationRequest::first();
        $item->update(['schema_version' => 1, 'answers' => $answers]);
        GroupMember::factory()->create(['group_id' => $this->panel->group_id])->assignRole('grant-liaison');
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.answers.liaisons.0.name', 'Legacy manual');
        $this->assertArrayHasKey('liaison', $item->fresh()->answers); // GET does not rewrite stored history.
        $this->putJson($this->url, ['version' => 1, 'answers' => $answers])->assertOk()->assertJsonCount(1, 'data.answers.liaisons');
        $this->assertSame(3, $item->fresh()->schema_version);
        $this->assertArrayNotHasKey('liaison', $item->fresh()->answers);
    }

    #[Test]
    public function multiple_contacts_and_receiving_details_are_synchronized_and_preserved(): void
    {
        $data = $this->start();
        $answers = $this->completeAnswers($data);
        $receiver = Group::find($answers['receiving_group_id']);
        $parent = Group::factory()->cdwg()->create();
        $receiver->update(['parent_id' => $parent->id, 'affiliation_id' => '59999']);
        $contact = GroupMember::factory()->create(['group_id' => $receiver->id])->assignRole('grant-liaison');
        $parentContact = GroupMember::factory()->create(['group_id' => $parent->id])->assignRole('grant-liaison');
        $suggestions = $this->getJson($this->url.'/options?receiving_group_id='.$receiver->id)->assertOk()->json('receiving_liaison_suggestions');
        $this->assertSame([$contact->id], array_column($suggestions, 'member_id'));
        $this->assertNotContains($parentContact->id, array_column($suggestions, 'member_id'));
        $own = GroupMember::factory()->create(['group_id' => $this->panel->group_id])->assignRole('grant-liaison');
        $answers['liaisons'][] = ['member_id' => $own->id, 'person_id' => 99999, 'name' => 'Spoofed', 'email' => 'wrong@example.org'];
        $answers['receiving_liaisons'][] = ['member_id' => $contact->id, 'name' => 'Wrong', 'email' => 'wrong@example.org'];
        $answers['receiving_name'] = 'Spoofed receiver';
        $answers['receiving_parent_group_id'] = $parent->id;
        $saved = $this->putJson($this->url, ['version' => 1, 'answers' => $answers])->assertOk()
            ->assertJsonPath('data.answers.receiving_name', $receiver->display_name)
            ->assertJsonPath('data.answers.receiving_affiliation_id', '59999')
            ->assertJsonPath('data.answers.receiving_parent_name', $parent->display_name)
            ->assertJsonPath('data.answers.liaisons.1.person_id', $own->person_id)
            ->assertJsonPath('data.answers.liaisons.1.email', $own->person->email)
            ->assertJsonCount(2, 'data.answers.receiving_liaisons')->json('data');
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.answers', $saved['answers']);
        $duplicate = $saved['answers'];
        $duplicate['liaisons'][] = $duplicate['liaisons'][0];
        $this->putJson($this->url, ['version' => 2, 'answers' => $duplicate])->assertUnprocessable()->assertJsonValidationErrors('liaisons.2.email');
        $this->postJson($this->url.'/documents', ['version' => 2, 'file' => UploadedFile::fake()->create('final.pdf', 10, 'application/pdf')])->assertOk();
        $this->postJson($this->url.'/submit', ['version' => 3])->assertOk();
    }

    #[Test]
    public function no_transfer_preserves_hidden_answers_but_has_no_workflow_receiver(): void
    {
        $this->panel->group->update(['group_type_id' => config('groups.types.vcep.id'), 'affiliation_id' => '51111']);
        $data = $this->start();
        $answers = $this->completeAnswers($data);
        $receiver = Group::find($answers['receiving_group_id']);
        $receiver->update(['group_type_id' => config('groups.types.scvcep.id'), 'affiliation_id' => '52222']);
        $answers['transfer_planned'] = 'yes';
        $answers['transfer_discussion_date'] = '2026-11-01';
        $saved = $this->putJson($this->url, ['version' => 1, 'answers' => $answers])->assertOk()->json('data.answers');
        $saved['transfer_planned'] = 'no';
        $saved['no_transfer_attestation'] = true;
        $this->putJson($this->url, ['version' => 2, 'answers' => $saved])->assertOk()
            ->assertJsonPath('data.receiving_group_id', null)->assertJsonPath('data.answers.receiving_liaisons', $saved['receiving_liaisons']);
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.answers.receiving_group_id', $receiver->id);
        $saved['transfer_planned'] = 'yes';
        $this->putJson($this->url, ['version' => 3, 'answers' => $saved])->assertOk()->assertJsonPath('data.receiving_group_id', $receiver->id);
    }

    #[Test]
    public function authorized_roles_can_permanently_delete_drafts_and_their_files_then_start_again(): void
    {
        foreach (['coordinator', 'super-user', 'super-admin'] as $role) {
            $actor = $this->actor;
            if ($role !== 'coordinator') {
                $actor = $this->setupUserWithPerson();
                $actor->assignRole($role);
            }
            Sanctum::actingAs($actor);
            $data = $this->start();
            $first = $this->postJson($this->url.'/documents', ['version' => 1, 'file' => UploadedFile::fake()->create('old.pdf', 10, 'application/pdf')])->assertOk()->json('data.documents.0');
            $this->deleteJson($this->url.'/documents/'.$first['uuid'], ['version' => 2])->assertOk();
            $this->postJson($this->url.'/documents', ['version' => 3, 'file' => UploadedFile::fake()->create('final.pdf', 10, 'application/pdf')])->assertOk();
            $item = ExpertPanelInactivationRequest::first();
            $documents = $item->documents()->withTrashed()->get();
            $this->assertCount(2, $documents);
            foreach ($documents as $document) Storage::disk('local')->assertExists($document->storage_path);

            // A group-owned document must not be touched by request deletion.
            $path = 'documents/unrelated-'.$role.'.pdf';
            Storage::disk('local')->put($path, 'Unrelated report');
            $other = $this->panel->group->documents()->create([
                'uuid' => (string) \Illuminate\Support\Str::uuid(), 'filename' => 'unrelated.pdf',
                'storage_path' => $path, 'document_type_id' => 100,
            ]);
            $this->deleteJson($this->url, ['uuid' => $data['uuid'], 'version' => 4])->assertOk()->assertJsonPath('can_start', true);
            $this->assertDatabaseMissing('expert_panel_inactivation_requests', ['id' => $item->id]);
            foreach ($documents as $document) {
                Storage::disk('local')->assertMissing($document->storage_path);
                $this->assertDatabaseMissing('documents', ['id' => $document->id]);
            }
            Storage::disk('local')->assertExists($path);
            $this->assertDatabaseHas('documents', ['id' => $other->id]);
            $this->getJson($this->url)->assertOk()->assertJsonPath('data', null)->assertJsonPath('can_start', true);
            $replacement = $this->start();
            $this->assertNotSame($data['uuid'], $replacement['uuid']);
            $this->assertSame([], $replacement['documents']);
            // A stale tab cannot delete the replacement even when its version matches.
            $this->deleteJson($this->url, ['uuid' => $data['uuid'], 'version' => 1])->assertStatus(409);
            $this->deleteJson($this->url, ['uuid' => $replacement['uuid'], 'version' => 1])->assertOk();
        }
    }

    #[Test]
    public function deletion_is_forbidden_in_every_non_draft_status_even_for_super_roles(): void
    {
        $data = $this->start();
        $item = ExpertPanelInactivationRequest::first();
        foreach (['coordinator', 'super-user', 'super-admin'] as $role) {
            $user = $this->actor;
            if ($role !== 'coordinator') { $user = $this->setupUserWithPerson(); $user->assignRole($role); }
            Sanctum::actingAs($user);
            foreach (['submitted', 'revision_requested', 'pending_oc_review', 'approved'] as $status) {
                $item->update(['status' => $status]);
                $this->getJson($this->url)->assertOk()->assertJsonPath('data.can_delete', false);
                $this->deleteJson($this->url, ['uuid' => $data['uuid'], 'version' => 1])->assertForbidden();
                $this->assertDatabaseHas('expert_panel_inactivation_requests', ['id' => $item->id, 'status' => $status]);
            }
        }
    }

    #[Test]
    public function stale_deletion_preserves_the_draft_and_attachments(): void
    {
        $data = $this->start();
        $this->postJson($this->url.'/documents', ['version' => 1, 'file' => UploadedFile::fake()->create('final.pdf', 10, 'application/pdf')])->assertOk();
        $item = ExpertPanelInactivationRequest::first();
        $document = $item->documents()->first();
        $this->deleteJson($this->url, ['uuid' => $data['uuid'], 'version' => 1])->assertStatus(409);
        Storage::disk('local')->assertExists($document->storage_path);
        $this->assertDatabaseHas('expert_panel_inactivation_requests', ['id' => $item->id]);
        $this->assertDatabaseHas('documents', ['id' => $document->id]);
    }

    #[Test]
    public function storage_cleanup_failure_does_not_delete_database_records(): void
    {
        $data = $this->start();
        $this->postJson($this->url.'/documents', ['version' => 1, 'file' => UploadedFile::fake()->create('final.pdf', 10, 'application/pdf')])->assertOk();
        $item = ExpertPanelInactivationRequest::first();
        $document = $item->documents()->first();
        $disk = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class);
        $disk->shouldReceive('exists')->with($document->storage_path)->once()->andReturn(true);
        $disk->shouldReceive('delete')->with($document->storage_path)->once()->andReturn(false);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $this->deleteJson($this->url, ['uuid' => $data['uuid'], 'version' => 2])->assertStatus(500);
        $this->assertDatabaseHas('expert_panel_inactivation_requests', ['id' => $item->id, 'status' => 'draft']);
        $this->assertDatabaseHas('documents', ['id' => $document->id]);
    }
    #[Test]
    public function publication_refresh_filters_links_deduplicates_and_preserves_answers(): void
    {
        $group = $this->panel->group;
        $article = $group->publications()->create(['source' => 'pmid', 'identifier' => '101', 'meta' => ['title' => 'Article', 'pmcid' => ['id' => 'PMC101']]]);
        $duplicate = $group->publications()->create(['source' => 'pmcid', 'identifier' => 'PMC101', 'meta' => ['title' => 'Article']]);
        $preprint = $group->publications()->create(['source' => 'doi', 'identifier' => '10.1/preprint', 'pub_type' => 'preprint', 'meta' => ['title' => 'Preprint']]);
        Group::factory()->gcep()->create()->publications()->create(['source' => 'pmid', 'identifier' => '999', 'meta' => ['title' => 'Other EP']]);
        $data = $this->start();
        $this->assertCount(2, $data['answers']['publications']);
        $answers = $data['answers'];
        $answers['public_text'] = 'Keep this text';
        $answers['publications'][0]['pmc_compliant'] = 'yes';
        $answers['publications'][1]['pmc_compliant'] = 'no';
        $answers['publications_acknowledged'] = true;
        $this->putJson($this->url, ['version' => 1, 'answers' => $answers])->assertOk();
        $preprint->forceFill(['published_publication_id' => $article->id])->save();
        $refresh = $this->postJson($this->url.'/publications/refresh', ['version' => 2] + $answers)->assertOk()
            ->assertJsonCount(1, 'data.answers.publications')->assertJsonPath('data.answers.publications.0.pmc_compliant', 'yes')
            ->assertJsonPath('data.answers.publications_acknowledged', false)->assertJsonPath('data.answers.public_text', 'Keep this text')->json('data');
        $this->assertSame($article->id, $preprint->fresh()->published_publication_id);
        $this->assertSame(3, $group->publications()->count());
        $unchanged = $this->postJson($this->url.'/publications/refresh', ['version' => 3, 'publications' => $refresh['answers']['publications'], 'publications_acknowledged' => true])
            ->assertOk()->assertJsonPath('data.answers.publications_acknowledged', true)->json('data');
        $preprint->forceFill(['published_publication_id' => null])->save();
        $this->postJson($this->url.'/publications/refresh', ['version' => 4] + $unchanged['answers'])->assertOk()
            ->assertJsonCount(2, 'data.answers.publications')->assertJsonPath('data.answers.publications.1.pmc_compliant', 'no')
            ->assertJsonPath('data.answers.publications_acknowledged', false);
        $latest = $this->getJson($this->url)->json('data');
        $article->delete();
        $this->postJson($this->url.'/publications/refresh', ['version' => 5] + $latest['answers'])->assertOk()
            ->assertJsonPath('data.answers.publications.0.publication_id', $duplicate->uuid)
            ->assertJsonPath('data.answers.publications.0.pmc_compliant', 'yes');
    }

    #[Test]
    public function submission_rechecks_publications_and_freezes_the_final_snapshot(): void
    {
        $data = $this->start();
        $answers = $this->completeAnswers($data);
        $this->putJson($this->url, ['version' => 1, 'answers' => $answers])->assertOk();
        $this->postJson($this->url.'/documents', ['version' => 2, 'file' => UploadedFile::fake()->create('report.pdf', 10, 'application/pdf')])->assertOk();
        $publication = $this->panel->group->publications()->create(['source' => 'pmid', 'identifier' => '202', 'meta' => ['title' => 'New article']]);
        $updated = $this->postJson($this->url.'/submit', ['version' => 3])->assertUnprocessable()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.answers.publications_acknowledged', false)->json('data');
        $updated['answers']['publications_acknowledged'] = true;
        $this->putJson($this->url, ['version' => 4, 'answers' => $updated['answers']])->assertOk();
        $snapshot = $this->postJson($this->url.'/submit', ['version' => 5])->assertOk()->json('data.answers');
        $publication->update(['meta' => ['title' => 'Changed later']]);
        $this->postJson($this->url.'/publications/refresh', ['version' => 6] + $snapshot)->assertForbidden();
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.answers', $snapshot);
    }

    #[Test]
    public function submission_captures_actual_group_summaries_without_changing_groups(): void
    {
        $data = $this->start();
        $answers = $this->completeAnswers($data);
        $answers['group_name'] = 'Legacy request name';
        $answers['parent_group_id'] = null;
        $this->putJson($this->url, ['version' => 1, 'answers' => $answers])->assertOk();
        $parent = Group::factory()->cdwg()->create();
        $group = $this->panel->group;
        $receiver = Group::findOrFail($answers['receiving_group_id']);
        $group->update(['parent_id' => $parent->id]);
        $receiver->update(['parent_id' => $parent->id]);
        $this->postJson($this->url.'/documents', ['version' => 2, 'file' => UploadedFile::fake()->create('report.pdf', 10, 'application/pdf')])->assertOk();
        $snapshot = $this->postJson($this->url.'/submit', ['version' => 3])->assertOk()
            ->assertJsonPath('data.answers.group_name', $group->display_name)
            ->assertJsonPath('data.answers.parent_name', $parent->display_name)
            ->assertJsonPath('data.answers.receiving_parent_name', $parent->display_name)
            ->assertJsonPath('data.answers.parent_type', 'cdwg')->json('data.answers');
        $this->assertSame($parent->id, $group->fresh()->parent_id);
        $this->assertSame($parent->id, $receiver->fresh()->parent_id);
        $group->update(['parent_id' => null]);
        $receiver->update(['parent_id' => null]);
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.answers', $snapshot);
    }

    #[Test]
    public function nonmember_permissions_do_not_grant_request_or_tab_access(): void
    {
        $this->start();
        $user = $this->setupUserWithPerson();
        $user->givePermissionTo(['groups-manage', 'ep-applications-manage', 'ep-applications-comment', 'ep-applications-approve']);
        Sanctum::actingAs($user);
        $this->getJson($this->url)->assertForbidden();
        $this->postJson($this->url.'/publications/refresh', ['version' => 1, 'publications' => []])->assertForbidden();
        $request = request();
        $data = (new \App\Modules\Group\Http\Resources\GroupResource($this->panel->group))->toArray($request);
        $this->assertFalse($data['can_view_inactivation_request']);
        $member = GroupMember::factory()->create(['group_id' => $this->panel->group_id, 'person_id' => $user->person->id]);
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.can_edit', false);
        $member->update(['end_date' => now()]);
        $this->getJson($this->url)->assertForbidden();
    }

    #[Test]
    public function rich_text_optional_contacts_and_runtime_upload_limit_survive_saving(): void
    {
        $data = $this->start();
        $answers = $data['answers'];
        $answers['public_text'] = '**Completed** scope with [details](https://example.org).';
        $answers['materials_access'] = '- Notes\n- Recordings';
        $answers['continuing_members'] = [['name' => 'External Contact', 'email' => 'contact@example.org']];
        $saved = $this->putJson($this->url, ['version' => 1, 'answers' => $answers])->assertOk()->json('data');
        $this->assertStringContainsString('**Completed**', $saved['answers']['public_text']);
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.answers', $saved['answers']);
        $limit = $data['upload_max_kb'];
        $this->postJson($this->url.'/documents', ['version' => 2, 'file' => UploadedFile::fake()->create('large.pdf', $limit + 1, 'application/pdf')])->assertUnprocessable();
        $this->postJson($this->url.'/documents', ['version' => 2, 'file' => UploadedFile::fake()->create('allowed.pdf', $limit, 'application/pdf')])->assertOk();
    }

    #[Test]
    public function both_parent_fields_use_applicable_relationships_for_every_ep_type(): void
    {
        $this->actor->assignRole('super-user');
        foreach (['gcep' => 'cdwg', 'vcep' => 'cdwg', 'scvcep' => 'sccdwg'] as $type => $parentType) {
            foreach ([$parentType, 'wg', null] as $assignedType) {
                $parent = $assignedType ? Group::factory()->create(['group_type_id' => config("groups.types.$assignedType.id")]) : null;
                $expected = $assignedType === $parentType ? $parent->display_name : null;
                $attributes = ['group_type_id' => config("groups.types.$type.id"), 'parent_id' => $parent?->id, 'group_status_id' => config('groups.statuses.active.id')];
                $group = Group::factory()->create($attributes);
                $receiver = Group::factory()->create($attributes);
                $url = '/api/groups/'.$group->uuid.'/inactivation-request';
                $data = $this->postJson($url)->assertSuccessful()->assertJsonPath('data.answers.parent_name', $expected)
                    ->assertJsonPath('data.group_summary.parent_name', $expected)
                    ->assertJsonPath('data.group_summary.parent_type', $parentType)
                    ->assertJsonPath('data.answers.parent_group_id', $assignedType === $parentType ? $parent->id : null)->json('data');
                $receivers = $this->getJson($url.'/options')->assertOk()->json('receiving_groups');
                $option = collect($receivers)->firstWhere('id', $receiver->id);
                $this->assertSame($expected, $option['parent_name']);
                $this->assertSame($parentType, $option['parent_type']);
                $this->assertSame($assignedType === $parentType ? $parent->id : null, $option['parent_group_id']);
                $answers = $data['answers'];
                $answers['parent_name'] = 'Forged parent';
                $answers['receiving_parent_name'] = 'Forged receiving parent';
                $answers['receiving_group_id'] = $receiver->id;
                $answers['receiving_parent_group_id'] = $assignedType === $parentType ? $parent->id : null;
                $answers['transfer_planned'] = 'yes';
                $answers['materials_access'] = 'Keep these draft notes.';
                $this->putJson($url, ['version' => 1, 'answers' => $answers])->assertOk()
                    ->assertJsonPath('data.answers.parent_name', $expected)
                    ->assertJsonPath('data.answers.receiving_parent_name', $expected)
                    ->assertJsonPath('data.receiving_summary.parent_name', $expected)
                    ->assertJsonPath('data.receiving_summary.parent_type', $parentType)
                    ->assertJsonPath('data.answers.materials_access', 'Keep these draft notes.');
                $stored = ExpertPanelInactivationRequest::where('group_id', $group->id)->first()->answers;
                $this->assertSame($expected, $stored['parent_name']);
                $this->assertSame($expected, $stored['receiving_parent_name']);
                $this->assertSame($parent?->id, $group->fresh()->parent_id);
                $this->assertSame($parent?->id, $receiver->fresh()->parent_id);
            }
        }
    }

    #[Test]
    public function legacy_parent_names_are_preserved_without_rewriting_drafts_or_submitted_snapshots(): void
    {
        $data = $this->start();
        $receiver = Group::factory()->gcep()->create();
        $item = ExpertPanelInactivationRequest::first();
        $answers = array_replace($data['answers'], ['parent_name' => 'Old parent', 'receiving_parent_name' => 'Old receiver parent', 'receiving_group_id' => $receiver->id, 'materials_access' => 'Existing notes']);
        $item->update(['answers' => $answers]);
        $parent = Group::factory()->cdwg()->create();
        $this->panel->group->update(['parent_id' => $parent->id]);
        $receiver->update(['parent_id' => $parent->id]);
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.answers.parent_name', 'Old parent')
            ->assertJsonPath('data.answers.receiving_parent_name', 'Old receiver parent')
            ->assertJsonPath('data.group_summary.parent_name', $parent->display_name)
            ->assertJsonPath('data.receiving_summary.parent_name', $parent->display_name)
            ->assertJsonPath('data.answers.materials_access', 'Existing notes');
        $this->assertSame($answers, $item->fresh()->answers);
        foreach (['submitted', 'approved'] as $status) {
            $item->update(['status' => $status]);
            $this->getJson($this->url)->assertOk()->assertJsonPath('data.answers', $answers)->assertJsonPath('data.group_summary', null)->assertJsonPath('data.receiving_summary', null);
        }
    }

    #[Test]
    public function parent_choices_persist_validate_types_and_never_change_group_relationships(): void
    {
        $this->actor->assignRole('super-user');
        foreach (['gcep' => 'cdwg', 'vcep' => 'cdwg', 'scvcep' => 'sccdwg'] as $type => $parentType) {
            $original = Group::factory()->create(['group_type_id' => config("groups.types.$parentType.id")]);
            $chosen = Group::factory()->create(['group_type_id' => $original->group_type_id]);
            $wrong = Group::factory()->create(['group_type_id' => config('groups.types.'.($parentType === 'cdwg' ? 'sccdwg' : 'cdwg').'.id')]);
            $attrs = ['group_type_id' => config("groups.types.$type.id"), 'parent_id' => $original->id, 'group_status_id' => config('groups.statuses.active.id')];
            $group = Group::factory()->create($attrs);
            $receiver = Group::factory()->create($attrs);
            $url = '/api/groups/'.$group->uuid.'/inactivation-request';
            $answers = $this->postJson($url)->assertSuccessful()->assertJsonPath('data.answers.parent_group_id', $original->id)->json('data.answers');
            $answers['parent_group_id'] = $chosen->id;
            $answers['parent_name'] = 'Spoofed';
            $answers['transfer_planned'] = 'yes';
            $answers['receiving_group_id'] = $receiver->id;
            $answers['receiving_parent_group_id'] = $chosen->id;
            $saved = $this->putJson($url, ['version' => 1, 'answers' => $answers])->assertOk()
                ->assertJsonPath('data.answers.parent_name', $chosen->display_name)
                ->assertJsonPath('data.answers.receiving_parent_name', $chosen->display_name)->json('data.answers');
            $this->getJson($url)->assertOk()->assertJsonPath('data.answers', $saved);
            $this->assertSame($original->id, $group->fresh()->parent_id);
            $this->assertSame($original->id, $receiver->fresh()->parent_id);
            $invalid = array_replace($saved, ['parent_group_id' => $wrong->id, 'receiving_parent_group_id' => $wrong->id]);
            $this->putJson($url, ['version' => 2, 'answers' => $invalid])->assertUnprocessable()->assertJsonValidationErrors(['parent_group_id', 'receiving_parent_group_id']);
            $saved['parent_group_id'] = null;
            $saved['receiving_parent_group_id'] = null;
            $this->putJson($url, ['version' => 2, 'answers' => $saved])->assertOk()->assertJsonPath('data.answers.parent_name', null)->assertJsonPath('data.answers.receiving_parent_name', null);
            $this->getJson($url)->assertOk()->assertJsonPath('data.answers.parent_group_id', null)->assertJsonPath('data.answers.receiving_parent_group_id', null);
        }
    }

    #[Test]
    public function pmc_defaults_preserve_overrides_and_legacy_submitted_snapshots(): void
    {
        $cases = [
            ['pmcid', 'PMC123', [], 'yes'],
            ['pmid', '124', ['pmcid' => ['id' => 'PMC124']], 'yes'],
            ['pmid', '125', ['ids' => ['pmcid' => 'https://www.ncbi.nlm.nih.gov/pmc/articles/PMC125/']], 'yes'],
            ['pmid', '126', ['ids' => ['pmcid' => 'PMC126']], 'yes'],
            ['pmid', '127', ['ids' => ['pmcid' => 'not-a-pmcid']], 'no'],
            ['pmid', '128', [], 'no'],
        ];
        $records = [];
        foreach ($cases as [$source, $identifier, $meta]) $records[] = $this->panel->group->publications()->create(compact('source', 'identifier', 'meta'));
        $data = $this->start();
        $this->assertSame(array_column($cases, 3), array_column($data['answers']['publications'], 'pmc_compliant'));
        $answers = $data['answers'];
        $answers['publications'][0]['pmc_compliant'] = 'no';
        $answers['publications'][5]['pmc_compliant'] = 'yes';
        $answers['publications_acknowledged'] = true;
        $saved = $this->putJson($this->url, ['version' => 1, 'answers' => $answers])->assertOk()->json('data.answers');
        $this->postJson($this->url.'/publications/refresh', ['version' => 2] + $saved)->assertOk()
            ->assertJsonPath('data.answers.publications.0.pmc_compliant', 'no')
            ->assertJsonPath('data.answers.publications.5.pmc_compliant', 'yes')
            ->assertJsonPath('data.answers.publications_acknowledged', true);
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.answers', $saved);
        $item = ExpertPanelInactivationRequest::first();
        $legacy = $saved;
        $legacy['publications'][0]['pmc_compliant'] = 'unknown';
        $legacy['publications'][4]['pmc_compliant'] = 'unknown';
        $item->update(['answers' => $legacy]);
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.answers.publications.0.pmc_compliant', 'yes')
            ->assertJsonPath('data.answers.publications.4.pmc_compliant', 'no')->assertJsonPath('data.answers.publications_acknowledged', true);
        $this->assertSame($legacy, $item->fresh()->answers);
        $normalized = $this->putJson($this->url, ['version' => 3, 'answers' => $legacy])->assertOk()->json('data.answers');
        $this->assertSame('yes', $normalized['publications'][0]['pmc_compliant']);
        $item->refresh()->update(['status' => 'submitted', 'answers' => $legacy]);
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.answers', $legacy);
        foreach ($records as $index => $record) $this->assertSame($cases[$index][2], $record->fresh()->meta);
    }

}
