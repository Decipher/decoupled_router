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
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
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

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'user',
    'system',
    'path_alias',
    'serialization',
    'language',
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

    user_role_grant_permissions(RoleInterface::ANONYMOUS_ID, ['access content']);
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
