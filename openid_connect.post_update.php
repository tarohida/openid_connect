<?php

/**
 * @file
 * Post update functions for the OpenID Connect module.
 */

declare(strict_types=1);

/**
 * Rebuild the container to ensure that the cache is cleared.
 */
function openid_connect_post_update_rebuild_container_3462532(): void {
  // Leaving empty will trigger a cache rebuild.
  // @see https://www.drupal.org/project/openid_connect/issues/3462532
}

/**
 * Preserve registration behavior for existing OpenID Connect clients.
 */
function openid_connect_post_update_add_allow_registration(): void {
  // Use raw configuration so missing client plugins cannot abort the update.
  $config_factory = \Drupal::configFactory();
  foreach ($config_factory->listAll('openid_connect.client.') as $name) {
    $config = $config_factory->getEditable($name);
    if ($config->get('allow_registration') === NULL) {
      $config->set('allow_registration', TRUE)->save();
    }
  }
}
