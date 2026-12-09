<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\TagRule;

use Doctrine\DBAL\Exception\TableNotFoundException;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\Settings\ConnectorSettings;

class TagRuleMatcher
{
    public const FIELD_NAMES = [
        RuleValues::FROM_NAME        => 'From name',
        RuleValues::FROM_ADDRESS     => 'From address',
        RuleValues::REPLY_TO_ADDRESS => 'Reply-To address',
        RuleValues::CATEGORY_ID      => 'category',
    ];

    /**
     * Build the matcher.
     *
     * @param TagRuleStore      $store    Tag rule tables
     * @param ConnectorSettings $settings Plugin settings
     */
    public function __construct(private TagRuleStore $store, private ConnectorSettings $settings)
    {
    }

    /**
     * Email settings the tag rules give a design, null when the rule tables are missing.
     *
     * A rule applies when its tag is on the design and its language is the email's language, that language without
     * its region, or any language. Within one tag, each setting comes from the rule with the most specific language
     * that gives it. Across tags, a setting two tags give with different values is not set and is reported.
     *
     * @param list<string>                $tags     Design tags
     * @param string|null                 $language Email language, null when the design has none Mautic knows
     * @param array<string, list<string>> $problems Problems by marker kind, added to
     *
     * @return RuleValues|null
     */
    public function ruleValues(array $tags, ?string $language, array &$problems): ?RuleValues
    {
        $tags = array_values(array_unique(array_map(fn (string $tag): string => $this->settings->normaliseTag($tag), $tags)));

        try {
            $rules = $this->store->rulesForTags($tags);
        } catch (TableNotFoundException) {
            $problems[ConnectorSettings::MARKER_OTHER][] = 'The tag rule tables are missing, so no tag rule was applied. Reload the plugins.';

            return null;
        }

        $languageChain = $this->languageChain($language);
        $rulesByTag    = [];
        $ruleLabels    = [];
        foreach ($rules as $rule) {
            $rank = array_search($rule->getLanguage(), $languageChain, true);
            if (false !== $rank) {
                $rulesByTag[$rule->getTag()][$rank] = $rule;
                $ruleLabels[]                       = $rule->label();
            }
        }

        $tagValues = [];
        foreach ($rulesByTag as $tag => $rulesByRank) {
            ksort($rulesByRank);
            $tagValues[(string) $tag] = $this->tagValues($rulesByRank);
        }

        $values = RuleValues::fromRow([], $ruleLabels);
        foreach (RuleValues::FIELDS as $field) {
            $values = $values->with($field, $this->agreedValue($field, $tagValues, $problems));
        }

        return $values;
    }

    /**
     * Languages a rule may be limited to for an email in this language, the most specific first, any language last.
     *
     * @param string|null $language Email language
     *
     * @return list<string>
     */
    private function languageChain(?string $language): array
    {
        if (null === $language) {
            return [''];
        }

        $bare = explode('_', $language)[0];

        return array_values(array_unique([$language, $bare, '']));
    }

    /**
     * Settings one tag gives: each from its rule with the most specific language that gives it.
     *
     * @param array<int, TagRule> $rulesByRank Rules of the tag, the most specific language first
     *
     * @return RuleValues
     */
    private function tagValues(array $rulesByRank): RuleValues
    {
        $values = RuleValues::none();
        foreach (array_reverse($rulesByRank) as $rule) {
            $ruleValues = RuleValues::fromRule($rule);
            foreach (RuleValues::FIELDS as $field) {
                $value  = $ruleValues->value($field);
                $values = null === $value ? $values : $values->with($field, $value);
            }
        }

        return $values;
    }

    /**
     * Value of one setting that every tag giving it agrees on, null when none gives it or they disagree.
     *
     * Addresses are compared without case.
     *
     * @param string                      $field     One of the RuleValues::FIELDS constants
     * @param array<string, RuleValues>   $tagValues Settings per tag
     * @param array<string, list<string>> $problems  Problems by marker kind, added to
     *
     * @return string|int|null
     */
    private function agreedValue(string $field, array $tagValues, array &$problems): string|int|null
    {
        $valuesByKey = [];
        $tags        = [];
        foreach ($tagValues as $tag => $values) {
            $value = $values->value($field);
            if (null !== $value) {
                $valuesByKey[$this->comparable($field, $value)] ??= $value;
                $tags[]                                           = $tag;
            }
        }

        if (count($valuesByKey) > 1) {
            $problems[ConnectorSettings::MARKER_OTHER][] = 'The tag rules for '.implode(' and ', $tags).' disagree on the '
                .self::FIELD_NAMES[$field].', so it was not set.';

            return null;
        }

        return [] === $valuesByKey ? null : reset($valuesByKey);
    }

    /**
     * Value as compared between tags: addresses in lower case, anything else as it is.
     *
     * @param string     $field One of the RuleValues::FIELDS constants
     * @param string|int $value Value
     *
     * @return string
     */
    private function comparable(string $field, string|int $value): string
    {
        $isAddress = RuleValues::FROM_ADDRESS === $field || RuleValues::REPLY_TO_ADDRESS === $field;

        return $isAddress ? mb_strtolower((string) $value) : (string) $value;
    }
}
