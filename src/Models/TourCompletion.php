<?php

namespace Arzcode\InfinitoOnboarding\Models;

use Arzcode\InfinitoOnboarding\Concerns\UsesOnboardingConnection;
use Arzcode\InfinitoOnboarding\Database\Factories\TourCompletionFactory;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use UnexpectedValueException;

/**
 * @property int $id
 * @property int $tour_id
 * @property string $user_id
 * @property string $tenant_id
 * @property string $seen_version
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $dismissed_at
 * @property array<string, mixed>|null $meta
 * @property-read Tour $tour
 */
class TourCompletion extends Model
{
    /** @use HasFactory<TourCompletionFactory> */
    use HasFactory;

    use UsesOnboardingConnection;

    /**
     * Tenant-less completions are stored with an empty string so the unique
     * index (tour, user, tenant, version) works on every database engine.
     */
    public const NO_TENANT = '';

    protected $guarded = [];

    protected $attributes = [
        'tenant_id' => self::NO_TENANT,
    ];

    protected function casts(): array
    {
        return [
            'completed_at' => 'immutable_datetime',
            'dismissed_at' => 'immutable_datetime',
            'meta' => 'array',
        ];
    }

    public function getTable(): string
    {
        return config()->string('infinito-onboarding.table_names.tour_completions', 'onboarding_tour_completions');
    }

    protected static function newFactory(): TourCompletionFactory
    {
        return TourCompletionFactory::new();
    }

    /**
     * The value stored in `user_id` for the given user.
     */
    public static function userIdOf(Authenticatable $user): string
    {
        $id = $user->getAuthIdentifier();

        if (! is_int($id) && ! is_string($id)) {
            throw new UnexpectedValueException('Onboarding needs users with a string or integer identifier.');
        }

        return (string) $id;
    }

    public static function normalizeTenantId(?string $tenantId): string
    {
        return filled($tenantId) ? (string) $tenantId : self::NO_TENANT;
    }

    protected function setTenantIdAttribute(?string $value): void
    {
        $this->attributes['tenant_id'] = static::normalizeTenantId($value);
    }

    protected function setUserIdAttribute(string|int $value): void
    {
        $this->attributes['user_id'] = (string) $value;
    }

    /** @return BelongsTo<Tour, $this> */
    public function tour(): BelongsTo
    {
        return $this->belongsTo(Tour::class);
    }

    /**
     * @param  Builder<TourCompletion>  $query
     * @return Builder<TourCompletion>
     */
    protected function scopeForUser(Builder $query, string|int $userId, ?string $tenantId = null): Builder
    {
        return $query
            ->where('user_id', (string) $userId)
            ->where('tenant_id', static::normalizeTenantId($tenantId));
    }

    /**
     * Hint mode: ids of the hints the user already dismissed.
     *
     * @return array<int, int>
     */
    public function getDismissedStepIds(): array
    {
        return array_values(array_map(intval(...), array_filter((array) ($this->meta['dismissed_steps'] ?? []), is_numeric(...))));
    }

    /**
     * Whether this row means the tour is done for the user: a completion or
     * a dismissal. A hint-mode row that only tracks partial dismissals is not.
     */
    public function isFinished(): bool
    {
        return $this->completed_at !== null || $this->dismissed_at !== null;
    }

    public function isCompleted(): bool
    {
        return $this->completed_at !== null;
    }

    public function isDismissed(): bool
    {
        return $this->dismissed_at !== null;
    }
}
