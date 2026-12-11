<?php

declare(strict_types=1);

namespace Drupal\Tests\decoupled_router\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\DataProvider;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Language\LanguageManager;
use Drupal\decoupled_router\EventSubscriber\RouterPathTranslatorSubscriber;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the langCode and includeFallback refusals without Redirect.
 *
 * When Redirect is installed, its subscriber runs first and refuses a bad
 * request before the router subscriber sees it. Without Redirect, the router
 * subscriber has to refuse it on its own.
 *
 * The site is the one from the issue: German is the default language and has
 * no prefix, English is on "/en".
 *
 * @group decoupled_router
 * @coversDefaultClass \Drupal\decoupled_router\EventSubscriber\RouterPathTranslatorSubscriber
 */
#[Group('decoupled_router')]
#[RunTestsInSeparateProcesses]
final class LangCodeParameterWithoutRedirectTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'user',
    'system',
    'path_alias',
    'serialization',
    'language',
    'config_test',
    'decoupled_router',
    'test_decoupled_router',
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
    $this->installConfig(['user', 'system', 'language', 'decoupled_router']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');

    ConfigurableLanguage::createFromLangcode('de')->save();
    $this->config('system.site')->set('default_langcode', 'de')->save();
    $this->config('language.negotiation')
      ->set('url.prefixes', ['de' => '', 'en' => 'en'])
      ->save();
    $this->config('language.types')
      ->set('negotiation.language_interface.enabled', ['language-url' => 0])
      ->save();
    $this->container->get('kernel')->rebuildContainer();

    $this->grantPermissions(Role::load(RoleInterface::ANONYMOUS_ID), ['access content']);
  }

  /**
   * Provides bad language parameters and the refusal each one gets.
   *
   * @return array<string, array{array<string, string>, int, string}>
   *   The query, the status code and the message.
   */
  public static function providerBadParameter(): array {
    return [
      'unknown langCode' => [
        ['langCode' => 'xx'],
        422,
        'The specified language ("xx") is invalid or has not been configured.',
      ],
      'includeFallback other than 1' => [
        ['includeFallback' => 'true', 'langCode' => 'en'],
        400,
        'The "includeFallback" query parameter only accepts the value "1".',
      ],
      'includeFallback without langCode' => [
        ['includeFallback' => '1'],
        400,
        'The "includeFallback" query parameter requires the "langCode" query parameter.',
      ],
      'langCode contradicting the path prefix' => [
        ['path' => '/en/user/login', 'langCode' => 'de'],
        422,
        'Path language mismatch: the path is in "en" and the "langCode" query parameter asks for "de".',
      ],
    ];
  }

  /**
   * Tests that a bad parameter is refused with the right status and message.
   *
   * @param array<string, string> $query
   *   The language query parameters to send.
   * @param int $expected_status
   *   The status code the refusal should have.
   * @param string $expected_message
   *   The message the refusal should give.
   *
   * @dataProvider providerBadParameter
   */
  #[DataProvider('providerBadParameter')]
  public function testBadParameterIsRefused(array $query, int $expected_status, string $expected_message): void {
    self::assertFalse($this->container->get('module_handler')->moduleExists('redirect'));

    [$data, $status] = $this->translate($query);

    self::assertSame($expected_status, $status, var_export($data, TRUE));
    self::assertSame($expected_message, $data['message'] ?? NULL, var_export($data, TRUE));
  }

  /**
   * Tests that the front page of the empty prefix language takes langCode.
   *
   * Core matches "/" to the language whose prefix is empty. That is not a
   * prefix the caller wrote, so it must not contradict langCode.
   */
  public function testLangCodeOnTheFrontPageIsAccepted(): void {
    [$data, $status] = $this->translate(['path' => '/', 'langCode' => 'en']);

    self::assertNotSame(422, $status, var_export($data, TRUE));
  }

  /**
   * Tests that refusing an unknown language varies by the language list.
   *
   * The page cache keeps a 4xx response. Adding the language has to clear
   * it, or the refusal outlives the reason for it.
   */
  public function testUnknownLangCodeRefusalCarriesTheLanguageListTag(): void {
    $response = $this->container->get('http_kernel')->handle(Request::create(
      '/router/translate-path',
      'GET',
      ['path' => '/user/login', '_format' => 'json', 'langCode' => 'fr']
    ));

    self::assertSame(422, $response->getStatusCode());
    self::assertInstanceOf(CacheableResponseInterface::class, $response);
    self::assertContains('config:configurable_language_list', $response->getCacheableMetadata()->getCacheTags());
  }

  /**
   * Tests that an accepted langCode varies by the language list too.
   *
   * Removing the language turns the same request into a refusal, so a
   * cached answer has to go when the list of languages changes.
   */
  public function testAcceptedLangCodeCarriesTheLanguageListTag(): void {
    $response = $this->container->get('http_kernel')->handle(Request::create(
      '/router/translate-path',
      'GET',
      ['path' => $this->createConfigEntity('en'), '_format' => 'json', 'langCode' => 'en']
    ));

    self::assertSame(200, $response->getStatusCode());
    self::assertInstanceOf(CacheableResponseInterface::class, $response);
    self::assertContains('config:configurable_language_list', $response->getCacheableMetadata()->getCacheTags());
  }

  /**
   * Tests that refusing a path language mismatch varies by the prefixes.
   *
   * The refusal depends on the language prefixes. Changing them has to clear
   * a cached copy of it.
   */
  public function testPathLanguageMismatchRefusalCarriesTheNegotiationTag(): void {
    $response = $this->container->get('http_kernel')->handle(Request::create(
      '/router/translate-path',
      'GET',
      ['path' => '/en/user/login', '_format' => 'json', 'langCode' => 'de']
    ));

    self::assertSame(422, $response->getStatusCode());
    self::assertInstanceOf(CacheableResponseInterface::class, $response);
    self::assertContains('config:language.negotiation', $response->getCacheableMetadata()->getCacheTags());
  }

  /**
   * Tests that langCode is strict on a site with one language.
   *
   * An entity keeps its language when that language is no longer configured.
   * Such an entity is not in the language the caller names.
   */
  public function testLangCodeIsStrictOnSiteWithOneLanguage(): void {
    $path = $this->createConfigEntity('en');
    ConfigurableLanguage::load('en')?->delete();
    $this->container->get('kernel')->rebuildContainer();
    self::assertFalse($this->container->get('language_manager')->isMultilingual());

    [$data, $status] = $this->translate(['path' => $path, 'langCode' => 'de']);
    self::assertSame(404, $status, var_export($data, TRUE));

    [$data, $status] = $this->translate(['path' => $path, 'langCode' => 'de', 'includeFallback' => '1']);
    self::assertSame(200, $status, var_export($data, TRUE));
    self::assertSame('feedback', $data['entity']['id']);
  }

  /**
   * Creates a config entity that has a canonical path.
   *
   * @param string $langcode
   *   The language of the config entity.
   *
   * @return string
   *   The canonical path of the config entity.
   */
  protected function createConfigEntity(string $langcode): string {
    $this->container->get('entity_type.manager')
      ->getStorage('config_test')
      ->create([
        'id' => 'feedback',
        'label' => 'Feedback',
        'langcode' => $langcode,
      ])
      ->save();

    return '/test-decoupled-router/config-test/feedback';
  }

  /**
   * Tests that langCode resolves a config entity in the language it names.
   *
   * A config entity is not translatable, so it has no translation to select.
   * Its own language is the one asked for, so there is nothing missing.
   */
  public function testLangCodeResolvesConfigEntityInItsOwnLanguage(): void {
    $path = $this->createConfigEntity('en');

    [$data, $status] = $this->translate(['path' => $path, 'langCode' => 'en']);

    self::assertSame(200, $status, var_export($data, TRUE));
    self::assertSame('config_test', $data['entity']['type'] ?? NULL, var_export($data, TRUE));
    self::assertSame('feedback', $data['entity']['id']);
    self::assertSame('Feedback', $data['label']);
  }

  /**
   * Tests that langCode resolves a config entity with a config override.
   *
   * A config entity is translated with a language config override, and the
   * response describes it with the override applied. The response carries
   * the config cache tag, which saving or deleting the override clears.
   */
  public function testLangCodeResolvesConfigEntityWithAnOverride(): void {
    $path = $this->createConfigEntity('de');
    $this->container->get('language.config_factory_override')
      ->getOverride('en', 'config_test.dynamic.feedback')
      ->set('label', 'Feedback in English')
      ->save();

    $request = Request::create(
      '/router/translate-path',
      'GET',
      ['path' => $path, '_format' => 'json', 'langCode' => 'en']
    );
    $response = $this->container->get('http_kernel')->handle($request);

    self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    self::assertInstanceOf(CacheableResponseInterface::class, $response);
    self::assertContains('config:config_test.dynamic.feedback', $response->getCacheableMetadata()->getCacheTags());
    $data = Json::decode((string) $response->getContent());
    self::assertSame('Feedback in English', $data['label'] ?? NULL, var_export($data, TRUE));

    // The override language does not leak into the next lookup.
    [$data, $status] = $this->translate(['path' => $path, 'langCode' => 'de']);

    self::assertSame(200, $status, var_export($data, TRUE));
    self::assertSame('Feedback', $data['label'] ?? NULL, var_export($data, TRUE));
  }

  /**
   * Tests that a path prefix describes a config entity in its language.
   *
   * The call arrives without a prefix, so the request is in German. The
   * path names English, and the config entity has an English override.
   */
  public function testPathPrefixDescribesConfigEntityWithAnOverride(): void {
    $path = $this->createConfigEntity('de');
    $this->container->get('language.config_factory_override')
      ->getOverride('en', 'config_test.dynamic.feedback')
      ->set('label', 'Feedback in English')
      ->save();

    [$data, $status] = $this->translate(['path' => '/en' . $path]);

    self::assertSame(200, $status, var_export($data, TRUE));
    self::assertSame('Feedback in English', $data['label'] ?? NULL, var_export($data, TRUE));
  }

  /**
   * Tests that a config entity in another language stays a strict miss.
   *
   * The config entity is German and has no English override. The 404 carries
   * the config cache tag, so saving an override clears a cached copy.
   */
  public function testLangCodeDoesNotResolveConfigEntityInAnotherLanguage(): void {
    $path = $this->createConfigEntity('de');

    $request = Request::create(
      '/router/translate-path',
      'GET',
      ['path' => $path, '_format' => 'json', 'langCode' => 'en']
    );
    $response = $this->container->get('http_kernel')->handle($request);

    self::assertSame(404, $response->getStatusCode(), (string) $response->getContent());
    self::assertInstanceOf(CacheableResponseInterface::class, $response);
    self::assertContains('config:config_test.dynamic.feedback', $response->getCacheableMetadata()->getCacheTags());

    [$data, $status] = $this->translate([
      'path' => $path,
      'langCode' => 'en',
      'includeFallback' => '1',
    ]);

    self::assertSame(200, $status, var_export($data, TRUE));
    self::assertSame('feedback', $data['entity']['id'] ?? NULL, var_export($data, TRUE));
    self::assertSame('Feedback', $data['label']);
  }

  /**
   * Tests that a config entity is kept as it is without config overrides.
   *
   * Only the language manager of the Language module knows about config
   * overrides. With any other one there is nothing to load the entity in.
   */
  public function testConfigEntityIsKeptWithoutLanguageConfigOverrides(): void {
    $this->createConfigEntity('de');
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('config_test')
      ->load('feedback');
    // Get the subscriber first. Its own services need the real manager.
    $subscriber = $this->container->get('decoupled_router.router_path_translator.subscriber');
    $this->container->set('language_manager', new LanguageManager($this->container->get('language.default')));
    $method = new \ReflectionMethod(RouterPathTranslatorSubscriber::class, 'loadConfigEntityInLanguage');

    self::assertSame($entity, $method->invoke($subscriber, $entity, 'en'));
  }

  /**
   * Tests that an entity that is neither content nor config has no language.
   */
  public function testOtherEntityIsInNoLanguage(): void {
    $subscriber = $this->container->get('decoupled_router.router_path_translator.subscriber');
    $method = new \ReflectionMethod(RouterPathTranslatorSubscriber::class, 'isInLanguage');

    self::assertFalse($method->invoke($subscriber, $this->createMock(EntityInterface::class), 'en'));
  }

  /**
   * Translates a path and returns the decoded body and the status code.
   *
   * @param array<string, string> $query
   *   The query parameters. "path" defaults to "/user/login".
   *
   * @return array{mixed, int}
   *   The decoded response body and the status code.
   */
  protected function translate(array $query): array {
    $request = Request::create(
      '/router/translate-path',
      'GET',
      $query + ['path' => '/user/login', '_format' => 'json']
    );
    $response = $this->container->get('http_kernel')->handle($request);
    $content = $response->getContent();

    return [Json::decode($content === FALSE ? '' : $content), $response->getStatusCode()];
  }

}
