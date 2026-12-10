<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Security\Permissions;

use Mautic\CoreBundle\Security\Permissions\AbstractPermissions;
use Symfony\Component\Form\FormBuilderInterface;

final class RgeStudioPermissions extends AbstractPermissions
{
    public const NAME = 'rgestudio';

    public const VIEW   = 'rgestudio:tagrules:view';
    public const CREATE = 'rgestudio:tagrules:create';
    public const EDIT   = 'rgestudio:tagrules:edit';
    public const DELETE = 'rgestudio:tagrules:delete';

    /**
     * Build the permissions: view, create, edit and delete the tag rules, and full access.
     *
     * @param array<mixed> $params Mautic parameters
     */
    public function __construct(array $params)
    {
        parent::__construct($params);

        $this->addStandardPermissions(['tagrules'], false);
    }

    /**
     * Name of the permission set, the first part of every permission.
     *
     * @return string
     */
    public function getName(): string
    {
        return self::NAME;
    }

    /**
     * Add the tag rule checkboxes to the role form.
     *
     * @param FormBuilderInterface<mixed> $builder Role form builder
     * @param array<mixed>                $options Form options
     * @param array<mixed>                $data    Permissions the role has
     *
     * @return void
     */
    public function buildForm(FormBuilderInterface &$builder, array $options, array $data): void
    {
        $roleForm = $builder;
        $this->addStandardFormFields(self::NAME, 'tagrules', $roleForm, $data, false);
    }
}
