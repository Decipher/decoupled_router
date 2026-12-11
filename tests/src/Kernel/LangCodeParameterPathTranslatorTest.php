<?php

declare(strict_types=1);

namespace Drupal\Tests\decoupled_router\Kernel;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\decoupled_router\PathTranslatorEvent;
use Drupal\language\Plugin\LanguageNegotiation\LanguageNegotiationUrl;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\redirect\Entity\Redirect;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\KernelTests\KernelTestBase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests the langCode and includeFallback query parameters #3611686.
 *
 * A path with no language of its own is read in the language of the
 * translate-path request. A frontend that negotiates language by session, by
 * browser or by a custom method has no language to put in that request, and
 * a site whose default language has an empty prefix cannot name the default
 * language in a path either. These parameters let the caller say which
 * language to read the path in.
 *
 * The site here is the one from the issue: German is the default language and
 * has no prefix, English is on "/en".
 *
 * @group decoupled_router
 * @coversDefaultClass \Drupal\decoupled_router\EventSubscriber\RouterPathTranslatorSubscriber
 */
#[Group('decoupled_router')]
#[RunTestsInSeparateProcesses]
final class LangCodeParameterPathTranslatorTest extends KernelTestBase {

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

    // German is the default language and carries no prefix. English is on
    // "/en". Core reads an unprefixed path as German, so a call that arrives
    // on "/en" cannot ask for a German path without saying so.
    ConfigurableLanguage::createFromLangcode('de')->save();
    $this->config('system.site')->set('default_langcode', 'de')->save();
    $this->config('language.negotiation')
      ->set('url.prefixes', ['de' => '', 'en' => 'en'])
      ->save();
    $this->config('language.types')
      ->set('negotiation.language_interface.enabled', ['language-url' => 0])
      ->save();

    // Rebuild so the negotiator picks up the new language and config.
    $this->container->get('kernel')->rebuildContainer();

    $this->grantPermissions(
      Role::load(RoleInterface::ANONYMOUS_ID),
      ['access content', 'view test entity', 'view test entity translations']
    );
  }

  /**
   * Creates a German entity with a German alias.
   *
   * @param string $alias
   *   The alias to give it.
   * @param bool $translated
   *   Whether to add an English translation as well.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface
   *   The saved entity.
   */
  protected function createGermanEntity(string $alias = '/ueber-uns', bool $translated = FALSE): ContentEntityInterface {
    /** @var \Drupal\Core\Entity\ContentEntityInterface $entity */
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mul')
      ->create([
        'name' => 'Ueber uns',
        'langcode' => 'de',
      ]);
    if ($translated) {
      $entity->addTranslation('en', ['name' => 'About us']);
    }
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
   * Translates a path on a request that carries a language prefix.
   *
   * @param string $path
   *   The path to translate.
   * @param string $prefix
   *   The language prefix of the translate-path call itself, "en" for
   *   example. An empty string calls the unprefixed, default language form.
   * @param array $query
   *   Extra query parameters, "langCode" for example.
   *
   * @return array
   *   The decoded response body and the status code, in that order.
   */
  protected function translate(string $path, string $prefix = '', array $query = []): array {
    $request = Request::create(
      ($prefix === '' ? '' : '/' . $prefix) . '/router/translate-path',
      'GET',
      $query + ['path' => $path, '_format' => 'json']
    );

    $response = $this->container->get('http_kernel')->handle($request);
    $content = $response->getContent();

    return [
      Json::decode($content === FALSE ? '' : $content),
      $response->getStatusCode(),
    ];
  }

  /**
   * Tests that langCode reads an unprefixed path in the language it names.
   *
   * This is the case from the issue. The German alias "/ueber-uns" has no
   * language in it, and the call arrives on "/en", so without the parameter
   * the alias is looked up in English and nothing is found.
   */
  public function testLangCodeResolvesUnprefixedAliasOfDefaultLanguage(): void {
    $entity = $this->createGermanEntity();

    [$data, $status] = $this->translate('/ueber-uns', 'en', ['langCode' => 'de']);

    self::assertSame(200, $status, var_export($data, TRUE));
    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
    self::assertArrayNotHasKey('langcode', $data['entity'], var_export($data, TRUE));
  }

  /**
   * Tests that langCode does not resolve an alias of another language.
   *
   * The alias has to exist in the language langCode names. The answer is
   * the same from every endpoint, so the language of the translate-path
   * request does not lend the path an alias of its own.
   */
  public function testLangCodeDoesNotResolveAliasOfAnotherLanguage(): void {
    $entity = $this->createGermanEntity('/ueber-uns', TRUE);
    $this->container->get('entity_type.manager')->getStorage('path_alias')
      ->create([
        'path' => '/entity_test_mul/manage/' . $entity->id(),
        'alias' => '/about-us',
        'langcode' => 'en',
      ])
      ->save();

    foreach (['', 'en'] as $endpoint) {
      [$data, $status] = $this->translate('/ueber-uns', $endpoint, ['langCode' => 'de']);
      self::assertSame(200, $status, $endpoint . var_export($data, TRUE));
      self::assertArrayNotHasKey('langcode', $data['entity'], var_export($data, TRUE));

      [$data, $status] = $this->translate('/about-us', $endpoint, ['langCode' => 'en']);
      self::assertSame(200, $status, $endpoint . var_export($data, TRUE));
      self::assertSame('en', $data['entity']['langcode'] ?? NULL);

      [$data, $status] = $this->translate('/ueber-uns', $endpoint, ['langCode' => 'en']);
      self::assertSame(404, $status, $endpoint . var_export($data, TRUE));

      [$data, $status] = $this->translate('/about-us', $endpoint, ['langCode' => 'de']);
      self::assertSame(404, $status, $endpoint . var_export($data, TRUE));
    }
  }

  /**
   * Tests that langCode reads an alias that arrives URL encoded.
   *
   * A redirect target is a URL that Drupal generated, so "/grün" arrives as
   * "/gr%C3%BCn". It is the same alias, in the same language.
   */
  public function testLangCodeReadsAnEncodedAlias(): void {
    $entity = $this->createGermanEntity('/grün', TRUE);

    foreach (['', 'en'] as $endpoint) {
      [$data, $status] = $this->translate('/gr%C3%BCn', $endpoint, ['langCode' => 'de']);
      self::assertSame(200, $status, $endpoint . var_export($data, TRUE));
      self::assertSame($entity->uuid(), $data['entity']['uuid'] ?? NULL);
      self::assertArrayNotHasKey('langcode', $data['entity'], var_export($data, TRUE));

      // The alias is German, so it does not resolve in English.
      [$data, $status] = $this->translate('/gr%C3%BCn', $endpoint, ['langCode' => 'en']);
      self::assertSame(404, $status, $endpoint . var_export($data, TRUE));
    }
  }

  /**
   * Tests that a URL encoded prefix is still the language of the path.
   *
   * Core reads "/%65n" as the "en" prefix. A langCode that names another
   * language contradicts it, the same as it contradicts "/en".
   */
  public function testEncodedPathPrefixContradictingLangCodeIsRefused(): void {
    $entity = $this->createGermanEntity('/ueber-uns', TRUE);

    [$data, $status] = $this->translate(
      '/%65n/entity_test_mul/manage/' . $entity->id(),
      '',
      ['langCode' => 'de']
    );

    self::assertSame(422, $status, var_export($data, TRUE));
  }

  /**
   * Tests that langCode reads a path with a trailing slash the router trims.
   *
   * The router removes a trailing slash before it looks an alias up, so the
   * alias rule has to read the same path.
   */
  public function testLangCodeReadsAliasWithTrailingSlash(): void {
    $entity = $this->createGermanEntity('/ueber-uns', TRUE);

    foreach (['', 'en'] as $endpoint) {
      [$data, $status] = $this->translate('/ueber-uns/', $endpoint, ['langCode' => 'de']);
      self::assertSame(200, $status, $endpoint . var_export($data, TRUE));
      self::assertSame($entity->uuid(), $data['entity']['uuid'] ?? NULL);

      // The alias is German, so it does not resolve in English.
      [$data, $status] = $this->translate('/ueber-uns/', $endpoint, ['langCode' => 'en']);
      self::assertSame(404, $status, $endpoint . var_export($data, TRUE));
    }
  }

  /**
   * Tests that a refused entity does not show which translations it has.
   *
   * The access check comes first. A caller who cannot view the entity gets
   * a 403 whether or not it has a translation in the language named.
   */
  public function testRefusedEntityHidesItsTranslations(): void {
    /** @var \Drupal\Core\Entity\ContentEntityInterface $entity */
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mul')
      ->create(['name' => 'forbid_access', 'langcode' => 'de']);
    $entity->save();
    $path = '/entity_test_mul/manage/' . $entity->id();

    [, $status_with] = $this->translate($path, '', ['langCode' => 'de']);
    [, $status_without] = $this->translate($path, '', ['langCode' => 'en']);

    self::assertSame(403, $status_with);
    self::assertSame(403, $status_without);
  }

  /**
   * Tests that a missing translation is the final answer.
   *
   * A subscriber that runs later, as the wildcard resolver of the Druxt
   * module does, matches the path with the router again and would describe
   * the route. It must not be reached.
   */
  public function testMissingTranslationIsTheFinalAnswer(): void {
    $entity = $this->createGermanEntity();

    /** @var \ArrayObject<int, string> $reached */
    $reached = new \ArrayObject();
    $this->container->get('event_dispatcher')->addListener(
      PathTranslatorEvent::TRANSLATE,
      static function (PathTranslatorEvent $event) use ($reached): void {
        $reached->append($event->getPath());
      },
      -100
    );

    [$data, $status] = $this->translate(
      '/entity_test_mul/manage/' . $entity->id(),
      '',
      ['langCode' => 'en']
    );

    self::assertSame(404, $status, var_export($data, TRUE));
    self::assertSame([], $reached->getArrayCopy());
  }

  /**
   * Tests that the path keeps deciding when no langCode is given.
   *
   * The parameter is additive. Without it the request language still reads
   * the path, which is what this module has always done, so the same call
   * without the parameter has to keep failing.
   */
  public function testWithoutLangCodeTheRequestLanguageStillReadsThePath(): void {
    $this->createGermanEntity();

    [$data, $status] = $this->translate('/ueber-uns', 'en');

    self::assertSame(404, $status, var_export($data, TRUE));
  }

  /**
   * Tests that a prefixed call resolves a path in its own language.
   *
   * This asserts the test's own plumbing rather than the feature. The two
   * tests above read a 404 as the alias being looked up in the wrong
   * language, which only holds if a prefixed call reaches the endpoint at
   * all. Were the prefix not processed, the route itself would 404 and both
   * would pass for the wrong reason.
   */
  public function testPrefixedCallResolvesItsOwnLanguage(): void {
    /** @var \Drupal\Core\Entity\ContentEntityInterface $entity */
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mul')
      ->create(['name' => 'About us', 'langcode' => 'en']);
    $entity->save();
    $this->container->get('entity_type.manager')->getStorage('path_alias')
      ->create([
        'path' => '/entity_test_mul/manage/' . $entity->id(),
        'alias' => '/about-us',
        'langcode' => 'en',
      ])
      ->save();

    [$data, $status] = $this->translate('/about-us', 'en');

    self::assertSame(200, $status, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
  }

  /**
   * Tests that langCode is not needed for a path that carries its language.
   *
   * A prefixed path says which language it is in, so the parameter agrees
   * with it and is accepted. It still makes the request strict: without
   * includeFallback, an entity with no translation in that language is a
   * 404, where the prefix alone falls back.
   */
  public function testLangCodeAgreeingWithThePathLanguageIsAccepted(): void {
    /** @var \Drupal\Core\Entity\ContentEntityInterface $entity */
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mul')
      ->create(['name' => 'About us', 'langcode' => 'en']);
    $entity->save();
    $this->container->get('entity_type.manager')->getStorage('path_alias')
      ->create([
        'path' => '/entity_test_mul/manage/' . $entity->id(),
        'alias' => '/about-us',
        'langcode' => 'en',
      ])
      ->save();

    [$data, $status] = $this->translate('/en/about-us', '', ['langCode' => 'en']);

    self::assertSame(200, $status, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
    self::assertSame('en', $data['entity']['langcode'], var_export($data, TRUE));
  }

  /**
   * Tests that a langCode contradicting the path's own language is refused.
   *
   * Two language signals that disagree are a client error rather than a
   * guess. JSON:API Multilingual refuses the same contradiction between its
   * langCode parameter and the Content-Language header with a 422, so the
   * same pair of values gets the same answer from both modules.
   */
  public function testLangCodeContradictingThePathLanguageIsRefused(): void {
    $this->createGermanEntity();

    [$data, $status] = $this->translate('/en/about-us', '', ['langCode' => 'de']);

    self::assertSame(422, $status, var_export($data, TRUE));
    self::assertStringContainsString(
      'language',
      strtolower((string) ($data['message'] ?? '')),
      var_export($data, TRUE)
    );
  }

  /**
   * Tests that a langcode that is not configured is refused with a 422.
   *
   * The status code and the message are JSON:API Multilingual's, so a
   * consumer that sends one value to both modules reads one answer.
   */
  public function testUnknownLangCodeIsRefused(): void {
    $this->createGermanEntity();

    [$data, $status] = $this->translate('/ueber-uns', 'en', ['langCode' => 'xx']);

    self::assertSame(422, $status, var_export($data, TRUE));
    self::assertSame(
      'The specified language ("xx") is invalid or has not been configured.',
      $data['message'] ?? NULL,
      var_export($data, TRUE)
    );
  }

  /**
   * Tests that langCode alone is strict about the translation.
   *
   * Without includeFallback the caller asked for one language and gets it or
   * nothing, so an entity with no translation in it is not resolved. The
   * path here is the system path, because an alias belongs to one language
   * and would decide the question before the translation is ever selected.
   */
  public function testLangCodeWithoutFallbackDoesNotResolveAnUntranslatedEntity(): void {
    $entity = $this->createGermanEntity();

    [$data, $status] = $this->translate(
      '/entity_test_mul/manage/' . $entity->id(),
      '',
      ['langCode' => 'en']
    );

    self::assertSame(404, $status, var_export($data, TRUE));
  }

  /**
   * Tests that includeFallback resolves through the fallback chain.
   *
   * With the parameter an entity that has no translation in the language
   * asked for is described in the language core's fallback candidates land
   * on, which ends at the original translation.
   */
  public function testIncludeFallbackResolvesAnUntranslatedEntity(): void {
    $entity = $this->createGermanEntity();

    [$data, $status] = $this->translate(
      '/entity_test_mul/manage/' . $entity->id(),
      '',
      ['langCode' => 'en', 'includeFallback' => '1']
    );

    self::assertSame(200, $status, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
    self::assertArrayNotHasKey('langcode', $data['entity'], var_export($data, TRUE));
  }

  /**
   * Tests that includeFallback still prefers a real translation.
   *
   * The fallback only applies where there is nothing better. An entity that
   * does have the translation asked for is described in it.
   */
  public function testIncludeFallbackPrefersTheRealTranslation(): void {
    $entity = $this->createGermanEntity('/ueber-uns', TRUE);

    [$data, $status] = $this->translate(
      '/entity_test_mul/manage/' . $entity->id(),
      '',
      ['langCode' => 'en', 'includeFallback' => '1']
    );

    self::assertSame(200, $status, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
    self::assertSame('en', $data['entity']['langcode'], var_export($data, TRUE));
  }

  /**
   * Tests that includeFallback without langCode is a bad request.
   *
   * The parameter says how to read langCode, so on its own it says nothing
   * and silently ignoring it would hide a mistake in the caller.
   */
  public function testIncludeFallbackWithoutLangCodeIsRefused(): void {
    $this->createGermanEntity();

    [$data, $status] = $this->translate('/ueber-uns', '', ['includeFallback' => '1']);

    self::assertSame(400, $status, var_export($data, TRUE));
    self::assertSame(
      'The "includeFallback" query parameter requires the "langCode" query parameter.',
      $data['message'] ?? NULL,
      var_export($data, TRUE)
    );
  }

  /**
   * Tests that only the literal "1" turns the fallback on.
   *
   * Accepting "true" or "0" as well would make a typo mean the opposite of
   * what it says. JSON:API Multilingual accepts the one value, so this does
   * too.
   */
  public function testIncludeFallbackRejectsAnyOtherValue(): void {
    $this->createGermanEntity();

    [$data, $status] = $this->translate('/ueber-uns', '', [
      'langCode' => 'en',
      'includeFallback' => 'true',
    ]);

    self::assertSame(400, $status, var_export($data, TRUE));
    self::assertSame(
      'The "includeFallback" query parameter only accepts the value "1".',
      $data['message'] ?? NULL,
      var_export($data, TRUE)
    );
  }

  /**
   * Tests that a redirect is matched in the language langCode names.
   *
   * A redirect is stored per language. The redirect subscriber reads the
   * path in the same language the router subscriber does, so the parameter
   * has to reach it as well.
   */
  public function testLangCodeMatchesTheRedirectInThatLanguage(): void {
    $entity = $this->createGermanEntity();
    Redirect::create([
      'redirect_source' => 'alte-seite',
      'redirect_redirect' => 'internal:/ueber-uns',
      'language' => 'de',
      'status_code' => 301,
    ])->save();

    [$data, $status] = $this->translate('/alte-seite', 'en', ['langCode' => 'de']);

    self::assertSame(200, $status, var_export($data, TRUE));
    self::assertArrayHasKey('entity', $data, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid']);
  }

  /**
   * Tests a redirect whose target is a system path, called on another prefix.
   *
   * The target has no language of its own, so it must be built in the
   * language langCode names, not in the language of the call.
   */
  public function testLangCodeRedirectToSystemPathKeepsTheLanguage(): void {
    $entity = $this->createGermanEntity();
    Redirect::create([
      'redirect_source' => 'alte-seite',
      'redirect_redirect' => 'internal:/entity_test_mul/manage/' . $entity->id(),
      'language' => 'de',
      'status_code' => 301,
    ])->save();

    [$data, $status] = $this->translate('/alte-seite', 'en', ['langCode' => 'de']);

    self::assertSame(200, $status, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid'] ?? NULL, var_export($data, TRUE));
  }

  /**
   * Tests that a redirect does not turn a strict translation miss into a 200.
   *
   * Without includeFallback, an entity with no translation in the language
   * asked for is a 404, whether the path reached it directly or through a
   * redirect.
   */
  public function testLangCodeStrictMissThroughRedirectIsNotFound(): void {
    $entity = $this->createGermanEntity();
    Redirect::create([
      'redirect_source' => 'old-page',
      'redirect_redirect' => 'internal:/entity_test_mul/manage/' . $entity->id(),
      'language' => 'en',
      'status_code' => 301,
    ])->save();

    [$data, $status] = $this->translate('/old-page', '', ['langCode' => 'en']);

    self::assertSame(404, $status, var_export($data, TRUE));
  }

  /**
   * Tests that a prefixed path contradicting langCode is refused first.
   *
   * The redirect to an external URL must not hide the mismatch.
   */
  public function testLangCodeMismatchIsRefusedBeforeAnExternalRedirect(): void {
    Redirect::create([
      'redirect_source' => 'old-page',
      'redirect_redirect' => 'https://example.com/',
      'language' => 'en',
      'status_code' => 301,
    ])->save();

    [$data, $status] = $this->translate('/en/old-page', '', ['langCode' => 'de']);

    self::assertSame(422, $status, var_export($data, TRUE));
  }

  /**
   * Provides the two language-neutral language codes.
   *
   * @return array<string, array{string}>
   *   The langcode of the entity.
   */
  public static function providerLanguageNeutral(): array {
    return [
      'not specified' => [LanguageInterface::LANGCODE_NOT_SPECIFIED],
      'not applicable' => [LanguageInterface::LANGCODE_NOT_APPLICABLE],
    ];
  }

  /**
   * Tests that langCode resolves language-neutral content.
   *
   * Language-neutral content belongs to no language, so it matches any
   * language the caller names.
   *
   * @dataProvider providerLanguageNeutral
   */
  #[DataProvider('providerLanguageNeutral')]
  public function testLangCodeResolvesLanguageNeutralContent(string $entity_langcode): void {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mul')
      ->create([
        'name' => 'Neutral',
        'langcode' => $entity_langcode,
      ]);
    $entity->save();

    // The English endpoint has a path prefix. The content has no language, so
    // the prefix of the endpoint does not make the response report one.
    foreach (['', 'en'] as $prefix) {
      foreach (['de', 'en'] as $langcode) {
        [$data, $status] = $this->translate(
          '/entity_test_mul/manage/' . $entity->id(),
          $prefix,
          ['langCode' => $langcode]
        );

        self::assertSame(200, $status, var_export($data, TRUE));
        self::assertSame($entity->uuid(), $data['entity']['uuid'] ?? NULL, var_export($data, TRUE));
        self::assertArrayNotHasKey('langcode', $data['entity'], var_export($data, TRUE));
      }
    }
  }

  /**
   * Tests that a missing translation is cleared when the prefixes change.
   *
   * The path carries a prefix, and which language that prefix means comes
   * from the negotiation settings. A cached 404 has to go when they change.
   */
  public function testMissingTranslationCarriesTheNegotiationTag(): void {
    $entity = $this->createGermanEntity();

    $response = $this->container->get('http_kernel')->handle(Request::create(
      '/router/translate-path',
      'GET',
      [
        'path' => '/en/entity_test_mul/manage/' . $entity->id(),
        '_format' => 'json',
        'langCode' => 'en',
      ]
    ));

    self::assertSame(404, $response->getStatusCode());
    self::assertInstanceOf(CacheableResponseInterface::class, $response);
    self::assertContains('config:language.negotiation', $response->getCacheableMetadata()->getCacheTags());
  }

  /**
   * Translates a path for a call that arrived on a given host.
   *
   * The event is dispatched directly. A kernel test has one base URL, so the
   * HTTP kernel rejects a request on a second host.
   *
   * @param string $path
   *   The path to translate.
   * @param string $base_url
   *   The scheme and host the call arrived on.
   * @param array $query
   *   Extra query parameters, "langCode" for example.
   *
   * @return array
   *   The decoded response body and the status code, in that order.
   */
  protected function translateOnHost(string $path, string $base_url, array $query = []): array {
    $event = new PathTranslatorEvent(
      $this->container->get('http_kernel'),
      Request::create($base_url . '/router/translate-path', 'GET', $query),
      HttpKernelInterface::MAIN_REQUEST,
      $path
    );
    $this->container->get('event_dispatcher')
      ->dispatch($event, PathTranslatorEvent::TRANSLATE);

    $content = $event->getResponse()->getContent();

    return [
      Json::decode($content === FALSE ? '' : $content),
      $event->getResponse()->getStatusCode(),
    ];
  }

  /**
   * Puts English on "example.test" and German on "de.example.test".
   */
  protected function configureDomainNegotiation(): void {
    $this->config('language.negotiation')
      ->set('url.source', LanguageNegotiationUrl::CONFIG_DOMAIN)
      ->set('url.domains', ['en' => 'example.test', 'de' => 'de.example.test'])
      ->save();
    $this->container->get('kernel')->rebuildContainer();
  }

  /**
   * Tests that langCode replaces the language of the domain.
   *
   * The domain is the host of the translate-path call. The path has no
   * language in it, so langCode decides and there is nothing to contradict.
   */
  public function testLangCodeReplacesTheDomainLanguage(): void {
    $entity = $this->createGermanEntity();
    $this->configureDomainNegotiation();

    [$data, $status] = $this->translateOnHost('/ueber-uns', 'http://example.test', ['langCode' => 'de']);

    self::assertSame(200, $status, var_export($data, TRUE));
    self::assertSame($entity->uuid(), $data['entity']['uuid'] ?? NULL, var_export($data, TRUE));
    self::assertArrayNotHasKey('langcode', $data['entity'], var_export($data, TRUE));
  }

  /**
   * Tests that langCode replaces the domain language for a redirect too.
   *
   * The site default is German, so the redirect and its target are English
   * here. Without langCode both would be read in German. Whether the target
   * is then reported as external is a separate matter.
   */
  public function testLangCodeReplacesTheDomainLanguageOfRedirects(): void {
    $entity = $this->createGermanEntity('/ueber-uns', TRUE);
    $this->container->get('entity_type.manager')->getStorage('path_alias')
      ->create([
        'path' => '/entity_test_mul/manage/' . $entity->id(),
        'alias' => '/about-us',
        'langcode' => 'en',
      ])
      ->save();
    Redirect::create([
      'redirect_source' => 'old-page',
      'redirect_redirect' => 'internal:/entity_test_mul/manage/' . $entity->id(),
      'language' => 'en',
      'status_code' => 301,
    ])->save();
    $this->configureDomainNegotiation();

    [$data, $status] = $this->translateOnHost('/old-page', 'http://de.example.test', ['langCode' => 'en']);

    self::assertSame(200, $status, var_export($data, TRUE));
    self::assertSame('/old-page', $data['redirect'][0]['from'] ?? NULL, var_export($data, TRUE));
    self::assertSame('http://example.test/about-us', $data['redirect'][0]['to']);
  }

  /**
   * Tests that the front page of the empty prefix language takes langCode.
   *
   * Core matches "/" to German, whose prefix is empty. The redirect
   * subscriber must not read that as a German prefix either.
   */
  public function testLangCodeOnTheFrontPageIsAccepted(): void {
    [$data, $status] = $this->translate('/', '', ['langCode' => 'en']);

    self::assertNotSame(422, $status, var_export($data, TRUE));
  }

  /**
   * Tests that the string "0" is read as a langcode, not as no langcode.
   */
  public function testLangCodeZeroIsRefused(): void {
    $this->createGermanEntity();

    [$data, $status] = $this->translate('/ueber-uns', 'en', ['langCode' => '0']);

    self::assertSame(422, $status, var_export($data, TRUE));
  }

  /**
   * Tests that the response varies by both parameters.
   *
   * Two requests that differ only in these parameters get different
   * answers, so a response cached for one must never be served for the
   * other.
   */
  public function testResponseVariesByBothParameters(): void {
    $this->createGermanEntity();

    $request = Request::create(
      '/router/translate-path',
      'GET',
      ['path' => '/ueber-uns', '_format' => 'json', 'langCode' => 'de']
    );
    $response = $this->container->get('http_kernel')->handle($request);
    self::assertInstanceOf(CacheableResponseInterface::class, $response);

    $contexts = $response->getCacheableMetadata()->getCacheContexts();
    self::assertContains('url.query_args:langCode', $contexts);
    self::assertContains('url.query_args:includeFallback', $contexts);
  }

}
