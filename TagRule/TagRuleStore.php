<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\TagRule;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Entity\AuditLog;
use Mautic\EmailBundle\Entity\Email;
use MauticPlugin\RgeStudioConnectorBundle\Entity\EmailRuleSegment;
use MauticPlugin\RgeStudioConnectorBundle\Entity\EmailRuleValues;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRuleSegment;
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
        foreach ([$this->rulesTable(), $this->valuesTable(), $this->ruleSegmentsTable(), $this->emailSegmentsTable()] as $table) {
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
        return $this->rulesWhere(' ORDER BY tag, lang, id');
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

        return $this->rulesWhere(' WHERE tag IN (?) ORDER BY tag, lang, id', [$tags], [ArrayParameterType::STRING]);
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
        return $this->rulesWhere(' WHERE id = ?', [$id])[0] ?? null;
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
     * Insert a new rule with its segments, in one transaction.
     *
     * @param TagRule            $rule     Rule to insert
     * @param string             $userName Name of the Mautic user saving it
     * @param \DateTimeImmutable $now      Current time
     *
     * @return int Id of the new rule
     */
    public function insertRule(TagRule $rule, string $userName, \DateTimeImmutable $now): int
    {
        return $this->connection()->transactional(function (Connection $connection) use ($rule, $userName, $now): int {
            $connection->insert($this->rulesTable(), $this->ruleRow($rule, $userName, $now));
            $id = (int) $connection->lastInsertId();
            $this->replaceSegmentIds($this->ruleSegmentsTable(), 'rule_id', $id, $rule->getSegmentIds());

            return $id;
        });
    }

    /**
     * Update an existing rule and replace its segments, in one transaction. The update locks the rule's row, so a delete
     * at the same moment waits for it.
     *
     * @param TagRule            $rule     Rule to update, with its id
     * @param string             $userName Name of the Mautic user saving it
     * @param \DateTimeImmutable $now      Current time
     *
     * @return bool Whether the rule still exists, false when it was deleted meanwhile
     */
    public function updateRule(TagRule $rule, string $userName, \DateTimeImmutable $now): bool
    {
        return $this->connection()->transactional(function (Connection $connection) use ($rule, $userName, $now): bool {
            $id          = (int) $rule->getId();
            $changedRows = $connection->update($this->rulesTable(), $this->ruleRow($rule, $userName, $now), ['id' => $id]);
            $ruleExists  = (int) $changedRows > 0 || false !== $connection->fetchOne('SELECT 1 FROM '.$this->rulesTable().' WHERE id = ?', [$id]);
            if ($ruleExists) {
                $this->replaceSegmentIds($this->ruleSegmentsTable(), 'rule_id', $id, $rule->getSegmentIds());
            }

            return $ruleExists;
        });
    }

    /**
     * Delete one rule and its segments, in one transaction. The rule's row goes first, so the delete locks the rows in
     * the same order as an update of the rule.
     *
     * @param int $id Rule id
     *
     * @return bool Whether a rule was deleted
     */
    public function deleteRule(int $id): bool
    {
        return $this->connection()->transactional(function (Connection $connection) use ($id): bool {
            $isRuleDeleted = $connection->delete($this->rulesTable(), ['id' => $id]) > 0;
            $connection->delete($this->ruleSegmentsTable(), ['rule_id' => $id]);

            return $isRuleDeleted;
        });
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
        $segmentIds = $this->connection()->fetchFirstColumn('SELECT segment_id FROM '.$this->emailSegmentsTable().' WHERE email_id = ?', [$emailId]);

        return RuleValues::fromRow([RuleValues::SEGMENT_IDS => $segmentIds] + (false === $row ? [] : $row));
    }

    /**
     * Whether the email was saved after the tag rules last wrote into it, read from the stored rows so that changes made
     * to the email during an import do not count. The later of the email's modified date and its newest save in Mautic's
     * audit log decides, because on Mautic 7 an edit leaves the modified date as it was. True when the rules never wrote
     * into it, a time is missing or the audit log no longer holds a save of it, since a change may then be by hand. An
     * import saves the email before it stores what the rules wrote, so only a later save, such as an edit by hand, is
     * after it.
     *
     * @param int $emailId Email id
     *
     * @return bool
     */
    public function isEmailSavedSinceRulesWrote(int $emailId): bool
    {
        $emailsTable   = $this->entityManager->getClassMetadata(Email::class)->getTableName();
        $auditLogTable = $this->entityManager->getClassMetadata(AuditLog::class)->getTableName();
        $isSavedSince  = $this->connection()->fetchOne(
            'SELECT GREATEST(e.date_modified, (SELECT MAX(a.date_added) FROM '.$auditLogTable.' a'
            ." WHERE a.bundle = 'email' AND a.object = 'email' AND a.action IN ('create', 'update') AND a.object_id = e.id)) > v.date_modified"
            .' FROM '.$this->valuesTable().' v JOIN '.$emailsTable.' e ON e.id = v.email_id WHERE v.email_id = ?',
            [$emailId]
        );

        return !is_numeric($isSavedSince) || 0 !== (int) $isSavedSince;
    }

    /**
     * Keep the settings the tag rules wrote into an email, segments included, replacing the ones kept before. Run it
     * inside the import transaction.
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
        $this->replaceSegmentIds($this->emailSegmentsTable(), 'email_id', $emailId, $values->segmentIds());
    }

    /**
     * Rules the SQL after the table name selects, each with its segments, read in one transaction so the rules and their
     * segments come from the same moment.
     *
     * @param string          $sqlAfterTable SQL after the table name: the condition and the order
     * @param list<mixed>     $parameters    Values of its placeholders
     * @param array<int, int> $types         Types of its placeholders that hold lists, ArrayParameterType constants
     *
     * @return list<TagRule>
     */
    private function rulesWhere(string $sqlAfterTable, array $parameters = [], array $types = []): array
    {
        return $this->connection()->transactional(function (Connection $connection) use ($sqlAfterTable, $parameters, $types): array {
            $rows = $connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM '.$this->rulesTable().$sqlAfterTable, $parameters, $types);

            return $this->rulesFromRows($rows);
        });
    }

    /**
     * Rules built from rows of their table, each with its segments.
     *
     * @param list<array<string, mixed>> $rows Rows with every column of the rules table
     *
     * @return list<TagRule>
     */
    private function rulesFromRows(array $rows): array
    {
        $rules = array_map(static fn (array $row): TagRule => TagRule::fromRow($row), $rows);
        if ([] === $rules) {
            return [];
        }

        $segmentIdsByRule = [];
        $segmentRows      = $this->connection()->fetchAllAssociative(
            'SELECT rule_id, segment_id FROM '.$this->ruleSegmentsTable().' WHERE rule_id IN (?)',
            [array_map(static fn (TagRule $rule): int => (int) $rule->getId(), $rules)],
            [ArrayParameterType::INTEGER]
        );
        foreach ($segmentRows as $segmentRow) {
            $ruleId = $segmentRow['rule_id'];
            if (is_numeric($ruleId)) {
                $segmentIdsByRule[(int) $ruleId][] = $segmentRow['segment_id'];
            }
        }
        foreach ($rules as $rule) {
            $rule->setSegmentIds($segmentIdsByRule[(int) $rule->getId()] ?? []);
        }

        return $rules;
    }

    /**
     * Replace the segment ids kept for one rule or one email.
     *
     * @param string    $table      Segments table
     * @param string    $keyColumn  Column of the rule or email id
     * @param int       $key        Rule or email id
     * @param list<int> $segmentIds Segment ids to keep
     *
     * @return void
     */
    private function replaceSegmentIds(string $table, string $keyColumn, int $key, array $segmentIds): void
    {
        $this->connection()->delete($table, [$keyColumn => $key]);
        foreach ($segmentIds as $segmentId) {
            $this->connection()->insert($table, [$keyColumn => $key, 'segment_id' => $segmentId]);
        }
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
     * Rule segments table name with Mautic's prefix.
     *
     * @return string
     */
    private function ruleSegmentsTable(): string
    {
        return $this->entityManager->getClassMetadata(TagRuleSegment::class)->getTableName();
    }

    /**
     * Written segments table name with Mautic's prefix.
     *
     * @return string
     */
    private function emailSegmentsTable(): string
    {
        return $this->entityManager->getClassMetadata(EmailRuleSegment::class)->getTableName();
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
