<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional\Controller;

use Mautic\CategoryBundle\Entity\Category;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

final class TagRuleControllerTest extends MauticMysqlTestCase
{
    private const LIST = '/s/rge-studio/tag-rules';
    private const NEW  = '/s/rge-studio/tag-rules/new';

    /**
     * The menu leads to the page. Mautic keeps a built menu for the whole PHP process, so this runs in its own process.
     *
     * @runInSeparateProcess
     *
     * @preserveGlobalState disabled
     *
     * @return void
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMenuItem(): void
    {
        $this->client->request('GET', '/s/dashboard');

        self::assertStringContainsString('href="'.self::LIST.'"', (string) $this->client->getResponse()->getContent());
    }

    /**
     * The page shows the empty list and the New button.
     *
     * @return void
     */
    public function testEmptyList(): void
    {
        $crawler = $this->client->request('GET', self::LIST);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('#rge-tag-rules-empty'));
        self::assertCount(1, $crawler->filter('#rge-tag-rule-new'));

        $this->client->request('GET', self::NEW);
        self::assertStringContainsString('New tag rule', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('Edit tag rule', (string) $this->client->getResponse()->getContent());
    }

    /**
     * A rule saved through the form is stored with its tag in lower case and listed.
     *
     * @return void
     */
    public function testCreateRule(): void
    {
        $category = $this->category('Press');

        $this->submit(self::NEW, [
            'tag_rule[tag]'            => ' PR ',
            'tag_rule[language]'       => 'es',
            'tag_rule[fromName]'       => 'Equipo de prensa',
            'tag_rule[fromAddress]'    => 'prensa@example.com',
            'tag_rule[replyToAddress]' => 'reply@example.com',
            'tag_rule[categoryId]'     => (string) $category->getId(),
        ]);

        $this->assertRedirectToTheList();
        self::assertStringContainsString('Tag rule pr (es) saved.', (string) $this->client->getResponse()->getContent());
        $rules = $this->store()->allRules();
        self::assertCount(1, $rules);
        self::assertSame('pr (es)', $rules[0]->label());
        self::assertSame('Equipo de prensa', $rules[0]->getFromName());
        self::assertSame('prensa@example.com', $rules[0]->getFromAddress());
        self::assertSame('reply@example.com', $rules[0]->getReplyToAddress());
        self::assertSame($category->getId(), $rules[0]->getCategoryId());
        self::assertNotEmpty($rules[0]->getModifiedBy());
        self::assertNotNull($rules[0]->getDateModified());

        $crawler = $this->client->request('GET', self::LIST);
        $row     = $crawler->filter('#rge-tag-rule-'.$rules[0]->getId());
        self::assertCount(1, $row);
        self::assertStringContainsString('Equipo de prensa', $row->text());
        self::assertStringContainsString('Press ('.$category->getId().')', $row->text());
    }

    /**
     * Each wrong value shows its error and saves nothing.
     *
     * @param array<string, string> $values Form values
     * @param string                $error  Error shown
     *
     * @return void
     *
     * @dataProvider wrongValues
     */
    #[DataProvider('wrongValues')]
    public function testWrongValuesAreRejected(array $values, string $error): void
    {
        $this->submit(self::NEW, $values + ['tag_rule[tag]' => 'pr']);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString($error, (string) $this->client->getResponse()->getContent());
        self::assertSame([], $this->store()->allRules());
    }

    /**
     * Form values that cannot be saved, with the error each shows.
     *
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function wrongValues(): iterable
    {
        yield 'no setting' => [[], 'Give at least one setting'];
        yield 'no tag' => [['tag_rule[tag]' => ' ', 'tag_rule[fromName]' => 'Press'], 'Enter the design tag.'];
        yield 'comma in the tag' => [['tag_rule[tag]' => 'pr,news', 'tag_rule[fromName]' => 'Press'], 'A tag cannot hold a comma'];
        yield 'tag too long once in lower case' => [['tag_rule[tag]' => str_repeat('İ', 191), 'tag_rule[fromName]' => 'Press'], 'A tag can have at most 191 characters.'];
        yield 'bad From address' => [['tag_rule[fromAddress]' => 'not an address'], 'This value is not a valid email address.'];
        yield 'bad Reply-To address' => [['tag_rule[replyToAddress]' => 'reply@'], 'This value is not a valid email address.'];
    }

    /**
     * A second rule for the same tag and language is rejected, while another language is fine.
     *
     * @return void
     */
    public function testDuplicateIsRejected(): void
    {
        $this->store()->insertRule($this->rule('pr', 'es', 'Prensa'), 'Admin User', new \DateTimeImmutable());

        $this->submit(self::NEW, ['tag_rule[tag]' => 'PR', 'tag_rule[language]' => 'es', 'tag_rule[fromName]' => 'Other']);
        self::assertStringContainsString('There is already a rule for this tag and language.', (string) $this->client->getResponse()->getContent());
        self::assertCount(1, $this->store()->allRules());

        $this->submit(self::NEW, ['tag_rule[tag]' => 'pr', 'tag_rule[fromName]' => 'Press']);
        self::assertCount(2, $this->store()->allRules());
    }

    /**
     * An existing rule opens with its values and is saved in place.
     *
     * @return void
     */
    public function testEditRule(): void
    {
        $id = $this->store()->insertRule($this->rule('pr', '', 'Press'), 'Someone', new \DateTimeImmutable());

        $crawler = $this->client->request('GET', '/s/rge-studio/tag-rules/edit/'.$id);
        self::assertSame('Press', $crawler->filter('#tag_rule_fromName')->attr('value'));
        self::assertStringContainsString('Edit tag rule', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('New tag rule', (string) $this->client->getResponse()->getContent());

        $this->submit('/s/rge-studio/tag-rules/edit/'.$id, ['tag_rule[fromName]' => 'Press office', 'tag_rule[replyToAddress]' => 'office@example.com']);

        $this->assertRedirectToTheList();
        $rule = $this->store()->ruleById($id);
        self::assertNotNull($rule);
        self::assertSame('Press office', $rule->getFromName());
        self::assertSame('office@example.com', $rule->getReplyToAddress());
        self::assertCount(1, $this->store()->allRules());
    }

    /**
     * A rule deleted while its form was open is not created again, and the form comes back with what was typed and says
     * why.
     *
     * @return void
     */
    public function testRuleDeletedWhileOpenIsNotSaved(): void
    {
        $id      = $this->store()->insertRule($this->rule('pr', '', 'Press'), 'Admin User', new \DateTimeImmutable());
        $crawler = $this->client->request('GET', '/s/rge-studio/tag-rules/edit/'.$id);
        $form    = $crawler->filter('button[name="tag_rule[buttons][save]"]')->form();
        $form->setValues(['tag_rule[fromName]' => 'Press office']);

        $this->store()->deleteRule($id);
        $crawler = $this->client->submit($form);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('This rule was deleted while the form was open, so it was not saved.', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('Tag rule pr saved.', (string) $this->client->getResponse()->getContent());
        self::assertSame('Press office', $crawler->filter('#tag_rule_fromName')->attr('value'));
        self::assertSame([], $this->store()->allRules());
    }

    /**
     * Cancelling the form saves nothing.
     *
     * @return void
     */
    public function testCancelSavesNothing(): void
    {
        $crawler = $this->client->request('GET', self::NEW);
        $form    = $crawler->filter('button[name="tag_rule[buttons][cancel]"]')->form();
        $form->setValues(['tag_rule[tag]' => 'pr', 'tag_rule[fromName]' => 'Press']);
        $this->client->submit($form);

        $this->assertRedirectToTheList();
        self::assertSame([], $this->store()->allRules());
    }

    /**
     * An unknown rule goes back to the list.
     *
     * @return void
     */
    public function testUnknownRuleGoesBackToTheList(): void
    {
        $this->client->request('GET', '/s/rge-studio/tag-rules/edit/999999');

        $this->assertRedirectToTheList();
        self::assertStringContainsString('Tag rule 999999 does not exist.', (string) $this->client->getResponse()->getContent());
    }

    /**
     * Only an AJAX POST with Mautic's token deletes a rule.
     *
     * @return void
     */
    public function testDeleteNeedsAnAjaxPost(): void
    {
        $id  = $this->store()->insertRule($this->rule('pr', '', 'Press'), 'Admin User', new \DateTimeImmutable());
        $url = '/s/rge-studio/tag-rules/delete/'.$id;

        $this->client->request('GET', $url);
        self::assertContains($this->client->getResponse()->getStatusCode(), [Response::HTTP_NOT_FOUND, Response::HTTP_METHOD_NOT_ALLOWED]);

        $this->client->request('POST', $url);
        $this->assertRedirectToTheList();
        self::assertNotNull($this->store()->ruleById($id));

        $this->client->request('POST', $url, [], [], $this->createAjaxHeaders());
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->store()->ruleById($id));
        $answer = $this->ajaxAnswer();
        self::assertStringContainsString('Tag rule pr deleted.', $answer['flashes']);
        self::assertStringContainsString('id="rge-tag-rules"', $answer['newContent']);

        $this->client->request('POST', $url, [], [], $this->createAjaxHeaders());
        self::assertMatchesRegularExpression('/alert-(growl--error|danger)[^>]*>\s*<span>Tag rule '.$id.' does not exist\./', $this->ajaxAnswer()['flashes']);
    }

    /**
     * Opening a rule that does not exist goes back to the list with the message styled as an error.
     *
     * @return void
     */
    public function testUnknownRuleIsAnError(): void
    {
        $this->client->request('GET', '/s/rge-studio/tag-rules/edit/999999', [], [], $this->createAjaxHeaders());

        self::assertMatchesRegularExpression('/alert-(growl--error|danger)[^>]*>\s*<span>Tag rule 999999 does not exist\./', $this->ajaxAnswer()['flashes']);
    }

    /**
     * Mautic's page script gets the menu link, the content name and the address of the page.
     *
     * @return void
     */
    public function testAjaxListGivesThePageValues(): void
    {
        $this->client->request('GET', self::LIST, [], [], $this->createAjaxHeaders());

        $answer = $this->ajaxAnswer();
        self::assertSame('#rge_studio_connector_tag_rules', $answer['activeLink']);
        self::assertSame('rgeStudioTagRules', $answer['mauticContent']);
        self::assertStringEndsWith(self::LIST, $answer['route']);
        self::assertStringContainsString('id="rge-tag-rules-empty"', $answer['newContent']);
    }

    /**
     * The New and Edit pages opened by their buttons give Mautic's page script their own address, and their form posts
     * to it.
     *
     * @return void
     */
    public function testFormPagesGiveTheirOwnAddress(): void
    {
        $id = $this->store()->insertRule($this->rule('pr', '', 'Press'), 'Someone', new \DateTimeImmutable());

        foreach ([self::NEW, '/s/rge-studio/tag-rules/edit/'.$id] as $pageUrl) {
            $this->client->request('GET', $pageUrl, [], [], $this->createAjaxHeaders());

            $answer = $this->ajaxAnswer();
            self::assertStringEndsWith($pageUrl, $answer['route']);
            self::assertStringEndsWith($pageUrl, (string) (new Crawler($answer['newContent']))->filter('form[name="tag_rule"]')->attr('action'));
        }
    }

    /**
     * A rule made and then changed through the pages the buttons open is saved, posted where the browser posts it.
     *
     * @return void
     */
    public function testRuleSavedAsTheBrowserPostsIt(): void
    {
        $this->postAsTheBrowser(self::NEW, ['tag_rule[tag]' => 'pr', 'tag_rule[fromName]' => 'Press']);

        self::assertStringContainsString('Tag rule pr saved.', $this->ajaxAnswer()['flashes']);
        $rules = $this->store()->allRules();
        self::assertCount(1, $rules);

        $this->postAsTheBrowser('/s/rge-studio/tag-rules/edit/'.$rules[0]->getId(), ['tag_rule[fromName]' => 'Press office']);

        self::assertStringContainsString('Tag rule pr saved.', $this->ajaxAnswer()['flashes']);
        self::assertSame('Press office', $this->store()->ruleById((int) $rules[0]->getId())?->getFromName());
    }

    /**
     * A form shown again with an error keeps its own address, so the next Save posts to it and saves.
     *
     * @return void
     */
    public function testRejectedFormKeepsItsAddress(): void
    {
        $this->postAsTheBrowser(self::NEW, ['tag_rule[tag]' => 'pr', 'tag_rule[fromAddress]' => 'not an address']);

        $answer = $this->ajaxAnswer();
        self::assertStringContainsString('This value is not a valid email address.', $answer['newContent']);
        self::assertStringEndsWith(self::NEW, $answer['route']);
        self::assertSame([], $this->store()->allRules());

        $this->postFormAsTheBrowser($answer, ['tag_rule[fromAddress]' => 'press@example.com']);

        self::assertStringContainsString('Tag rule pr saved.', $this->ajaxAnswer()['flashes']);
        self::assertCount(1, $this->store()->allRules());
    }

    /**
     * Every published email category is offered in the form.
     *
     * @return void
     */
    public function testFormOffersEveryEmailCategory(): void
    {
        $press = $this->category('Press');
        $news  = $this->category('News');

        $crawler = $this->client->request('GET', self::NEW);
        $values  = $crawler->filter('#tag_rule_categoryId option')->each(static fn (Crawler $option): string => (string) $option->attr('value'));

        self::assertContains((string) $press->getId(), $values);
        self::assertContains((string) $news->getId(), $values);
    }

    /**
     * Text values of the last AJAX answer.
     *
     * @return array{flashes: string, newContent: string, activeLink: string, mauticContent: string, route: string}
     */
    private function ajaxAnswer(): array
    {
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($answer);

        $text = static fn (string $key): string => is_scalar($answer[$key] ?? null) ? (string) $answer[$key] : '';

        return [
            'flashes'       => $text('flashes'),
            'newContent'    => $text('newContent'),
            'activeLink'    => $text('activeLink'),
            'mauticContent' => $text('mauticContent'),
            'route'         => $text('route'),
        ];
    }

    /**
     * Check that the last answer sent the browser back to the list, whether or not the client follows redirects.
     *
     * @return void
     */
    private function assertRedirectToTheList(): void
    {
        $response = $this->client->getResponse();
        $location = $response->isRedirect() ? (string) $response->headers->get('Location') : $this->client->getRequest()->getUri();

        self::assertStringEndsWith(self::LIST, $location);
        self::assertContains($response->getStatusCode(), [Response::HTTP_OK, Response::HTTP_FOUND]);
    }

    /**
     * Open a form, set the values and press Save.
     *
     * @param string                $url    Form address
     * @param array<string, string> $values Field values by name
     *
     * @return void
     */
    private function submit(string $url, array $values): void
    {
        $crawler = $this->client->request('GET', $url);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $form = $crawler->filter('button[name="tag_rule[buttons][save]"]')->form();
        $form->setValues($values);
        $this->client->submit($form);
    }

    /**
     * Open a form page by AJAX as its button does, set the values and press Save as the browser does.
     *
     * @param string                $pageUrl Form page address
     * @param array<string, string> $values  Field values by name
     *
     * @return void
     */
    private function postAsTheBrowser(string $pageUrl, array $values): void
    {
        $this->client->request('GET', $pageUrl, [], [], $this->createAjaxHeaders());
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $this->postFormAsTheBrowser($this->ajaxAnswer(), $values);
    }

    /**
     * Press Save on the form of an AJAX answer as the browser does. Mautic's page script puts the answer's route in the
     * address bar, and jQuery Form posts a form without an action to the address bar.
     *
     * @param array{newContent: string, route: string} $answer AJAX answer that shows the form
     * @param array<string, string>                    $values Field values by name
     *
     * @return void
     */
    private function postFormAsTheBrowser(array $answer, array $values): void
    {
        $page = new Crawler($answer['newContent'], 'http://localhost'.$answer['route']);
        $form = $page->filter('button[name="tag_rule[buttons][save]"]')->form();
        $form->setValues($values);

        $this->client->request('POST', (string) parse_url($form->getUri(), PHP_URL_PATH), $form->getPhpValues(), [], $this->createAjaxHeaders());
    }

    /**
     * Store over the test database.
     *
     * @return TagRuleStore
     */
    private function store(): TagRuleStore
    {
        return new TagRuleStore($this->em);
    }

    /**
     * Rule giving a From name.
     *
     * @param string $tag      Tag
     * @param string $language Language, empty for any
     * @param string $fromName From name
     *
     * @return TagRule
     */
    private function rule(string $tag, string $language, string $fromName): TagRule
    {
        $rule = new TagRule();
        $rule->setTag($tag);
        $rule->setLanguage($language);
        $rule->setFromName($fromName);

        return $rule;
    }

    /**
     * Saved email category.
     *
     * @param string $title Title
     *
     * @return Category
     */
    private function category(string $title): Category
    {
        $category = new Category();
        $category->setTitle($title);
        $category->setAlias(strtolower($title));
        $category->setBundle('email');
        $category->setIsPublished(true);
        $this->em->persist($category);
        $this->em->flush();

        return $category;
    }
}
