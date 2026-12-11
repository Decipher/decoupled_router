<?php

declare(strict_types=1);

namespace Drupal\decoupled_router\EventSubscriber;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\ContentEntityType;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityMalformedException;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Entity\TranslatableInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\PathProcessor\InboundPathProcessorInterface;
use Drupal\Core\PathProcessor\OutboundPathProcessorInterface;
use Drupal\Core\Routing\RouteMatch;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\Core\Utility\Error;
use Drupal\Component\Plugin\Exception\PluginNotFoundException;
use Drupal\decoupled_router\PathTranslatorEvent;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\language\LanguageNegotiationMethodInterface;
use Drupal\language\Plugin\LanguageNegotiation\LanguageNegotiationUrl;
use Drupal\path_alias\AliasManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Symfony\Component\Routing\Route;

/**
 * Event subscriber that processes a path translation with the router info.
 */
class RouterPathTranslatorSubscriber implements EventSubscriberInterface {
  use StringTranslationTrait;

  /**
   * The decoupled_router.settings config.
   */
  protected Config $decoupledRouterConfig;

  /**
   * The JSON:API query parameter that selects a revision.
   *
   * @see https://www.drupal.org/docs/core-modules-and-themes/core-modules/jsonapi-module/revisions
   */
  protected const RESOURCE_VERSION_PARAMETER = 'resourceVersion';

  /**
   * Determines if a message should be logged if an entity not found.
   */
  protected const LOG_ENTITY_NOT_FOUND = TRUE;

  /**
   * The query parameter that names the language to read the path in.
   *
   * The name matches JSON:API Multilingual, so one value serves both
   * modules. It has to carry an uppercase letter: JSON:API refuses an
   * all-lowercase custom query parameter, see
   * \Drupal\jsonapi\JsonApiSpec::isValidCustomQueryParameter().
   */
  public const LANG_CODE_PARAMETER = 'langCode';

  /**
   * The query parameter that opts into the language fallback chain.
   */
  public const INCLUDE_FALLBACK_PARAMETER = 'includeFallback';

  /**
   * The langcode if added as a prefix to the path.
   */
  protected ?string $langcode = NULL;

  /**
   * Whether a language prefix was removed from the path.
   */
  protected bool $pathHasLanguagePrefix = FALSE;

  /**
   * The langcode the langCode query parameter asked for, if any.
   */
  protected ?string $langCodeParameter = NULL;

  /**
   * Whether the caller opted into the language fallback chain.
   */
  protected bool $includeFallback = FALSE;

  /**
   * The language the negotiation plugin reported for the path, if any.
   */
  protected ?string $pathLanguage = NULL;

  /**
   * Whether the entity has no translation in the language langCode names.
   *
   * The redirect subscriber reads this, so it keeps the 404 rather than
   * answering with the redirect alone.
   */
  protected bool $translationMissing = FALSE;

  /**
   * RouterPathTranslatorSubscriber constructor.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger.
   * @param \Symfony\Component\Routing\Matcher\UrlMatcherInterface $router
   *   The router.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\path_alias\AliasManagerInterface $aliasManager
   *   The alias manager.
   */
  public function __construct(
    protected ContainerInterface $container,
    protected LoggerInterface $logger,
    protected UrlMatcherInterface $router,
    protected ModuleHandlerInterface $moduleHandler,
    protected ConfigFactoryInterface $configFactory,
    protected AliasManagerInterface $aliasManager,
  ) {
    $this->decoupledRouterConfig = $this->configFactory->get('decoupled_router.settings');
  }

  /**
   * Processes a path translation request.
   */
  public function onPathTranslation(PathTranslatorEvent $event): void {
    $response = $event->getResponse();
    if (!$this->readLanguageParameters($event)) {
      return;
    }
    $cacheable_metadata = new CacheableMetadata();
    $path = $this->cleanSubdirInPath($event->getPath(), $event->getRequest());

    // Preserve the original query string and fragment if any.
    $resolved_url_options = UrlHelper::parse($path);
    unset($resolved_url_options['path']);
    $resolved_url_options['absolute'] = $this->decoupledRouterConfig->get('absolute_resolved_urls');

    // If URL is external, we won't perform checks for content in Drupal,
    // but assume that it's working.
    if (UrlHelper::isExternal($path)) {
      $response->setStatusCode(200);
      $response->setData([
        'resolved' => $path,
        'isExternal' => TRUE,
        'isHomePath' => FALSE,
      ]);
      return;
    }

    $path = $this->cleanQueriesAndFragment($path);

    // Get the system path from the alias if applicable. The alias lookup
    // needs the bare path, so this runs after the query string and the
    // fragment are removed.
    if ($this->container->get('language_manager')->isMultilingual()) {
      $path = $this->getPathFromAlias($path, $event->getRequest());

      if ($this->refusesPathLanguage($event, $this->pathLanguage)) {
        return;
      }
      if ($path === NULL) {
        // The 404 is the final answer. A later subscriber that matches the
        // path with the router would find the alias in the language of the
        // current request, which is the answer this refuses.
        $event->stopPropagation();
        return;
      }
    }
    else {
      // With one language there is no path language to work out. The
      // langCode parameter still names the language to describe.
      $this->langcode = $this->langCodeParameter;
    }
    try {
      $match_info = $this->router->match($path);
    }
    catch (ResourceNotFoundException) {
      return;
    }
    catch (MethodNotAllowedException) {
      $response->setStatusCode(403);
      return;
    }
    /** @var \Drupal\Core\Entity\EntityInterface $entity */
    [
      $entity,
      $route_parameter_entity_key,
    ] = $this->findEntityAndKeys($match_info);
    if (!$entity) {
      if (static::LOG_ENTITY_NOT_FOUND) {
        $this->logger->notice('A route has been found but it has no entity information.');
      }
      return;
    }

    // The translation and the revision are chosen from here on, and the
    // answer depends on resourceVersion from the first of them. Record that
    // before any of the returns below.
    $response->addCacheableDependency(
      (new CacheableMetadata())->setCacheContexts(['url.query_args:' . static::RESOURCE_VERSION_PARAMETER])
    );
    // With langCode, the answer also depends on which languages have a path
    // prefix. That holds for a missing translation as much as for a found
    // one.
    if ($this->langCodeParameter !== NULL) {
      $response->addCacheableDependency($this->configFactory->get('language.negotiation'));
    }

    // Get entity translation if applicable.
    if (!empty($this->langcode)) {
      if ($entity instanceof TranslatableInterface && $entity->hasTranslation($this->langcode)) {
        $entity = $entity->getTranslation($this->langcode);
      }
      elseif ($this->langCodeIsStrict() && !$this->isInLanguage($entity, $this->langcode)) {
        if (!$entity instanceof TranslatableInterface) {
          // The caller named a language and did not ask for the fallback
          // chain, so there is nothing to describe. The response keeps the
          // 404 it started with. Saving the entity, or a config override of
          // it, clears a cached copy.
          $this->translationMissing = TRUE;
          $response->addCacheableDependency($entity);
          // The 404 is the final answer. A later subscriber would match the
          // path again and describe the route.
          $event->stopPropagation();
          return;
        }
        // Content is checked again after the access check. The revision the
        // caller named can have a translation this one does not, and a
        // caller who cannot view the entity must not learn which
        // translations it has.
      }
      elseif ($entity instanceof ConfigEntityInterface) {
        // Describe a config entity with the overrides of the language. It
        // keeps its own values where the language has no override.
        $entity = $this->loadConfigEntityInLanguage($entity, $this->langcode);
      }
      elseif (!$this->langCodeIsStrict()) {
        $entity = $this->container->get('entity.repository')->getTranslationFromContext($entity, $this->langcode);
      }
    }

    // Swap in the revision the resourceVersion parameter asks for, so the
    // label and the JSON:API link describe the version the client will fetch.
    // This runs after the translation is selected, because the revision is
    // loaded in the language of the entity handed to it.
    $resource_version = $this->getResourceVersion($event->getRequest());
    if ($resource_version !== NULL) {
      $revision = $this->loadResourceVersion($entity, $resource_version);
      if (!$revision instanceof EntityInterface) {
        // Not a revision of this entity. Ignore the parameter and describe
        // the entity the route loaded.
        $resource_version = NULL;
      }
      else {
        $entity = $revision;
      }
    }
    if ($resource_version === NULL && $entity instanceof RevisionableInterface && $entity->getEntityType()->isRevisionable() && !$entity->isDefaultRevision()) {
      // The route loaded a revision other than the default one, as the latest
      // version page of content_moderation does. Name that revision on the
      // link, or JSON:API returns the default revision under this label. The
      // access check below treats it like a revision the client asked for.
      $resource_version = 'id:' . $entity->getLoadedRevisionId();
    }

    // Read after the revision is chosen. A revision that has no translation in
    // this language falls back to another one, so the language is not known
    // until the entity being described is final.
    $resolved_url_options['language'] = $entity->language();

    $response->addCacheableDependency($entity);
    if ($entity->getEntityType() instanceof ContentEntityType) {
      $can_view = $this->checkViewAccess($entity);
      // Recorded before the response is decided, so that an allowed response
      // carries the same cache contexts as a refused one. Revision access can
      // differ per user, and without this a cached draft label is served to a
      // user the access check would refuse.
      $response->addCacheableDependency($can_view);
      if (!$can_view->isAllowed()) {
        $response->setData([
          'message' => 'Access denied for entity.',
          'details' => 'This user does not have access to view the resolved entity. Please authenticate and try again.',
        ]);
        $response->setStatusCode(403);
        return;
      }
    }

    if (
      $this->langCodeIsStrict()
      && $entity instanceof TranslatableInterface
      && $entity->language()->getId() !== $this->langcode
      && !$this->isInLanguage($entity, $this->langcode)
    ) {
      // The entity, or the revision the caller named, has no translation in
      // the language the caller named, and the caller did not ask for the
      // fallback chain. This runs after the access check, so a caller who
      // cannot view it does not learn which languages it has. The 404 is
      // the final answer.
      $this->translationMissing = TRUE;
      $event->stopPropagation();
      return;
    }

    $entity_type_id = $entity->getEntityTypeId();

    try {
      $canonical_url = $entity->toUrl('canonical', ['absolute' => TRUE])->toString(TRUE);
    }
    catch (EntityMalformedException $e) {
      $response->setData([
        'message' => 'Unable to build entity URL.',
        'details' => 'A valid entity was found but it was impossible to generate a valid canonical URL for it.',
      ]);
      $response->setStatusCode(500);
      // Logging error exceptions.
      Error::logException($this->logger, $e);

      return;
    }
    // JSON:API routes take the entity UUID in their parameter. All other
    // routes take the entity ID. Use the ID when possible, because that gives
    // the canonical form of the URL.
    $entity_param = $match_info[RouteObjectInterface::ROUTE_OBJECT]->getDefault('_is_jsonapi')
      ? $entity->uuid()
      : $entity->id();
    $resolved_url = Url::fromRoute($match_info[RouteObjectInterface::ROUTE_NAME], [
      $route_parameter_entity_key => $entity_param,
    ], $resolved_url_options);

    $resolved_generated_url = $resolved_url->toString(TRUE);
    $response->addCacheableDependency($canonical_url);
    $response->addCacheableDependency($resolved_generated_url);
    $is_home_path = $this->resolvedPathIsHomePath($resolved_url, $cacheable_metadata);

    $label_accessible = $entity->access('view label', NULL, TRUE);
    $response->addCacheableDependency($label_accessible);
    $output = [
      'resolved' => $resolved_generated_url->getGeneratedUrl(),
      'isExternal' => FALSE,
      'isHomePath' => $is_home_path,
      'entity' => [
        'canonical' => $canonical_url->getGeneratedUrl(),
        'type' => $entity_type_id,
        'bundle' => $entity->bundle(),
        'id' => $entity->id(),
        'uuid' => $entity->uuid(),
      ],
    ];

    // Some clients put the langcode in front of the JSON:API path, and a
    // language without a prefix has no such path. So the langcode is only
    // reported to a caller that named a language, and only for a language
    // that has a prefix. With a prefix on the path that is when the entity
    // is in the language of the prefix. With langCode it is the language of
    // the translation described, which shows a caller that sent
    // includeFallback the language it got.
    if ($entity instanceof TranslatableInterface) {
      if ($this->langCodeParameter !== NULL) {
        $reports_langcode = $this->languageHasPathPrefix($entity->language(), $event->getRequest());
      }
      else {
        $reports_langcode = $this->pathHasLanguagePrefix && $entity->language()->getId() === $this->langcode;
      }
      if ($reports_langcode) {
        $output['entity']['langcode'] = $entity->language()->getId();
      }
    }

    if ($label_accessible->isAllowed()) {
      $output['label'] = $entity->label();
    }
    // Allow to alter basic router info.
    $this->moduleHandler->invokeAll('decoupled_router_info_alter', [
      &$output, ['entity' => $entity],
    ]);

    // If the route is JSON API, it means that JSON API is installed and its
    // services can be used.
    if ($this->moduleHandler->moduleExists('jsonapi')) {
      /** @var \Drupal\jsonapi\ResourceType\ResourceTypeRepositoryInterface $rt_repo */
      $rt_repo = $this->container->get('jsonapi.resource_type.repository');
      $rt = $rt_repo->get($entity_type_id, $entity->bundle());
      $type_name = $rt->getTypeName();
      $jsonapi_base_path = Url::fromRoute(
        'jsonapi.resource_list',
        [],
        ['language' => $entity->language()]
      )->toString(TRUE);
      $entry_point_url = Url::fromRoute(
        'jsonapi.resource_list',
        [],
        [
          'absolute' => TRUE,
          'language' => $entity->language(),
        ]
      )->toString(TRUE);
      $route_name = sprintf('jsonapi.%s.individual', $type_name);
      $individual_options = [
        'absolute' => TRUE,
        'language' => $entity->language(),
      ];
      if ($resource_version !== NULL) {
        // Passed as a query option so that other outbound path processors,
        // such as language negotiation, can add their own parameters to the
        // same query string. JSON:API builds its own version links this way.
        // @see \Drupal\jsonapi\JsonApiResource\ResourceObject::createFromEntity()
        $individual_options['query'] = [
          static::RESOURCE_VERSION_PARAMETER => $resource_version,
        ];
      }
      $individual = Url::fromRoute(
        $route_name,
        [
          static::getEntityRouteParameterName($route_name, $entity_type_id) => $entity->uuid(),
        ],
        $individual_options
      )->toString(TRUE);
      $response->addCacheableDependency($entry_point_url);
      $response->addCacheableDependency($individual);
      $output['jsonapi'] = [
        'individual' => $individual->getGeneratedUrl(),
        'resourceName' => $type_name,
        'pathPrefix' => trim($jsonapi_base_path->getGeneratedUrl(), '/'),
        'basePath' => $jsonapi_base_path->getGeneratedUrl(),
        'entryPoint' => $entry_point_url->getGeneratedUrl(),
      ];
      $output['meta'] = [
        'deprecated' => [
          'jsonapi.pathPrefix' => $this->t(
            'This property has been deprecated and will be removed in the next version of Decoupled Router. Use @alternative instead.', ['@alternative' => 'basePath']
          ),
        ],
      ];
    }
    $response->addCacheableDependency($entity);
    $response->addCacheableDependency($this->decoupledRouterConfig);
    $response->addCacheableDependency($cacheable_metadata);
    $response->setStatusCode(200);
    $response->setData($output);

    $event->stopPropagation();
  }

  /**
   * Get the underlying entity and the type of ID param enhancer for the routes.
   *
   * @param array $match_info
   *   The router match info.
   *
   * @return array
   *   The pair of \Drupal\Core\Entity\EntityInterface and bool with the
   *   underlying entity. It also returns the name of the parameter under which
   *   the entity lives in the route ('node' vs 'entity').
   */
  protected function findEntityAndKeys(array $match_info): array {
    $entity = NULL;
    /** @var \Symfony\Component\Routing\Route $route */
    $route = $match_info[RouteObjectInterface::ROUTE_OBJECT];
    $route_parameter_entity_key = 'entity';
    if (
      !empty($match_info['entity']) &&
      $match_info['entity'] instanceof EntityInterface
    ) {
      $entity = $match_info['entity'];
    }
    else {
      $entity_type_id = $this->findEntityTypeFromRoute($route);
      // @todo $match_info[$entity_type_id] is broken for JSON API 2.x routes.
      // Now it will be $match_info[$entity_type_id] for core and
      // $match_info['entity'] for JSON API :-(.
      if (
        !empty($entity_type_id) &&
        !empty($match_info[$entity_type_id]) &&
        $match_info[$entity_type_id] instanceof EntityInterface
      ) {
        $route_parameter_entity_key = $entity_type_id;
        $entity = $match_info[$entity_type_id];
      }
    }

    return [$entity, $route_parameter_entity_key];
  }

  /**
   * Computes the name of the entity route parameter for JSON API routes.
   *
   * @param string $route_name
   *   A JSON API route name.
   * @param string $entity_type_id
   *   The corresponding entity type ID.
   *
   * @return string
   *   Either 'entity' or $entity_type_id.
   *
   * @todo Remove this once decoupled_router requires jsonapi >= 8.x-2.0.
   */
  protected static function getEntityRouteParameterName($route_name, $entity_type_id) {
    static $first;

    if (!isset($first)) {
      $route_parameters = \Drupal::service('router.route_provider')
        ->getRouteByName($route_name)
        ->getOption('parameters');
      $first = isset($route_parameters['entity'])
        ? 'entity'
        : $entity_type_id;
      return $first;
    }

    return $first === 'entity'
      ? 'entity'
      : $entity_type_id;
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    $events[PathTranslatorEvent::TRANSLATE][] = ['onPathTranslation'];
    return $events;
  }

  /**
   * Extracts the entity type for the route parameters.
   *
   * If there are more than one parameter, this function will return the first
   * one.
   *
   * @param \Symfony\Component\Routing\Route $route
   *   The route.
   *
   * @return string|null
   *   The entity type ID or NULL if not found.
   */
  protected function findEntityTypeFromRoute(Route $route) {
    $parameters = (array) $route->getOption('parameters');
    // Find the entity type for the first parameter that has one.
    return array_reduce($parameters, function ($carry, array $parameter) {
      if (!$carry && !empty($parameter['type'])) {
        $parts = explode(':', $parameter['type']);
        // We know that the parameter is for an entity if the type is set to
        // 'entity:<entity-type-id>'.
        if ($parts[0] === 'entity' && !empty($parts[1])) {
          $carry = $parts[1];
        }
      }
      return $carry;
    });
  }

  /**
   * Removes the subdir prefix from the path.
   *
   * @param string $path
   *   The path that can contain the subdir prefix.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request to extract the path prefix from.
   *
   * @return string
   *   The clean path.
   */
  protected function cleanSubdirInPath($path, Request $request): ?string {
    // Remove any possible leading subdir information in case Drupal is
    // installed under http://example.com/d8/index.php
    $regexp = preg_quote($request->getBasePath(), '/');
    return preg_replace(sprintf('/^%s/', $regexp), '', $path);
  }

  /**
   * Removes the query string and the fragment from the path.
   *
   * The router only matches a bare path. The query string and the fragment
   * are captured before this runs and reapplied to the resolved URL.
   *
   * @param string $path
   *   The path, which can carry a query string and a fragment.
   *
   * @return string
   *   The path without the query string and the fragment.
   */
  protected function cleanQueriesAndFragment(string $path): string {
    $path = explode('?', $path)[0];

    return explode('#', $path)[0];
  }

  /**
   * Checks if the resolved path is the home path.
   *
   * @param string|\Drupal\Core\Url $resolved_url
   *   The resolved url from the request.
   * @param \Drupal\Core\Cache\CacheableMetadata|null $cacheable_metadata
   *   The cacheable metadata that will be added to the response.
   *
   * @return bool
   *   True if the resolved path is the home path, false otherwise.
   */
  protected function resolvedPathIsHomePath(string|Url $resolved_url, ?CacheableMetadata $cacheable_metadata = NULL): bool {
    $config = $this->configFactory->get('system.site');
    if ($cacheable_metadata) {
      $cacheable_metadata->addCacheableDependency($config);
    }
    else {
      @trigger_error('The $cacheable_metadata not being an instance of \Drupal\Core\Cache\CacheableMetadata is deprecated in decoupled_router:2.0.6 and is removed in decoupled_router:3.0.0. Pass in a \Drupal\Core\Cache\CacheableMetadata object instead. See https://www.drupal.org/node/3543536', E_USER_DEPRECATED);
    }
    $home_path = $this->configFactory->get('system.site')->get('page.front');
    if ($resolved_url instanceof Url) {
      // Compare in the language of the resolved URL. Without this a prefixed
      // home path never matches the home URL built for the request language.
      $home_url_object = Url::fromUserInput($home_path)
        ->setAbsolute((bool) $resolved_url->getOption('absolute'));
      $language = $resolved_url->getOption('language');
      if ($language) {
        $home_url_object->setOption('language', $language);
      }
      $home_url = $home_url_object->toString();
      $resolved_url = $resolved_url->toString();
    }
    else {
      @trigger_error('The $resolved_url not being an instance of \Drupal\Core\Url is deprecated in decoupled_router:2.0.6 and is removed in decoupled_router:3.0.0. Pass in a Url object instead. See https://www.drupal.org/node/3543536', E_USER_DEPRECATED);
      $home_url = Url::fromUserInput($home_path, ['absolute' => $this->decoupledRouterConfig->get('absolute_resolved_urls')])->toString(TRUE)->getGeneratedUrl();
    }

    return $resolved_url === $home_url;
  }

  /**
   * Reads the langCode and includeFallback query parameters.
   *
   * The rules are JSON:API Multilingual's, down to the messages, so a
   * consumer that sends one value to both modules reads one answer from
   * both. A request that sends neither parameter is unaffected.
   *
   * @param \Drupal\decoupled_router\PathTranslatorEvent $event
   *   The path translation event.
   *
   * @return bool
   *   TRUE to carry on. FALSE when the request was refused, in which case
   *   the response already says why.
   */
  protected function readLanguageParameters(PathTranslatorEvent $event): bool {
    $this->langCodeParameter = NULL;
    $this->includeFallback = FALSE;
    $this->pathLanguage = NULL;
    $this->translationMissing = FALSE;

    $query = $event->getRequest()->query;
    $langcode = $query->getString(static::LANG_CODE_PARAMETER);

    if ($query->has(static::INCLUDE_FALLBACK_PARAMETER)) {
      if ($query->getString(static::INCLUDE_FALLBACK_PARAMETER) !== '1') {
        $this->refuse($event, 400, $this->t(
          'The "@parameter" query parameter only accepts the value "1".',
          ['@parameter' => static::INCLUDE_FALLBACK_PARAMETER]
        ));
        return FALSE;
      }
      if ($langcode === '') {
        $this->refuse($event, 400, $this->t(
          'The "@parameter" query parameter requires the "@required" query parameter.',
          [
            '@parameter' => static::INCLUDE_FALLBACK_PARAMETER,
            '@required' => static::LANG_CODE_PARAMETER,
          ]
        ));
        return FALSE;
      }
      $this->includeFallback = TRUE;
    }

    if ($langcode === '') {
      return TRUE;
    }
    // A non-scalar value, "?langCode[]=de" for example, never arrives here:
    // InputBag::getString() refuses it with a 400 of its own.
    // Whether langCode is accepted depends on the configured languages.
    // Adding or removing one must clear a cached answer either way. The
    // page cache keeps a 4xx response too.
    $definition = $this->container->get('entity_type.manager')->getDefinition('configurable_language', FALSE);
    if ($definition !== NULL) {
      $event->getResponse()->addCacheableDependency(
        (new CacheableMetadata())->setCacheTags($definition->getListCacheTags())
      );
    }
    $languages = $this->container->get('language_manager')->getLanguages();
    if (!isset($languages[$langcode])) {
      // 422 and this wording are JSON:API Multilingual's.
      $this->refuse($event, 422, $this->t(
        'The specified language ("@langcode") is invalid or has not been configured.',
        ['@langcode' => $langcode]
      ));
      return FALSE;
    }

    $this->langCodeParameter = $langcode;

    return TRUE;
  }

  /**
   * Gets the language of the path, unless langCode replaces it.
   *
   * The negotiation plugin can report a language for a path that has none
   * in it. A domain is the host of the translate-path request, and core
   * matches a path with no prefix to the language whose prefix is empty. The
   * caller wrote no language in the path then, so langCode decides instead.
   * The path only has a language of its own when the plugin strips a prefix
   * from it.
   *
   * @param \Drupal\language\LanguageNegotiationMethodInterface&\Drupal\Core\PathProcessor\InboundPathProcessorInterface $method
   *   The URL negotiation plugin.
   * @param string $path
   *   The path to read the language of.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request for the negotiation plugin.
   *
   * @return string|null
   *   The language, or NULL when there is none or langCode replaces it.
   */
  protected function explicitPathLanguage(LanguageNegotiationMethodInterface&InboundPathProcessorInterface $method, string $path, Request $request): ?string {
    $path_langcode = $method->getLangcode($request) ?: NULL;
    if ($path_langcode === NULL || $this->langCodeParameter === NULL) {
      return $path_langcode;
    }

    // Core reads the prefix from the decoded path, so "/%65n" is "en".
    // Compare the decoded path, or an encoded prefix looks like no prefix.
    $decoded = rawurldecode($path);

    return $method->processInbound($decoded, $request) === $decoded ? NULL : $path_langcode;
  }

  /**
   * Refuses a langCode that contradicts the language of the path.
   *
   * A path that carries its own language and a langCode naming another are
   * two assertions that cannot both hold, so answering either one would hide
   * the caller's mistake. The language of the request is a different matter:
   * that is this module's own fallback rather than something the caller
   * said, and replacing it is the whole point of the parameter.
   *
   * @param \Drupal\decoupled_router\PathTranslatorEvent $event
   *   The path translation event.
   * @param string|null $path_langcode
   *   The language the path carries, or NULL when it carries none.
   *
   * @return bool
   *   TRUE when the request was refused.
   */
  protected function refusesPathLanguage(PathTranslatorEvent $event, ?string $path_langcode): bool {
    if ($this->langCodeParameter === NULL || $path_langcode === NULL || $path_langcode === $this->langCodeParameter) {
      return FALSE;
    }
    $this->refuse($event, 422, $this->t(
      'Path language mismatch: the path is in "@path_langcode" and the "@parameter" query parameter asks for "@langcode".',
      [
        '@path_langcode' => $path_langcode,
        '@parameter' => static::LANG_CODE_PARAMETER,
        '@langcode' => $this->langCodeParameter,
      ]
    ));
    // The page cache keeps a 4xx response. A change to the language prefixes
    // must clear this one.
    $event->getResponse()->addCacheableDependency($this->configFactory->get('language.negotiation'));
    return TRUE;
  }

  /**
   * Determines whether URLs in a language carry a path prefix.
   *
   * Asks the URL negotiation plugin, so no prefix configuration is read
   * here. A language that is negotiated by domain, a language with an empty
   * prefix and a language that is not configured have none.
   *
   * @param \Drupal\Core\Language\LanguageInterface $language
   *   The language.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request the path translation call arrived on.
   *
   * @return bool
   *   TRUE when a URL in that language gets a path prefix.
   */
  protected function languageHasPathPrefix(LanguageInterface $language, Request $request): bool {
    $method = $this->getUrlNegotiationMethod();
    if (!$method instanceof OutboundPathProcessorInterface) {
      return FALSE;
    }
    $options = ['language' => $language];
    $method->processOutbound('/', $options, $request);

    // Core swaps "Not specified" for the language of the request. A prefix
    // found that way belongs to the request, not to the language asked about.
    return !empty($options['prefix']) && $options['language']->getId() === $language->getId();
  }

  /**
   * Refuses the request with a status code and a message.
   *
   * A refusal is the final answer, so no other subscriber gets to replace
   * it with a resolution of the same bad request.
   *
   * @param \Drupal\decoupled_router\PathTranslatorEvent $event
   *   The path translation event.
   * @param int $status
   *   The status code.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $message
   *   The message explaining the refusal.
   */
  protected function refuse(PathTranslatorEvent $event, int $status, TranslatableMarkup $message): void {
    $response = $event->getResponse();
    $response->setStatusCode($status);
    $response->setData([
      'message' => $message,
      'details' => $this->t('The request was not processed. Correct the query parameters and try again.'),
    ]);
    $event->stopPropagation();
  }

  /**
   * Determines whether the requested language has to be the one described.
   *
   * The caller named a language and did not ask for the fallback chain, so
   * an entity without that translation has nothing to describe.
   *
   * @return bool
   *   TRUE when a missing translation is a 404 rather than a fallback.
   */
  protected function langCodeIsStrict(): bool {
    return $this->langCodeParameter !== NULL
      && !$this->includeFallback
      && $this->langcode === $this->langCodeParameter;
  }

  /**
   * Determines whether an entity without a translation still fits a language.
   *
   * These are the rules of JSON:API Multilingual. Language-neutral content
   * belongs to no language, so it matches all of them. A config entity is
   * in its own language, and in each language it has a config override in.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity the path resolved to.
   * @param string $langcode
   *   The language the caller named.
   *
   * @return bool
   *   TRUE when the entity can be described in that language.
   */
  protected function isInLanguage(EntityInterface $entity, string $langcode): bool {
    if ($entity instanceof TranslatableInterface) {
      $neutral = [
        LanguageInterface::LANGCODE_NOT_SPECIFIED,
        LanguageInterface::LANGCODE_NOT_APPLICABLE,
      ];
      return in_array($entity->getUntranslated()->language()->getId(), $neutral, TRUE);
    }
    if (!$entity instanceof ConfigEntityInterface) {
      return FALSE;
    }
    if ($entity->language()->getId() === $langcode) {
      return TRUE;
    }
    $language_manager = $this->container->get('language_manager');

    return $language_manager instanceof ConfigurableLanguageManagerInterface
      && !$language_manager->getLanguageConfigOverride($langcode, $entity->getConfigDependencyName())->isNew();
  }

  /**
   * Loads a config entity with the config overrides of a language.
   *
   * The router loads a config entity in the language of the translate-path
   * request. This loads it again in the language of the path. The language
   * manager gets its own override language back afterwards, so the rest of
   * the request is not affected.
   *
   * @param \Drupal\Core\Config\Entity\ConfigEntityInterface $entity
   *   The config entity.
   * @param string $langcode
   *   The language to load it in.
   *
   * @return \Drupal\Core\Config\Entity\ConfigEntityInterface
   *   The config entity in that language, or the one given when it cannot
   *   be loaded again.
   */
  protected function loadConfigEntityInLanguage(ConfigEntityInterface $entity, string $langcode): ConfigEntityInterface {
    $language_manager = $this->container->get('language_manager');
    $language = $language_manager->getLanguage($langcode);
    if (!$language_manager instanceof ConfigurableLanguageManagerInterface || $language === NULL) {
      return $entity;
    }
    $storage = $this->container->get('entity_type.manager')->getStorage($entity->getEntityTypeId());
    $original = $language_manager->getConfigOverrideLanguage();
    try {
      $language_manager->setConfigOverrideLanguage($language);
      $loaded = $storage->loadUnchanged($entity->id());
    }
    finally {
      $language_manager->setConfigOverrideLanguage($original);
      // Do not keep the entity of this language in the static cache.
      $storage->resetCache([$entity->id()]);
    }

    return $loaded instanceof ConfigEntityInterface ? $loaded : $entity;
  }

  /**
   * Convert an alias to its source path.
   *
   * The router matches with the negotiated request language, so an alias
   * behind another language's prefix does not resolve. This method asks the
   * URL negotiation plugin for the path language, resolves the alias in that
   * language, and puts the prefix back.
   *
   * Language negotiation is pluggable. The URL prefix is only one method, so
   * this method uses the negotiation plugin itself and reads no prefix
   * configuration. When URL negotiation is not enabled, the path is returned
   * unchanged.
   *
   * @param string $path
   *   The input path string.
   * @param \Symfony\Component\HttpFoundation\Request $inbound_request
   *   The request the path translation call arrived on.
   *
   * @return string|null
   *   The output path string. NULL when the path is an alias of another
   *   language than its prefix, which does not resolve.
   */
  protected function getPathFromAlias(string $path, Request $inbound_request): ?string {
    $this->langcode = NULL;
    $this->pathHasLanguagePrefix = FALSE;
    $method = $this->getUrlNegotiationMethod();
    if (!$method instanceof InboundPathProcessorInterface) {
      return $path;
    }
    $router_request = $this->createNegotiationRequest($path, $inbound_request);
    $langcode = $this->explicitPathLanguage($method, $path, $router_request);
    if (!$langcode) {
      if ($this->langCodeParameter === NULL) {
        return $path;
      }
      // The path says nothing about its language, which is the case the
      // langCode parameter exists for: an alias of the language whose
      // prefix is empty, or a site that negotiates by domain, by session,
      // by browser or by a custom method. Read the path in the language
      // named, in place of falling back to the language of this request.
      $this->langcode = $this->langCodeParameter;

      // There is no prefix to put back here, so the source path stands on
      // its own and "/" stays "/".
      // The router trims a trailing slash before it looks an alias up, so
      // the lookups here read the same path.
      $alias = rtrim($path, '/') ?: '/';
      $resolved = $this->getPathByEncodedAlias($alias, $this->langCodeParameter);
      $decoded = rawurldecode($alias);
      if ($resolved === $alias && $this->aliasManager->getPathByAlias($decoded) !== $decoded) {
        // There is no alias in the language named. The router would still
        // find one in the language of the current request, so the answer
        // would depend on which endpoint was called.
        return NULL;
      }

      return $resolved === $alias ? $path : $resolved;
    }
    $this->pathLanguage = $langcode;
    $inner_path = $method->processInbound($path, $router_request);
    if ($inner_path === $path) {
      // The plugin found no prefix to strip, so there is no prefix to put
      // back. It still reported a language for this path, by domain or by
      // session for example, and the translation lookup needs it. The
      // redirect subscriber uses the language on the same terms. The alias
      // is looked up in that language as well. The router alone only knows
      // the aliases of the current request language.
      $this->langcode = $langcode;
      return $this->getPathByEncodedAlias($path, $langcode);
    }
    $prefix = $this->splitLanguagePrefix($path, $inner_path);
    if ($prefix === NULL) {
      // The prefix could not be identified. Leave the path alone.
      return $path;
    }
    $this->langcode = $langcode;
    $this->pathHasLanguagePrefix = $prefix !== '';
    $resolved = $this->getPathByEncodedAlias($inner_path, $langcode);
    if ($resolved === $inner_path) {
      // There is no alias in the language of the prefix. The router would
      // still look the path up as an alias in the language of the current
      // request, and find one that Drupal does not serve under this prefix.
      $decoded = rawurldecode($inner_path);
      if ($this->aliasManager->getPathByAlias($decoded) !== $decoded) {
        return NULL;
      }
    }

    return $prefix . ($resolved === '/' ? '' : $resolved);
  }

  /**
   * Looks up the path of an alias that can be URL encoded.
   *
   * A redirect target is a URL that Drupal generated, so its alias is
   * encoded: "/grün" arrives as "/gr%C3%BCn". Aliases are stored decoded.
   *
   * @param string $alias
   *   The alias, encoded or not.
   * @param string $langcode
   *   The language to look the alias up in.
   *
   * @return string
   *   The path of the alias, or the alias as it was given when there is none.
   */
  protected function getPathByEncodedAlias(string $alias, string $langcode): string {
    $decoded = rawurldecode($alias);
    $path = $this->aliasManager->getPathByAlias($decoded, $langcode);

    return $path === $decoded ? $alias : $path;
  }

  /**
   * Builds the request that the negotiation plugin reads a language from.
   *
   * The plugin needs more than the path. Domain negotiation reads the host,
   * so a request built from the path alone always looks like the default
   * domain and reports no language at all. Keep the scheme and the host of
   * the call that arrived, so the path is read on the site it was asked for.
   *
   * @param string $path
   *   The path to build the request for.
   * @param \Symfony\Component\HttpFoundation\Request $inbound_request
   *   The request the path translation call arrived on.
   *
   * @return \Symfony\Component\HttpFoundation\Request
   *   The request for the negotiation plugin.
   */
  protected function createNegotiationRequest(string $path, Request $inbound_request): Request {
    return Request::create($inbound_request->getSchemeAndHttpHost() . $path);
  }

  /**
   * Gets the language prefix that the negotiation plugin removed from a path.
   *
   * The plugin normalises the path it returns, so the inner path is not
   * always a literal tail of the input. A trailing slash is the common case:
   * "/de/node/1/" comes back as "/node/1". Counting characters then leaves
   * the separator in the prefix and builds "/de//node/1", which matches no
   * route. Compare the two paths without their trailing slashes instead.
   *
   * @param string $path
   *   The path as it arrived, including the prefix.
   * @param string $inner_path
   *   The path the plugin returned, without the prefix.
   *
   * @return string|null
   *   The prefix, or NULL when it cannot be identified.
   */
  protected function splitLanguagePrefix(string $path, string $inner_path): ?string {
    $path = rtrim($path, '/');
    $inner_path = rtrim($inner_path, '/');
    if ($inner_path === '') {
      // The path is only the prefix.
      return $path;
    }
    if (!str_ends_with($path, $inner_path)) {
      return NULL;
    }

    return rtrim(substr($path, 0, -strlen($inner_path)), '/');
  }

  /**
   * Get the URL language negotiation method plugin, if the site has one.
   *
   * @return \Drupal\language\LanguageNegotiationMethodInterface|null
   *   The plugin, or NULL when URL negotiation is not available.
   */
  protected function getUrlNegotiationMethod(): ?LanguageNegotiationMethodInterface {
    if (!$this->container->has('language_negotiator')) {
      return NULL;
    }
    /** @var \Drupal\language\LanguageNegotiatorInterface $negotiator */
    $negotiator = $this->container->get('language_negotiator');
    // The negotiator receives the current user from LanguageRequestSubscriber,
    // which only runs for an HTTP request. Code that dispatches the path
    // translation event from Drush, cron or a queue worker leaves it unset,
    // and the plugin then fails on a NULL user. Set it here as well.
    $negotiator->setCurrentUser($this->container->get('current_user'));
    try {
      return $negotiator->getNegotiationMethodInstance(LanguageNegotiationUrl::METHOD_ID);
    }
    catch (PluginNotFoundException) {
      return NULL;
    }
  }

  /**
   * Gets the resourceVersion the client asked for.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request the path translation call arrived on.
   *
   * @return string|null
   *   A version identifier JSON:API understands, or NULL.
   */
  protected function getResourceVersion(Request $request): ?string {
    // Read through all(): get() throws when a caller sends an array.
    $version = $request->query->all()[static::RESOURCE_VERSION_PARAMETER] ?? NULL;
    if (!is_string($version)) {
      return NULL;
    }
    if (in_array($version, ['rel:working-copy', 'rel:latest-version'], TRUE) || preg_match('/^id:[1-9]\d*\z/', $version)) {
      return $version;
    }

    return NULL;
  }

  /**
   * Loads the revision of an entity that a resourceVersion identifies.
   *
   * Mirrors the version negotiators in JSON:API, so the label reported here
   * belongs to the revision the JSON:API link returns.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity the path resolved to.
   * @param string $resource_version
   *   A value returned by getResourceVersion().
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   The revision in the language of the path, or NULL when the entity has
   *   no such revision.
   *
   * @see \Drupal\jsonapi\Revisions\VersionByRel
   * @see \Drupal\jsonapi\Revisions\VersionById
   */
  protected function loadResourceVersion(EntityInterface $entity, string $resource_version): ?EntityInterface {
    // Every content entity implements RevisionableInterface, so ask the entity
    // type. A non-revisionable type has no revision table to load from.
    $storage = $this->container->get('entity_type.manager')->getStorage($entity->getEntityTypeId());
    if (!$entity instanceof RevisionableInterface || !$entity->getEntityType()->isRevisionable() || !$storage instanceof RevisionableStorageInterface) {
      return NULL;
    }

    [, $value] = explode(':', $resource_version, 2);
    // JSON:API reads latest-version as the default revision. The route can
    // load a later one, as the latest version page of content_moderation does.
    $default = $entity->isDefaultRevision() ? $entity : $storage->load($entity->id());
    $revision_id = (int) match (TRUE) {
      $value === 'latest-version' => $default instanceof RevisionableInterface ? $default->getLoadedRevisionId() : 0,
      $value === 'working-copy' => $storage->getLatestRevisionId($entity->id()),
      default => $value,
    };
    $revision = $revision_id === (int) $entity->getLoadedRevisionId()
      ? $entity
      : $storage->loadRevision($revision_id);
    // A revision ID is global to the entity type. Refuse one that belongs to
    // a different entity rather than describe that entity at this path.
    if (!$revision instanceof RevisionableInterface || (string) $revision->id() !== (string) $entity->id()) {
      return NULL;
    }

    if ($revision instanceof TranslatableInterface) {
      // A draft can add a translation the default revision does not have yet,
      // so use the language of the path, not the fallback chosen earlier.
      $langcode = $this->langcode ?: $entity->language()->getId();
      $revision = $revision->hasTranslation($langcode)
        ? $revision->getTranslation($langcode)
        : $this->container->get('entity.repository')->getTranslationFromContext($revision, $langcode);
    }

    return $revision;
  }

  /**
   * Checks view access the way JSON:API does for the same revision.
   *
   * A pending revision needs more than view access to the entity. Without
   * the same checks JSON:API makes, this endpoint would report the draft
   * label to a client that gets a 403 from the JSON:API link.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity or revision to check.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The access result.
   *
   * @see \Drupal\jsonapi\Access\EntityAccessChecker::checkRevisionViewAccess()
   */
  protected function checkViewAccess(EntityInterface $entity): AccessResultInterface {
    $access = $entity->access('view', NULL, TRUE);
    if (!$entity instanceof RevisionableInterface || $entity->isDefaultRevision()) {
      return $access;
    }

    $access = $access->andIf($entity->access('view all revisions', NULL, TRUE));
    if (
      $entity->getEntityType()->hasLinkTemplate('latest-version')
      && $entity->isLatestRevision()
      && $this->container->has('access_check.latest_revision')
      && $this->moduleHandler->moduleExists('jsonapi')
    ) {
      // The content_moderation checker reads the entity off a route match.
      // Hand it a copy of the JSON:API route, as JSON:API itself does.
      $type_name = $this->container->get('jsonapi.resource_type.repository')
        ->get($entity->getEntityTypeId(), $entity->bundle())
        ->getTypeName();
      $route_name = sprintf('jsonapi.%s.individual', $type_name);
      $route = clone $this->container->get('router.route_provider')->getRouteByName($route_name);
      $route->setOption('_content_moderation_entity_type', 'entity');
      $route_match = new RouteMatch($route_name, $route, ['entity' => $entity], ['entity' => $entity->uuid()]);
      $access = $access->andIf(
        $this->container->get('access_check.latest_revision')->access($route, $route_match, $this->container->get('current_user'))
      );
    }

    return $access;
  }

}
