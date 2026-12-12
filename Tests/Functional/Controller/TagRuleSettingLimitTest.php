<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleStore;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

final class TagRuleSettingLimitTest extends MauticMysqlTestCase
{
    private const NEW = '/s/rge-studio/tag-rules/new';

    /**
     * A rule setting longer than the 191 characters of the email column it fills is rejected, and one of 191 is saved.
     *
     * @param string $field Form field name
     * @param string $tail  End of a value that makes it an address where the field needs one
     *
     * @return void
     *
     * @dataProvider settingFields
     */
    #[DataProvider('settingFields')]
    public function testSettingLongerThanTheEmailColumnIsRejected(string $field, string $tail): void
    {
        $this->submit(['tag_rule[tag]' => 'pr', 'tag_rule['.$field.']' => str_repeat('a', 192 - strlen($tail)).$tail]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('It should have 191 characters or less.', (string) $this->client->getResponse()->getContent());
        self::assertSame([], (new TagRuleStore($this->em))->allRules());

        $fittingValue = str_repeat('a', 191 - strlen($tail)).$tail;
        $this->submit(['tag_rule[tag]' => 'pr', 'tag_rule['.$field.']' => $fittingValue]);

        $rules = (new TagRuleStore($this->em))->allRules();
        self::assertCount(1, $rules);
        self::assertContains($fittingValue, [$rules[0]->getFromName(), $rules[0]->getFromAddress(), $rules[0]->getReplyToAddress()]);
    }

    /**
     * Rule settings that fill an email column, with the end that makes the value an address where one is needed.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function settingFields(): iterable
    {
        yield 'From name' => ['fromName', ''];
        yield 'From address' => ['fromAddress', '@example.com'];
        yield 'Reply-To address' => ['replyToAddress', '@example.com'];
    }

    /**
     * Open the New form, set the values and press Save.
     *
     * @param array<string, string> $values Field values by name
     *
     * @return void
     */
    private function submit(array $values): void
    {
        $crawler = $this->client->request('GET', self::NEW);
        $form    = $crawler->filter('button[name="tag_rule[buttons][save]"]')->form();
        $form->setValues($values);
        $this->client->submit($form);
    }
}
