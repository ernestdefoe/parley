<?php

namespace ErnestDefoe\Parley\Tests\integration;

use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Extensions written before the rename resolve Parley's shared services as Ernestdefoe\Parley\…
 * (lower-case d). Container keys are case-sensitive, so the provider aliases the old spelling.
 */
class NamespaceAliasTest extends TestCase
{
    #[Test]
    public function the_old_spelling_resolves_the_same_shared_instance(): void
    {
        $this->extension('ernestdefoe-parley');
        $container = $this->app()->getContainer();

        $this->assertSame(
            $container->make(\ErnestDefoe\Parley\People::class),
            $container->make('Ernestdefoe\\Parley\\People')
        );
    }
}
