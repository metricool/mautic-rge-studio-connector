<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\TagRule;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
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
                throw new ConnectorConfigurationException('The plugin table '.$table.' is missing. Reload the plugins.');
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
     * Rules for any of the given tags.
     *
     * The database compares text without case or accents, so the tags are matched again exactly here.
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

        $rules = array_map(static fn (array $row): TagRule => TagRule::fromRow($row), $rows);

        return array_values(array_filter($rules, static fn (TagRule $rule): bool => in_array($rule->getTag(), $tags, true)));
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
     * Insert a new rule or update an existing one.
     *
     * @param TagRule            $rule     Rule to save
     * @param string             $userName Name of the Mautic user saving it
     * @param \DateTimeImmutable $now      Current time
     *
     * @return int Id of the saved rule
     */
    public function saveRule(TagRule $rule, string $userName, \DateTimeImmutable $now): int
    {
        $row = [
            'tag'              => $rule->getTag(),
            'lang'             => $rule->getLanguage(),
            'from_name'        => $rule->getFromName(),
            'from_address'     => $rule->getFromAddress(),
            'reply_to_address' => $rule->getReplyToAddress(),
            'category_id'      => $rule->getCategoryId(),
            'date_modified'    => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'modified_by'      => mb_substr($userName, 0, 191),
        ];

        $id = $rule->getId();
        if (null !== $id) {
            $this->connection()->update($this->rulesTable(), $row, ['id' => $id]);

            return $id;
        }

        $this->connection()->insert($this->rulesTable(), $row);

        return (int) $this->connection()->lastInsertId();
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
