<?php

namespace Arzcode\InfinitoOnboarding\Concerns;

use Arzcode\InfinitoOnboarding\Support\OnboardingDatabase;

/**
 * Keeps the package models on `infinito-onboarding.connection` instead of
 * whatever `database.default` points at during the request.
 */
trait UsesOnboardingConnection
{
    public function getConnectionName(): ?string
    {
        return OnboardingDatabase::connectionName() ?? parent::getConnectionName();
    }
}
