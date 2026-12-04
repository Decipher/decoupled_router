<?php

/**
 * @file
 * Post update functions for Decoupled Router.
 */

declare(strict_types=1);

/**
 * Rebuilds the container for the new hook services.
 */
function decoupled_router_post_update_hook_services(): void {
  // Empty update to trigger a container rebuild.
}
