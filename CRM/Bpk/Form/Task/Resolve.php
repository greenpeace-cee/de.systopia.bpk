<?php
/*-------------------------------------------------------+
| SYSTOPIA bPK Extension                                 |
| Copyright (C) 2018 SYSTOPIA                            |
| Author: B. Endres (endres@systopia.de)                 |
|         P. Batroff (batroff@systopia.de)               |
+--------------------------------------------------------+
| This program is released as free software under the    |
| Affero GPL license. You can redistribute it and/or     |
| modify it under the terms of this license which you    |
| can read by viewing the included agpl.txt or online    |
| at www.gnu.org/licenses/agpl.html. Removal of this     |
| copyright header is strictly prohibited without        |
| written permission from the original author(s).        |
+--------------------------------------------------------*/

use CRM_Bpk_ExtensionUtil as E;

/**
 * Form controller class
 *
 * @see https://wiki.civicrm.org/confluence/display/CRMDOC/QuickForm+Reference
 */
class CRM_Bpk_Form_Task_Resolve extends CRM_Contact_Form_Task {

  /**
   * The task changes the selected contacts.
   *
   * @var bool
   */
  protected $isEditTask = TRUE;

  /**
   * Compile task form
   */
  public function buildQuickForm() {
    CRM_Utils_System::setTitle(E::ts('Look up BPKs for %1 contacts',
      [1 => count($this->_contactIds)]));

    CRM_Core_Form::addDefaultButtons(E::ts("Query BPKs"));
  }

  public function postProcess() {
    $total_count  = count($this->_contactIds);
    $failed_count = 0;

    // now query each contact individually
    foreach ($this->_contactIds as $contact_id) {
      try {
        CRM_Bpk_Lookup::doSoapLookup(['contact_id' => $contact_id]);
      }
      catch (Exception $e) {
        $failed_count += 1;
      }
    }

    // add status message
    CRM_Core_Session::setStatus(E::ts("%1 of %2 contacts queried.", [
      1 => ($total_count - $failed_count),
      2 => $total_count,
    ]),
      E::ts('Success'), 'info');

    parent::postProcess();
  }

}
