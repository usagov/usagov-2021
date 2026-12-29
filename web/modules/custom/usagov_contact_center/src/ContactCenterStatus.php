<?php

namespace Drupal\usagov_contact_center;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\State\StateInterface;
use Psr\Log\LoggerInterface;

/**
 * The site-wide switch for USAGov Contact Center information.
 *
 * The switch lives in State, which is outside config/sync, so `drush cim` on
 * deploy never resets it. Flip it with `drush usagov:contact-center:off` or
 * `drush usagov:contact-center:on`. Until it has been set, the contact center
 * counts as enabled, so the site looks exactly as it did before this module.
 */
class ContactCenterStatus {

  /**
   * State key holding the switch: TRUE shows contact info, FALSE hides it.
   */
  public const STATE_KEY = 'usagov_contact_center.enabled';

  /**
   * Cache tag on everything that depends on the switch.
   */
  public const CACHE_TAG = 'usagov_contact_center';

  /**
   * Block config IDs removed while the contact center is off.
   *
   * Header phone (desktop and mobile menu), footer "USAGov Contact Center"
   * section, and the "Have a question?" box, in English and Spanish.
   */
  public const BLOCK_IDS = [
    'usagov_topnavphone_2',
    'usagov_topnavphonees_2',
    'usagov_topnavmobile_2',
    'usagov_topnavmobilees_2',
    'usagov_footerphone_2',
    'usagov_footerphonees_2',
    'usagov_questionbox',
    'usagov_questionboxes',
  ];

  /**
   * Nodes that deny view access while the contact center is off.
   *
   * Every environment runs on a copy of the prod database, so these node IDs
   * are the same everywhere. `drush usagov:contact-center:status` lists each
   * one with its title and alias, so drift is easy to spot.
   */
  public const HIDDEN_NODE_IDS = [
    // English.
    178, // /contact-us
    177, // /phone
    626, // /chat
    1917, // /site-issue-report-form
    171, // /contact-center
    // Spanish.
    715, // /es/contactenos
    714, // /es/llamenos
    1729, // /es/chat
    1919, // /es/reporte-problemas-en-este-sitio-web
    1708, // /es/centro-llamadas
  ];

  public function __construct(
    protected StateInterface $state,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Whether contact center information should be shown.
   */
  public function isEnabled(): bool {
    return (bool) $this->state->get(self::STATE_KEY, TRUE);
  }

  /**
   * Turns contact center information on or off, site-wide.
   *
   * Invalidating the cache tag re-renders every page and expires Tome's
   * static copies, so the next static export picks up the change.
   *
   * @param bool $enabled
   *   TRUE to show contact center information, FALSE to hide it.
   * @param string $actor
   *   Who made the change, for the audit log (for example the OS user).
   */
  public function setEnabled(bool $enabled, string $actor): void {
    $this->state->set(self::STATE_KEY, $enabled);
    $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
    // NIST 800-53: AU-2 - Event Logging; CM-3 - Configuration Change Control.
    // Record every change to site-wide public content visibility, and who made it.
    $this->logger->notice('Contact center information turned @state by @actor.', [
      '@state' => $enabled ? 'ON' : 'OFF',
      '@actor' => $actor,
    ]);
  }

  /**
   * Whether a node is one of the pages hidden while the switch is off.
   */
  public function isHiddenNode(int|string $nid): bool {
    return !$this->isEnabled() && in_array((int) $nid, self::HIDDEN_NODE_IDS, TRUE);
  }

  /**
   * Cache metadata to attach to anything that depends on the switch.
   */
  public function getCacheableMetadata(): CacheableMetadata {
    return (new CacheableMetadata())->addCacheTags([self::CACHE_TAG]);
  }

}
