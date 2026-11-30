<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Tests\Unit;

use FusionStack\Laravel\Testing\VersionChangeTestCase;
use FusionStack\Laravel\Tests\Fixtures\RenameNameToFullName;

/** The base class package users extend, run as a plain PHPUnit test without an application. */
final class VersionChangeTestCaseTest extends VersionChangeTestCase
{
    public function test_old_clients_see_name(): void
    {
        $old = $this->assertRoundTrip(new RenameNameToFullName, ['data' => ['type' => 'customers', 'id' => '1', 'attributes' => ['full_name' => 'Ada']]]);

        $this->assertSame(['name' => 'Ada'], $old['data']['attributes']);
    }
}
