<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Tests;

use CraftCms\Cms\Edition;
use CraftCms\Cms\Plugin\Testing\PluginTestCase;
use JustinHoltWeb\Heat\Tests\Support\CreatesUsers;
use JustinHoltWeb\Heat\Tests\Support\RecordsRuns;
use Override;

abstract class TestCase extends PluginTestCase
{
    use CreatesUsers;
    use RecordsRuns;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        // Solo allows one user account, and the permission tests need a second.
        Edition::set(Edition::Team);
    }
}
