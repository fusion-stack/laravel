<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Testing;

use PHPUnit\Framework\TestCase;

/**
 * A base class for unit testing one version change's transforms in isolation. Version changes
 * are pure array operations, so no application is booted:
 *
 *     final class RenameNameToFullNameTest extends VersionChangeTestCase
 *     {
 *         public function test_old_clients_see_name(): void
 *         {
 *             $old = $this->assertRoundTrip(new RenameNameToFullName, $document);
 *             $this->assertSame('Ada', $old['data']['attributes']['name']);
 *         }
 *     }
 */
abstract class VersionChangeTestCase extends TestCase
{
    use TransformsVersionChanges;
}
