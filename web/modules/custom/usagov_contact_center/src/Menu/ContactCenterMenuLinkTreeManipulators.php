<?php

namespace Drupal\usagov_contact_center\Menu;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Menu\DefaultMenuLinkTreeManipulators;
use Drupal\usagov_contact_center\ContactCenterStatus;

/**
 * Applies the contact center switch to checkNodeAccess().
 *
 * Core's checkNodeAccess() decides node link access with an entity query, which
 * never calls hook_node_access(). The usagov_menus sidebar and mobile menu
 * blocks use it, so without this the hidden pages would stay in the left nav.
 */
class ContactCenterMenuLinkTreeManipulators extends DefaultMenuLinkTreeManipulators {

  /**
   * The contact center status service.
   */
  protected ?ContactCenterStatus $contactCenterStatus = NULL;

  /**
   * Setter injection, so the parent constructor signature stays untouched.
   */
  public function setContactCenterStatus(ContactCenterStatus $status): void {
    $this->contactCenterStatus = $status;
  }

  /**
   * {@inheritdoc}
   */
  public function checkNodeAccess(array $tree) {
    if (!$this->contactCenterStatus) {
      return parent::checkNodeAccess($tree);
    }

    // Collect before calling the parent: collectNodeLinks() resets each link's
    // access to neutral, so calling it afterwards would deny every node link.
    // The tree elements are objects, so these references see the access the
    // parent sets.
    $node_links = [];
    $this->collectNodeLinks($tree, $node_links);
    $tree = parent::checkNodeAccess($tree);
    if (!$node_links) {
      return $tree;
    }

    // Admins with "bypass node access" still see the pages, as with
    // hook_node_access().
    $bypass = $this->account->hasPermission('bypass node access');
    $metadata = $this->contactCenterStatus->getCacheableMetadata();
    foreach ($node_links as $nid => $links) {
      $hidden = !$bypass && $this->contactCenterStatus->isHiddenNode($nid);
      foreach ($links as $link) {
        if ($hidden) {
          $link->access = AccessResult::forbidden('Contact center pages are turned off.')
            ->cachePerPermissions()
            ->addCacheableDependency($metadata);
        }
        elseif (isset($link->access)) {
          // Same access, but re-checked when the switch changes.
          $link->access = AccessResult::allowedIf($link->access->isAllowed())
            ->addCacheableDependency($link->access)
            ->addCacheableDependency($metadata);
        }
      }
    }
    return $tree;
  }

}
