<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\Security;

use MauticPlugin\RgeStudioConnectorBundle\Security\Permissions\RgeStudioPermissions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormBuilderInterface;

final class RgeStudioPermissionsTest extends TestCase
{
    /**
     * The tag rules can be viewed, created, edited and deleted, with full access, and nothing is published.
     *
     * @return void
     */
    public function testTagRulePermissions(): void
    {
        $permissions = new RgeStudioPermissions([]);

        self::assertSame('rgestudio', $permissions->getName());
        self::assertSame(
            ['view' => 4, 'edit' => 16, 'create' => 32, 'delete' => 128, 'full' => 1024],
            $permissions->getPermissions()['tagrules'] ?? null
        );
        foreach (['view', 'edit', 'create', 'delete', 'full'] as $level) {
            self::assertTrue($permissions->isSupported('tagrules', $level), $level);
        }
        self::assertFalse($permissions->isSupported('tagrules', 'publish'));
    }

    /**
     * The role form gets one tag rule field named after the permission set.
     *
     * @return void
     */
    public function testRoleFormField(): void
    {
        $builder = $this->createMock(FormBuilderInterface::class);
        $builder->expects(self::once())->method('add')->with('rgestudio:tagrules', self::anything(), self::callback(
            static fn (array $options): bool => 'mautic.rgestudio.permissions.tagrules' === ($options['label'] ?? null)
                && is_array($options['choices'] ?? null) && !in_array('publish', $options['choices'], true)
        ))->willReturnSelf();

        (new RgeStudioPermissions([]))->buildForm($builder, [], []);
    }
}
