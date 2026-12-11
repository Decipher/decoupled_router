<?php

declare(strict_types=1);

namespace Drupal\test_decoupled_router\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\user\EntityOwnerInterface;

/**
 * Hook implementations for test_decoupled_router.
 */
class TestDecoupledRouterHooks {

  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * Implements hook_entity_access().
   *
   * Adds a cache tag of its own to the access result, so a test can tell
   * whether the router recorded the access result it relied on. The result
   * stays neutral, so it never changes who may see what. Off unless a test
   * asks for it, because it would otherwise add the tag for every test that
   * enables this module.
   */
  #[Hook('entity_access')]
  public function entityAccess(EntityInterface $entity, string $operation, AccountInterface $account): AccessResultInterface {
    if (!$this->state->get('test_decoupled_router.tag_access', FALSE)) {
      return AccessResult::neutral();
    }

    return AccessResult::neutral()->addCacheTags(['test_decoupled_router:' . str_replace(' ', '_', $operation)]);
  }

  /**
   * Implements hook_decoupled_router_info_alter().
   */
  #[Hook('decoupled_router_info_alter')]
  public function decoupledRouterInfoAlter(array &$output, array $context): void {
    $entity = $context['entity'];
    if (!$entity instanceof EntityOwnerInterface) {
      return;
    }
    $output['entity']['owner'] = $entity->getOwner()->uuid();
  }

  /**
   * Implements hook_entity_type_alter().
   *
   * Core has no test config entity with a canonical link. This gives the one
   * from the config_test module a canonical link, so a path can resolve to a
   * config entity. The route is in test_decoupled_router.routing.yml.
   */
  #[Hook('entity_type_alter')]
  public function entityTypeAlter(array &$entity_types): void {
    if (isset($entity_types['config_test'])) {
      $entity_types['config_test']->setLinkTemplate('canonical', '/test-decoupled-router/config-test/{config_test}');
    }
  }

}
