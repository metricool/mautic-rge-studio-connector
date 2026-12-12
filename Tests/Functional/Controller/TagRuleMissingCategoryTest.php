<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleStore;

final class TagRuleMissingCategoryTest extends MauticMysqlTestCase
{
    private const MISSING_CATEGORY_ID = 999999;

    /**
     * A rule whose category is no longer offered opens with that category selected and keeps it when another setting is
     * saved, so the export still flags it instead of the rule losing it without notice.
     *
     * @return void
     */
    public function testCategoryNoLongerOfferedIsKept(): void
    {
        $id      = $this->insertRule('Press');
        $editUrl = '/s/rge-studio/tag-rules/edit/'.$id;

        $crawler  = $this->client->request('GET', $editUrl);
        $selected = $crawler->filter('#tag_rule_categoryId option[selected]');
        self::assertSame((string) self::MISSING_CATEGORY_ID, $selected->attr('value'));
        self::assertSame('Category '.self::MISSING_CATEGORY_ID.' is not available', trim($selected->text()));

        $form = $crawler->filter('button[name="tag_rule[buttons][save]"]')->form();
        $form->setValues(['tag_rule[fromName]' => 'Press office']);
        $this->client->submit($form);

        $rule = (new TagRuleStore($this->em))->ruleById($id);
        self::assertNotNull($rule);
        self::assertSame('Press office', $rule->getFromName());
        self::assertSame(self::MISSING_CATEGORY_ID, $rule->getCategoryId());
    }

    /**
     * A rule whose only setting is a category no longer offered can still be saved.
     *
     * @return void
     */
    public function testRuleWithOnlyThatCategoryCanBeSaved(): void
    {
        $id      = $this->insertRule(null);
        $crawler = $this->client->request('GET', '/s/rge-studio/tag-rules/edit/'.$id);

        $form = $crawler->filter('button[name="tag_rule[buttons][save]"]')->form();
        $form->setValues(['tag_rule[tag]' => 'press']);
        $this->client->submit($form);

        self::assertStringNotContainsString('Give at least one setting', (string) $this->client->getResponse()->getContent());
        $rule = (new TagRuleStore($this->em))->ruleById($id);
        self::assertNotNull($rule);
        self::assertSame('press', $rule->getTag());
        self::assertSame(self::MISSING_CATEGORY_ID, $rule->getCategoryId());
    }

    /**
     * Store a rule for the tag pr whose category does not exist.
     *
     * @param string|null $fromName From name, null for none
     *
     * @return int Rule id
     */
    private function insertRule(?string $fromName): int
    {
        $rule = new TagRule();
        $rule->setTag('pr');
        $rule->setFromName($fromName);
        $rule->setCategoryId(self::MISSING_CATEGORY_ID);

        return (new TagRuleStore($this->em))->insertRule($rule, 'Someone', new \DateTimeImmutable());
    }
}
