<?php

namespace Arzcode\InfinitoOnboarding\Support;

use Arzcode\InfinitoOnboarding\Enums\TourMode;
use Arzcode\InfinitoOnboarding\Models\Tour;
use Arzcode\InfinitoOnboarding\Models\TourCompletion;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

/**
 * Decides which tour (if any) should be shown to a user on a given page.
 *
 * Rule (all must hold, first match by `sort` wins):
 *  1. is_active
 *  2. published_at not null and not in the future
 *  3. now() within [starts_at, ends_at] (null bounds are open)
 *  4. route_pattern matches the current route (`*` wildcards via Str::is)
 *  5. user passes the audience gate
 *  6. tenant_id equals the current tenant, or is null
 *  7. no completion row for the tour's current version
 */
class TourResolver
{
    public function resolveFor(
        Authenticatable $user,
        string $currentRoute,
        ?string $tenantId = null,
        ?TourMode $mode = null,
    ): ?Tour {
        return $this->candidatesFor($user, $currentRoute, $tenantId, $mode)->first();
    }

    /**
     * Every tour the user is eligible for on this route, ordered by `sort`.
     *
     * @return Collection<int, Tour>
     */
    public function candidatesFor(
        Authenticatable $user,
        string $currentRoute,
        ?string $tenantId = null,
        ?TourMode $mode = null,
    ): Collection {
        return $this->withoutSeen($this->eligibleFor($user, $currentRoute, $tenantId, $mode), $user, $tenantId);
    }

    /**
     * Every tour the user may see, ordered by `sort`, ignoring seen-state. A
     * null route matches every page.
     *
     * @return Collection<int, Tour>
     */
    public function eligibleFor(
        Authenticatable $user,
        ?string $currentRoute,
        ?string $tenantId = null,
        ?TourMode $mode = null,
    ): Collection {
        return $this->eligibleQuery($currentRoute, $tenantId, $mode)
            ->get()
            ->filter(fn (Tour $tour): bool => ($currentRoute === null || $tour->matchesRoute($currentRoute))
                && $this->passesGates($tour, $user, $tenantId))
            ->values();
    }

    /**
     * Unseen tours of a mode for a user, regardless of route. Used for the
     * "what's new" badge, where the changelog can be opened from any page.
     *
     * @return Collection<int, Tour>
     */
    public function unseenFor(Authenticatable $user, ?string $tenantId = null, ?TourMode $mode = null): Collection
    {
        return $this->withoutSeen($this->eligibleFor($user, null, $tenantId, $mode), $user, $tenantId);
    }

    /**
     * Preview for tour authors: ignores seen-state. With a key, the tour is
     * loaded directly (even unpublished / out of window) so authors can check
     * a draft on the real page; without one, the first otherwise-eligible tour
     * for the route is returned.
     */
    public function resolveForPreview(
        Authenticatable $user,
        string $currentRoute,
        ?string $tenantId = null,
        ?string $key = null,
    ): ?Tour {
        if ($key !== null) {
            return Tour::query()->with('steps')->where('key', $key)->forTenant($tenantId)->first();
        }

        return $this->eligibleFor($user, $currentRoute, $tenantId)->first();
    }

    /**
     * The guided tour a user can replay on this route: eligible in every way
     * except seen-state, which is ignored. Changelogs reopen from the topbar
     * trigger and hints keep their own per-beacon state, so both are left out.
     */
    public function replayableFor(Authenticatable $user, string $currentRoute, ?string $tenantId = null): ?Tour
    {
        return $this->replayableAmong($this->eligibleFor($user, $currentRoute, $tenantId));
    }

    /**
     * @param  Collection<int, Tour>  $eligible
     */
    public function replayableAmong(Collection $eligible): ?Tour
    {
        return $eligible->first(fn (Tour $tour): bool => $tour->mode === TourMode::Tour);
    }

    /**
     * Whether a specific tour would be shown to the user right now.
     */
    public function passes(Tour $tour, Authenticatable $user, string $currentRoute, ?string $tenantId = null): bool
    {
        return $tour->is_active
            && $tour->isPublished()
            && $tour->isWithinWindow()
            && $tour->matchesRoute($currentRoute)
            && $this->passesGates($tour, $user, $tenantId)
            && ! $this->isSeen($tour, $user, $tenantId);
    }

    public function isSeen(Tour $tour, Authenticatable $user, ?string $tenantId = null): bool
    {
        return $tour->isSeenBy(TourCompletion::userIdOf($user), $tenantId);
    }

    /**
     * Drop the tours the user already completed or dismissed for their current
     * version, using a single query instead of one per tour.
     *
     * @param  Collection<int, Tour>  $tours
     * @return Collection<int, Tour>
     */
    public function withoutSeen(Collection $tours, Authenticatable $user, ?string $tenantId = null): Collection
    {
        if ($tours->isEmpty()) {
            return $tours;
        }

        $seen = TourCompletion::query()
            ->forUser(TourCompletion::userIdOf($user), $tenantId)
            ->whereIn('tour_id', $tours->modelKeys())
            ->where(fn (Builder $query) => $query->whereNotNull('completed_at')->orWhereNotNull('dismissed_at'))
            ->get(['tour_id', 'seen_version'])
            ->map(fn (TourCompletion $completion): string => $completion->tour_id . '|' . $completion->seen_version)
            ->flip();

        return $tours
            ->reject(fn (Tour $tour): bool => $seen->has($tour->id . '|' . $tour->version))
            ->values();
    }

    /**
     * The checks SQL cannot make. Every path that lists tours for a user goes
     * through here.
     */
    public function passesGates(Tour $tour, Authenticatable $user, ?string $tenantId): bool
    {
        return $this->passesTenant($tour, $tenantId) && $this->passesAudience($tour, $user);
    }

    /**
     * A tour owned by a tenant (`tenant_id`) only shows inside it. Any other
     * tour shows everywhere unless its audience targets tenants or tenant
     * groups (see Support\TenantTargets).
     */
    public function passesTenant(Tour $tour, ?string $tenantId): bool
    {
        if (blank($tour->tenant_id)) {
            return app(TenantTargets::class)->allows($tour->audience ?? [], $tenantId);
        }

        return filled($tenantId) && (string) $tour->tenant_id === (string) $tenantId;
    }

    /**
     * Audience gate. The `audience` JSON column may contain any of:
     *
     *  - `roles`:       any of these role names (spatie/laravel-permission's
     *                   hasAnyRole()/hasRole(), or a `roles` attribute / relation)
     *  - `exclude_roles`: none of these role names; wins over `roles`
     *  - `permissions`: any of these permissions / abilities, checked through
     *                   the Gate so any permission package (or plain policies) work
     *  - `users`:       any of these user identifiers
     *  - `segments`:    any of these named segments (see Support\Segments)
     *
     * Every present criterion must be satisfied. An empty audience means everyone.
     */
    public function passesAudience(Tour $tour, Authenticatable $user): bool
    {
        $audience = $tour->audience ?? [];

        if (! $this->passesCriteria($audience, $user)) {
            return false;
        }

        $segments = $this->normaliseList(Arr::get($audience, 'segments'));

        if ($segments === []) {
            return true;
        }

        /** @var Segments $registry */
        $registry = app(Segments::class);

        foreach ($segments as $segment) {
            if ($registry->matches($segment, $user)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Evaluate plain criteria (`roles`, `exclude_roles`, `permissions`,
     * `users`): every present criterion must be satisfied, each by any of its
     * values (`exclude_roles` by none). Also used for array-defined segments.
     *
     * @param  array<string, mixed>  $criteria
     */
    public function passesCriteria(array $criteria, Authenticatable $user): bool
    {
        $roles = $this->normaliseList(Arr::get($criteria, 'roles'));
        $excludedRoles = $this->normaliseList(Arr::get($criteria, 'exclude_roles'));
        $permissions = $this->normaliseList(Arr::get($criteria, 'permissions'));
        $users = $this->normaliseList(Arr::get($criteria, 'users'));

        if ($roles !== [] && ! $this->userHasAnyRole($user, $roles)) {
            return false;
        }

        if ($excludedRoles !== [] && $this->userHasAnyRole($user, $excludedRoles)) {
            return false;
        }

        if ($permissions !== [] && ! $this->userHasAnyPermission($user, $permissions)) {
            return false;
        }

        if ($users !== [] && ! in_array(TourCompletion::userIdOf($user), array_map(strval(...), $users), true)) {
            return false;
        }

        return true;
    }

    /**
     * @return Builder<Tour>
     */
    protected function eligibleQuery(?string $currentRoute, ?string $tenantId, ?TourMode $mode)
    {
        // no steps: choosing a tour never reads them, and only the one shown needs them
        $query = Tour::query()
            ->active()
            ->published()
            ->withinWindow()
            ->forTenant($tenantId)
            ->ordered();

        if ($currentRoute !== null) {
            $query->forRoute($currentRoute);
        }

        if ($mode instanceof TourMode) {
            $query->mode($mode);
        }

        return $query;
    }

    /**
     * @param  array<int, string>  $roles
     */
    protected function userHasAnyRole(Authenticatable $user, array $roles): bool
    {
        if (method_exists($user, 'hasAnyRole')) {
            return (bool) $user->hasAnyRole($roles);
        }

        if (method_exists($user, 'hasRole')) {
            foreach ($roles as $role) {
                if ($user->hasRole($role)) {
                    return true;
                }
            }

            return false;
        }

        $userRoles = $this->extractRoleNames($user);

        return $userRoles !== [] && array_intersect($roles, $userRoles) !== [];
    }

    /**
     * @param  array<int, string>  $permissions
     */
    protected function userHasAnyPermission(Authenticatable $user, array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if (Gate::forUser($user)->check($permission)) {
                return true;
            }

            if (method_exists($user, 'hasPermissionTo')) {
                try {
                    if ($user->hasPermissionTo($permission)) {
                        return true;
                    }
                } catch (\Throwable) {
                    // Unknown permission names throw in some packages; treat as "no".
                }
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    protected function extractRoleNames(Authenticatable $user): array
    {
        $roles = null;

        if (method_exists($user, 'getAttribute')) {
            $roles = $user->getAttribute('roles');
        } elseif (property_exists($user, 'roles') && $user->roles !== null) {
            $roles = $user->roles;
        }

        if ($roles === null) {
            return [];
        }

        return collect(is_iterable($roles) ? iterator_to_array($roles, false) : [$roles])
            ->map(function (mixed $role): ?string {
                if (is_string($role) || is_int($role)) {
                    return (string) $role;
                }

                if (is_array($role)) {
                    return Cast::string($role['name'] ?? null);
                }

                if (is_object($role) && isset($role->name)) {
                    return Cast::string($role->name);
                }

                return null;
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    protected function normaliseList(mixed $value): array
    {
        if (blank($value)) {
            return [];
        }

        if (is_string($value)) {
            $value = explode(',', $value);
        }

        return collect(Arr::wrap($value))
            ->map(fn (mixed $item): ?string => is_scalar($item) ? trim((string) $item) : null)
            ->filter(fn (?string $item): bool => filled($item))
            ->values()
            ->all();
    }
}
