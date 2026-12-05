<?php

declare(strict_types=1);

namespace Drupal\Tests\decoupled_router\Kernel;

use Drupal\Component\Plugin\Exception\PluginNotFoundException;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\PathProcessor\InboundPathProcessorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\decoupled_router\PathTranslatorEvent;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\language\LanguageNegotiationMethodInterface;
use Drupal\language\LanguageNegotiatorInterface;
use Drupal\language\Plugin\LanguageNegotiation\LanguageNegotiationUrl;
use Drupal\redirect\Entity\Redirect;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests path translation for paths that carry a language prefix #3111456.
 *
 * The router matches with the negotiated request language. An alias behind
 * another language's prefix does not resolve without the alias mapping this
 * module adds. These tests cover the behaviour matrix for that mapping.
 *
 * @group decoupled_router
 * @coversDefaultClass \Drupal\decoupled_router\EventSubscriber\RouterPathTranslatorSubscriber
 */
#[Group('decoupled_router')]
#[RunTestsInSeparateProcesses]
final class LanguagePrefixPathTranslatorTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'user',
    'system',
    'field',
    'filter',
    'text',
    'file',
    'entity_test',
    'path',
    'path_alias',
    'serialization',
    'jsonapi',
    'language',
    'content_translation',
    'link',
    'views',
    'redirect',
    'decoupled_router',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);

    // The parent class clears these tags.
    $container->getDefinition('path_alias.path_processor')
      ->addTag('path_processor_inbound', ['priority' => 100])
      ->addTag('path_processor_outbound', ['priority' => 300]);

    $container->set('cache.data', new NullBackend('data'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['user', 'system', 'language', 'redirect', 'decoupled_router']);
    $this->installEntitySchema('user');
    $this->container->get('entity_type.manager')->getStorage('user')
      ->create([
        'uid' => 0,
        'status' => 0,
        'name' => '',
      ])
      ->save();

    $this->installEntitySchema('entity_test_mul');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');

    ConfigurableLanguage::createFromLangcode('de')->save();
    $this->config('language.negotiation')
      ->set('url.prefixes', ['en' => '', 'de' => 'de'])
      ->save();
    $this->config('language.types')
      ->set('negotiation.language_interface.enabled', ['language-url' => 0])
      ->save();

    // Rebuild so the negotiator picks up the new language and config.
    $this->container->get('kernel')->rebuildContainer();

    $this->grantPermissions(
      Role::load(RoleInterface::ANONYMOUS_ID),
      ['access content', 'view test entity']
    );
  }

  /**
   * Creates a German-only test entity with a German alias.
   */
  protected function createGermanEntity(string $alias = '/hallowelt'): ContentEntityInterface {
    /** @var \Drupal\Core\Entity\ContentEntityInterface $entity */
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mul')
      ->create([
        'name' => 'Hallo Welt',
        'langcode' => 'de',
      ]);
    $entity->save();

    $this->container->get('entity_type.manager')->getStorage('path_alias')
      ->create([
        'path' => '/entity_test_mul/manage/' . $entity->id(),
        'alias' => $alias,
        'langcode' => 'de',
      ])
      ->save();

    return $entity;
  }

  /**
   * Creates a test entity in English with a German translation.
   */
  protected function createTranslatedEntity(): ContentEntityInterface {
    // Viewing a translation that is not the default one needs its own
    // permission, see EntityTestAccessControlHandler.
    $this->grantPermissions(
      Role::load(RoleInterface::ANONYMOUS_ID),
      ['view test entity translations']
    );
    /** @var \Drupal\Core\Entity\ContentEntityInterface $entity */
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mul')
      ->create(['name' => 'English name', 'langcode' => 'en']);
    $entity->addTranslation('de', ['name' => 'Deutscher Name']);
    $entity->save();

    return $entity;
  }

  /**
   * Translates a path and returns the decoded response body.
   */
  protected function translate(string $path): array {
    $request = Request::create(
      Url::fromRoute('decoupled_router.path_translation', [], [
        'query' => ['path' => $path, '_format' => 'json'],
      ])->toString()
    );

    $response = $this->container->get('http_kernel')->handle($request);
    $content = $response->getContent();
    return Json::decode($content === FALSE ? '' : $content);
  }

  /**
   * Switches URL language negotiation from path prefixes to domains.
   */
  protected function configureDomainNegotiation(): void {
    $this->config('language.negotiation')
      ->set('url.source', LanguageNegotiationUrl::CONFIG_DOMAIN)
      ->set('url.domains', ['en' => 'example.test', 'de' => 'de.example.test'])
      ->save();
    $this->container->get('kernel')->rebuildContainer();
  }

  /**
   * Translates a path for a call that arrived on a given host.
   *
   * The event is dispatched directly rather than through the HTTP kernel.
   * A kernel test has one base URL, so a request on a second host makes
   * Drupal normalise the route to an absolute URL and then reject it as
   * external.
   *
   * @param string $path
   *   The path to translate.
   * @param string $base_url
   *   The scheme and host the call arrived on.
   *
   * @return array
   *   The decoded response body.
   */
  protected function translateOnHost(string $path, string $base_url): array {
    $event = new PathTranslatorEvent(
      $this->container->get('http_kernel'),
      Request::create($base_url . '/router/translate-path'),
      HttpKernelInterface::MAIN_REQUEST,
      $path
    );
    $this->container->get('event_dispatcher')
      ->dispatch($event, PathTranslatorEvent::TRANSLATE);

    $content = $event->getResponse()->getContent();
    return Json::decode($content === FALSE ? '' : $content);
  }

  /**
   * Tests that an alias in a non-default language resolves via its prefix.
   *
   * This is the original report: /de/helloworld fails while /de/node/63
   * works.
   */
  public function testPrefixedAliasResolves(): void {
    $entity = $this->createGermanEntity();

    $data = $this->translate('/de/hallowelt');

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
  }

  /**
   * Tests that a prefixed system path keeps resolving.
   */
  public function testPrefixedSystemPathResolves(): void {
    $entity = $this->createGermanEntity();

    $data = $this->translate('/de/entity_test_mul/manage/' . $entity->id());

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
  }

  /**
   * Tests that a prefixed alias with query and fragment resolves #3495182.
   *
   * The alias lookup must see the bare path. The query string and fragment
   * must still survive into the resolved URL.
   */
  public function testPrefixedAliasWithQueryAndFragmentResolves(): void {
    $entity = $this->createGermanEntity();

    $data = $this->translate('/de/hallowelt?query=value#anchor');

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
    self::assertStringContainsString('query=value', $data['resolved']);
    self::assertStringEndsWith('#anchor', $data['resolved']);
  }

  /**
   * Tests that the langcode is inside the entity object.
   *
   * Regression guard: consumers such as next-drupal read entity.langcode.
   * Moving it broke them once already (issue comment 90).
   */
  public function testLangcodeStaysInsideEntityObject(): void {
    $this->createGermanEntity();

    $data = $this->translate('/de/hallowelt');

    self::assertSame('de', $data['entity']['langcode'] ?? NULL, var_export($data, TRUE));
    self::assertArrayNotHasKey('langcode', array_diff_key($data, ['entity' => 1]), 'langcode must not sit at the response root.');
  }

  /**
   * Tests that a prefix different from the langcode still resolves.
   *
   * Sites can configure a prefix such as "ger" for the "de" langcode. The
   * mapping must come from the negotiation plugin, not from assuming the
   * prefix equals the langcode.
   */
  public function testPrefixDifferentFromLangcodeResolves(): void {
    $this->config('language.negotiation')
      ->set('url.prefixes', ['en' => '', 'de' => 'ger'])
      ->save();
    $this->container->get('kernel')->rebuildContainer();

    $entity = $this->createGermanEntity();

    $data = $this->translate('/ger/hallowelt');

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
    self::assertSame('de', $data['entity']['langcode'] ?? NULL);
  }

  /**
   * Tests that the JSON:API block carries the resolved language.
   */
  public function testJsonapiBlockCarriesLanguage(): void {
    $this->createGermanEntity();

    $data = $this->translate('/de/hallowelt');

    self::assertArrayHasKey('jsonapi', $data, var_export($data, TRUE));
    self::assertStringContainsString('/de/', $data['jsonapi']['entryPoint']);
    self::assertStringContainsString('/de/', $data['jsonapi']['basePath']);
  }

  /**
   * Tests that a language-specific redirect matches behind its prefix.
   *
   * Redirects are stored without a language prefix. The lookup must strip
   * the prefix and match in the language the prefix negotiates.
   */
  public function testPrefixedRedirectMatchesInPathLanguage(): void {
    $entity = $this->createGermanEntity();

    $redirect = Redirect::create(['status_code' => 301]);
    $redirect->setSource('/aktion');
    $redirect->setRedirect('/hallowelt');
    $redirect->setLanguage('de');
    $redirect->save();

    $data = $this->translate('/de/aktion');

    self::assertArrayHasKey('redirect', $data, var_export($data, TRUE));
    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
  }

  /**
   * Tests that a German redirect does not match without its prefix.
   */
  public function testGermanRedirectDoesNotMatchUnprefixed(): void {
    $this->createGermanEntity();

    $redirect = Redirect::create(['status_code' => 301]);
    $redirect->setSource('/aktion');
    $redirect->setRedirect('/hallowelt');
    $redirect->setLanguage('de');
    $redirect->save();

    $data = $this->translate('/aktion');

    self::assertArrayNotHasKey('redirect', $data, var_export($data, TRUE));
  }

  /**
   * Tests a prefixed redirect to a path with no entity route.
   *
   * The route level cannot resolve /user/login to an entity, so the
   * subscriber reports the redirect target itself. The reported target
   * must keep the path prefix and match the redirect trace.
   */
  public function testPrefixedRedirectToNonEntityPathKeepsPrefix(): void {
    $redirect = Redirect::create(['status_code' => 301]);
    $redirect->setSource('/zum-login');
    $redirect->setRedirect('/user/login');
    $redirect->setLanguage('de');
    $redirect->save();

    $data = $this->translate('/de/zum-login');

    self::assertArrayHasKey('resolved', $data, var_export($data, TRUE));
    self::assertStringEndsWith('/de/user/login', $data['resolved']);
    self::assertSame('/de/user/login', $data['redirect'][0]['to']);
    self::assertArrayNotHasKey('entity', $data);
  }

  /**
   * Tests an unprefixed redirect to a path with no entity route.
   *
   * Guards against over-prefixing. With no prefix on the source path the
   * reported target must stay unprefixed.
   */
  public function testUnprefixedRedirectToNonEntityPathStaysUnprefixed(): void {
    $redirect = Redirect::create(['status_code' => 301]);
    $redirect->setSource('/plain-login');
    $redirect->setRedirect('/user/login');
    $redirect->save();

    $data = $this->translate('/plain-login');

    self::assertArrayHasKey('resolved', $data, var_export($data, TRUE));
    self::assertStringEndsWith('/user/login', $data['resolved']);
    self::assertStringNotContainsString('/de/', $data['resolved']);
  }

  /**
   * Tests that an absolute redirect target keeps the inbound scheme.
   *
   * The subscriber builds the reported target from the prefixed string, not
   * from the Url object. The scheme and host come from the inbound request,
   * so a call over https must report an https target.
   */
  public function testPrefixedRedirectKeepsInboundScheme(): void {
    $this->config('decoupled_router.settings')
      ->set('absolute_resolved_urls', TRUE)
      ->save();

    $redirect = Redirect::create(['status_code' => 301]);
    $redirect->setSource('/zum-login');
    $redirect->setRedirect('/user/login');
    $redirect->setLanguage('de');
    $redirect->save();

    $data = $this->translateOnHost('/de/zum-login', 'https://localhost');

    self::assertSame('https://localhost/de/user/login', $data['resolved'] ?? NULL, var_export($data, TRUE));
    self::assertFalse($data['isExternal']);
  }

  /**
   * Tests the home path check on a prefixed redirect with no entity route.
   *
   * The reported target carries the prefix. The home path check compares
   * the Url object with the front page in the same language, so the prefix
   * must not change the result.
   */
  public function testPrefixedRedirectToFrontPageIsHomePath(): void {
    $this->config('system.site')->set('page.front', '/user/login')->save();

    $to_front = Redirect::create(['status_code' => 301]);
    $to_front->setSource('/zum-start');
    $to_front->setRedirect('/user/login');
    $to_front->setLanguage('de');
    $to_front->save();

    $elsewhere = Redirect::create(['status_code' => 301]);
    $elsewhere->setSource('/zum-passwort');
    $elsewhere->setRedirect('/user/password');
    $elsewhere->setLanguage('de');
    $elsewhere->save();

    $data = $this->translate('/de/zum-start');
    self::assertSame('/de/user/login', $data['redirect'][0]['to'] ?? NULL, var_export($data, TRUE));
    self::assertTrue($data['isHomePath']);

    $data = $this->translate('/de/zum-passwort');
    self::assertSame('/de/user/password', $data['redirect'][0]['to'] ?? NULL, var_export($data, TRUE));
    self::assertFalse($data['isHomePath']);
  }

  /**
   * Tests the alias of a translated front page in its own language.
   *
   * The front page is an English entity with a German translation. Its
   * German alias must resolve to the German translation and report the
   * home path, see #3328770.
   */
  public function testPrefixedAliasOfTranslatedFrontPageIsHomePath(): void {
    // Viewing a translation that is not the default one needs its own
    // permission, see EntityTestAccessControlHandler.
    $this->grantPermissions(
      Role::load(RoleInterface::ANONYMOUS_ID),
      ['view test entity translations']
    );

    /** @var \Drupal\Core\Entity\ContentEntityInterface $entity */
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mul')
      ->create(['name' => 'Home', 'langcode' => 'en']);
    $entity->save();
    $entity->addTranslation('de', ['name' => 'Startseite'])->save();

    $alias_storage = $this->container->get('entity_type.manager')->getStorage('path_alias');
    foreach (['en' => '/home', 'de' => '/startseite'] as $langcode => $alias) {
      $alias_storage->create([
        'path' => '/entity_test_mul/manage/' . $entity->id(),
        'alias' => $alias,
        'langcode' => $langcode,
      ])->save();
    }
    $this->config('system.site')
      ->set('page.front', '/entity_test_mul/manage/' . $entity->id())
      ->save();

    $data = $this->translate('/de/startseite');

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame('de', $data['entity']['langcode']);
    self::assertStringEndsWith('/de/startseite', $data['resolved']);
    self::assertTrue($data['isHomePath']);
  }

  /**
   * Tests that a bare language prefix resolves the front page #3111456.
   *
   * A decoupled frontend asks for the prefixed homepage as its first call:
   * /router/translate-path?path=/de. The path is only the prefix, so the
   * alias mapping must handle the inner path being "/".
   */
  public function testPrefixedHomepageResolves(): void {
    $entity = $this->createGermanEntity();
    $this->config('system.site')
      ->set('page.front', '/entity_test_mul/manage/' . $entity->id())
      ->save();

    $data = $this->translate('/de');

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
    self::assertTrue($data['isHomePath']);
  }

  /**
   * Tests the Umami-style configuration where every language has a prefix.
   *
   * The umami.demo.druxtjs.org site runs this configuration and asserts that
   * an unprefixed system path resolves to the prefixed alias form. That is
   * the consumer contract for DruxtJS.
   */
  public function testAllLanguagesPrefixedSystemPathResolvesToPrefixedAlias(): void {
    $this->config('language.negotiation')
      ->set('url.prefixes', ['en' => 'en', 'de' => 'de'])
      ->save();
    $this->container->get('kernel')->rebuildContainer();

    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mul')
      ->create(['name' => 'test', 'langcode' => 'en']);
    $entity->save();
    $this->container->get('entity_type.manager')->getStorage('path_alias')
      ->create([
        'path' => '/entity_test_mul/manage/' . $entity->id(),
        'alias' => '/english-alias',
        'langcode' => 'en',
      ])
      ->save();

    $data = $this->translate('/entity_test_mul/manage/' . $entity->id());

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
    self::assertStringContainsString('/en/english-alias', $data['resolved']);
  }

  /**
   * Tests a prefixed default-language alias in the Umami-style configuration.
   */
  public function testAllLanguagesPrefixedDefaultLanguageAliasResolves(): void {
    $this->config('language.negotiation')
      ->set('url.prefixes', ['en' => 'en', 'de' => 'de'])
      ->save();
    $this->container->get('kernel')->rebuildContainer();

    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mul')
      ->create(['name' => 'test', 'langcode' => 'en']);
    $entity->save();
    $this->container->get('entity_type.manager')->getStorage('path_alias')
      ->create([
        'path' => '/entity_test_mul/manage/' . $entity->id(),
        'alias' => '/english-alias',
        'langcode' => 'en',
      ])
      ->save();

    $data = $this->translate('/en/english-alias');

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
  }

  /**
   * Tests that an unprefixed alias still resolves in the default language.
   */
  public function testDefaultLanguageAliasStillResolves(): void {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mul')
      ->create(['name' => 'test', 'langcode' => 'en']);
    $entity->save();
    $this->container->get('entity_type.manager')->getStorage('path_alias')
      ->create([
        'path' => '/entity_test_mul/manage/' . $entity->id(),
        'alias' => '/english-alias',
        'langcode' => 'en',
      ])
      ->save();

    $data = $this->translate('/english-alias');

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
  }

  /**
   * Tests that a path without a language prefix reports no langcode.
   *
   * Clients such as druxt-router and the Drupal API Client put the langcode
   * in front of the JSON:API path. English has no prefix here, so "/en/jsonapi"
   * does not exist, and the response has to stay as it was in 2.0.x.
   */
  public function testUnprefixedPathReportsNoLangcode(): void {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mul')
      ->create(['name' => 'test', 'langcode' => 'en']);
    $entity->save();
    $this->container->get('entity_type.manager')->getStorage('path_alias')
      ->create([
        'path' => '/entity_test_mul/manage/' . $entity->id(),
        'alias' => '/english-alias',
        'langcode' => 'en',
      ])
      ->save();

    foreach (['/english-alias', '/entity_test_mul/manage/' . $entity->id()] as $path) {
      $data = $this->translate($path);

      self::assertSame($entity->uuid(), $data['entity']['uuid'] ?? NULL, var_export($data, TRUE));
      self::assertArrayNotHasKey('langcode', $data['entity'], $path);
    }
  }

  /**
   * Tests that a prefix does not resolve an alias of another language.
   *
   * Drupal serves a 404 for "/de/english-alias" when the alias only exists
   * in English. The router must agree, whatever language the path
   * translation call itself arrived in.
   */
  public function testPrefixDoesNotResolveAliasOfAnotherLanguage(): void {
    $this->config('language.negotiation')
      ->set('url.prefixes', ['en' => 'en', 'de' => 'de'])
      ->save();
    $this->container->get('kernel')->rebuildContainer();

    $entity = $this->createTranslatedEntity();
    $storage = $this->container->get('entity_type.manager')->getStorage('path_alias');
    foreach (['en' => '/english-alias', 'de' => '/deutscher-alias'] as $langcode => $alias) {
      $storage->create([
        'path' => '/entity_test_mul/manage/' . $entity->id(),
        'alias' => $alias,
        'langcode' => $langcode,
      ])->save();
    }

    // Each alias resolves under its own prefix.
    $data = $this->translate('/en/english-alias');
    self::assertSame($entity->uuid(), $data['entity']['uuid'] ?? NULL, var_export($data, TRUE));
    self::assertSame('English name', $data['label']);
    $data = $this->translate('/de/deutscher-alias');
    self::assertSame($entity->uuid(), $data['entity']['uuid'] ?? NULL, var_export($data, TRUE));
    self::assertSame('Deutscher Name', $data['label']);

    // A subscriber that runs later, as the wildcard resolver of the Druxt
    // module does, matches the path with the router again and would find
    // the alias in the language of the request. It must not be reached.
    /** @var \ArrayObject<int, string> $reached */
    $reached = new \ArrayObject();
    $this->container->get('event_dispatcher')->addListener(
      PathTranslatorEvent::TRANSLATE,
      static function (PathTranslatorEvent $event) use ($reached): void {
        $reached->append($event->getPath());
      },
      -100
    );

    // The call arrives in English, the language of the alias.
    $request = Request::create('/en/router/translate-path', 'GET', [
      'path' => '/de/english-alias',
      '_format' => 'json',
    ]);
    $response = $this->container->get('http_kernel')->handle($request);
    self::assertSame(404, $response->getStatusCode(), (string) $response->getContent());

    // The call arrives in German, the language of the alias.
    $request = Request::create('/de/router/translate-path', 'GET', [
      'path' => '/en/deutscher-alias',
      '_format' => 'json',
    ]);
    $response = $this->container->get('http_kernel')->handle($request);
    self::assertSame(404, $response->getStatusCode(), (string) $response->getContent());

    self::assertSame([], $reached->getArrayCopy());

    // A path that no language has an alias for still reaches it.
    $this->translate('/de/no-such-alias');
    self::assertSame(['/de/no-such-alias'], $reached->getArrayCopy());
  }

  /**
   * Tests a prefixed redirect to a route when every language has a prefix.
   *
   * A target that has a route is built with the language of the current
   * request. Where every language carries a prefix that is the fallback
   * language, so the target comes back as "/en/user/login" and then gains
   * the path prefix as well, giving "/de/en/user/login".
   */
  public function testAllLanguagesPrefixedRedirectToRouteKeepsOnePrefix(): void {
    $this->config('language.negotiation')
      ->set('url.prefixes', ['en' => 'en', 'de' => 'de'])
      ->save();
    $this->container->get('kernel')->rebuildContainer();

    $redirect = Redirect::create(['status_code' => 301]);
    $redirect->setSource('/zum-login');
    $redirect->setRedirect('/user/login');
    $redirect->setLanguage('de');
    $redirect->save();

    $data = $this->translate('/de/zum-login');

    self::assertArrayHasKey('resolved', $data, var_export($data, TRUE));
    self::assertStringEndsWith('/de/user/login', $data['resolved']);
    self::assertSame('/de/user/login', $data['redirect'][0]['to']);
    self::assertStringNotContainsString('/de/en/', $data['resolved']);
  }

  /**
   * Tests a prefixed redirect to an alias when every language has a prefix.
   */
  public function testAllLanguagesPrefixedRedirectToAliasResolves(): void {
    $this->config('language.negotiation')
      ->set('url.prefixes', ['en' => 'en', 'de' => 'de'])
      ->save();
    $this->container->get('kernel')->rebuildContainer();

    $entity = $this->createGermanEntity();

    $redirect = Redirect::create(['status_code' => 301]);
    $redirect->setSource('/aktion');
    $redirect->setRedirect('/hallowelt');
    $redirect->setLanguage('de');
    $redirect->save();

    $data = $this->translate('/de/aktion');

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
    self::assertStringNotContainsString('/de/en/', $data['resolved']);
  }

  /**
   * Tests the translation lookup for a plugin language without a prefix.
   *
   * A negotiation method can report a language for a path that carries no
   * prefix, by domain or by session for example. The entity must then be
   * reported in that language, the same language the redirect lookup uses.
   */
  public function testNonStrippingPluginLanguageSelectsTranslation(): void {
    // Viewing a translation that is not the default one needs its own
    // permission, see EntityTestAccessControlHandler.
    $this->grantPermissions(
      Role::load(RoleInterface::ANONYMOUS_ID),
      ['view test entity translations']
    );

    $negotiator = $this->createMock(LanguageNegotiatorInterface::class);
    $negotiator->method('getNegotiationMethodInstance')
      ->willReturn(new NonStrippingUrlNegotiationMethodStub());
    $negotiator->method('getNegotiationMethods')->willReturn([]);
    $this->container->set('language_negotiator', $negotiator);

    /** @var \Drupal\Core\Entity\ContentEntityInterface $entity */
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mul')
      ->create(['name' => 'English name', 'langcode' => 'en']);
    $entity->addTranslation('de', ['name' => 'Deutscher Name']);
    $entity->save();

    $this->container->get('entity_type.manager')->getStorage('path_alias')
      ->create([
        'path' => '/entity_test_mul/manage/' . $entity->id(),
        'alias' => '/english-alias',
        'langcode' => 'en',
      ])
      ->save();

    $data = $this->translate('/english-alias');

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
    // The label proves the German translation was picked. The langcode is
    // not reported, as the path carries no prefix a client could reuse.
    self::assertSame('Deutscher Name', $data['label'] ?? NULL, var_export($data, TRUE));
    self::assertArrayNotHasKey('langcode', $data['entity']);
  }

  /**
   * Tests domain negotiation, where the language comes from the host.
   *
   * The URL negotiation plugin reads the host of the request it is given for
   * domain negotiation. A path carries no language of its own there, so the
   * request the subscriber builds for the plugin must keep the host that the
   * call arrived on.
   */
  public function testDomainNegotiationResolvesFromInboundHost(): void {
    // Viewing a translation that is not the default one needs its own
    // permission, see EntityTestAccessControlHandler.
    $this->grantPermissions(
      Role::load(RoleInterface::ANONYMOUS_ID),
      ['view test entity translations']
    );
    $this->configureDomainNegotiation();

    /** @var \Drupal\Core\Entity\ContentEntityInterface $entity */
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mul')
      ->create(['name' => 'English name', 'langcode' => 'en']);
    $entity->addTranslation('de', ['name' => 'Deutscher Name']);
    $entity->save();

    $this->container->get('entity_type.manager')->getStorage('path_alias')
      ->create([
        'path' => '/entity_test_mul/manage/' . $entity->id(),
        'alias' => '/english-alias',
        'langcode' => 'en',
      ])
      ->save();

    $data = $this->translateOnHost('/english-alias', 'http://de.example.test');

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
    // The label proves the German translation was picked. The langcode is
    // not reported, as the path carries no prefix a client could reuse.
    self::assertSame('Deutscher Name', $data['label'] ?? NULL, var_export($data, TRUE));
    self::assertArrayNotHasKey('langcode', $data['entity']);
  }

  /**
   * Tests that a redirect is matched in the language of the inbound host.
   *
   * Redirects are looked up in the language of the path. Under domain
   * negotiation that language is only in the host, so the redirect
   * subscriber needs the host as well. Without it the lookup runs in the
   * default language and finds nothing.
   *
   * The target is built on the domain of that language as well, and it is
   * described like any other page of this site.
   */
  public function testDomainNegotiationMatchesRedirectFromInboundHost(): void {
    $this->configureDomainNegotiation();

    $entity = $this->createGermanEntity();

    $redirect = Redirect::create(['status_code' => 301]);
    $redirect->setSource('/umleitung');
    $redirect->setRedirect('/entity_test_mul/manage/' . $entity->id());
    $redirect->setLanguage('de');
    $redirect->save();

    $data = $this->translateOnHost('/umleitung', 'http://de.example.test');

    self::assertArrayHasKey('redirect', $data, var_export($data, TRUE));
    self::assertSame('/umleitung', $data['redirect'][0]['from']);
    // The German alias is the URL Drupal links to on the German domain.
    self::assertSame(
      'http://de.example.test/hallowelt',
      $data['redirect'][0]['to'],
      var_export($data, TRUE)
    );
    self::assertSame('http://de.example.test/hallowelt', $data['resolved']);
    self::assertFalse($data['isExternal']);
    self::assertSame($entity->uuid(), $data['entity']['uuid'] ?? NULL, var_export($data, TRUE));
  }

  /**
   * Tests that a redirect target on a language domain is resolved.
   *
   * Drupal generates an absolute URL for every route under domain
   * negotiation. The target is still a page of this site, so it has to be
   * routed and described like a target on a site with path prefixes.
   */
  public function testDomainNegotiationResolvesRedirectTarget(): void {
    $this->configureDomainNegotiation();
    $entity = $this->createTranslatedEntity();

    $redirect = Redirect::create(['status_code' => 301]);
    $redirect->setSource('/umleitung');
    $redirect->setRedirect('/entity_test_mul/manage/' . $entity->id());
    $redirect->setLanguage('de');
    $redirect->save();

    $event = new PathTranslatorEvent(
      $this->container->get('http_kernel'),
      Request::create('http://de.example.test/router/translate-path'),
      HttpKernelInterface::MAIN_REQUEST,
      '/umleitung'
    );
    $this->container->get('event_dispatcher')
      ->dispatch($event, PathTranslatorEvent::TRANSLATE);
    $response = $event->getResponse();
    $content = $response->getContent();
    $data = Json::decode($content === FALSE ? '' : $content);

    // The target language is read from the negotiation settings.
    self::assertContains(
      'config:language.negotiation',
      $response->getCacheableMetadata()->getCacheTags()
    );
    $target = 'http://de.example.test/entity_test_mul/manage/' . $entity->id();
    self::assertFalse($data['isExternal'], var_export($data, TRUE));
    self::assertSame([
      ['from' => '/umleitung', 'to' => $target, 'status' => '301'],
    ], $data['redirect']);
    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
    self::assertArrayNotHasKey('langcode', $data['entity'], var_export($data, TRUE));
    self::assertSame('Deutscher Name', $data['label']);
    self::assertSame($target, $data['resolved']);
    self::assertArrayHasKey('jsonapi', $data, var_export($data, TRUE));
    self::assertSame('entity_test_mul--entity_test_mul', $data['jsonapi']['resourceName']);
    self::assertStringStartsWith('http://de.example.test/jsonapi/', $data['jsonapi']['individual']);
  }

  /**
   * Creates a redirect to the edit page of a test entity.
   */
  protected function createRedirectToEntity(ContentEntityInterface $entity, string $langcode, array $options = []): Redirect {
    $redirect = Redirect::create(['status_code' => 301]);
    $redirect->setSource('/umleitung');
    $redirect->setRedirect('/entity_test_mul/manage/' . $entity->id(), [], $options);
    $redirect->setLanguage($langcode);
    $redirect->save();

    return $redirect;
  }

  /**
   * Tests a redirect without a language under domain negotiation.
   *
   * The Redirect module sends a page request to the target on the domain it
   * arrived on. The target is read in the language of that domain.
   */
  public function testDomainNegotiationResolvesNeutralRedirectOnInboundHost(): void {
    $this->configureDomainNegotiation();
    $entity = $this->createTranslatedEntity();
    $this->createRedirectToEntity($entity, LanguageInterface::LANGCODE_NOT_SPECIFIED);
    $path = '/entity_test_mul/manage/' . $entity->id();

    $data = $this->translateOnHost('/umleitung', 'http://de.example.test');
    self::assertFalse($data['isExternal'], var_export($data, TRUE));
    self::assertSame('http://de.example.test' . $path, $data['redirect'][0]['to']);
    self::assertSame('http://de.example.test' . $path, $data['resolved']);
    self::assertArrayNotHasKey('langcode', $data['entity'], var_export($data, TRUE));
    self::assertSame('Deutscher Name', $data['label']);

    $data = $this->translateOnHost('/umleitung', 'http://example.test');
    self::assertFalse($data['isExternal'], var_export($data, TRUE));
    self::assertSame('http://example.test' . $path, $data['redirect'][0]['to']);
    self::assertSame('http://example.test' . $path, $data['resolved']);
    self::assertArrayNotHasKey('langcode', $data['entity'], var_export($data, TRUE));
    self::assertSame('English name', $data['label']);
  }

  /**
   * Tests a redirect target on another domain than the call arrived on.
   *
   * The language of the target is the language of the domain Drupal builds
   * the target on. That is the language a client gets when it follows the
   * redirect, so the host of the call does not decide it.
   */
  public function testDomainNegotiationReadsTargetOnItsOwnDomain(): void {
    $this->configureDomainNegotiation();
    $entity = $this->createTranslatedEntity();
    $path = '/entity_test_mul/manage/' . $entity->id();

    // A host that has no language, such as a host only the API is served
    // on. Drupal builds the target in the language of the current request,
    // which is English in this test.
    $redirect = $this->createRedirectToEntity($entity, LanguageInterface::LANGCODE_NOT_SPECIFIED);
    $data = $this->translateOnHost('/umleitung', 'http://api.example.test');
    self::assertFalse($data['isExternal'], var_export($data, TRUE));
    self::assertSame('http://example.test' . $path, $data['redirect'][0]['to']);
    self::assertSame('http://example.test' . $path, $data['resolved']);
    self::assertArrayNotHasKey('langcode', $data['entity'], var_export($data, TRUE));
    self::assertSame('English name', $data['label']);

    // A target that names its own language stays on the domain of that
    // language, also when the call arrived on the German domain.
    $redirect->delete();
    $this->createRedirectToEntity($entity, LanguageInterface::LANGCODE_NOT_SPECIFIED, [
      'language' => $this->container->get('language_manager')->getLanguage('en'),
    ]);
    $data = $this->translateOnHost('/umleitung', 'http://de.example.test');
    self::assertFalse($data['isExternal'], var_export($data, TRUE));
    self::assertSame('http://example.test' . $path, $data['redirect'][0]['to']);
    self::assertSame('http://example.test' . $path, $data['resolved']);
    self::assertArrayNotHasKey('langcode', $data['entity'], var_export($data, TRUE));
    self::assertSame('English name', $data['label']);
  }

  /**
   * Tests a redirect to an alias with a letter that a URL has to encode.
   *
   * Drupal encodes the alias in the target it generates. The alias has to be
   * looked up as it is stored, or a target in another language than the
   * call arrived in resolves to nothing.
   */
  public function testDomainNegotiationResolvesEncodedAliasOnAnotherDomain(): void {
    $this->configureDomainNegotiation();
    $entity = $this->createTranslatedEntity();
    $this->container->get('entity_type.manager')->getStorage('path_alias')
      ->create([
        'path' => '/entity_test_mul/manage/' . $entity->id(),
        'alias' => '/grün',
        'langcode' => 'de',
      ])
      ->save();
    $this->createRedirectToEntity($entity, LanguageInterface::LANGCODE_NOT_SPECIFIED, [
      'language' => $this->container->get('language_manager')->getLanguage('de'),
    ]);

    $data = $this->translateOnHost('/umleitung', 'http://example.test');

    self::assertFalse($data['isExternal'], var_export($data, TRUE));
    self::assertSame('http://de.example.test/gr%C3%BCn', $data['redirect'][0]['to']);
    self::assertSame($entity->uuid(), $data['entity']['uuid'] ?? NULL, var_export($data, TRUE));
    self::assertSame('Deutscher Name', $data['label']);
  }

  /**
   * Tests that the port of the call stays on a redirect target.
   */
  public function testDomainNegotiationRedirectKeepsPort(): void {
    $this->configureDomainNegotiation();
    $entity = $this->createTranslatedEntity();
    $this->createRedirectToEntity($entity, LanguageInterface::LANGCODE_NOT_SPECIFIED);
    $path = '/entity_test_mul/manage/' . $entity->id();

    // Through the HTTP kernel, so Drupal sees the port of the call.
    $request = Request::create('http://api.example.test:8080/router/translate-path?path=/umleitung&_format=json');
    $response = $this->container->get('http_kernel')->handle($request);
    $content = $response->getContent();
    $data = Json::decode($content === FALSE ? '' : $content);

    self::assertFalse($data['isExternal'] ?? NULL, var_export($data, TRUE));
    self::assertSame('http://example.test:8080' . $path, $data['redirect'][0]['to']);
    // The target depends on the host and the port of the call.
    self::assertInstanceOf(CacheableResponseInterface::class, $response);
    self::assertContains('url.site', $response->getCacheableMetadata()->getCacheContexts());
    self::assertSame($entity->uuid(), $data['entity']['uuid'] ?? NULL, var_export($data, TRUE));
  }

  /**
   * Tests that a target read from a host without a language varies by domain.
   *
   * The target is built on the domain of a language, also when the call
   * arrived on a host that has none. A change to the domains has to clear a
   * cached copy of the response.
   */
  public function testDomainNegotiationTargetFromOtherHostCarriesTheNegotiationTag(): void {
    $this->configureDomainNegotiation();
    $entity = $this->createTranslatedEntity();
    $this->createRedirectToEntity($entity, LanguageInterface::LANGCODE_NOT_SPECIFIED);

    $event = new PathTranslatorEvent(
      $this->container->get('http_kernel'),
      Request::create('http://api.example.test/router/translate-path'),
      HttpKernelInterface::MAIN_REQUEST,
      '/umleitung'
    );
    $this->container->get('event_dispatcher')
      ->dispatch($event, PathTranslatorEvent::TRANSLATE);

    self::assertContains(
      'config:language.negotiation',
      $event->getResponse()->getCacheableMetadata()->getCacheTags()
    );
  }

  /**
   * Tests that a redirect to another site stays external.
   *
   * A host that only looks like a language domain is another site too.
   */
  public function testDomainNegotiationKeepsExternalRedirectExternal(): void {
    $this->configureDomainNegotiation();

    $targets = [
      '/extern' => 'https://www.drupal.org/project/decoupled_router',
      '/similar' => 'http://de.example.test.example.com/hallowelt',
      '/prefixed' => 'http://notde.example.test/hallowelt',
    ];
    foreach ($targets as $source => $target) {
      $redirect = Redirect::create(['status_code' => 301]);
      $redirect->setSource($source);
      $redirect->setRedirect($target);
      $redirect->setLanguage('de');
      $redirect->save();

      $data = $this->translateOnHost($source, 'http://de.example.test');

      self::assertTrue($data['isExternal'], var_export($data, TRUE));
      self::assertSame($target, $data['resolved']);
      self::assertSame($target, $data['redirect'][0]['to']);
      self::assertArrayNotHasKey('entity', $data);
      self::assertArrayNotHasKey('jsonapi', $data);
    }
  }

  /**
   * Tests the query string and the fragment on a language domain target.
   */
  public function testDomainNegotiationRedirectKeepsQueryAndFragment(): void {
    $this->config('redirect.settings')
      ->set('passthrough_querystring', TRUE)
      ->save();
    $this->configureDomainNegotiation();
    $entity = $this->createTranslatedEntity();
    $this->createRedirectToEntity($entity, 'de');

    $data = $this->translateOnHost('/umleitung?page=2#section', 'http://de.example.test');

    $target = 'http://de.example.test/entity_test_mul/manage/' . $entity->id() . '?page=2#section';
    self::assertSame($target, $data['redirect'][0]['to'], var_export($data, TRUE));
    self::assertSame($target, $data['resolved']);
    self::assertFalse($data['isExternal']);
    self::assertSame($entity->uuid(), $data['entity']['uuid'] ?? NULL, var_export($data, TRUE));
  }

  /**
   * Tests a language domain target that is not an entity.
   *
   * The target is absolute already, so the absolute URL setting must not
   * put a second host in front of it.
   */
  public function testDomainNegotiationRedirectToNonEntityPath(): void {
    $this->config('decoupled_router.settings')
      ->set('absolute_resolved_urls', TRUE)
      ->save();
    $this->configureDomainNegotiation();

    $redirect = Redirect::create(['status_code' => 301]);
    $redirect->setSource('/zum-login');
    $redirect->setRedirect('/user/password');
    $redirect->setLanguage('de');
    $redirect->save();

    $data = $this->translateOnHost('/zum-login', 'http://de.example.test');

    self::assertSame('http://de.example.test/user/password', $data['resolved'] ?? NULL, var_export($data, TRUE));
    self::assertSame('http://de.example.test/user/password', $data['redirect'][0]['to']);
    self::assertFalse($data['isExternal']);
    self::assertFalse($data['isHomePath']);
  }

  /**
   * Tests that a redirect answer without an entity varies by the host too.
   *
   * The target is built on the domain of the call. A cache that is shared
   * between hosts must not hand one host the target of another.
   */
  public function testDomainNegotiationRedirectVariesByHost(): void {
    $this->configureDomainNegotiation();

    $redirect = Redirect::create(['status_code' => 301]);
    $redirect->setSource('/zum-login');
    $redirect->setRedirect('/user/password');
    $redirect->setLanguage(LanguageInterface::LANGCODE_NOT_SPECIFIED);
    $redirect->save();

    $response = $this->container->get('http_kernel')->handle(
      Request::create('http://de.example.test/router/translate-path?path=/zum-login&_format=json')
    );
    $content = $response->getContent();
    $data = Json::decode($content === FALSE ? '' : $content);

    self::assertSame('/zum-login', $data['redirect'][0]['from'] ?? NULL, var_export($data, TRUE));
    self::assertInstanceOf(CacheableResponseInterface::class, $response);
    self::assertContains('url.site', $response->getCacheableMetadata()->getCacheContexts());
  }

  /**
   * Tests a language domain target on a site in a subdirectory.
   *
   * This goes through the HTTP kernel on a host that has no language, such
   * as a host only the API is served on. Drupal links to the page on the
   * domain of the default language from there.
   */
  public function testDomainNegotiationRedirectKeepsBasePath(): void {
    $this->configureDomainNegotiation();
    $entity = $this->createTranslatedEntity();
    $this->createRedirectToEntity($entity, LanguageInterface::LANGCODE_NOT_SPECIFIED);

    $request = Request::create(
      'http://api.example.test/subdir/router/translate-path?path=/subdir/umleitung&_format=json',
      'GET',
      [],
      [],
      [],
      ['SCRIPT_NAME' => '/subdir/index.php', 'SCRIPT_FILENAME' => '/subdir/index.php']
    );
    $response = $this->container->get('http_kernel')->handle($request);
    $content = $response->getContent();
    $data = Json::decode($content === FALSE ? '' : $content);

    $target = 'http://example.test/subdir/entity_test_mul/manage/' . $entity->id();
    self::assertSame($target, $data['redirect'][0]['to'] ?? NULL, var_export($data, TRUE));
    self::assertSame($target, $data['resolved']);
    self::assertFalse($data['isExternal']);
    self::assertSame($entity->uuid(), $data['entity']['uuid'] ?? NULL, var_export($data, TRUE));
    self::assertArrayNotHasKey('langcode', $data['entity'], var_export($data, TRUE));
  }

  /**
   * Tests a plugin whose returned path is not a tail of the one given.
   *
   * The prefix cannot be worked out from such a path, so the path has to be
   * left as it arrived rather than have a wrong prefix built from it.
   */
  public function testUnidentifiablePrefixLeavesPathAlone(): void {
    $negotiator = $this->createMock(LanguageNegotiatorInterface::class);
    $negotiator->method('getNegotiationMethodInstance')
      ->willReturn(new RewritingUrlNegotiationMethodStub());
    $negotiator->method('getNegotiationMethods')->willReturn([]);
    $this->container->set('language_negotiator', $negotiator);

    $this->createGermanEntity();

    $data = $this->translate('/de/hallowelt');

    // The path was left alone, so it does not resolve, and nothing broke.
    self::assertArrayNotHasKey('entity', $data, var_export($data, TRUE));
    self::assertArrayHasKey('message', $data, var_export($data, TRUE));
  }

  /**
   * Tests translating a path with no HTTP request in flight.
   *
   * Drush, cron and queue workers dispatch the event directly. The language
   * negotiator gets its current user from LanguageRequestSubscriber, which
   * only runs for an HTTP request, so the plugin must not be handed a NULL
   * user.
   */
  public function testPathTranslationOutsideHttpRequest(): void {
    $entity = $this->createGermanEntity();

    $event = new PathTranslatorEvent(
      $this->container->get('http_kernel'),
      Request::create('/router/translate-path'),
      HttpKernelInterface::MAIN_REQUEST,
      '/de/hallowelt'
    );
    $this->container->get('event_dispatcher')
      ->dispatch($event, PathTranslatorEvent::TRANSLATE);

    $content = $event->getResponse()->getContent();
    $data = Json::decode($content === FALSE ? '' : $content);

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
  }

  /**
   * Tests that a prefixed path with a trailing slash still resolves.
   *
   * The negotiation plugin normalises the trailing slash away, so the inner
   * path is not a literal tail of the input. Deriving the prefix by counting
   * characters leaves the separator behind and builds "/de//hallowelt".
   */
  public function testPrefixedAliasWithTrailingSlashResolves(): void {
    $entity = $this->createGermanEntity();

    $data = $this->translate('/de/hallowelt/');

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
  }

  /**
   * Tests that a prefixed system path with a trailing slash resolves.
   */
  public function testPrefixedSystemPathWithTrailingSlashResolves(): void {
    $entity = $this->createGermanEntity();

    $data = $this->translate('/de/entity_test_mul/manage/' . $entity->id() . '/');

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
  }

  /**
   * Tests that the prefix goes after the base path in a subdirectory install.
   *
   * Drupal below /subdir serves the German login page at
   * /subdir/de/user/login, not /de/subdir/user/login.
   */
  public function testPrefixedRedirectKeepsBasePathBeforePrefix(): void {
    $redirect = Redirect::create(['status_code' => 301]);
    $redirect->setSource('/zum-login');
    $redirect->setRedirect('/user/login');
    $redirect->setLanguage('de');
    $redirect->save();

    $request = Request::create(
      'http://localhost/subdir/router/translate-path?path=/subdir/de/zum-login&_format=json',
      'GET',
      [],
      [],
      [],
      ['SCRIPT_NAME' => '/subdir/index.php', 'SCRIPT_FILENAME' => '/subdir/index.php']
    );
    $response = $this->container->get('http_kernel')->handle($request);
    $content = $response->getContent();
    $data = Json::decode($content === FALSE ? '' : $content);

    self::assertArrayHasKey('resolved', $data, var_export($data, TRUE));
    self::assertStringEndsWith('/subdir/de/user/login', $data['resolved']);
    self::assertSame('/subdir/de/user/login', $data['redirect'][0]['to']);
  }

  /**
   * Tests a prefixed alias for an entity without that translation.
   *
   * The alias negotiates German but the entity only exists in English. The
   * entity repository picks the best translation from context instead.
   */
  public function testPrefixedAliasToUntranslatedEntityResolves(): void {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mul')
      ->create(['name' => 'english only', 'langcode' => 'en']);
    $entity->save();
    $this->container->get('entity_type.manager')->getStorage('path_alias')
      ->create([
        'path' => '/entity_test_mul/manage/' . $entity->id(),
        'alias' => '/englischer-inhalt',
        'langcode' => 'de',
      ])
      ->save();

    $data = $this->translate('/de/englischer-inhalt');

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
    // The entity is English, which is not the language of the prefix.
    self::assertArrayNotHasKey('langcode', $data['entity']);
  }

  /**
   * Tests that a missing URL negotiation plugin degrades gracefully.
   *
   * Language negotiation is pluggable, so the URL method can be missing
   * even when the negotiator service exists. Path translation must then
   * behave as if no prefix mapping is available.
   */
  public function testMissingUrlNegotiationPluginDegradesGracefully(): void {
    $negotiator = $this->createMock(LanguageNegotiatorInterface::class);
    $negotiator->method('getNegotiationMethodInstance')
      ->willThrowException(new PluginNotFoundException('language-url'));
    $negotiator->method('getNegotiationMethods')->willReturn([]);
    $this->container->set('language_negotiator', $negotiator);

    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mul')
      ->create(['name' => 'test', 'langcode' => 'en']);
    $entity->save();
    $this->container->get('entity_type.manager')->getStorage('path_alias')
      ->create([
        'path' => '/entity_test_mul/manage/' . $entity->id(),
        'alias' => '/english-alias',
        'langcode' => 'en',
      ])
      ->save();

    $data = $this->translate('/english-alias');

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
  }

  /**
   * Tests a negotiation plugin that reports a language but strips nothing.
   *
   * When the plugin removes no prefix there is nothing to re-map, so the
   * path must pass through unchanged.
   */
  public function testNegotiationPluginWithoutPrefixLeavesPathAlone(): void {
    $negotiator = $this->createMock(LanguageNegotiatorInterface::class);
    $negotiator->method('getNegotiationMethodInstance')
      ->willReturn(new NonStrippingUrlNegotiationMethodStub());
    $negotiator->method('getNegotiationMethods')->willReturn([]);
    $this->container->set('language_negotiator', $negotiator);

    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mul')
      ->create(['name' => 'test', 'langcode' => 'en']);
    $entity->save();
    $this->container->get('entity_type.manager')->getStorage('path_alias')
      ->create([
        'path' => '/entity_test_mul/manage/' . $entity->id(),
        'alias' => '/english-alias',
        'langcode' => 'en',
      ])
      ->save();

    $data = $this->translate('/english-alias');

    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
  }

  /**
   * Tests redirect matching for a plugin language without a prefix.
   *
   * A negotiation method can know the path language without a prefix in
   * the path, for example by domain. Redirect matching must then use that
   * language even though there is nothing to strip.
   */
  public function testRedirectMatchesLanguageFromNonStrippingPlugin(): void {
    $negotiator = $this->createMock(LanguageNegotiatorInterface::class);
    $negotiator->method('getNegotiationMethodInstance')
      ->willReturn(new NonStrippingUrlNegotiationMethodStub());
    $negotiator->method('getNegotiationMethods')->willReturn([]);
    $this->container->set('language_negotiator', $negotiator);

    $entity = $this->createGermanEntity();

    $redirect = Redirect::create(['status_code' => 301]);
    $redirect->setSource('/umleitung');
    $redirect->setRedirect('/entity_test_mul/manage/' . $entity->id());
    $redirect->setLanguage('de');
    $redirect->save();

    $data = $this->translate('/umleitung');

    self::assertArrayHasKey('redirect', $data, var_export($data, TRUE));
    self::assertSame('/umleitung', $data['redirect'][0]['from']);
    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
  }

}

/**
 * Stub negotiation method that returns an unrelated path.
 *
 * The path it returns is not a tail of the path it was given, so the prefix
 * cannot be worked out by comparing the two.
 */
final class RewritingUrlNegotiationMethodStub implements LanguageNegotiationMethodInterface, InboundPathProcessorInterface {

  /**
   * {@inheritdoc}
   */
  public function setLanguageManager(ConfigurableLanguageManagerInterface $language_manager): void {
  }

  /**
   * {@inheritdoc}
   */
  public function setConfig(ConfigFactoryInterface $config): void {
  }

  /**
   * {@inheritdoc}
   */
  public function setCurrentUser(AccountInterface $current_user): void {
  }

  /**
   * {@inheritdoc}
   */
  public function getLangcode(?Request $request = NULL): string {
    return 'de';
  }

  /**
   * {@inheritdoc}
   */
  public function persist(LanguageInterface $language): void {
  }

  /**
   * {@inheritdoc}
   */
  public function processInbound($path, Request $request): string {
    return '/somewhere-entirely-different';
  }

}

/**
 * Stub negotiation method that reports a language but strips no prefix.
 */
final class NonStrippingUrlNegotiationMethodStub implements LanguageNegotiationMethodInterface, InboundPathProcessorInterface {

  /**
   * {@inheritdoc}
   */
  public function setLanguageManager(ConfigurableLanguageManagerInterface $language_manager): void {
  }

  /**
   * {@inheritdoc}
   */
  public function setConfig(ConfigFactoryInterface $config): void {
  }

  /**
   * {@inheritdoc}
   */
  public function setCurrentUser(AccountInterface $current_user): void {
  }

  /**
   * {@inheritdoc}
   */
  public function getLangcode(?Request $request = NULL): string {
    return 'de';
  }

  /**
   * {@inheritdoc}
   */
  public function persist(LanguageInterface $language): void {
  }

  /**
   * {@inheritdoc}
   */
  public function processInbound($path, Request $request) {
    return $path;
  }

}
