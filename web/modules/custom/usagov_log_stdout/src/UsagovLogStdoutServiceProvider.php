<?php

namespace Drupal\usagov_log_stdout;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceModifierInterface;
use Drupal\usagov_log_stdout\Logger\JsonEscapedStdout;

/**
 * Swaps the log_stdout logger for one that escapes its values.
 *
 * Only the class changes; log_stdout's constructor arguments are kept.
 */
class UsagovLogStdoutServiceProvider implements ServiceModifierInterface {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    if ($container->hasDefinition('logger.stdout')) {
      $container->getDefinition('logger.stdout')
        ->setClass(JsonEscapedStdout::class);
    }
  }

}
