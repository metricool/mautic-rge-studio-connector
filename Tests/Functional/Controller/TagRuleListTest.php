<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleStore;

final class TagRuleListTest extends MauticMysqlTestCase
{
    /**
     * The Edit and Delete buttons use Mautic's ghost button, which follows every appearance theme, and stay on one line.
     *
     * @return void
     */
    public function testRowButtonsFollowTheTheme(): void
    {
        $rule = new TagRule();
        $rule->setTag('pr');
        $rule->setFromName('Press');
        $id = (new TagRuleStore($this->em))->insertRule($rule, 'Someone', new \DateTimeImmutable());

        $crawler = $this->client->request('GET', '/s/rge-studio/tag-rules');

        $edit = $crawler->filter('#rge-tag-rule-edit-'.$id);
        self::assertCount(1, $edit);
        self::assertStringContainsString('btn-ghost', (string) $edit->attr('class'));
        self::assertStringContainsString('text-nowrap', (string) $edit->closest('td')?->attr('class'));
        self::assertStringNotContainsString('btn-default', $crawler->filter('#rge-tag-rule-'.$id)->html());
    }
}
