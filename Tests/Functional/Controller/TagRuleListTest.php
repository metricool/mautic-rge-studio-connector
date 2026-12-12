<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleStore;

final class TagRuleListTest extends MauticMysqlTestCase
{
    /**
     * The Edit button uses Mautic's ghost button. Delete gets the ghost button the list passes before Mautic 6, and
     * Mautic's own delete style from Mautic 6 on, which replaces the class the list passes. Both follow every appearance
     * theme, no row button uses btn-default, which stays white in every theme, and the buttons stay on one line.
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
        $delete = $crawler->filter('#rge-tag-rule-'.$id.' a[data-toggle="confirmation"]');
        self::assertCount(1, $delete);
        $expectedDeleteClass = version_compare(\MAUTIC_VERSION, '6', '<') ? 'btn-ghost' : 'danger';
        self::assertContains($expectedDeleteClass, explode(' ', (string) $delete->attr('class')));
        self::assertStringNotContainsString('btn-default', $crawler->filter('#rge-tag-rule-'.$id)->html());
    }
}
