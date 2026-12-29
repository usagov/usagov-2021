<?php

namespace Drupal\usagov_login\RouteSubscriber;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Restricts the JSON:API user resource to user administrators.
 *
 * JSON:API gives its read routes an "_access: TRUE" requirement and checks
 * entity access in the controller. A user that anonymous visitors may not
 * view in full is still served with its label, so the user collection lists
 * the display name of every CMS account to anyone. Nothing outside the CMS
 * uses that resource, so this requires "administer users" on every route of
 * it. Route requirements are ANDed, so this narrows access and never widens
 * it.
 *
 * NIST 800-53: AC-3 - Access Enforcement.
 * NIST 800-53: AC-6 - Least Privilege.
 */
class JsonApiUserRouteSubscriber extends RouteSubscriberBase {

  /**
   * Prefix shared by every route of the user--user JSON:API resource.
   *
   * This covers the collection, individual, related, relationship and
   * file_upload routes.
   *
   * @see \Drupal\jsonapi\Routing\Routes::getRouteName()
   * @see \Drupal\jsonapi\Routing\Routes::getFileUploadRouteName()
   */
  const ROUTE_PREFIX = 'jsonapi.user--user.';

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    foreach ($collection->all() as $name => $route) {
      if (str_starts_with($name, self::ROUTE_PREFIX)) {
        $route->setRequirement('_permission', 'administer users');
      }
    }
  }

}
