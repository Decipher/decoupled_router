<?php

declare(strict_types=1);

namespace Drupal\Tests\decoupled_router\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Url;
use Drupal\decoupled_router\PathTranslatorEvent;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the langCode parameter together with resourceVersion.
 *
 * Without includeFallback, langCode needs the entity to have a translation
 * in that language. A revision can have a translation the default revision
 * lacks, and lack one it has, so the check has to read the revision that
 * resourceVersion names.
 *
 * Revision access on entity_test_mulrev is granted by the revision label.
 *
 * @group decoupled_router
 * @coversDefaultClass \Drupal\decoupled_router\EventSubscriber\RouterPathTranslatorSubscriber
 */
#[Group('decoupled_router')]
#[RunTestsInSeparateProcesses]
final class LangCodeResourceVersionPathTranslatorTest extends KernelTestBase {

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
    $this->container->get('entity_type.manager')->getStorage('user')
      ->create([
        'uid' => 0,
        'status' => 0,
        'name' => '',
      ])
      ->save();

    $this->installEntitySchema('entity_test_mulrev');
    $this->installEntitySchema('path_alias');

    ConfigurableLanguage::createFromLangcode('de')->save();
    $this->config('language.negotiation')
      ->set('url.prefixes', ['en' => '', 'de' => 'de'])
      ->save();
    $this->config('language.types')
      ->set('negotiation.language_interface.enabled', ['language-url' => 0])
      ->save();

    // Rebuild so the negotiator picks up the new language and config.
    $this->container->get('kernel')->rebuildContainer();

    // Viewing a translation needs its own permission on entity_test, or every
    // prefixed request is refused before the revision logic is reached.
    $this->grantPermissions(
      Role::load(RoleInterface::ANONYMOUS_ID),
      ['access content', 'view test entity', 'view test entity translations']
    );
  }

  /**
   * The system path of the entity under test.
   */
  protected string $path;

  /**
   * Creates an English entity.
   *
   * The tests use its system path. An English alias does not resolve with
   * another langCode, and that would hide the revision check.
   *
   * @param string $label
   *   The label of the first revision.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface
   *   The entity.
   */
  protected function createEnglishEntity(string $label): ContentEntityInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_mulrev');
    /** @var \Drupal\Core\Entity\ContentEntityInterface $entity */
    $entity = $storage->create(['name' => $label, 'langcode' => 'en']);
    $entity->save();
    $this->path = '/entity_test_mulrev/manage/' . $entity->id();

    return $entity;
  }

  /**
   * Adds a pending revision that has a German translation.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   * @param string $de_label
   *   The label of the German translation in the pending revision.
   */
  protected function addDraftWithGermanTranslation(ContentEntityInterface $entity, string $de_label): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_mulrev');
    /** @var \Drupal\Core\Entity\ContentEntityInterface $draft */
    $draft = $storage->load($entity->id());
    $draft->setNewRevision();
    $draft->isDefaultRevision(FALSE);
    $draft->addTranslation('de', ['name' => $de_label]);
    $draft->save();
  }

  /**
   * Translates a path and returns the status code and the decoded body.
   *
   * @param array $query
   *   The query parameters to send with the path.
   *
   * @return array
   *   The status code, and the decoded response body.
   */
  protected function translate(array $query): array {
    $request = Request::create(
      Url::fromRoute('decoupled_router.path_translation', [], [
        'query' => ['path' => $this->path, '_format' => 'json'] + $query,
      ])->toString()
    );

    $response = $this->container->get('http_kernel')->handle($request);
    $content = $response->getContent();
    return [$response->getStatusCode(), Json::decode($content === FALSE ? '' : $content)];
  }

  /**
   * Tests a translation that only exists in the pending revision.
   */
  public function testTranslationOnlyInWorkingCopy(): void {
    $entity = $this->createEnglishEntity('published en');
    $this->addDraftWithGermanTranslation($entity, 'entwurf de, view all revisions');

    // The default revision has no German translation.
    [$status, $data] = $this->translate(['langCode' => 'de']);
    self::assertSame(404, $status, var_export($data, TRUE));

    // The pending revision has one.
    [$status, $data] = $this->translate([
      'langCode' => 'de',
      'resourceVersion' => 'rel:working-copy',
    ]);
    self::assertSame(200, $status, var_export($data, TRUE));
    self::assertSame('entwurf de, view all revisions', $data['label']);
    self::assertSame('de', $data['entity']['langcode'] ?? NULL, var_export($data, TRUE));
    self::assertStringContainsString('/de/jsonapi/', $data['jsonapi']['individual']);
    self::assertStringContainsString(
      UrlHelper::buildQuery(['resourceVersion' => 'rel:working-copy']),
      $data['jsonapi']['individual']
    );

    // The default revision is still the one latest-version names.
    [$status, $data] = $this->translate([
      'langCode' => 'de',
      'resourceVersion' => 'rel:latest-version',
    ]);
    self::assertSame(404, $status, var_export($data, TRUE));
  }

  /**
   * Tests a revision from before the translation was added.
   */
  public function testRevisionWithoutTheTranslation(): void {
    $entity = $this->createEnglishEntity('first en, view all revisions');
    $first_revision_id = $entity->getRevisionId();

    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_mulrev');
    /** @var \Drupal\Core\Entity\ContentEntityInterface $next */
    $next = $storage->load($entity->id());
    $next->setNewRevision();
    $next->addTranslation('de', ['name' => 'veroeffentlicht de']);
    $next->save();

    // The default revision has the German translation.
    [$status, $data] = $this->translate(['langCode' => 'de']);
    self::assertSame(200, $status, var_export($data, TRUE));
    self::assertSame('veroeffentlicht de', $data['label']);

    // The first revision does not.
    [$status, $data] = $this->translate([
      'langCode' => 'de',
      'resourceVersion' => 'id:' . $first_revision_id,
    ]);
    self::assertSame(404, $status, var_export($data, TRUE));

    // The fallback chain describes it in English.
    [$status, $data] = $this->translate([
      'langCode' => 'de',
      'includeFallback' => '1',
      'resourceVersion' => 'id:' . $first_revision_id,
    ]);
    self::assertSame(200, $status, var_export($data, TRUE));
    self::assertSame('first en, view all revisions', $data['label']);
    // English has no path prefix, so no langcode is reported for it.
    self::assertArrayNotHasKey('langcode', $data['entity'], var_export($data, TRUE));
  }

  /**
   * Tests that a missing translation varies by resourceVersion.
   *
   * The same request with a resourceVersion can find the translation in
   * another revision. A cached 404 must not answer that request.
   */
  public function testMissingTranslationVariesByResourceVersion(): void {
    $this->createEnglishEntity('published en');

    $request = Request::create(
      Url::fromRoute('decoupled_router.path_translation', [], [
        'query' => ['path' => $this->path, '_format' => 'json', 'langCode' => 'de'],
      ])->toString()
    );
    $response = $this->container->get('http_kernel')->handle($request);

    self::assertSame(404, $response->getStatusCode());
    self::assertInstanceOf(CacheableResponseInterface::class, $response);
    self::assertContains(
      'url.query_args:resourceVersion',
      $response->getCacheableMetadata()->getCacheContexts()
    );
  }

  /**
   * Tests that a revision without the translation is the final answer.
   *
   * A subscriber that runs later must not be reached for that 404.
   */
  public function testRevisionWithoutTheTranslationIsTheFinalAnswer(): void {
    $entity = $this->createEnglishEntity('first en, view all revisions');
    $first_revision_id = $entity->getRevisionId();
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_mulrev');
    /** @var \Drupal\Core\Entity\ContentEntityInterface $next */
    $next = $storage->load($entity->id());
    $next->setNewRevision();
    $next->addTranslation('de', ['name' => 'veroeffentlicht de']);
    $next->save();

    /** @var \ArrayObject<int, string> $reached */
    $reached = new \ArrayObject();
    $this->container->get('event_dispatcher')->addListener(
      PathTranslatorEvent::TRANSLATE,
      static function (PathTranslatorEvent $event) use ($reached): void {
        $reached->append($event->getPath());
      },
      -100
    );

    [$status, $data] = $this->translate([
      'langCode' => 'de',
      'resourceVersion' => 'id:' . $first_revision_id,
    ]);

    self::assertSame(404, $status, var_export($data, TRUE));
    self::assertSame([], $reached->getArrayCopy());
  }

  /**
   * Tests that a refused revision does not show which languages it has.
   */
  public function testRefusedRevisionHidesItsLanguages(): void {
    // Neither label grants access to the pending revision.
    $with = $this->createEnglishEntity('published en');
    $this->addDraftWithGermanTranslation($with, 'entwurf de');
    [$status_with] = $this->translate([
      'langCode' => 'de',
      'resourceVersion' => 'rel:working-copy',
    ]);

    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_mulrev');
    self::assertInstanceOf(RevisionableStorageInterface::class, $storage);
    /** @var \Drupal\Core\Entity\ContentEntityInterface $draft */
    $draft = $storage->loadRevision($storage->getLatestRevisionId($with->id()));
    $draft->removeTranslation('de');
    $draft->setNewRevision();
    $draft->isDefaultRevision(FALSE);
    $draft->save();
    [$status_without] = $this->translate([
      'langCode' => 'de',
      'resourceVersion' => 'rel:working-copy',
    ]);

    self::assertSame(403, $status_with);
    self::assertSame(403, $status_without);
  }

}
