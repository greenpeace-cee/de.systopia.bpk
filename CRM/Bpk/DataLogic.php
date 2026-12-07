<?php
/*-------------------------------------------------------+
| SYSTOPIA bPK Extension                                 |
| Copyright (C) 2017 SYSTOPIA                            |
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

use Civi\Api4;

define('BPK_STATUS_UNKNOWN',  1);
define('BPK_STATUS_MANUAL',   2);
define('BPK_STATUS_RESOLVED', 3);
define('BPK_STATUS_NOMATCH',  4);
define('BPK_STATUS_ERROR',    5);
define('BPK_STATUS_AMBIG',    6);

/**
 * This class deals with the automatic
 * adjustement of date, e.g. delete the vBPK
 * if somebody sets it to 'unknown'
 * of reset it if somebody changes
 * relevant contact attributes
 */
class CRM_Bpk_DataLogic {

  // also declare the statuses as constants
  const STATUS_UNKNOWN  = BPK_STATUS_UNKNOWN;
  const STATUS_MANUAL   = BPK_STATUS_MANUAL;
  const STATUS_RESOLVED = BPK_STATUS_RESOLVED;
  const STATUS_NOMATCH  = BPK_STATUS_NOMATCH;
  const STATUS_ERROR    = BPK_STATUS_ERROR;
  const STATUS_AMBIG    = BPK_STATUS_AMBIG;

  /**
   * detect relevant changes and
   *  reset BPK
   */
  public static function processContactPreHook($op, $id, &$params) {
    if (empty($id)) return;
    if (isset(\Civi::$statics[__CLASS__]['scheduled_reset'])) return;
    if (!in_array($op, ['create', 'edit'])) return;
    if (!self::hasRelevantChanges($id, $params)) return;

    // Relevant changes detected => reset BPKs
    $reset = [
      'id'                  => $id,
      'bpk.bpk_error_code'  => '',
      'bpk.bpk_error_note'  => '',
      'bpk.bpk_extern'      => '',
      'bpk.bpk_lookup_date' => NULL,
      'bpk.bpk_status'      => BPK_STATUS_UNKNOWN,
      'bpk.vbpk'            => '',
    ];

    CRM_Bpk_CustomData::resolveCustomFields($reset);

    \Civi::$statics[__CLASS__]['scheduled_reset'] = $reset;
  }

  /**
   * Detect whether a contact update contains BPK-relevant changes
   *
   * @param int $contact_id
   * @param array $update
   * @return bool
   */
  public static function hasRelevantChanges($contact_id, $update) {
    $relevant_attributes = ['first_name', 'last_name', 'birth_date'];

    // Reduce update to relevant entries
    $update = array_filter(
      $update,
      fn ($value, $key) => in_array($key, $relevant_attributes) && isset($value),
      ARRAY_FILTER_USE_BOTH
    );

    if (empty($update)) return FALSE;

    // Load current contact data
    $contact = Api4\Contact::get(FALSE)
      ->addSelect('first_name', 'last_name', 'birth_date')
      ->addWhere('id', '=', $contact_id)
      ->execute()
      ->first();

    $contact['birth_date'] = date('Y-m-d', strtotime($contact['birth_date']));

    // Check for differences
    foreach ($update as $key => $new_value) {
      $new_value = $key === 'birth_date' ? date('Y-m-d', strtotime($new_value)) : $new_value;

      if ($new_value !== $contact[$key]) return TRUE;
    }

    return FALSE;
  }

  /**
   * send any pending BPK request
   */
  public static function sendPendingBPKRequests() {
    if (!empty(\Civi::$statics[__CLASS__]['scheduled_reset'])) {
      if (!empty(\Civi::$statics[__CLASS__]['reset_recursion'])) return; // avoid catching own reset
      \Civi::$statics[__CLASS__]['reset_recursion'] = TRUE;
      civicrm_api3('Contact', 'create', \Civi::$statics[__CLASS__]['scheduled_reset']);
      \Civi::$statics[__CLASS__]['scheduled_reset'] = NULL;
      \Civi::$statics[__CLASS__]['reset_recursion'] = FALSE;
    }
  }

  /**
   * process the CUSTOM data hook
   */
  public static function processCustomHook($op, $groupID, $entityID, &$params) {
    if (!empty(\Civi::$statics[__CLASS__]['recursion'])) return; // protect agains recursion

    // check if the groupID is ours
    if ($groupID == self::getBpkGroupID()) {
      $status = self::getCustomValue('status', $params);
      $update = array();
      switch ($status) {
        case BPK_STATUS_UNKNOWN:
          self::addCustomUpdate('bpk_extern', '', $params, $update);
          self::addCustomUpdate('vbpk',       '', $params, $update);
          self::addCustomUpdate('error_code', '', $params, $update);
          self::addCustomUpdate('error_note', '', $params, $update);
          self::addCustomUpdate('lookup_date', '', $params, $update);
          break;

        case BPK_STATUS_MANUAL:
          self::addCustomUpdate('error_code', '', $params, $update);
          self::addCustomUpdate('error_note', '', $params, $update);
          self::addCustomUpdate('lookup_date', '', $params, $update);
          break;

        case BPK_STATUS_RESOLVED:
          self::addCustomUpdate('error_code', '', $params, $update);
          self::addCustomUpdate('error_note', '', $params, $update);
          break;

        case BPK_STATUS_NOMATCH:
          self::addCustomUpdate('bpk_extern', '', $params, $update);
          self::addCustomUpdate('vbpk',       '', $params, $update);
          self::addCustomUpdate('error_code', '', $params, $update);
          self::addCustomUpdate('error_note', '', $params, $update);
          break;

        case BPK_STATUS_ERROR:
          self::addCustomUpdate('bpk_extern', '', $params, $update);
          self::addCustomUpdate('vbpk',       '', $params, $update);
          self::addCustomUpdate('error_note', '', $params, $update);
          break;

        case BPK_STATUS_AMBIG:
          self::addCustomUpdate('bpk_extern', '', $params, $update);
          self::addCustomUpdate('vbpk',       '', $params, $update);
          self::addCustomUpdate('error_note', '', $params, $update);
          break;

        default:
          break;
      }

      // execute the update
      if (!empty($update)) {
        \Civi::$statics[__CLASS__]['recursion'] = TRUE;
        $update['id'] = $entityID;
        civicrm_api3('Contact', 'create', $update);
        \Civi::$statics[__CLASS__]['recursion'] = FALSE;
      }
    }
  }

  /**
   * Save bPK fields as given: the fields processCustomHook() clears on edits
   * are kept, e.g. the error code and note of a lookup.
   *
   * @param array $params
   *   API3 Contact.create parameters
   */
  public static function saveAsGiven(array $params): void {
    $recursion = \Civi::$statics[__CLASS__]['recursion'] ?? FALSE;
    \Civi::$statics[__CLASS__]['recursion'] = TRUE;
    try {
      civicrm_api3('Contact', 'create', $params);
    }
    finally {
      \Civi::$statics[__CLASS__]['recursion'] = $recursion;
    }
  }

  /**
   * get a vale from the custom data blob
   */
  protected static function getCustomValue($col_name, $customData) {
    foreach ($customData as $customFieldData) {
      if ($customFieldData['column_name'] == $col_name) {
        return $customFieldData['value'];
      }
    }
    return NULL;
  }

  /**
   * Add a variable to the $update set
   *  unless the value already has the expected value
   */
  protected static function addCustomUpdate($col_name, $value, $customData, &$update) {
    foreach ($customData as &$customFieldData) {
      if ($customFieldData['column_name'] == $col_name) {
        if ($customFieldData['value'] != $value) {
          $update["custom_{$customFieldData['custom_field_id']}"] = $value;
        }
        return;
      }
    }
  }

  /**
   * get the ID of the bpk group
   */
  public static function getBpkGroupID() {
    if (!isset(\Civi::$statics[__CLASS__]['bpk_group_id'])) {
      \Civi::$statics[__CLASS__]['bpk_group_id'] = civicrm_api3('CustomGroup', 'getvalue', array('name' => 'bpk', 'return' => 'id'));
    }
    return \Civi::$statics[__CLASS__]['bpk_group_id'];
  }

  /**
   * Determine whether an identical BPK change has been attempted recently
   * and if so, reset the associated session data
   *
   * This is used to bypass warnings about (possibly unintentional) BPK changes
   * triggered by an update of a contact's first_name, last_name or birth_date
   *
   * @param array $params
   *   - form_name   => (string) Name of the submitted form
   *   - current_bpk => (string) The contact's current BPK
   *   - new_bpk     => (string) The designated new BPK
   * @param int $max_age_seconds The maximum age of the last attempt in seconds
   *
   * @return bool
   */
  public static function isRepeatedUpdateAttempt($params, $max_age_seconds) {
    $session = CRM_Core_Session::singleton();
    $session_prefix = 'de.systopia.bpk/' . $params['form_name'];
    $bpk_change = $session->get('bpk_change', $session_prefix);

    if (
      isset($bpk_change)
      && $bpk_change['current'] === $params['current_bpk']
      && $bpk_change['new'] === $params['new_bpk']
      && $bpk_change['timestamp'] >= time() - $max_age_seconds
    ) {
      // The same change has been attempted recently => reset the session data
      $session->resetScope($session_prefix);
      return TRUE;
    }

    // This change has NOT been attempted recently => store its data in the current session
    $session->set('bpk_change', [
      'current'   => $params['current_bpk'],
      'new'       => $params['new_bpk'],
      'timestamp' => time(),
    ], $session_prefix);

    return FALSE;
  }
}
