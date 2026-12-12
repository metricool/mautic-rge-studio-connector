<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\TagRule;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\EmailBundle\Entity\Email;
use MauticPlugin\RgeStudioConnectorBundle\Entity\EmailRuleValues;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\Import\ConnectorConfigurationException;

class TagRuleStore
{
    private const COLUMNS = 'id, tag, lang, from_name, from_address, reply_to_address, category_id, date_modified, modified_by';

    /**
     * Build the store.
     *
     * @param EntityManagerInterface $entityManager Entity manager whose connection also saves the email
     */
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * Check that the tables of the tag rules exist. Mautic creates them when it reloads its plugins.
     *
     * @return void
     *
     * @throws ConnectorConfigurationException When a table is missing
     */
    public function checkTables(): void
    {
        foreach ([$this->rulesTable(), $this->valuesTable()] as $table) {
            try {
                $this->connection()->fetchOne('SELECT 1 FROM '.$table.' LIMIT 1');
            } catch (TableNotFoundException) {
                throw new ConnectorConfigurationException('The plugin table '.$table.' is missing. Mautic creates it when the plugins are reloaded after the plugin is installed or updated.');
            }
        }
    }

    /**
     * Every rule, by tag and then language, the rules for any language first.
     *
     * @return list<TagRule>
     */
    public function allRules(): array
    {
        $rows = $this->connection()->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM '.$this->rulesTable().' ORDER BY tag, lang, id');

        return array_map(static fn (array $row): TagRule => TagRule::fromRow($row), $rows);
    }

    /**
     * Rules for any of the given tags, matched exactly.
     *
     * @param list<string> $tags Design tags, already in lower case
     *
     * @return list<TagRule>
     */
    public function rulesForTags(array $tags): array
    {
        if ([] === $tags) {
            return [];
        }

        $rows = $this->connection()->fetchAllAssociative(
            'SELECT '.self::COLUMNS.' FROM '.$this->rulesTable().' WHERE tag IN (?) ORDER BY tag, lang, id',
            [$tags],
            [ArrayParameterType::STRING]
        );

        return array_map(static fn (array $row): TagRule => TagRule::fromRow($row), $rows);
    }

    /**
     * One rule by its id, null when it does not exist.
     *
     * @param int $id Rule id
     *
     * @return TagRule|null
     */
    public function ruleById(int $id): ?TagRule
    {
        $row = $this->connection()->fetchAssociative('SELECT '.self::COLUMNS.' FROM '.$this->rulesTable().' WHERE id = ?', [$id]);

        return false === $row ? null : TagRule::fromRow($row);
    }

    /**
     * Whether another rule already exists for the same tag and language.
     *
     * @param TagRule $rule Rule about to be saved
     *
     * @return bool
     */
    public function hasOtherRule(TagRule $rule): bool
    {
        foreach ($this->rulesForTags([$rule->getTag()]) as $other) {
            if ($other->getLanguage() === $rule->getLanguage() && $other->getId() !== $rule->getId()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Insert a new rule.
     *
     * @param TagRule            $rule     Rule to insert
     * @param string             $userName Name of the Mautic user saving it
     * @param \DateTimeImmutable $now      Current time
     *
     * @return int Id of the new rule
     */
    public function insertRule(TagRule $rule, string $userName, \DateTimeImmutable $now): int
    {
        $this->connection()->insert($this->rulesTable(), $this->ruleRow($rule, $userName, $now));

        return (int) $this->connection()->lastInsertId();
    }

    /**
     * Update an existing rule.
     *
     * @param TagRule            $rule     Rule to update, with its id
     * @param string             $userName Name of the Mautic user saving it
     * @param \DateTimeImmutable $now      Current time
     *
     * @return bool Whether the rule still exists, false when it was deleted meanwhile
     */
    public function updateRule(TagRule $rule, string $userName, \DateTimeImmutable $now): bool
    {
        $id          = (int) $rule->getId();
        $changedRows = $this->connection()->update($this->rulesTable(), $this->ruleRow($rule, $userName, $now), ['id' => $id]);

        return (int) $changedRows > 0 || false !== $this->connection()->fetchOne('SELECT 1 FROM '.$this->rulesTable().' WHERE id = ?', [$id]);
    }

    /**
     * Delete one rule.
     *
     * @param int $id Rule id
     *
     * @return bool Whether a rule was deleted
     */
    public function deleteRule(int $id): bool
    {
        return $this->connection()->delete($this->rulesTable(), ['id' => $id]) > 0;
    }

    /**
     * Settings the tag rules last wrote into an email, none when they never wrote any.
     *
     * @param int $emailId Email id
     *
     * @return RuleValues
     */
    public function emailRuleValues(int $emailId): RuleValues
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT from_name, from_address, reply_to_address, category_id FROM '.$this->valuesTable().' WHERE email_id = ?',
            [$emailId]
        );

        return false === $row ? RuleValues::none() : RuleValues::fromRow($row);
    }

    /**
     * Whether the email was saved after the tag rules last wrote into it, read from the stored rows so that changes made
     * to the email during an import do not count. True when the rules never wrote into it or a time is missing, since a
     * change may then be by hand. An import saves the email before it stores what the rules wrote, so only a later save,
     * such as an edit by hand, is after it.
     *
     * @param int $emailId Email id
     *
     * @return bool
     */
    public function isEmailSavedSinceRulesWrote(int $emailId): bool
    {
        $isSavedSince = $this->connection()->fetchOne(
            'SELECT e.date_modified IS NULL OR v.date_modified IS NULL OR e.date_modified > v.date_modified FROM '.$this->valuesTable().' v'
            .' JOIN '.$this->entityManager->getClassMetadata(Email::class)->getTableName().' e ON e.id = v.email_id WHERE v.email_id = ?',
            [$emailId]
        );

        return !is_numeric($isSavedSince) || 0 !== (int) $isSavedSince;
    }

    /**
     * Keep the settings the tag rules wrote into an email, replacing the ones kept before.
     *
     * @param int                $emailId Email id
     * @param RuleValues         $values  Settings written
     * @param \DateTimeImmutable $now     Current time
     *
     * @return void
     */
    public function saveEmailRuleValues(int $emailId, RuleValues $values, \DateTimeImmutable $now): void
    {
        $row = $values->toRow();
        $this->connection()->executeStatement(
            'INSERT INTO '.$this->valuesTable().' (email_id, from_name, from_address, reply_to_address, category_id, date_modified) VALUES (?, ?, ?, ?, ?, ?)'
            .' ON DUPLICATE KEY UPDATE from_name = VALUES(from_name), from_address = VALUES(from_address),'
            .' reply_to_address = VALUES(reply_to_address), category_id = VALUES(category_id), date_modified = VALUES(date_modified)',
            [
                $emailId,
                $row[RuleValues::FROM_NAME],
                $row[RuleValues::FROM_ADDRESS],
                $row[RuleValues::REPLY_TO_ADDRESS],
                $row[RuleValues::CATEGORY_ID],
                $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ]
        );
    }

    /**
     * Columns of a rule as stored, with who saved it and when.
     *
     * @param TagRule            $rule     Rule
     * @param string             $userName Name of the Mautic user saving it, cut to its column
     * @param \DateTimeImmutable $now      Current time
     *
     * @return array<string, string|int|null>
     */
    private function ruleRow(TagRule $rule, string $userName, \DateTimeImmutable $now): array
    {
        return [
            'tag'              => $rule->getTag(),
            'lang'             => $rule->getLanguage(),
            'from_name'        => $rule->getFromName(),
            'from_address'     => $rule->getFromAddress(),
            'reply_to_address' => $rule->getReplyToAddress(),
            'category_id'      => $rule->getCategoryId(),
            'date_modified'    => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'modified_by'      => mb_substr($userName, 0, 191),
        ];
    }

    /**
     * Rules table name with Mautic's prefix.
     *
     * @return string
     */
    private function rulesTable(): string
    {
        return $this->entityManager->getClassMetadata(TagRule::class)->getTableName();
    }

    /**
     * Written values table name with Mautic's prefix.
     *
     * @return string
     */
    private function valuesTable(): string
    {
        return $this->entityManager->getClassMetadata(EmailRuleValues::class)->getTableName();
    }

    /**
     * Connection shared with the entity manager.
     *
     * @return Connection
     */
    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
