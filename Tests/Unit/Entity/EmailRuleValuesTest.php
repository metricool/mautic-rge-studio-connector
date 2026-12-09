<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\Entity;

use Doctrine\ORM\Mapping\ClassMetadata;
use MauticPlugin\RgeStudioConnectorBundle\Entity\EmailRuleValues;
use PHPUnit\Framework\TestCase;

final class EmailRuleValuesTest extends TestCase
{
    /**
     * The table keeps one row per email, keyed by the email id, with the values the rules wrote.
     *
     * @return void
     */
    public function testTableMapping(): void
    {
        $metadata = new ClassMetadata(EmailRuleValues::class);
        EmailRuleValues::loadMetadata($metadata);

        self::assertSame(EmailRuleValues::TABLE, $metadata->getTableName());
        self::assertSame(['emailId'], $metadata->getIdentifierFieldNames());
        self::assertTrue($metadata->isIdentifierNatural());

        $expected = [
            'emailId'        => ['email_id', 'integer', null, false],
            'fromName'       => ['from_name', 'string', 255, true],
            'fromAddress'    => ['from_address', 'string', 255, true],
            'replyToAddress' => ['reply_to_address', 'string', 255, true],
            'categoryId'     => ['category_id', 'integer', null, true],
            'dateModified'   => ['date_modified', 'datetime_immutable', null, true],
        ];
        foreach ($expected as $field => [$column, $type, $length, $nullable]) {
            $mapping = $metadata->getFieldMapping($field);
            self::assertSame(
                [$column, $type, $length, $nullable],
                [$mapping['columnName'], $mapping['type'], $mapping['length'] ?? null, $mapping['nullable'] ?? false],
                $field
            );
        }
    }

    /**
     * A new row is for no email and holds no value.
     *
     * @return void
     */
    public function testNewRowIsEmpty(): void
    {
        $values = new EmailRuleValues();

        self::assertSame(0, $values->getEmailId());
        self::assertNull($values->getFromName());
        self::assertNull($values->getFromAddress());
        self::assertNull($values->getReplyToAddress());
        self::assertNull($values->getCategoryId());
        self::assertNull($values->getDateModified());
    }
}
