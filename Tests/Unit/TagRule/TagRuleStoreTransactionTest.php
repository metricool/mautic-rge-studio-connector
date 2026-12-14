<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\TagRule;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use MauticPlugin\RgeStudioConnectorBundle\Entity\EmailRuleSegment;
use MauticPlugin\RgeStudioConnectorBundle\Entity\EmailRuleValues;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRuleSegment;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleStore;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class TagRuleStoreTransactionTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $calls = [];

    /**
     * A delete removes the rule's row before its segment rows, in one transaction, so it locks the rows in the same order
     * as an update of the rule and the two cannot wait for each other.
     *
     * @return void
     */
    public function testDeleteRemovesTheRuleRowFirst(): void
    {
        $connection = $this->connection();
        $connection->method('delete')->willReturnCallback(function (string $table): int {
            $this->calls[] = 'delete '.$table;

            return 1;
        });

        self::assertTrue($this->store($connection)->deleteRule(5));
        self::assertSame(['begin', 'delete '.TagRule::TABLE, 'delete '.TagRuleSegment::TABLE, 'commit'], $this->calls);
    }

    /**
     * Each way of reading rules reads the rules and their segments in one transaction, so both come from the same moment.
     *
     * @return void
     */
    public function testRulesAndTheirSegmentsAreReadInOneTransaction(): void
    {
        $connection = $this->connection();
        $connection->method('fetchAllAssociative')->willReturnCallback(function (string $sql): array {
            $isSegmentRead = str_contains($sql, TagRuleSegment::TABLE);
            $this->calls[] = $isSegmentRead ? 'read segments' : 'read rules';

            return $isSegmentRead ? [['rule_id' => 5, 'segment_id' => 3]] : [['id' => 5, 'tag' => 'pr', 'lang' => '', 'from_name' => 'Press']];
        });
        $store = $this->store($connection);

        self::assertSame([3], $store->ruleById(5)?->getSegmentIds());
        self::assertSame([[3]], array_map(static fn (TagRule $rule): array => $rule->getSegmentIds(), $store->allRules()));
        self::assertSame([[3]], array_map(static fn (TagRule $rule): array => $rule->getSegmentIds(), $store->rulesForTags(['pr'])));
        self::assertSame(array_merge(...array_fill(0, 3, ['begin', 'read rules', 'read segments', 'commit'])), $this->calls);
    }

    /**
     * Connection whose transactions run their work between a begin and a commit entry of the calls.
     *
     * @return Connection&MockObject
     */
    private function connection(): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactional')->willReturnCallback(function (\Closure $work) use ($connection): mixed {
            $this->calls[] = 'begin';
            $result        = $work($connection);
            $this->calls[] = 'commit';

            return $result;
        });

        return $connection;
    }

    /**
     * Store over the connection, with the plugin's table names.
     *
     * @param Connection $connection Connection
     *
     * @return TagRuleStore
     */
    private function store(Connection $connection): TagRuleStore
    {
        $ruleMetadata = new ClassMetadata(TagRule::class);
        TagRule::loadMetadata($ruleMetadata);
        $ruleSegmentMetadata = new ClassMetadata(TagRuleSegment::class);
        TagRuleSegment::loadMetadata($ruleSegmentMetadata);
        $valuesMetadata = new ClassMetadata(EmailRuleValues::class);
        EmailRuleValues::loadMetadata($valuesMetadata);
        $emailSegmentMetadata = new ClassMetadata(EmailRuleSegment::class);
        EmailRuleSegment::loadMetadata($emailSegmentMetadata);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->method('getClassMetadata')->willReturnMap([
            [TagRule::class, $ruleMetadata],
            [TagRuleSegment::class, $ruleSegmentMetadata],
            [EmailRuleValues::class, $valuesMetadata],
            [EmailRuleSegment::class, $emailSegmentMetadata],
        ]);

        return new TagRuleStore($entityManager);
    }
}
