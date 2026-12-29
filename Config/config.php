<?php

declare(strict_types=1);

return [
    'name'        => 'RGE Studio Connector',
    'description' => 'Turns RGE Studio (formerly Beefree) Custom Connector exports into Mautic emails.',
    'version'     => '1.3.0',
    'author'      => 'Metricool',
    'routes'      => [
        'public' => [
            'rge_studio_connector_webhook' => [
                'path'       => '/rge-studio/webhook',
                'controller' => 'MauticPlugin\RgeStudioConnectorBundle\Controller\WebhookController::receiveAction',
                'method'     => 'POST',
                'defaults'   => ['_fos_rest_zone' => false],
            ],
        ],
        'main' => [
            'rge_studio_connector_tag_rules' => [
                'path'       => '/rge-studio/tag-rules',
                'controller' => 'MauticPlugin\RgeStudioConnectorBundle\Controller\TagRuleController::indexAction',
            ],
            'rge_studio_connector_tag_rule_new' => [
                'path'       => '/rge-studio/tag-rules/new',
                'controller' => 'MauticPlugin\RgeStudioConnectorBundle\Controller\TagRuleController::newAction',
            ],
            'rge_studio_connector_tag_rule_edit' => [
                'path'         => '/rge-studio/tag-rules/edit/{objectId}',
                'controller'   => 'MauticPlugin\RgeStudioConnectorBundle\Controller\TagRuleController::editAction',
                'requirements' => ['objectId' => '\d+'],
            ],
            'rge_studio_connector_tag_rule_delete' => [
                'path'         => '/rge-studio/tag-rules/delete/{objectId}',
                'controller'   => 'MauticPlugin\RgeStudioConnectorBundle\Controller\TagRuleController::deleteAction',
                'method'       => 'POST',
                'requirements' => ['objectId' => '\d+'],
            ],
        ],
    ],
    'menu' => [
        'main' => [
            'mautic.rgestudio.tagrules.menu' => [
                'route'    => 'rge_studio_connector_tag_rules',
                'access'   => 'rgestudio:tagrules:view',
                'parent'   => 'mautic.core.channels',
                'priority' => 99,
            ],
        ],
    ],
    'parameters' => [
        'rge_studio_connector_secret'                    => '',
        'rge_studio_connector_previous_secret'           => '',
        'rge_studio_connector_secret_header'             => 'X-Webhook-Secret',
        'rge_studio_connector_user_id'                   => 0,
        'rge_studio_connector_project'                   => 'RGE Studio',
        'rge_studio_connector_campaign_tag'              => 'mautic-campaign',
        'rge_studio_connector_segment_tag'               => 'mautic-segment',
        'rge_studio_connector_transactional_tag'         => 'transactional',
        'rge_studio_connector_accepted_statuses'         => [],
        'rge_studio_connector_marker_unsubscribe'        => '[FIX UNSUBSCRIBE]',
        'rge_studio_connector_marker_images'             => '[FIX IMAGES]',
        'rge_studio_connector_marker_other'              => '[FIX EMAIL]',
        'rge_studio_connector_image_folder'              => 'rge-studio',
        'rge_studio_connector_temporary_folder'          => '',
        'rge_studio_connector_designer_hosts'            => ['media.beefree.cloud', 'd15k2d11r6t6rl.cloudfront.net', 'imgdist.com'],
        'rge_studio_connector_language_regions'          => ['pt_BR'],
        'rge_studio_connector_pasted_unsubscribe_paths'  => ['/email/unsubscribe/', '/email/dnc/'],
        'rge_studio_connector_max_body_bytes'            => 10485760,
        'rge_studio_connector_max_image_bytes'           => 5242880,
        'rge_studio_connector_max_images'                => 150,
        'rge_studio_connector_image_seconds'             => 25,
        'rge_studio_connector_image_attempts'            => 2,
        'rge_studio_connector_claim_seconds'             => 60,
        'rge_studio_connector_wait_seconds'              => 35,
    ],
];
