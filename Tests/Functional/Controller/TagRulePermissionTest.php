<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Model\RoleModel;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleStore;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\HttpFoundation\Response;

final class TagRulePermissionTest extends MauticMysqlTestCase
{
    /**
     * Run every request as the fixture user "sales", who is not an administrator.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->clientServer = ['PHP_AUTH_USER' => 'sales', 'PHP_AUTH_PW' => 'Maut1cR0cks!'];
        parent::setUp();
    }

    /**
     * Without the permission the menu item is hidden. Mautic keeps a built menu for the whole PHP process, so this
     * runs in its own process.
     *
     * @runInSeparateProcess
     *
     * @preserveGlobalState disabled
     *
     * @return void
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMenuItemIsHiddenWithoutPermission(): void
    {
        $this->client->request('GET', '/s/dashboard');

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('href="/s/rge-studio/tag-rules"', (string) $this->client->getResponse()->getContent());
    }

    /**
     * Without the permission every page is denied.
     *
     * @return void
     */
    public function testNoPermissionIsDenied(): void
    {
        $id = $this->savedRuleId();

        foreach (['/s/rge-studio/tag-rules', '/s/rge-studio/tag-rules/new', '/s/rge-studio/tag-rules/edit/'.$id] as $url) {
            $this->client->request('GET', $url);
            self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode(), $url);
        }

        $this->client->request('POST', '/s/rge-studio/tag-rules/delete/'.$id, [], [], $this->createAjaxHeaders());
        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        self::assertNotNull((new TagRuleStore($this->em))->ruleById($id));
    }

    /**
     * With view only, the list shows without New, Edit or Delete, and the other pages stay denied.
     *
     * @return void
     */
    public function testViewOnly(): void
    {
        $id = $this->savedRuleId();
        $this->grant(['view']);

        $crawler = $this->client->request('GET', '/s/rge-studio/tag-rules');
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('#rge-tag-rule-'.$id));
        self::assertCount(0, $crawler->filter('#rge-tag-rule-new'));
        self::assertCount(0, $crawler->filter('a[href="/s/rge-studio/tag-rules/edit/'.$id.'"]'));
        self::assertCount(0, $crawler->filter('a[href="/s/rge-studio/tag-rules/delete/'.$id.'"]'));

        $this->client->request('GET', '/s/rge-studio/tag-rules/new');
        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
    }

    /**
     * With full access the user sees every action and can delete.
     *
     * @return void
     */
    public function testFullAccess(): void
    {
        $id = $this->savedRuleId();
        $this->grant(['full']);

        $crawler = $this->client->request('GET', '/s/rge-studio/tag-rules');
        self::assertCount(1, $crawler->filter('#rge-tag-rule-new'));
        self::assertCount(1, $crawler->filter('a[href="/s/rge-studio/tag-rules/edit/'.$id.'"]'));
        self::assertCount(1, $crawler->filter('a[href="/s/rge-studio/tag-rules/delete/'.$id.'"]'));

        $this->client->request('POST', '/s/rge-studio/tag-rules/delete/'.$id, [], [], $this->createAjaxHeaders());
        self::assertNull((new TagRuleStore($this->em))->ruleById($id));
    }

    /**
     * Give the sales user's role the tag rule levels.
     *
     * @param list<string> $levels Permission levels
     *
     * @return void
     */
    private function grant(array $levels): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'sales']);
        self::assertInstanceOf(User::class, $user);
        $role = $user->getRole();
        self::assertInstanceOf(Role::class, $role);

        $roleModel = static::getContainer()->get(RoleModel::class);
        $roleModel->setRolePermissions($role, ['rgestudio:tagrules' => $levels]);
        $this->em->persist($role);
        $this->em->flush();
    }

    /**
     * Id of one saved rule.
     *
     * @return int
     */
    private function savedRuleId(): int
    {
        $rule = new TagRule();
        $rule->setTag('pr');
        $rule->setFromName('Press');

        return (new TagRuleStore($this->em))->insertRule($rule, 'Admin User', new \DateTimeImmutable());
    }
}
