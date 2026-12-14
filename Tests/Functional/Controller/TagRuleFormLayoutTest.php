<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleStore;
use Symfony\Component\DomCrawler\Crawler;

final class TagRuleFormLayoutTest extends MauticMysqlTestCase
{
    /**
     * The form shows three blocks in order: the design tag, the filters that choose the designs the rule applies to,
     * and the fields it assigns to the email, so the design language reads as a filter and not as a field to fill.
     *
     * @return void
     */
    public function testFormHasTagFilterAndAssignedFieldBlocks(): void
    {
        $crawler = $this->client->request('GET', '/s/rge-studio/tag-rules/new');

        $blocks = $crawler->filter('form[name="tag_rule"] .rge-tag-rule-block');
        self::assertSame(['Design tag', 'Filters', 'Assigned fields'], $blocks->each(static fn (Crawler $block): string => trim($block->filter('.panel-title')->text())));
        self::assertSame(['tag_rule_tag'], $this->fieldIds($blocks->eq(0)));
        self::assertSame(['tag_rule_language'], $this->fieldIds($blocks->eq(1)));
        self::assertSame(['tag_rule_fromName', 'tag_rule_fromAddress', 'tag_rule_replyToAddress', 'tag_rule_categoryId', 'tag_rule_segmentIds'], $this->fieldIds($blocks->eq(2)));
        self::assertSame('Design language', trim($crawler->filter('label[for="tag_rule_language"]')->text()));
    }

    /**
     * The rule list names the language column as the design language it filters on.
     *
     * @return void
     */
    public function testListNamesTheDesignLanguage(): void
    {
        $rule = new TagRule();
        $rule->setTag('pr');
        $rule->setFromName('Press');
        (new TagRuleStore($this->em))->insertRule($rule, 'Someone', new \DateTimeImmutable());

        $crawler = $this->client->request('GET', '/s/rge-studio/tag-rules');

        self::assertContains('Design language', $crawler->filter('#rge-tag-rules-table thead th')->each(static fn (Crawler $header): string => trim($header->text())));
    }

    /**
     * Ids of the rule fields inside a block, in page order.
     *
     * @param Crawler $block Block
     *
     * @return list<string>
     */
    private function fieldIds(Crawler $block): array
    {
        return $block->filter('input[id^="tag_rule_"], select[id^="tag_rule_"]')->each(static fn (Crawler $field): string => (string) $field->attr('id'));
    }
}
