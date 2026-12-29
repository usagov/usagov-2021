<?php

namespace Drupal\usagov_contact_center;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\usagov_contact_center\Menu\ContactCenterMenuLinkTreeManipulators;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Swaps in a menu tree manipulator that respects the contact center switch.
 */
class UsagovContactCenterServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    if ($container->hasDefinition('menu.default_tree_manipulators')) {
      $container->getDefinition('menu.default_tree_manipulators')
        ->setClass(ContactCenterMenuLinkTreeManipulators::class)
        ->addMethodCall('setContactCenterStatus', [new Reference('usagov_contact_center.status')]);
    }
  }

}
