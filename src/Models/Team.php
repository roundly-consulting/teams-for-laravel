<?php

declare(strict_types=1);

namespace RoundlyConsulting\Teams\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use RoundlyConsulting\Addresses\Traits\HasAddresses;
use RoundlyConsulting\Connections\Concerns\HasConnections;
use RoundlyConsulting\Connections\Contracts\Connectable;
use RoundlyConsulting\Contacts\Concerns\HasContacts;
use RoundlyConsulting\Options\Traits\HasOptions;
use RoundlyConsulting\Teams\Bridges\Permissions\PermissionsBridge;
use RoundlyConsulting\Teams\Database\Factories\TeamFactory;
use RoundlyConsulting\Teams\Exceptions\TeamContextException;
use RoundlyConsulting\Teams\Exceptions\TeamsException;
use RoundlyConsulting\Teams\Models\Concerns\HasConfigurableKey;
use RoundlyConsulting\Teams\Models\Concerns\NestsTeams;
use RoundlyConsulting\Teams\Roles\Permission;
use RoundlyConsulting\Teams\Roles\Role;
use RoundlyConsulting\Teams\Support\InviteModel;
use RoundlyConsulting\Teams\Support\JoinRequestModel;
use RoundlyConsulting\Teams\Support\MemberModel;
use RoundlyConsulting\Teams\Support\TeamRoleModel;
use RoundlyConsulting\Teams\Support\TeamsConfig;
use RoundlyConsulting\Teams\TeamsManager;

/**
 * @property int|string $id
 * @property string $name
 * @property bool $is_public
 * @property string|null $owner_type
 * @property int|null $owner_id
 * @property int|string|null $parent_id
 * @property Collection<string, mixed> $meta
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property CarbonInterface|null $deleted_at
 *
 * The convenience methods below (`addMember`, `removeMember`, `invite`,
 * `defineRole`, `roles`) delegate to {@see TeamsManager} — the same code path as
 * `Teams::for($team)->…`, so `Teams::fake()` records them too.
 *
 * Deliberately not final: `teams.models.team` documents pointing the package at
 * your own subclass, which final would forbid.
 */
class Team extends Model implements Connectable
{
    // Both concerns ship an addAddress(): the structured addresses-package one
    // wins; the contacts free-text variant is kept under a distinct name.
    use HasAddresses, HasContacts {
        HasAddresses::addAddress insteadof HasContacts;
        HasContacts::addAddress as addContactAddress;
    }
    use HasConfigurableKey;
    use HasConnections;

    /** @use HasFactory<TeamFactory> */
    use HasFactory;

    use HasOptions;
    use NestsTeams;
    use SoftDeletes;

    /** @var string */
    protected $table = 'teams';

    /** @var array<string> */
    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'meta' => 'collection',
            'is_public' => 'boolean',
        ];
    }

    protected static function newFactory(): TeamFactory
    {
        return TeamFactory::new();
    }

    /**
     * Every relation below names `team_id` explicitly. Eloquent derives an unnamed
     * foreign key from the PARENT'S CLASS NAME, so a host that swaps
     * `teams.models.team` for its own subclass — which the config invites — would
     * otherwise get `custom_team_id`, a column no table has.
     *
     * @return HasMany<Member, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(MemberModel::class(), 'team_id');
    }

    /** @return HasMany<Invite, $this> */
    public function invites(): HasMany
    {
        return $this->hasMany(InviteModel::class(), 'team_id');
    }

    /** @return HasMany<TeamRole, $this> */
    public function teamRoles(): HasMany
    {
        return $this->hasMany(TeamRoleModel::class(), 'team_id');
    }

    /** @return HasMany<JoinRequest, $this> */
    public function joinRequests(): HasMany
    {
        return $this->hasMany(JoinRequestModel::class(), 'team_id');
    }

    /** @return MorphTo<Model, $this> */
    public function owner(): MorphTo
    {
        return $this->morphTo('owner');
    }

    /**
     * Whether `$owner` is recorded as this team's owner — the stored fact only. For "may act
     * as the owner", use ownerCanAct().
     */
    public function isOwnedBy(Model $owner): bool
    {
        return $this->owner_type === $owner->getMorphClass()
            && (string) $this->owner_id === (string) $owner->getKey();
    }

    /**
     * Whether `$owner` may act as this team's owner right now: the recorded owner of a team
     * that is not trashed, who still holds an active membership in it. An owner removed as a
     * member, or the owner of a trashed team, gets nothing — the gate and team policies agree
     * with the team context middleware, which already refuses them.
     */
    public function ownerCanAct(Model $owner): bool
    {
        return $this->exists
            && ! $this->trashed()
            && $this->isOwnedBy($owner)
            && $this->hasActiveMember($owner);
    }

    /**
     * @param  Builder<Team>  $query
     * @return Builder<Team>
     */
    public function scopePublic(Builder $query): Builder
    {
        return $query->where('is_public', true);
    }

    /**
     * @param  Builder<Team>  $query
     * @return Builder<Team>
     */
    public function scopeWithMember(Builder $query, Model $member): Builder
    {
        return $query->whereHas('members', function (Builder $members) use ($member): void {
            $members->whereMorphedTo('member', $member);
        });
    }

    /**
     * Whether a membership ROW exists for the model — an expired one included, kept for
     * audit until pruned. Not an access check.
     *
     * @deprecated Use hasActiveMember(), which honours expiry (and start dates). The next
     *             major makes hasMember() honour them too.
     */
    public function hasMember(Model $member): bool
    {
        return $this->members()
            ->whereMorphedTo('member', $member)
            ->exists();
    }

    /**
     * Whether the model is a member of this team right now: a membership that has not
     * expired and — with `teams.members.start_dates` on — has started. A direct membership only — for "may act in this team", which with
     * `teams.nesting.inherit_roles_down` also counts a team above, use isAccessibleBy().
     */
    public function hasActiveMember(Model $member): bool
    {
        return $this->members()
            ->active()
            ->whereMorphedTo('member', $member)
            ->exists();
    }

    /**
     * Whether the model holds `$role` on this team right now. An expired membership
     * holds no role (its row stays for audit until pruned).
     *
     * With `teams.permissions.bridge` on, a permissions-for-laravel role given to the member
     * in this team (or a governing team) counts too, while that membership is active.
     */
    public function memberHasRole(Model $member, string $role): bool
    {
        return $this->membershipHasRole($member, $role)
            || (PermissionsBridge::enabled() && PermissionsBridge::memberHasRole($this, $member, $role));
    }

    private function membershipHasRole(Model $member, string $role): bool
    {
        if (TeamsConfig::inheritRolesDown()) {
            return MemberModel::query()
                ->active()
                ->whereIn('team_id', $this->governingTeamKeys())
                ->whereMorphedTo('member', $member)
                ->where('role', $role)
                ->exists();
        }

        return $this->members()
            ->active()
            ->whereMorphedTo('member', $member)
            ->where('role', $role)
            ->exists();
    }

    /**
     * Whether the model's role on this team grants `$permission`. With
     * `teams.nesting.inherit_roles_down` on, a role held on any team above this one
     * counts too, resolved against that team's own role set.
     *
     * With `teams.permissions.bridge` on, a permissions-for-laravel grant made to the member
     * in this team (or a governing team) counts too, while that membership is active.
     */
    public function memberHasPermission(Model $member, string $permission): bool
    {
        return $this->membershipHasPermission($member, $permission)
            || (PermissionsBridge::enabled() && PermissionsBridge::memberHasPermission($this, $member, $permission));
    }

    private function membershipHasPermission(Model $member, string $permission): bool
    {
        if (TeamsConfig::inheritRolesDown()) {
            /** @var Collection<int, Member> $memberships */
            $memberships = MemberModel::query()
                ->active()
                ->whereIn('team_id', $this->governingTeamKeys())
                ->whereMorphedTo('member', $member)
                ->get();

            return $memberships->contains(
                static fn (Member $membership): bool => $membership->role()?->hasPermission($permission) === true,
            );
        }

        $found = $this->findMember($member);

        if ($found === null || ! $found->isActive()) {
            return false;
        }

        $role = $found->role();

        if ($role === null) {
            return false;
        }

        return $role->hasPermission($permission);
    }

    /**
     * Whether the model may act inside this team: an active (unexpired) membership of
     * this team — or, with `teams.nesting.inherit_roles_down` on, of a team above it. The
     * `teams.context` middleware and `Teams::setCurrentMany()` decide access with this.
     */
    public function isAccessibleBy(Model $user): bool
    {
        if (! $this->exists) {
            return false;
        }

        return MemberModel::query()
            ->active()
            ->whereIn('team_id', $this->governingTeamKeys())
            ->whereMorphedTo('member', $user)
            ->exists();
    }

    /**
     * A key or path prefix unique to this team, so caches and stored files of two teams
     * can never collide: `$team->scopedKey('files')` → `teams/42/files`. Built from the
     * primary key, which never changes, rather than a renameable slug. A `.` or `..`
     * segment is refused — a scoped path must not climb into another team's.
     */
    public function scopedKey(string $suffix = ''): string
    {
        $key = $this->getKey();

        if (! $this->exists || ! is_scalar($key)) {
            throw TeamContextException::unsavedTeam();
        }

        $suffix = trim($suffix, '/');

        foreach (preg_split('#[/\\\\]#', $suffix) ?: [] as $segment) {
            if ($segment === '.' || $segment === '..' || str_contains($segment, "\0")) {
                throw TeamsException::unsafeScopedKey($suffix);
            }
        }

        return 'teams/'.$key.($suffix === '' ? '' : '/'.$suffix);
    }

    /**
     * This team's key, followed by its ancestors' when roles inherit down.
     *
     * @return list<int|string>
     */
    private function governingTeamKeys(): array
    {
        $teams = TeamsConfig::inheritRolesDown()
            ? $this->ancestors()->prepend($this)
            : new Collection([$this]);

        /** @var list<int|string> $keys */
        $keys = $teams->map(static fn (Team $team): mixed => $team->getKey())->values()->all();

        return $keys;
    }

    /**
     * The effective role map for this team: global roles merged with this
     * team's per-team overrides (overrides win on key).
     *
     * @return array<string, Role>
     */
    public function roles(): array
    {
        return app(TeamsManager::class)->for($this)->roles()->all();
    }

    /** @param list<string|Permission> $permissions */
    public function defineRole(string $key, string $name, array $permissions = [], string $description = ''): TeamRole
    {
        return app(TeamsManager::class)->for($this)->roles()->define($key, $name, $permissions, $description);
    }

    public function findMember(Model $member): ?Member
    {
        /** @var ?Member $found */
        $found = $this->members()
            ->whereMorphedTo('member', $member)
            ->first();

        return $found;
    }

    /** @param array<string, mixed> $meta */
    public function invite(
        string $role,
        ?CarbonInterface $expiresAt = null,
        ?string $email = null,
        ?Model $invitedBy = null,
        array $meta = [],
        ?int $maxUses = 1,
    ): Invite {
        return app(TeamsManager::class)->for($this)->invites()->create($role, $expiresAt, $email, $invitedBy, $meta, $maxUses);
    }

    /** @param array<string, mixed> $meta */
    public function addMember(
        Model $member,
        string $role,
        array $meta = [],
        ?CarbonInterface $expiresAt = null,
        ?CarbonInterface $startsAt = null,
    ): Member {
        return app(TeamsManager::class)->for($this)->members()->add($member, $role, $meta, $expiresAt, $startsAt);
    }

    public function removeMember(Model $member): bool
    {
        return app(TeamsManager::class)->for($this)->members()->remove($member);
    }
}
