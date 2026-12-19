<?php

namespace Tests\Feature;

use App\Modules\Group\Models\GroupMember;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use phpseclib3\Crypt\RSA;
use Tests\CreatesApplication;

class ClingenPersonEndpointTest extends TestCase
{
    use CreatesApplication;

    private const PERSON_UUID = 'e9aa0b35-39b0-4ca5-8656-3104b8b8eb41';
    private const GROUP_UUID = '8ae07de4-ed79-47e5-a8a1-7f90459f0694';

    protected function setUp(): void
    {
        parent::setUp();

        // Deliberately avoid RefreshDatabase: no application migrations are run.
        config([
            'database.default' => 'clingen_test',
            'database.connections.clingen_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
            ],
            'passport.connection' => 'clingen_test',
            'cache.default' => 'array',
        ]);

        $key = RSA::createKey(2048);
        config([
            'passport.private_key' => (string) $key,
            'passport.public_key' => (string) $key->getPublicKey(),
        ]);

        // Minimal relational fixtures, including the existing legacy OAuth schema.
        $tables = [
            'oauth_clients' => 'id varchar(36) primary key, user_id integer null, name text, secret varchar(100), provider text null, redirect text, personal_access_client boolean, password_client boolean, revoked boolean, created_at datetime, updated_at datetime',
            'oauth_access_tokens' => 'id varchar(100) primary key, user_id integer null, client_id varchar(36), name text null, scopes text, revoked boolean, created_at datetime, updated_at datetime, expires_at datetime',
            'people' => 'id integer primary key, uuid text, first_name text, last_name text, email text, institution_id integer null, deleted_at datetime null, biography text null, clerk_user_id text null',
            'institutions' => 'id integer primary key, name text, deleted_at datetime null',
            'credentials' => 'id integer primary key, name text',
            'credential_person' => 'person_id integer, credential_id integer, sort_order integer',
            'groups' => 'id integer primary key, uuid text, name text, group_type_id integer, group_status_id integer null, deleted_at datetime null',
            'group_types' => 'id integer primary key, name text',
            'group_statuses' => 'id integer primary key, name text',
            'expert_panels' => 'id integer primary key, group_id integer, affiliation_id text null, deleted_at datetime null',
            'group_members' => 'id integer primary key, person_id integer, group_id integer, start_date datetime null, end_date datetime null, deleted_at datetime null, notes text null',
            'roles' => 'id integer primary key, name text, guard_name text, scope text',
            'model_has_roles' => 'role_id integer, model_id integer, model_type text',
        ];

        foreach ($tables as $table => $columns) {
            DB::statement("create table $table ($columns)");
        }

        DB::table('people')->insert([
            'id' => 1, 'uuid' => self::PERSON_UUID,
            'first_name' => 'Alex', 'last_name' => 'Smith', 'email' => 'alex@example.test',
            'biography' => 'Private biography', 'clerk_user_id' => 'private-clerk-id',
        ]);

        DB::table('groups')->insert(['id' => 1, 'uuid' => self::GROUP_UUID, 'name' => 'Panel', 'group_type_id' => 1]);
        DB::table('group_members')->insert([
            'id' => 1, 'person_id' => 1, 'group_id' => 1, 'start_date' => '2020-01-01',
        ]);
        DB::table('roles')->insert(['id' => 1, 'name' => 'biocurator', 'guard_name' => 'web', 'scope' => 'group']);
        DB::table('model_has_roles')->insert([
            'role_id' => 1, 'model_id' => 1, 'model_type' => (new GroupMember)->getMorphClass(),
        ]);
    }

    public function test_real_token_issuance_and_explicit_resource_response(): void
    {
        $this->withToken($this->token())->getJson($this->endpoint())->assertOk()
            ->assertExactJson(['data' => [
                'uuid' => self::PERSON_UUID, 'first_name' => 'Alex', 'last_name' => 'Smith',
                'email' => 'alex@example.test', 'institution' => null, 'credentials' => [],
                'memberships' => [[
                    'status' => 'active', 'start_date' => '2020-01-01', 'end_date' => null,
                    'group' => ['uuid' => self::GROUP_UUID, 'name' => 'Panel', 'type' => null, 'affiliation_id' => null],
                    'roles' => ['biocurator'],
                ]],
            ]])
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_resource_includes_only_approved_profile_and_membership_fields(): void
    {
        DB::table('institutions')->insert(['id' => 1, 'name' => 'Example University']);
        DB::table('people')->where('id', 1)->update(['institution_id' => 1]);
        DB::table('credentials')->insert([['id' => 1, 'name' => 'MD'], ['id' => 2, 'name' => 'PhD']]);
        DB::table('credential_person')->insert([
            ['person_id' => 1, 'credential_id' => 1, 'sort_order' => 2],
            ['person_id' => 1, 'credential_id' => 2, 'sort_order' => 1],
        ]);
        DB::table('group_types')->insert(['id' => 1, 'name' => 'vcep']);
        DB::table('expert_panels')->insert(['id' => 1, 'group_id' => 1, 'affiliation_id' => '50001']);
        DB::table('group_members')->update(['notes' => 'Private notes']);
        DB::table('roles')->insert(['id' => 2, 'name' => 'chair', 'guard_name' => 'web', 'scope' => 'group']);
        DB::table('model_has_roles')->insert([
            'role_id' => 2, 'model_id' => 1, 'model_type' => (new GroupMember)->getMorphClass(),
        ]);

        $this->withToken($this->token())->getJson($this->endpoint())->assertOk()->assertExactJson(['data' => [
            'uuid' => self::PERSON_UUID, 'first_name' => 'Alex', 'last_name' => 'Smith',
            'email' => 'alex@example.test', 'institution' => 'Example University', 'credentials' => ['PhD', 'MD'],
            'memberships' => [[
                'status' => 'active', 'start_date' => '2020-01-01', 'end_date' => null,
                'group' => ['uuid' => self::GROUP_UUID, 'name' => 'Panel', 'type' => 'vcep', 'affiliation_id' => '50001'],
                'roles' => ['biocurator', 'chair'],
            ]],
        ]]);
    }

    public function test_missing_and_invalid_tokens_are_rejected_before_binding(): void
    {
        $this->getJson($this->endpoint())->assertUnauthorized();
        $this->getJson('/api/clingen/v1/people/unknown')->assertUnauthorized();
        $this->withToken('invalid')->getJson($this->endpoint())->assertUnauthorized();
        $this->get($this->endpoint())->assertUnauthorized()->assertHeader('Content-Type', 'application/json');
    }

    public function test_scope_is_required_and_not_defaulted(): void
    {
        $this->withToken($this->token(''))->getJson($this->endpoint())->assertForbidden();
    }

    public function test_wildcard_alone_cannot_replace_explicit_scope(): void
    {
        $this->withToken($this->token('*'))->getJson($this->endpoint())->assertForbidden();
        $this->withToken($this->token('* clingen-people-read'))->getJson($this->endpoint())->assertOk();
    }

    public function test_unrelated_scope_does_not_authorize_details(): void
    {
        Passport::tokensCan([
            'clingen-people-read' => 'Read Person Details',
            'unrelated-read' => 'Read unrelated data',
        ]);
        $this->withToken($this->token('unrelated-read'))->getJson($this->endpoint())->assertForbidden();
    }

    public function test_revoked_token_is_rejected(): void
    {
        $token = $this->token();
        DB::table('oauth_access_tokens')->update(['revoked' => true]);
        $this->withToken($token)->getJson($this->endpoint())->assertUnauthorized();
    }

    public function test_revoked_client_is_rejected_for_existing_token(): void
    {
        $token = $this->token();
        DB::table('oauth_clients')->update(['revoked' => true]);
        $this->withToken($token)->getJson($this->endpoint())->assertUnauthorized();
    }

    public function test_expired_signed_token_is_rejected(): void
    {
        Passport::clientCredentialsTokensExpireIn(new \DateInterval('PT0S'));
        $token = $this->token();
        $this->withToken($token)->getJson($this->endpoint())->assertUnauthorized();
    }

    public function test_valid_signature_with_user_subject_is_not_client_credentials(): void
    {
        $jwt = \Lcobucci\JWT\Configuration::forAsymmetricSigner(
            new \Lcobucci\JWT\Signer\Rsa\Sha256,
            \Lcobucci\JWT\Signer\Key\InMemory::plainText(config('passport.private_key')),
            \Lcobucci\JWT\Signer\Key\InMemory::plainText(config('passport.public_key')),
        );
        $claims = $jwt->parser()->parse($this->token())->claims();
        $token = $jwt->builder()
            ->permittedFor($claims->get('aud')[0])
            ->identifiedBy($claims->get('jti'))
            ->issuedAt($claims->get('iat'))
            ->canOnlyBeUsedAfter($claims->get('nbf'))
            ->expiresAt($claims->get('exp'))
            ->relatedTo('42')
            ->withClaim('scopes', ['clingen-people-read'])
            ->getToken($jwt->signer(), $jwt->signingKey())->toString();

        $this->withToken($token)->getJson($this->endpoint())->assertUnauthorized();
    }

    public function test_unknown_deleted_and_numeric_person_identifiers_are_not_found(): void
    {
        $this->withToken($this->token())->getJson('/api/clingen/v1/people/unknown')->assertNotFound();
        $this->getJson('/api/clingen/v1/people/1')->assertNotFound();
        DB::table('people')->where('id', 1)->update(['deleted_at' => now()]);
        $this->getJson($this->endpoint())->assertNotFound();
    }

    public function test_active_members_are_eligible_regardless_of_role_or_no_role(): void
    {
        $this->withToken($this->token());
        foreach (['biocurator', 'chair', 'coordinator', 'expert', 'biocurator-trainer'] as $role) {
            DB::table('roles')->update(['name' => $role]);
            $this->getJson($this->endpoint())->assertOk()->assertJsonPath('data.memberships.0.roles', [$role]);
        }
        DB::table('model_has_roles')->delete();
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('data.memberships.0.roles', []);
    }

    public function test_membership_lifecycle_fails_closed(): void
    {
        $this->withToken($this->token());
        foreach ([
            ['start_date' => null],
            ['start_date' => today()->addDay()->toDateString()],
            ['end_date' => today()->subDay()->toDateString()],
            ['end_date' => today()->toDateString()],
            // GPM treats any non-null end date as retired, even a future date.
            ['end_date' => today()->addDay()->toDateString()],
            ['deleted_at' => now()],
        ] as $change) {
            DB::table('group_members')->where('id', 1)->update(array_merge([
                'start_date' => '2020-01-01', 'end_date' => null, 'deleted_at' => null,
            ], $change));
            $this->getJson($this->endpoint())->assertNotFound();
        }
        DB::table('group_members')->update(['deleted_at' => null, 'start_date' => today()->toDateString()]);
        $this->getJson($this->endpoint())->assertOk();
        DB::table('groups')->update(['deleted_at' => now()]);
        $this->getJson($this->endpoint())->assertNotFound();
    }

    public function test_active_membership_without_roles_qualifies_but_history_is_not_disclosed(): void
    {
        DB::table('group_members')->where('id', 1)->update(['end_date' => '2021-01-01']);
        DB::table('group_members')->insert([
            'id' => 2, 'person_id' => 1, 'group_id' => 1, 'start_date' => '2020-01-01',
        ]);
        $this->withToken($this->token())->getJson($this->endpoint())->assertOk()
            ->assertJsonCount(1, 'data.memberships')->assertJsonPath('data.memberships.0.roles', []);
    }

    public function test_multiple_memberships_exclude_inactive_deleted_and_missing_groups(): void
    {
        DB::table('groups')->insert(['id' => 2, 'uuid' => 'deleted-group', 'name' => 'Deleted', 'deleted_at' => now()]);
        foreach ([
            [2, 1, '2021-01-01', null, null], // Second eligible membership.
            [3, 1, '2020-01-01', '2021-01-01', null],
            [4, 1, '2020-01-01', today()->addDay()->toDateString(), null],
            [5, 1, today()->addDay()->toDateString(), null, null],
            [6, 1, null, null, null],
            [7, 1, '2020-01-01', null, now()],
            [8, 2, '2020-01-01', null, null],
            [9, 999, '2020-01-01', null, null],
        ] as [$id, $groupId, $startDate, $endDate, $deletedAt]) {
            DB::table('group_members')->insert([
                'id' => $id, 'person_id' => 1, 'group_id' => $groupId,
                'start_date' => $startDate, 'end_date' => $endDate, 'deleted_at' => $deletedAt,
            ]);
        }
        $this->withToken($this->token())->getJson($this->endpoint())->assertOk()
            ->assertJsonCount(2, 'data.memberships')
            ->assertJsonPath('data.memberships.0.start_date', '2020-01-01')
            ->assertJsonPath('data.memberships.1.start_date', '2021-01-01');
        DB::table('group_members')->whereIn('id', [1, 2])->delete();
        $this->getJson($this->endpoint())->assertNotFound();
    }

    public function test_person_without_any_membership_is_not_disclosed(): void
    {
        DB::table('group_members')->delete();
        $this->withToken($this->token())->getJson($this->endpoint())->assertNotFound();
    }

    public function test_sanctum_still_works_but_cannot_authorize_people_api(): void
    {
        $user = new \App\Modules\User\Models\User;
        $user->forceFill(['id' => 42, 'name' => 'Test user', 'email' => 'user@example.test']);
        \Illuminate\Support\Facades\Route::middleware('auth:sanctum')->get('/sanctum-regression',
            fn (\Illuminate\Http\Request $request) => response()->json(['id' => $request->user()->id]));
        $this->actingAs($user, 'web')->getJson('/sanctum-regression')->assertOk()->assertJsonPath('id', 42);
        $this->getJson('/api/authenticated')->assertOk();
        $this->getJson($this->endpoint())->assertUnauthorized();
        \Laravel\Sanctum\Sanctum::actingAs($user, ['*']);
        $this->getJson('/sanctum-regression')->assertOk();
        $this->getJson($this->endpoint())->assertUnauthorized();
        $this->withToken($this->token())->getJson($this->endpoint())->assertOk();
    }

    private function token(string $scope = 'clingen-people-read'): string
    {
        $client = app(ClientRepository::class)->createClientCredentialsGrantClient('Test GT');
        $this->assertTrue(\Illuminate\Support\Str::isUuid($client->id));

        // Real OAuth issuance, signature checking, expiry, revocation and scopes.
        return $this->postJson('/oauth/token', [
            'grant_type' => 'client_credentials', 'client_id' => $client->id,
            'client_secret' => $client->plainSecret, 'scope' => $scope,
        ])->assertOk()->json('access_token');
    }

    private function endpoint(): string
    {
        return '/api/clingen/v1/people/'.self::PERSON_UUID;
    }
}

