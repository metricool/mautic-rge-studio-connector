<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleStore;

final class TagRuleFormErrorTest extends MauticMysqlTestCase
{
    private const NEW = '/s/rge-studio/tag-rules/new';

    /**
     * An error about the whole rule shows once, since Mautic's form start already prints the form's own errors.
     *
     * @return void
     */
    public function testRuleErrorShowsOnce(): void
    {
        $this->submit(['tag_rule[tag]' => 'pr']);
        self::assertSame(1, substr_count((string) $this->client->getResponse()->getContent(), 'Give at least one setting'));

        $rule = new TagRule();
        $rule->setTag('pr');
        $rule->setFromName('Press');
        (new TagRuleStore($this->em))->insertRule($rule, 'Someone', new \DateTimeImmutable());

        $this->submit(['tag_rule[tag]' => 'pr', 'tag_rule[fromName]' => 'Other']);
        self::assertSame(1, substr_count((string) $this->client->getResponse()->getContent(), 'There is already a rule for this tag and language.'));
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
