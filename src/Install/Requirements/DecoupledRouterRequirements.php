<?php

declare(strict_types=1);

namespace Drupal\decoupled_router\Install\Requirements;

use Drupal\Core\Extension\InstallRequirementsInterface;

/**
 * Install time requirements for decoupled_router.
 */
class DecoupledRouterRequirements implements InstallRequirementsInterface {

  /**
   * {@inheritdoc}
   */
  public static function getRequirements(): array {
    return _decoupled_router_redirect_requirements();
  }

}
