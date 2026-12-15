<?php

namespace Tests\Feature;

use App\Modules\Group\Models\Group;
use App\Modules\User\Models\User;
use Illuminate\Foundation\Testing\TestCase;
use Tests\CreatesApplication;

class CoiCanonicalUrlTest extends TestCase
{
    use CreatesApplication;

    public function test_legacy_links_redirect_for_guests_and_authenticated_users(): void
    {
        $this->withoutVite();

        foreach ([false, true] as $authenticated) {
            if ($authenticated) {
                $this->actingAs(new User());
            }

            $this->get('/expert-panels/unused-slug/coi/test-code?source=email')
                ->assertStatus(301)
                ->assertRedirect(route('coi', ['code' => 'test-code']).'?source=email');

            $this->get('/coi/test-code')->assertOk()->assertViewIs('app');
        }
    }

    public function test_group_url_accessor_uses_the_canonical_route(): void
    {
        $group = new Group(['coi_code' => 'group-specific-code']);
        $this->assertSame(url('/coi/group-specific-code'), $group->coiUrl);
    }

    public function test_coi_api_still_requires_authentication(): void
    {
        $this->getJson('/api/coi/test-code/group')->assertUnauthorized();
        $this->postJson('/api/coi/test-code', [])->assertUnauthorized();
    }

    public function test_added_to_group_and_reminder_emails_use_canonical_group_links(): void
    {
        $group = (object) [
            'displayName' => 'Example panel', 'isEp' => true, 'hasCoordinator' => false,
            'coiUrl' => (new Group(['coi_code' => 'email-group-code']))->coiUrl,
        ];
        $notifiable = (object) [
            'invite' => null,
            'membershipsWithPendingCoi' => collect([(object) ['group' => $group]]),
        ];

        foreach (['email.added_to_group', 'email.coi_reminder'] as $template) {
            $html = view($template, compact('group', 'notifiable'))->render();
            $this->assertStringContainsString('href="'.url('/coi/email-group-code').'"', $html);
            $this->assertStringNotContainsString('/expert-panels/', $html);
        }
    }
}
