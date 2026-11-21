<?php

declare(strict_types=1);

namespace Drupal\decoupled_router\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Requirements hook implementations.
 *
 * Core loads every .install file before it invokes these hooks.
 */
class RequirementsHooks {

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    return _decoupled_router_redirect_requirements();
  }

  /**
   * Implements hook_update_requirements().
   */
  #[Hook('update_requirements')]
  public function updateRequirements(): array {
    return _decoupled_router_redirect_requirements();
  }

}
