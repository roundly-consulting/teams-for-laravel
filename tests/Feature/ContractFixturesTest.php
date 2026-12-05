<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\PackageToolkit\Exceptions\InvalidConfigurationException;
use RoundlyConsulting\Teams\DataTransferObjects\CreateTeamData;
use RoundlyConsulting\Teams\Enums\JoinPolicy;
use RoundlyConsulting\Teams\Exceptions\InviteEmailMismatchException;
use RoundlyConsulting\Teams\Exceptions\InviteExhaustedException;
use RoundlyConsulting\Teams\Exceptions\InviteExpiredException;
use RoundlyConsulting\Teams\Exceptions\InviteNotFoundException;
use RoundlyConsulting\Teams\Exceptions\JoinRequestNotFoundException;
use RoundlyConsulting\Teams\Exceptions\JoinRequestNotPendingException;
use RoundlyConsulting\Teams\Exceptions\MemberNotFoundException;
use RoundlyConsulting\Teams\Exceptions\TeamContextException;
use RoundlyConsulting\Teams\Exceptions\TeamHierarchyException;
use RoundlyConsulting\Teams\Exceptions\TeamsException;
use RoundlyConsulting\Teams\Facades\Teams;
use RoundlyConsulting\Teams\Models\Invite;
use RoundlyConsulting\Teams\Models\JoinRequest;
use RoundlyConsulting\Teams\Models\Team;
use RoundlyConsulting\Teams\Scoping\ContextActor;
use RoundlyConsulting\Teams\Scoping\ContextSnapshot;
use RoundlyConsulting\Teams\Scoping\TeamContext;
use RoundlyConsulting\Teams\Support\TeamsConfig;
use RoundlyConsulting\Teams\Tests\User;

/*
 * The contract fixtures the Rust twin (teams-for-rust-laravel) copies byte-identical: the
 * package tables' SQLite schema, every error message in both languages, the hidden team
 * context, the stored team options, and the outcome of each membership, invite, join-request,
 * role, ownership and switching flow. Run with TEAMS_WRITE_CONTRACT=1 to rewrite them.
 */

function teamsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('TEAMS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function teamsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/**
 * The outcome of `$step`: its value, or the message it failed with (ids and codes masked).
 *
 * @return array<string, mixed>
 */
function teamsOutcome(Closure $step): array
{
    try {
        return ['ok' => $step()];
    } catch (TeamsException $exception) {
        // Keys and generated codes differ between runs and languages: only the message shape is pinned.
        $message = (string) preg_replace('/#[0-9A-Za-z-]+/', '#{id}', $exception->getMessage());

        return ['error' => (string) preg_replace('/"[A-Za-z0-9]{32}"/', '"{code}"', $message)];
    }
}

it('matches the schema contract fixture', function (): void {
    if (DB::connection()->getDriverName() !== 'sqlite' || strtolower(trim((string) config('teams.primary_key_type', 'bigint'))) !== 'bigint') {
        $this->markTestSkipped('The schema fixture is the SQLite dump on bigint team keys.');
    }

    $tables = ['teams', 'team_roles', 'team_invites', 'team_members', 'team_join_requests', 'team_role_overrides'];
    $schema = [];

    foreach ($tables as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));
        usort($foreignKeys, static fn (array $a, array $b): int => strcmp(implode(',', $a['columns']), implode(',', $b['columns'])));

        $schema[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    teamsContract('schema.sqlite.json', teamsContractJson($schema));
});

it('matches the messages contract fixture', function (): void {
    $team = (new Team)->forceFill(['id' => 7]);
    $invite = (new Invite)->forceFill(['id' => 12, 'code' => 'Xy7pQ2', 'email' => 'jane@acme.test']);
    $request = (new JoinRequest)->forceFill(['id' => 5]);

    $messages = [];

    foreach (['en', 'sk'] as $locale) {
        app()->setLocale($locale);

        $interval = static function (string $key, string $value): string {
            config([$key => $value]);

            try {
                TeamsConfig::inviteExpiresAfter();
                TeamsConfig::membersPruneAfter();
            } catch (InvalidConfigurationException $exception) {
                return $exception->getMessage();
            } finally {
                config([$key => null]);
            }

            return '';
        };

        $messages[$locale] = [
            'already_member' => TeamsException::alreadyMember($team)->getMessage(),
            'invite_expired' => InviteExpiredException::for($invite)->getMessage(),
            'invite_email_mismatch' => InviteEmailMismatchException::for($invite)->getMessage(),
            'invite_exhausted' => InviteExhaustedException::for($invite)->getMessage(),
            'invite_not_found' => InviteNotFoundException::forCode('Xy7pQ2')->getMessage(),
            'invite_team_missing' => InviteNotFoundException::teamMissing($invite)->getMessage(),
            'invite_unavailable' => InviteNotFoundException::unavailable($invite)->getMessage(),
            'invite_not_in_team' => InviteNotFoundException::inTeam($invite)->getMessage(),
            'join_request_not_pending' => JoinRequestNotPendingException::for($request)->getMessage(),
            'join_request_not_in_team' => JoinRequestNotFoundException::inTeam($request)->getMessage(),
            'member_not_found' => MemberNotFoundException::inTeam($team)->getMessage(),
            'join_policy_forbids_requests' => TeamsException::joinPolicyForbidsRequests()->getMessage(),
            'invalid_config_positive' => $interval('teams.invites.expires_after', '-1 day'),
            'invalid_config_non_negative' => $interval('teams.members.prune_after', 'soon'),
            'max_seats_reached_1' => TeamsException::maxSeatsReached(1)->getMessage(),
            'max_seats_reached_5' => TeamsException::maxSeatsReached(5)->getMessage(),
            'context_missing' => TeamContextException::missing()->getMessage(),
            'context_ambiguous' => TeamContextException::ambiguous()->getMessage(),
            'context_outside' => TeamContextException::outsideContext(9)->getMessage(),
            'context_not_accessible' => TeamContextException::notAccessible($team)->getMessage(),
            'context_no_user' => TeamContextException::noUser()->getMessage(),
            'context_unsaved_team' => TeamContextException::unsavedTeam()->getMessage(),
            'context_route_parameter' => TeamContextException::missingRouteParameter('company')->getMessage(),
            'context_switch_no_user' => TeamContextException::noUserToSwitch()->getMessage(),
            'context_revoked' => TeamContextException::revoked(7)->getMessage(),
            'context_actor_missing' => TeamContextException::actorMissing()->getMessage(),
            'start_dates_disabled' => TeamsException::startDatesDisabled()->getMessage(),
            'membership_window' => TeamsException::invalidMembershipWindow()->getMessage(),
            'nesting_disabled' => TeamHierarchyException::nestingDisabled()->getMessage(),
            'nesting_cycle' => TeamHierarchyException::cycle(7)->getMessage(),
            'nesting_too_deep_1' => TeamHierarchyException::tooDeep(1)->getMessage(),
            'nesting_too_deep_4' => TeamHierarchyException::tooDeep(4)->getMessage(),
            'unsafe_scoped_key' => TeamsException::unsafeScopedKey('files/../other')->getMessage(),
            'permissions_bridge_off' => TeamsException::permissionsBridgeOff()->getMessage(),
            'unique_in_team' => (string) trans('teams::validation.unique_in_team', ['attribute' => 'slug']),
        ];
    }

    app()->setLocale('en');

    teamsContract('messages.json', teamsContractJson($messages));
});

it('matches the hidden context contract fixture', function (): void {
    $context = app(TeamContext::class);
    $payloads = [];

    $context->restore(new ContextSnapshot([7], false));
    $payloads['one_team'] = Context::allHidden();

    $context->restore(new ContextSnapshot([7, 9], true, new ContextActor('user', 3)));
    $payloads['several_teams_with_actor'] = Context::allHidden();

    $context->restore(new ContextSnapshot([], true, new ContextActor('user', 3)));
    $payloads['empty_set'] = Context::allHidden();

    $context->clear();
    $payloads['cleared'] = Context::allHidden();

    teamsContract('context.json', teamsContractJson($payloads));
});

it('matches the options contract fixture', function (): void {
    $team = Teams::create(new CreateTeamData(name: 'Acme'));
    $settings = Teams::for($team)->settings();

    $defaults = [
        'join_policy' => $settings->joinPolicy()->value,
        'max_seats' => $settings->maxSeats(),
        'default_member_role' => $settings->defaultMemberRole(),
        'require_approval_to_join' => $settings->requireApprovalToJoin(),
    ];

    $settings->setJoinPolicy(JoinPolicy::InviteOnly)
        ->setMaxSeats(5)
        ->setDefaultMemberRole('editor')
        ->setRequireApprovalToJoin(true);

    $rows = DB::table('options')->orderBy('key')->get(['key', 'value'])
        ->map(static fn (object $row): array => ['key' => $row->key, 'value' => $row->value])
        ->all();

    $settings->setMaxSeats(null)->setDefaultMemberRole(null);

    teamsContract('options.json', teamsContractJson([
        'defaults' => $defaults,
        'stored' => $rows,
        'after_clearing' => DB::table('options')->orderBy('key')->pluck('key')->all(),
    ]));
});

it('matches the flows contract fixture', function (): void {
    $this->freezeSecond();

    $owner = User::create();
    $bob = User::create();
    $carol = User::create();
    $dave = User::create();
    $erin = User::create();
    $frank = User::create();
    $grace = User::create();
    $heidi = User::create();

    $role = static fn (Team $team, User $user): ?string => $team->findMember($user)?->role;

    $team = Teams::create(new CreateTeamData(name: 'Acme', owner: $owner));
    $handle = Teams::for($team);
    $flows = [];

    $flows['create'] = [
        'owner_role' => $role($team, $owner),
        'owned' => $team->isOwnedBy($owner),
        'members' => $handle->members()->all()->count(),
        'is_public' => $team->is_public,
    ];

    $single = $handle->invites()->create('user');
    $flows['invite'] = [
        'role' => $single->role,
        'uses' => $single->uses,
        'max_uses' => $single->max_uses,
        'code_length' => strlen($single->code),
        'email' => $single->email,
        'expires_in_seconds' => (int) now()->diffInSeconds($single->expires_at),
    ];

    $flows['accept_single_use'] = teamsOutcome(static function () use ($single, $bob, $role, $team): array {
        $member = Teams::invites()->accept($single, $bob);
        $single->refresh();

        return [
            'role' => $member->role,
            'linked_to_invite' => $member->accepted_invite_id === $single->id,
            'uses' => $single->uses,
            'trashed' => $single->trashed(),
            'bob_role' => $role($team, $bob),
        ];
    });
    $flows['accept_consumed'] = teamsOutcome(static fn (): string => (string) Teams::invites()->accept($single, $carol)->role);
    $flows['find_consumed_code'] = Teams::invites()->find($single->code) === null;

    $targeted = $handle->invites()->create('user', email: ' Jane@Acme.TEST ');
    $flows['targeted_email'] = $targeted->email;
    $flows['accept_wrong_email'] = teamsOutcome(static fn (): string => (string) Teams::invites()->accept($targeted, $dave, 'other@acme.test')->role);
    $flows['accept_no_email'] = teamsOutcome(static fn (): string => (string) Teams::invites()->accept($targeted, $dave)->role);
    $flows['accept_matching_email'] = teamsOutcome(static fn (): string => (string) Teams::invites()->accept($targeted, $dave, 'JANE@acme.test ')->role);

    $multi = $handle->invites()->create('admin', maxUses: 2);
    $flows['accept_as_active_member'] = teamsOutcome(static function () use ($multi, $bob): array {
        $member = Teams::invites()->accept($multi, $bob);
        $multi->refresh();

        return ['role' => $member->role, 'uses' => $multi->uses, 'remaining' => $multi->remainingSeats()];
    });

    $expired = $handle->invites()->create('user', expiresAt: now()->subSecond());
    $flows['accept_expired'] = teamsOutcome(static fn (): string => (string) Teams::invites()->accept($expired, $carol)->role);

    $revoked = $handle->invites()->create('user');
    $flows['revoke'] = $handle->invites()->revoke($revoked);
    $flows['accept_revoked'] = teamsOutcome(static fn (): string => (string) Teams::invites()->accept($revoked, $carol)->role);
    $flows['pending_invites'] = $handle->invites()->pending()->map(static fn (Invite $invite): string => $invite->role)->values()->all();

    $flows['change_role'] = teamsOutcome(static fn (): string => (string) $handle->members()->changeRole($bob, 'admin')->role);
    $flows['change_role_stranger'] = teamsOutcome(static fn (): string => (string) $handle->members()->changeRole($heidi, 'admin')->role);
    $flows['permissions'] = [
        'admin_has_anything' => $team->memberHasPermission($bob, 'posts.delete'),
        'user_has_nothing' => $team->memberHasPermission($dave, 'posts.delete'),
        'owner_role_unregistered' => $team->memberHasPermission($owner, 'posts.delete'),
        'bob_is_admin' => $team->memberHasRole($bob, 'admin'),
        'dave_is_admin' => $team->memberHasRole($dave, 'admin'),
    ];

    $handle->settings()->setMaxSeats(3);
    $flows['add_over_seat_cap'] = teamsOutcome(static fn (): string => (string) $handle->members()->add($erin, 'user')->role);
    $flows['re_add_within_cap'] = teamsOutcome(static fn (): string => (string) $handle->members()->add($bob, 'admin')->role);
    $handle->settings()->setMaxSeats(null);

    $pending = $handle->joinRequests()->open($erin, message: 'Hi');
    $flows['request_default_policy'] = ['status' => $pending->status->value, 'message' => $pending->message];
    $flows['request_again'] = $handle->joinRequests()->open($erin)->is($pending);
    $flows['approve'] = teamsOutcome(static function () use ($handle, $pending, $owner, $role, $team, $erin): array {
        $member = $handle->joinRequests()->approve($pending, $owner);
        $pending->refresh();

        return [
            'role' => $member->role,
            'status' => $pending->status->value,
            'responded' => $pending->responded_by_id === $owner->id,
            'erin_role' => $role($team, $erin),
        ];
    });
    $flows['approve_again'] = teamsOutcome(static fn (): string => (string) $handle->joinRequests()->approve($pending, $owner)->role);

    $handle->settings()->setJoinPolicy(JoinPolicy::Open);
    $flows['request_open_policy'] = teamsOutcome(static function () use ($handle, $frank, $role, $team): array {
        $request = $handle->joinRequests()->open($frank);

        return ['status' => $request->status->value, 'frank_role' => $role($team, $frank)];
    });
    $flows['request_open_policy_other_role'] = teamsOutcome(static function () use ($handle, $grace, $role, $team): array {
        $request = $handle->joinRequests()->open($grace, requestedRole: 'admin');

        return ['status' => $request->status->value, 'grace_role' => $role($team, $grace)];
    });
    $graceRequest = $handle->joinRequests()->pending()->first();
    $flows['deny'] = teamsOutcome(static fn (): string => $handle->joinRequests()->deny($graceRequest, $owner)->status->value);
    $flows['deny_again'] = teamsOutcome(static fn (): string => $handle->joinRequests()->deny($graceRequest, $owner)->status->value);

    $handle->settings()->setJoinPolicy(JoinPolicy::InviteOnly);
    $flows['request_invite_only'] = teamsOutcome(static fn (): string => $handle->joinRequests()->open($heidi)->status->value);
    $handle->settings()->setJoinPolicy(JoinPolicy::Request);
    $flows['request_as_member'] = teamsOutcome(static fn (): string => $handle->joinRequests()->open($bob)->status->value);

    $flows['remove'] = $handle->members()->remove($dave);
    $flows['remove_again'] = $handle->members()->remove($dave);
    $flows['revive'] = teamsOutcome(static function () use ($handle, $dave): array {
        $member = $handle->members()->add($dave, 'user', ['source' => 'revive']);

        return ['role' => $member->role, 'meta' => $member->meta->all(), 'trashed' => $member->trashed()];
    });

    $flows['transfer'] = teamsOutcome(static function () use ($handle, $team, $owner, $dave, $role): array {
        $handle->transferOwnershipTo($dave);
        $team->refresh();

        return [
            'previous_owner_role' => $role($team, $owner),
            'new_owner_role' => $role($team, $dave),
            'owned_by_new' => $team->isOwnedBy($dave),
        ];
    });

    $flows['switch_non_member'] = teamsOutcome(static function () use ($team, $heidi): bool {
        Teams::switchTo($team, $heidi);

        return true;
    });
    $flows['switch_member'] = teamsOutcome(static function () use ($team, $bob): array {
        Teams::switchTo($team, $bob);

        return ['current_is_team' => Teams::current()?->is($team) === true, 'multiple' => Teams::currentMany()->count()];
    });
    $other = Teams::create(new CreateTeamData(name: 'Globex'));
    $flows['set_many_with_outsider'] = teamsOutcome(static function () use ($team, $other, $bob): bool {
        Teams::setCurrentMany([$team, $other], $bob);

        return true;
    });
    $flows['context_after_refusal'] = Teams::current()?->is($team) === true;
    $flows['run_as'] = [
        'inside' => Teams::runAs($other, static fn (Team $inside): bool => Teams::current()?->is($inside) === true),
        'restored' => Teams::current()?->is($team) === true,
    ];
    $flows['without_context'] = [
        'inside' => Teams::withoutContext(static fn (): bool => Teams::current() === null),
        'restored' => Teams::current()?->is($team) === true,
    ];
    Teams::setCurrent(null);

    $flows['active_members'] = $handle->members()->all()
        ->filter(static fn ($member): bool => $member->isActive())
        ->map(static fn ($member): ?string => $member->role)
        ->sort()
        ->values()
        ->all();

    teamsContract('flows.json', teamsContractJson($flows));
});
