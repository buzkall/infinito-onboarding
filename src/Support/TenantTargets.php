<?php

namespace Arzcode\InfinitoOnboarding\Support;

use Closure;
use Illuminate\Http\Request;
use WeakMap;

/**
 * Tenants a tour can be targeted at, one by one or through groups.
 *
 * For apps whose tours are authored centrally and shown inside tenants (a
 * database per tenant): `audience.tenants` lists tenant ids and
 * `audience.tenant_groups` lists group keys. A tenant passes when it is listed
 * or belongs to a listed group; with neither, every tenant passes.
 *
 * Registered through InfinitoOnboardingPlugin::make()->tenantOptions(…) and
 * ->tenantGroups(…).
 */
class TenantTargets
{
    /** @var (Closure(): iterable<array-key, mixed>)|null */
    protected ?Closure $options = null;

    /** @var (Closure(): iterable<array-key, mixed>)|null */
    protected ?Closure $groups = null;

    /** @var WeakMap<Request, array<string, array{label: string, tenants: list<string>}>> */
    protected WeakMap $resolvedGroups;

    public function __construct()
    {
        $this->resolvedGroups = new WeakMap;
    }

    /**
     * @param  Closure(): iterable<array-key, mixed>  $options  tenant id => label
     */
    public function setOptions(Closure $options): static
    {
        $this->options = $options;

        return $this;
    }

    /**
     * @param  Closure(): iterable<array-key, mixed>  $groups  key => ['label' => …, 'tenants' => [ids]]
     */
    public function setGroups(Closure $groups): static
    {
        $this->groups = $groups;
        $this->resolvedGroups = new WeakMap;

        return $this;
    }

    public function hasOptions(): bool
    {
        return $this->options instanceof Closure;
    }

    public function hasGroups(): bool
    {
        return $this->groups instanceof Closure;
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        if (! $this->options instanceof Closure) {
            return [];
        }

        $options = [];

        foreach (($this->options)() as $id => $label) {
            $options[(string) $id] = Cast::string($label) ?? (string) $id;
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    public function groupOptions(): array
    {
        return array_map(fn (array $group): string => $group['label'], $this->groups());
    }

    /**
     * Groups are resolved once per request: membership is checked for every
     * candidate tour on every page load. Keyed by the request because this
     * singleton outlives it under Octane.
     *
     * @return array<string, array{label: string, tenants: list<string>}>
     */
    public function groups(): array
    {
        $request = request();

        if (isset($this->resolvedGroups[$request])) {
            return $this->resolvedGroups[$request];
        }

        if (! $this->groups instanceof Closure) {
            return [];
        }

        $groups = [];

        foreach (($this->groups)() as $key => $group) {
            if (! is_array($group)) {
                continue;
            }

            $groups[(string) $key] = [
                'label' => Cast::string($group['label'] ?? null) ?? (string) $key,
                'tenants' => $this->list($group['tenants'] ?? null),
            ];
        }

        return $this->resolvedGroups[$request] = $groups;
    }

    /**
     * Whether a tour's audience lets the tenant see it.
     *
     * @param  array<string, mixed>  $audience
     */
    public function allows(array $audience, ?string $tenantId): bool
    {
        $tenants = $this->list($audience['tenants'] ?? null);
        $groups = $this->list($audience['tenant_groups'] ?? null);

        if ($tenants === [] && $groups === []) {
            return true;
        }

        if (blank($tenantId)) {
            return false;
        }

        if (in_array($tenantId, $tenants, true)) {
            return true;
        }

        $known = $this->groups();

        foreach ($groups as $group) {
            if (in_array($tenantId, $known[$group]['tenants'] ?? [], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Any iterable, so a group can list its tenants with `Team::pluck('id')`.
     *
     * @return list<string>
     */
    protected function list(mixed $value): array
    {
        $items = [];

        foreach (is_iterable($value) ? $value : [$value] as $item) {
            if (($id = Cast::string($item)) !== null && $id !== '') {
                $items[] = $id;
            }
        }

        return $items;
    }
}
