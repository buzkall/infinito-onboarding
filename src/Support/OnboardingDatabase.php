<?php

namespace Arzcode\InfinitoOnboarding\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The database connection the onboarding tables live on.
 *
 * Null (the default) follows `database.default`. Multi-database tenancy apps
 * that switch the default connection per request (a database per tenant)
 * point this at the central connection, so every tenant reads the same tours.
 *
 * @internal
 */
final class OnboardingDatabase
{
    public static function connectionName(): ?string
    {
        return Cast::string(config('infinito-onboarding.connection')) ?: null;
    }

    public static function connection(): ConnectionInterface
    {
        return DB::connection(self::connectionName());
    }
}
