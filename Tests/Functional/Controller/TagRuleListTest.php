<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleStore;

final class TagRuleListTest extends MauticMysqlTestCase
{
    /**
     * The Edit button uses Mautic's ghost button, Delete uses Mautic's own delete style on Mautic 7 and the ghost button
     * on 5.2, both follow every appearance theme, no row button uses btn-default, which stays white in every theme, and
     * the buttons stay on one line.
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
        self::assertMatchesRegularExpression('/(^|\s)(danger|btn-ghost)(\s|$)/', (string) $delete->attr('class'));
        self::assertStringNotContainsString('btn-default', $crawler->filter('#rge-tag-rule-'.$id)->html());
    }
}
