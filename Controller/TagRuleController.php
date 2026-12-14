<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Controller;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CategoryBundle\Entity\Category;
use Mautic\CoreBundle\Controller\AbstractFormController;
use Mautic\LeadBundle\Model\ListModel;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\Form\Type\TagRuleType;
use MauticPlugin\RgeStudioConnectorBundle\Security\Permissions\RgeStudioPermissions;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleStore;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class TagRuleController extends AbstractFormController
{
    public const ROUTE_INDEX = 'rge_studio_connector_tag_rules';

    public const ROUTE_NEW = 'rge_studio_connector_tag_rule_new';

    public const ROUTE_EDIT = 'rge_studio_connector_tag_rule_edit';

    private const CONTENT = 'rgeStudioTagRules';

    /**
     * List every tag rule.
     *
     * @param TagRuleStore           $store         Tag rule tables
     * @param EntityManagerInterface $entityManager Entity manager that loads the categories
     * @param ListModel              $segmentModel  Mautic segment model that lists the segments the user may pick
     *
     * @return Response
     */
    public function indexAction(TagRuleStore $store, EntityManagerInterface $entityManager, ListModel $segmentModel): Response
    {
        $this->requirePermission(RgeStudioPermissions::VIEW);

        try {
            $rules = $store->allRules();
        } catch (TableNotFoundException) {
            $rules = [];
            $this->addFlashMessage('mautic.rgestudio.tagrules.table_missing', [], 'error');
        }

        return $this->delegateView([
            'viewParameters' => [
                'rules'      => $rules,
                'categories' => array_flip($this->categoryChoices($entityManager)),
                'segments'   => array_flip($this->segmentChoices($segmentModel)),
                'canCreate'  => $this->security->isGranted(RgeStudioPermissions::CREATE),
                'canEdit'    => $this->security->isGranted(RgeStudioPermissions::EDIT),
                'canDelete'  => $this->security->isGranted(RgeStudioPermissions::DELETE),
            ],
            'contentTemplate' => '@RgeStudioConnector/TagRule/list.html.twig',
            'passthroughVars' => $this->passthroughVars($this->generateUrl(self::ROUTE_INDEX)),
        ]);
    }

    /**
     * Show and save the form for a new tag rule.
     *
     * @param Request                $request       Current request
     * @param TagRuleStore           $store         Tag rule tables
     * @param EntityManagerInterface $entityManager Entity manager that loads the categories
     * @param ListModel              $segmentModel  Mautic segment model that lists the segments the user may pick
     * @param FormFactoryInterface   $formFactory   Form factory
     *
     * @return Response
     */
    public function newAction(Request $request, TagRuleStore $store, EntityManagerInterface $entityManager, ListModel $segmentModel, FormFactoryInterface $formFactory): Response
    {
        $this->requirePermission(RgeStudioPermissions::CREATE);

        return $this->responseUnlessTablesMissing(function () use ($request, $store, $entityManager, $segmentModel, $formFactory): Response {
            $rule = new TagRule();
            $form = $this->ruleForm($rule, $this->generateUrl(self::ROUTE_NEW), $entityManager, $segmentModel, $formFactory);

            return $this->handleForm($request, $rule, $form, $store);
        });
    }

    /**
     * Show and save the form of an existing tag rule. A save of a rule deleted while its form was open shows the form
     * again with what was typed and says why it was not saved.
     *
     * @param Request                $request       Current request
     * @param int                    $objectId      Rule id
     * @param TagRuleStore           $store         Tag rule tables
     * @param EntityManagerInterface $entityManager Entity manager that loads the categories
     * @param ListModel              $segmentModel  Mautic segment model that lists the segments the user may pick
     * @param FormFactoryInterface   $formFactory   Form factory
     *
     * @return Response
     */
    public function editAction(Request $request, int $objectId, TagRuleStore $store, EntityManagerInterface $entityManager, ListModel $segmentModel, FormFactoryInterface $formFactory): Response
    {
        $this->requirePermission(RgeStudioPermissions::EDIT);

        return $this->responseUnlessTablesMissing(function () use ($request, $objectId, $store, $entityManager, $segmentModel, $formFactory): Response {
            $rule = $store->ruleById($objectId);
            if (null === $rule && !$request->isMethod('POST')) {
                return $this->listRedirect('mautic.rgestudio.tagrules.not_found', ['%id%' => $objectId], 'error');
            }

            $rule ??= TagRule::fromRow(['id' => $objectId]);
            $form = $this->ruleForm($rule, $this->generateUrl(self::ROUTE_EDIT, ['objectId' => $objectId]), $entityManager, $segmentModel, $formFactory);

            return $this->handleForm($request, $rule, $form, $store);
        });
    }

    /**
     * Delete a tag rule. Only an AJAX POST deletes, because Mautic checks its token only on those.
     *
     * @param Request      $request  Current request
     * @param int          $objectId Rule id
     * @param TagRuleStore $store    Tag rule tables
     *
     * @return Response
     */
    public function deleteAction(Request $request, int $objectId, TagRuleStore $store): Response
    {
        $this->requirePermission(RgeStudioPermissions::DELETE);

        if (!$request->isXmlHttpRequest()) {
            return $this->listRedirect();
        }

        return $this->responseUnlessTablesMissing(function () use ($objectId, $store): Response {
            $rule = $store->ruleById($objectId);
            if (null === $rule || !$store->deleteRule($objectId)) {
                return $this->listRedirect('mautic.rgestudio.tagrules.not_found', ['%id%' => $objectId], 'error');
            }

            return $this->listRedirect('mautic.rgestudio.tagrules.deleted', ['%rule%' => $rule->label()]);
        });
    }

    /**
     * Response of a tag rule action, or the list with an error when the tag rule tables are missing, because the plugins
     * were not reloaded after the plugin was installed or updated.
     *
     * @param \Closure(): Response $action Action that reads or writes the tag rule tables
     *
     * @return Response
     */
    private function responseUnlessTablesMissing(\Closure $action): Response
    {
        try {
            return $action();
        } catch (TableNotFoundException) {
            return $this->listRedirect('mautic.rgestudio.tagrules.table_missing', [], 'error');
        }
    }

    /**
     * Stop the request when the user lacks the permission.
     *
     * @param string $permission Permission to check
     *
     * @return void
     *
     * @throws AccessDeniedHttpException When the user lacks it
     */
    private function requirePermission(string $permission): void
    {
        if (!$this->security->isGranted($permission)) {
            throw new AccessDeniedHttpException('You do not have access to the tag rules.');
        }
    }

    /**
     * Rule form, posting back to the page that shows it. Mautic's page script puts the page's route in the address bar
     * and jQuery Form posts a form without an action to the address bar, so the action is always set.
     *
     * @param TagRule                $rule          Rule the form edits
     * @param string                 $pageUrl       Address of the page that shows the form
     * @param EntityManagerInterface $entityManager Entity manager that loads the categories
     * @param ListModel              $segmentModel  Mautic segment model that lists the segments the user may pick
     * @param FormFactoryInterface   $formFactory   Form factory
     *
     * @return FormInterface<TagRule>
     */
    private function ruleForm(TagRule $rule, string $pageUrl, EntityManagerInterface $entityManager, ListModel $segmentModel, FormFactoryInterface $formFactory): FormInterface
    {
        return $formFactory->create(TagRuleType::class, $rule, [
            'action'           => $pageUrl,
            'category_choices' => $this->categoryChoices($entityManager),
            'segment_choices'  => $this->segmentChoices($segmentModel),
        ]);
    }

    /**
     * Save a posted rule form, or show the form again.
     *
     * @param Request                $request Current request
     * @param TagRule                $rule    Rule the form edits, changed in place when the form is posted
     * @param FormInterface<TagRule> $form    Rule form
     * @param TagRuleStore           $store   Tag rule tables
     *
     * @return Response
     */
    private function handleForm(Request $request, TagRule $rule, FormInterface $form, TagRuleStore $store): Response
    {
        $isNew = null === $rule->getId();
        if ($request->isMethod('POST')) {
            if ($this->isFormCancelled($form)) {
                return $this->listRedirect();
            }

            if ($this->isFormValid($form) && $this->saveRule($form, $rule, $store)) {
                return $this->listRedirect('mautic.rgestudio.tagrules.saved', ['%rule%' => $rule->label()]);
            }
        }

        return $this->delegateView([
            'viewParameters' => [
                'form'  => $form->createView(),
                'isNew' => $isNew,
            ],
            'contentTemplate' => '@RgeStudioConnector/TagRule/form.html.twig',
            'passthroughVars' => $this->passthroughVars($form->getConfig()->getAction()),
        ]);
    }

    /**
     * Save a valid rule, or add an error to the form when another rule has the same tag and language, or when the rule
     * was deleted while the form was open.
     *
     * @param FormInterface<TagRule> $form  Rule form
     * @param TagRule                $rule  Rule to save
     * @param TagRuleStore           $store Tag rule tables
     *
     * @return bool Whether the rule was saved
     */
    private function saveRule(FormInterface $form, TagRule $rule, TagRuleStore $store): bool
    {
        $error = 'mautic.rgestudio.tagrules.duplicate';
        try {
            if (!$store->hasOtherRule($rule)) {
                $userName = (string) $this->user?->getName();
                $now      = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                if (null === $rule->getId()) {
                    $store->insertRule($rule, $userName, $now);

                    return true;
                }
                if ($store->updateRule($rule, $userName, $now)) {
                    return true;
                }
                $error = 'mautic.rgestudio.tagrules.deleted_meanwhile';
            }
        } catch (UniqueConstraintViolationException) {
        }

        $form->addError(new FormError($this->translator->trans($error)));

        return false;
    }

    /**
     * Go back to the list, with a message when one is given.
     *
     * @param string|null          $message     Flash message key
     * @param array<string, mixed> $vars        Message variables
     * @param string               $messageType Flash type, notice for a done action or error for a failed one
     *
     * @return Response
     */
    private function listRedirect(?string $message = null, array $vars = [], string $messageType = 'notice'): Response
    {
        $flashes = null === $message ? [] : [['msg' => $message, 'msgVars' => $vars, 'type' => $messageType]];
        $listUrl = $this->generateUrl(self::ROUTE_INDEX);

        return $this->postActionRedirect([
            'returnUrl'       => $listUrl,
            'contentTemplate' => self::class.'::indexAction',
            'passthroughVars' => $this->passthroughVars($listUrl),
            'flashes'         => $flashes,
        ]);
    }

    /**
     * Values Mautic's page script needs for a page. It puts the route in the address bar.
     *
     * @param string $pageUrl Address of the page shown
     *
     * @return array<string, string>
     */
    private function passthroughVars(string $pageUrl): array
    {
        return [
            'activeLink'    => '#'.self::ROUTE_INDEX,
            'mauticContent' => self::CONTENT,
            'route'         => $pageUrl,
        ];
    }

    /**
     * Published categories offered for emails, title to id.
     *
     * @param EntityManagerInterface $entityManager Entity manager
     *
     * @return array<string, int>
     */
    private function categoryChoices(EntityManagerInterface $entityManager): array
    {
        $choices = [];
        foreach ($entityManager->getRepository(Category::class)->getCategoryList('email', '', 0) as $category) {
            $id    = is_array($category) ? $category['id'] ?? null : null;
            $title = is_array($category) ? $category['title'] ?? null : null;
            if (is_numeric($id) && is_scalar($title)) {
                $choices[$title.' ('.$id.')'] = (int) $id;
            }
        }

        return $choices;
    }

    /**
     * Segments the user may pick, as in the segment list of an email: published ones that are global or their own, every
     * published one with the permission to see other users' segments. Name to id.
     *
     * @param ListModel $segmentModel Mautic segment model
     *
     * @return array<string, int>
     */
    private function segmentChoices(ListModel $segmentModel): array
    {
        $choices = [];
        foreach ($segmentModel->getUserLists() as $segment) {
            $id   = is_array($segment) ? $segment['id'] ?? null : null;
            $name = is_array($segment) ? $segment['name'] ?? null : null;
            if (is_numeric($id) && is_scalar($name)) {
                $choices[$name.' ('.$id.')'] = (int) $id;
            }
        }

        return $choices;
    }
}
