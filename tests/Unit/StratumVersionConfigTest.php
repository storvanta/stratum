<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * Unit tests for the stratum config version derivation.
 */
class StratumVersionConfigTest extends TestCase
{
    public function test_stratum_version_derives_from_app_version(): void
    {
        config(['app.version' => 'sentinel-version-xyz']);

        config(['stratum' => require base_path('config/stratum.php')]);

        $this->assertSame('sentinel-version-xyz', config('stratum.version'));
    }
}
