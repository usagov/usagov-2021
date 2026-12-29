<?php

namespace Drupal\usagov_contact_center\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Drupal\usagov_contact_center\ContactCenterStatus;
use Drush\Attributes\Command;
use Drush\Attributes\Usage;
use Drush\Commands\DrushCommands;

/**
 * Drush commands to show or hide USAGov Contact Center information.
 */
class ContactCenterCommands extends DrushCommands {

  public function __construct(
    protected ContactCenterStatus $status,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct();
  }

  /**
   * Hide contact center phone, chat and contact pages site-wide.
   */
  #[Command(name: 'usagov:contact-center:off')]
  #[Usage(name: 'drush usagov:contact-center:off', description: 'Hide the header phone, footer contact section, "Have a question?" box and the contact pages.')]
  public function off(): void {
    $this->switchTo(FALSE);
  }

  /**
   * Show contact center phone, chat and contact pages site-wide.
   */
  #[Command(name: 'usagov:contact-center:on')]
  #[Usage(name: 'drush usagov:contact-center:on', description: 'Restore all contact center information.')]
  public function on(): void {
    $this->switchTo(TRUE);
  }

  /**
   * Show whether contact center information is on, and what the switch covers.
   */
  #[Command(name: 'usagov:contact-center:status')]
  #[Usage(name: 'drush usagov:contact-center:status', description: 'Show the current state, the blocks and the pages the switch controls.')]
  public function status(): void {
    $this->io()->writeln('Contact center information is <info>' . ($this->status->isEnabled() ? 'ON (shown)' : 'OFF (hidden)') . '</info>.');

    $this->io()->section('Blocks removed while off');
    $this->io()->listing(ContactCenterStatus::BLOCK_IDS);

    $this->io()->section('Pages hidden while off');
    $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple(ContactCenterStatus::HIDDEN_NODE_IDS);
    $rows = [];
    foreach (ContactCenterStatus::HIDDEN_NODE_IDS as $nid) {
      $node = $nodes[$nid] ?? NULL;
      if (!$node instanceof NodeInterface) {
        $this->logger()->warning(dt('Node @nid no longer exists; update ContactCenterStatus::HIDDEN_NODE_IDS.', ['@nid' => $nid]));
        continue;
      }
      $rows[] = [
        $nid,
        $node->language()->getId(),
        $node->isPublished() ? 'published' : 'unpublished',
        $node->toUrl()->toString(),
        $node->label(),
      ];
    }
    $this->io()->table(['nid', 'lang', 'status', 'path', 'title'], $rows);
  }

  /**
   * Flips the switch after confirmation, then explains what happens next.
   */
  protected function switchTo(bool $enabled): void {
    $label = $enabled ? 'ON' : 'OFF';
    if ($this->status->isEnabled() === $enabled) {
      $this->io()->writeln("Contact center information is already $label. Nothing changed.");
      return;
    }
    $question = $enabled
      ? 'Turn contact center information ON (show it site-wide)?'
      : 'Turn contact center information OFF (hide it site-wide)?';
    if (!$this->io()->confirm($question)) {
      $this->io()->writeln('Cancelled. Nothing changed.');
      return;
    }

    $this->status->setEnabled($enabled, $this->actor());
    $this->io()->success("Contact center information is now $label.");
    $this->io()->note([
      'The CMS reflects the change now. The public site updates after the next static (Tome) export.',
      'The Site Banner copy is not changed by this command; editors update it at /admin/content/site-banner.',
    ]);
  }

  /**
   * Who ran the command, for the audit log.
   *
   * On cloud.gov this is the container user (vcap). The person behind it is
   * recorded by the platform's audit.app.ssh-authorized event for the
   * `cf ssh` session, which the CFEvents audit logs capture.
   */
  protected function actor(): string {
    $user = getenv('USER') ?: getenv('LOGNAME');
    if (!$user && function_exists('posix_geteuid')) {
      $uid = posix_geteuid();
      $user = (function_exists('posix_getpwuid') ? (posix_getpwuid($uid)['name'] ?? NULL) : NULL) ?: (string) $uid;
    }
    return 'drush (OS user: ' . ($user ?: 'unknown') . ')';
  }

}
