<?php

/**
 * @file
 * Enables modules and site config for a JCC Components site installation.
 */

// D9 to D10: pantheon_advanced_page_cache_update_8002() uninstalls big_pipe
// after its post update is queued. This keeps the function defined in every
// drush batch process (unlike update 10004). Remove once all sites are on D10.
if (PHP_SAPI === 'cli' && !function_exists('big_pipe_post_update_html5_placeholders')) {
  $jcc_components_profile_big_pipe_file = DRUPAL_ROOT . '/core/modules/big_pipe/big_pipe.post_update.php';
  if (is_file($jcc_components_profile_big_pipe_file)) {
    include_once $jcc_components_profile_big_pipe_file;
  }
  unset($jcc_components_profile_big_pipe_file);
}
