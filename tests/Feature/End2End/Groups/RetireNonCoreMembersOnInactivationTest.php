<?php

namespace Tests\Feature\End2End\Groups;

use Tests\TestCase;
use App\Modules\Group\Models\Group;
use App\Modules\Group\Models\GroupStatus;
use App\Modules\Person\Models\Person;
use App\Modules\Group\Actions\MemberAdd;
use App\Modules\Group\Actions\GroupStatusUpdate;
use App\Modules\Group\Actions\GroupAttributesUpdate;
use App\Modules\Group\Events\MemberRetired;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;

class RetireNonCoreMembersOnInactivationTest extends TestCase
{
    use RefreshDatabase;

    public function setup(): void
    {
        parent::setup();
        $this->setupForGroupTest();
        $this->setupRoles(['grant-liaison', 'chair', 'expert'], 'group');
        $this->group = Group::factory()->create(['group_status_id' => config('groups.statuses.active.id')]);

        $this->coordinator = $this->addMember('coordinator');
        $this->liaison = $this->addMember('grant-liaison');
        $this->chair = $this->addMember('chair');
        $this->expert = $this->addMember('expert');
        $this->noRole = $this->addMember();
    }

    #[Test]
    public function retires_members_without_keep_roles_when_group_inactivated()
    {
        Event::fake([MemberRetired::class]);

        $this->setStatus('inactive');

        foreach ([$this->coordinator, $this->liaison] as $kept) {
            $this->assertNull($kept->fresh()->end_date);
        }
        foreach ([$this->chair, $this->expert, $this->noRole] as $retired) {
            $this->assertNotNull($retired->fresh()->end_date);
            $this->assertStringContainsString('group status changed to Inactive', $retired->fresh()->notes);
        }
        Event::assertDispatchedTimes(MemberRetired::class, 3);
    }

    #[Test]
    public function reason_names_retired_status()
    {
        $this->setStatus('retired');

        $this->assertStringContainsString('group status changed to Retired', $this->expert->fresh()->notes);
    }

    #[Test]
    public function retires_members_when_status_changed_via_attributes_update()
    {
        app(GroupAttributesUpdate::class)->handle($this->group->fresh(), [
            'name' => 'Renamed',
            'group_status_id' => config('groups.statuses.retired.id'),
        ]);

        $this->assertNotNull($this->expert->fresh()->end_date);
        $this->assertNull($this->coordinator->fresh()->end_date);
        $this->assertEquals('Renamed', $this->group->fresh()->name);
    }

    #[Test]
    public function attributes_update_saves_nothing_when_status_change_refused()
    {
        config(['groups.keep_roles_on_inactivation' => []]);

        try {
            app(GroupAttributesUpdate::class)->handle($this->group->fresh(), [
                'name' => 'Renamed',
                'group_status_id' => config('groups.statuses.inactive.id'),
            ]);
            $this->fail('Expected ValidationException');
        } catch (ValidationException $e) {
        }

        $this->assertNotEquals('Renamed', $this->group->fresh()->name);
        $this->assertEquals(config('groups.statuses.active.id'), $this->group->fresh()->group_status_id);
    }

    #[Test]
    public function does_not_retire_members_when_group_set_to_applying()
    {
        $this->setStatus('applying');

        $this->assertNull($this->expert->fresh()->end_date);
    }

    #[Test]
    public function refuses_status_change_when_keep_roles_empty()
    {
        config(['groups.keep_roles_on_inactivation' => []]);
        Log::spy();

        try {
            $this->setStatus('inactive');
            $this->fail('Expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('group_status_id', $e->errors());
        }

        Log::shouldHaveReceived('error')->once();
        $this->assertEquals(config('groups.statuses.active.id'), $this->group->fresh()->group_status_id);
        $this->assertNull($this->expert->fresh()->end_date);
    }

    #[Test]
    public function refuses_status_change_when_keep_role_not_found()
    {
        config(['groups.keep_roles_on_inactivation' => ['coordinator', 'grant-liason']]);

        $this->expectException(ValidationException::class);
        $this->setStatus('inactive');
    }

    private function addMember(?string $role = null)
    {
        $member = app(MemberAdd::class)->handle($this->group, Person::factory()->create());
        if ($role) {
            $member->assignRole($role);
        }
        return $member;
    }

    private function setStatus(string $name): void
    {
        app(GroupStatusUpdate::class)->handle(
            $this->group->fresh(),
            GroupStatus::find(config("groups.statuses.$name.id"))
        );
    }
}
