<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\TagRule;

use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\Settings\ConnectorSettings;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\RuleValues;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleMatcher;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleStore;
use MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\SettingsStub;
use PHPUnit\Framework\TestCase;

final class TagRuleMatcherTest extends TestCase
{
    /**
     * Tags are matched in lower case, once each, and a design without tags reads no rule.
     *
     * @return void
     */
    public function testTagsAreNormalisedBeforeTheLookup(): void
    {
        $store = $this->createMock(TagRuleStore::class);
        $store->expects(self::once())->method('rulesForTags')->with(['pr', 'news'])->willReturn([]);
        $problems = $this->problems();

        $values = (new TagRuleMatcher($store, SettingsStub::create()))->ruleValues([' PR ', 'pr', 'News'], 'es', $problems);

        self::assertSame(array_fill_keys(RuleValues::FIELDS, null), $values->toRow());
        self::assertSame([], $values->ruleLabels);
        self::assertSame($this->problems(), $problems);
    }

    /**
     * A rule for any language applies to every design with the tag, and its label is listed.
     *
     * @return void
     */
    public function testRuleForAnyLanguage(): void
    {
        $values = $this->match([$this->rule('pr', '', 'Press', 'press@example.com', 'reply@example.com', 4)], ['pr'], null);

        self::assertSame([
            RuleValues::FROM_NAME        => 'Press',
            RuleValues::FROM_ADDRESS     => 'press@example.com',
            RuleValues::REPLY_TO_ADDRESS => 'reply@example.com',
            RuleValues::CATEGORY_ID      => 4,
            RuleValues::SEGMENT_IDS      => null,
        ], $values->toRow());
        self::assertSame(['pr'], $values->ruleLabels);
    }

    /**
     * A rule for one language wins over the rule for any language, setting by setting, and the region of the email
     * language falls back to the bare language.
     *
     * @return void
     */
    public function testMostSpecificLanguageWinsPerSetting(): void
    {
        $rules = [
            $this->rule('pr', '', 'Press', 'press@example.com', 'reply@example.com', 4),
            $this->rule('pr', 'pt', 'Imprensa', null, null, null),
            $this->rule('pr', 'pt_BR', null, null, 'brasil@example.com', null),
            $this->rule('pr', 'es', 'Prensa', null, null, 8),
        ];

        $values = $this->match($rules, ['pr'], 'pt_BR');

        self::assertSame([
            RuleValues::FROM_NAME        => 'Imprensa',
            RuleValues::FROM_ADDRESS     => 'press@example.com',
            RuleValues::REPLY_TO_ADDRESS => 'brasil@example.com',
            RuleValues::CATEGORY_ID      => 4,
            RuleValues::SEGMENT_IDS      => null,
        ], $values->toRow());
        self::assertSame(['pr', 'pr (pt)', 'pr (pt_BR)'], $values->ruleLabels);
    }

    /**
     * A rule for a regional language never applies to an email in the bare language, and a design without a known
     * language gets only the rules for any language.
     *
     * @return void
     */
    public function testRegionalRuleNeedsTheRegion(): void
    {
        $rules = [
            $this->rule('pr', '', 'Press', null, null, null),
            $this->rule('pr', 'pt_BR', 'Imprensa Brasil', null, null, null),
        ];

        self::assertSame('Press', $this->match($rules, ['pr'], 'pt')->value(RuleValues::FROM_NAME));
        self::assertSame('Press', $this->match($rules, ['pr'], null)->value(RuleValues::FROM_NAME));
        self::assertSame(['pr'], $this->match($rules, ['pr'], null)->ruleLabels);
    }

    /**
     * Two tags giving different settings combine.
     *
     * @return void
     */
    public function testTagsCombine(): void
    {
        $values = $this->match([
            $this->rule('news', '', null, null, null, 6),
            $this->rule('sender', '', 'Ana', 'ana@example.com', null, null),
        ], ['news', 'sender'], 'en');

        self::assertSame([
            RuleValues::FROM_NAME        => 'Ana',
            RuleValues::FROM_ADDRESS     => 'ana@example.com',
            RuleValues::REPLY_TO_ADDRESS => null,
            RuleValues::CATEGORY_ID      => 6,
            RuleValues::SEGMENT_IDS      => null,
        ], $values->toRow());
        self::assertSame(['news', 'sender'], $values->ruleLabels);
    }

    /**
     * Two tags that give the same value agree, addresses compared without case.
     *
     * @return void
     */
    public function testEqualValuesAgree(): void
    {
        $problems = $this->problems();
        $values   = $this->match([
            $this->rule('news', '', 'Team', 'Team@Example.com', null, 3),
            $this->rule('pr', '', 'Team', 'team@example.com', null, 3),
        ], ['news', 'pr'], 'en', $problems);

        self::assertSame('Team', $values->value(RuleValues::FROM_NAME));
        self::assertSame('Team@Example.com', $values->value(RuleValues::FROM_ADDRESS));
        self::assertSame(3, $values->value(RuleValues::CATEGORY_ID));
        self::assertSame($this->problems(), $problems);
    }

    /**
     * Only addresses are compared without case: From names that differ in case disagree, addresses do not, accented
     * capitals included.
     *
     * @return void
     */
    public function testOnlyAddressesIgnoreCase(): void
    {
        $problems = $this->problems();
        $values   = $this->match([
            $this->rule('news', '', 'Press', 'ÑANDÚ@example.com', 'REPLY@example.com', null),
            $this->rule('pr', '', 'PRESS', 'ñandú@example.com', 'reply@example.com', null),
        ], ['news', 'pr'], 'en', $problems);

        self::assertNull($values->value(RuleValues::FROM_NAME));
        self::assertSame('ÑANDÚ@example.com', $values->value(RuleValues::FROM_ADDRESS));
        self::assertSame('REPLY@example.com', $values->value(RuleValues::REPLY_TO_ADDRESS));
        self::assertSame(['The tag rules for news and pr disagree on the From name, so it was not set.'], $problems[ConnectorSettings::MARKER_OTHER]);
    }

    /**
     * Two tags that disagree on a setting leave it empty and report it, and the other settings still apply.
     *
     * @return void
     */
    public function testDisagreementIsReported(): void
    {
        $problems = $this->problems();
        $values   = $this->match([
            $this->rule('news', '', 'News', 'news@example.com', 'reply@example.com', 3),
            $this->rule('pr', '', 'Press', 'news@example.com', 'reply@example.com', 5),
        ], ['news', 'pr'], 'en', $problems);

        self::assertNull($values->value(RuleValues::FROM_NAME));
        self::assertSame('news@example.com', $values->value(RuleValues::FROM_ADDRESS));
        self::assertSame('reply@example.com', $values->value(RuleValues::REPLY_TO_ADDRESS));
        self::assertNull($values->value(RuleValues::CATEGORY_ID));
        self::assertSame([
            'The tag rules for news and pr disagree on the From name, so it was not set.',
            'The tag rules for news and pr disagree on the category, so it was not set.',
        ], $problems[ConnectorSettings::MARKER_OTHER]);
    }

    /**
     * A language rule wins only over the rules of its own tag: against another tag's rule for any language it is a
     * disagreement, so the setting is left empty and reported.
     *
     * @return void
     */
    public function testLanguageRuleOfOneTagDisagreesWithAnotherTag(): void
    {
        $problems = $this->problems();
        $values   = $this->match([
            $this->rule('news', '', 'Newsletter', null, null, null),
            $this->rule('pr', 'es', 'Prensa', null, null, null),
        ], ['news', 'pr'], 'es', $problems);

        self::assertNull($values->value(RuleValues::FROM_NAME));
        self::assertSame(['news', 'pr (es)'], $values->ruleLabels);
        self::assertSame(['The tag rules for news and pr disagree on the From name, so it was not set.'], $problems[ConnectorSettings::MARKER_OTHER]);
    }

    /**
     * Names in the report list only the tags that give the setting.
     *
     * @return void
     */
    public function testReportNamesOnlyTheTagsGivingTheSetting(): void
    {
        $problems = $this->problems();
        $this->match([
            $this->rule('a', '', null, null, 'a@example.com', null),
            $this->rule('b', '', 'B', null, null, null),
            $this->rule('c', '', null, null, 'c@example.com', null),
        ], ['a', 'b', 'c'], 'en', $problems);

        self::assertSame(['The tag rules for a and c disagree on the Reply-To address, so it was not set.'], $problems[ConnectorSettings::MARKER_OTHER]);
    }

    /**
     * Segments follow the other settings: the rule with the most specific language that gives segments gives all of
     * them, tags giving the same segments in any order agree, and tags giving different segments set none and report it.
     *
     * @return void
     */
    public function testSegmentsFollowTheOtherSettings(): void
    {
        $anyLanguageRule = $this->rule('news', '', 'Newsletter', null, null, null);
        $anyLanguageRule->setSegmentIds([1, 2]);
        $germanRule = $this->rule('news', 'de', null, null, null, null);
        $germanRule->setSegmentIds([30]);
        $spanishRule = $this->rule('news', 'es', 'Boletín', null, null, null);

        self::assertSame('30', $this->match([$anyLanguageRule, $germanRule, $spanishRule], ['news'], 'de_AT')->value(RuleValues::SEGMENT_IDS));
        self::assertSame('1,2', $this->match([$anyLanguageRule, $germanRule, $spanishRule], ['news'], 'es')->value(RuleValues::SEGMENT_IDS));

        $sameSegmentsRule = $this->rule('weekly', '', null, null, null, null);
        $sameSegmentsRule->setSegmentIds([2, 1]);
        $problems = $this->problems();
        self::assertSame('1,2', $this->match([$anyLanguageRule, $sameSegmentsRule], ['news', 'weekly'], 'en', $problems)->value(RuleValues::SEGMENT_IDS));
        self::assertSame([], $problems[ConnectorSettings::MARKER_OTHER]);

        $otherSegmentsRule = $this->rule('weekly', '', null, null, null, null);
        $otherSegmentsRule->setSegmentIds([1]);
        $values = $this->match([$anyLanguageRule, $otherSegmentsRule], ['news', 'weekly'], 'en', $problems);
        self::assertNull($values->value(RuleValues::SEGMENT_IDS));
        self::assertSame('Newsletter', $values->value(RuleValues::FROM_NAME));
        self::assertSame(['The tag rules for news and weekly disagree on the list of segments, so it was not set.'], $problems[ConnectorSettings::MARKER_OTHER]);
    }

    /**
     * Run the matcher over a fixed list of rules, as the store would return them for the tags.
     *
     * @param list<TagRule>               $rules    Rules the store holds
     * @param list<string>                $tags     Design tags
     * @param string|null                 $language Email language
     * @param array<string, list<string>> $problems Problems by marker kind, added to
     *
     * @return RuleValues
     */
    private function match(array $rules, array $tags, ?string $language, array &$problems = []): RuleValues
    {
        $store = $this->createMock(TagRuleStore::class);
        $store->method('rulesForTags')->willReturnCallback(
            static fn (array $requestedTags): array => array_values(array_filter($rules, static fn (TagRule $rule): bool => in_array($rule->getTag(), $requestedTags, true)))
        );

        return (new TagRuleMatcher($store, SettingsStub::create()))->ruleValues($tags, $language, $problems);
    }

    /**
     * One rule.
     *
     * @param string      $tag            Tag
     * @param string      $language       Language, empty for any
     * @param string|null $fromName       From name
     * @param string|null $fromAddress    From address
     * @param string|null $replyToAddress Reply-To address
     * @param int|null    $categoryId     Category id
     *
     * @return TagRule
     */
    private function rule(string $tag, string $language, ?string $fromName, ?string $fromAddress, ?string $replyToAddress, ?int $categoryId): TagRule
    {
        $rule = new TagRule();
        $rule->setTag($tag);
        $rule->setLanguage($language);
        $rule->setFromName($fromName);
        $rule->setFromAddress($fromAddress);
        $rule->setReplyToAddress($replyToAddress);
        $rule->setCategoryId($categoryId);

        return $rule;
    }

    /**
     * Empty problems by marker kind.
     *
     * @return array<string, list<string>>
     */
    private function problems(): array
    {
        return [ConnectorSettings::MARKER_UNSUBSCRIBE => [], ConnectorSettings::MARKER_IMAGES => [], ConnectorSettings::MARKER_OTHER => []];
    }
}
