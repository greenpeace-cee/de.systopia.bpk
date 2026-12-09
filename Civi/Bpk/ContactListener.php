<?php

namespace Civi\Bpk;

use Civi\Core\Attribute\CiviEventListener;
use Civi\Core\Event\PostEvent;
use Civi\Core\Event\PreEvent;

/**
 * Resets the bPK of individuals whose name or birth date change.
 */
class ContactListener {

  /**
   * Runs after other extensions' hook_civicrm_pre implementations (priority
   * -100), which may change the name or birth date, so the check sees the
   * values that are saved.
   */
  #[CiviEventListener(event: 'hook_civicrm_pre', priority: -110)]
  public function onPre(PreEvent $event): void {
    if ($event->entity === 'Individual') {
      \CRM_Bpk_DataLogic::processContactPreHook($event->action, $event->id, $event->params);
    }
  }

  /**
   * Saves the reset scheduled in onPre(). Same priority as onPre(), to keep
   * both halves together.
   */
  #[CiviEventListener(event: 'hook_civicrm_post', priority: -110)]
  public function onPost(PostEvent $event): void {
    if ($event->entity === 'Individual') {
      \CRM_Bpk_DataLogic::sendPendingBPKRequests();
    }
  }

}
