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

/**
 * This class deals with the automatic
 * adjustement of date, e.g. delete the vBPK
 * if somebody sets it to 'unknown'
 * of reset it if somebody changes
 * relevant contact attributes
 */
class CRM_Bpk_DataLogic {

  const STATUS_UNKNOWN  = 1;
  const STATUS_MANUAL   = 2;
  const STATUS_RESOLVED = 3;
  const STATUS_NOMATCH  = 4;
  const STATUS_ERROR    = 5;
  const STATUS_AMBIG    = 6;

  /**
   * Statuses of a bPK that belongs to the contact's name and birth date:
   * merges keep that data with it (merge screen check, xdedupe resolver).
   */
  const VALID_STATUSES = [self::STATUS_MANUAL, self::STATUS_RESOLVED];

  /**
   * detect relevant changes and
   *  reset BPK
   */
  public static function processContactPreHook($op, $id, &$params) {
    if (empty($id)) {
      return;
    }
    if (isset(\Civi::$statics[__CLASS__]['scheduled_reset'])) {
      return;
    }
    if (!in_array($op, ['create', 'edit'])) {
      return;
    }
    if (!self::hasRelevantChanges($id, $params)) {
      return;
    }

    // Relevant changes detected => reset BPKs (the lookup date stays)
    \Civi::$statics[__CLASS__]['scheduled_reset'] = [
      'id' => $id,
      'values' => [
        'bpk.bpk_error_code' => '',
        'bpk.bpk_error_note' => '',
        'bpk.bpk_extern' => '',
        'bpk.bpk_status' => self::STATUS_UNKNOWN,
        'bpk.vbpk' => '',
      ],
    ];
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

    if (empty($update)) {
      return FALSE;
    }

    // Load current contact data
    $contact = Api4\Contact::get(FALSE)
      ->addSelect('first_name', 'last_name', 'birth_date')
      ->addWhere('id', '=', $contact_id)
      ->execute()
      ->first();

    $normalizeDate = fn ($date) => empty($date) ? NULL : date('Y-m-d', strtotime($date));
    $contact['birth_date'] = $normalizeDate($contact['birth_date']);

    // Check for differences
    foreach ($update as $key => $new_value) {
      $new_value = $key === 'birth_date' ? $normalizeDate($new_value) : $new_value;

      if ($new_value !== $contact[$key]) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * send any pending BPK request
   */
  public static function sendPendingBPKRequests() {
    if (!empty(\Civi::$statics[__CLASS__]['scheduled_reset'])) {
      // avoid catching own reset
      if (!empty(\Civi::$statics[__CLASS__]['reset_recursion'])) {
        return;
      }
      \Civi::$statics[__CLASS__]['reset_recursion'] = TRUE;
      $reset = \Civi::$statics[__CLASS__]['scheduled_reset'];
      Api4\Contact::update(FALSE)
        ->addWhere('id', '=', $reset['id'])
        ->setValues($reset['values'])
        ->execute();
      \Civi::$statics[__CLASS__]['scheduled_reset'] = NULL;
      \Civi::$statics[__CLASS__]['reset_recursion'] = FALSE;
    }
  }

  /**
   * process the CUSTOM data hook
   */
  public static function processCustomHook($op, $groupID, $entityID, &$params) {
    // protect against recursion
    if (!empty(\Civi::$statics[__CLASS__]['recursion'])) {
      return;
    }

    // check if the groupID is ours
    if ($groupID == self::getBpkGroupID()) {
      $status = self::getCustomValue('status', $params);
      $update = [];
      switch ($status) {
        case self::STATUS_UNKNOWN:
          self::addCustomUpdate('bpk_extern', '', $params, $update);
          self::addCustomUpdate('vbpk', '', $params, $update);
          self::addCustomUpdate('error_code', '', $params, $update);
          self::addCustomUpdate('error_note', '', $params, $update);
          self::addCustomUpdate('lookup_date', '', $params, $update);
          break;

        case self::STATUS_MANUAL:
          self::addCustomUpdate('error_code', '', $params, $update);
          self::addCustomUpdate('error_note', '', $params, $update);
          self::addCustomUpdate('lookup_date', '', $params, $update);
          break;

        case self::STATUS_RESOLVED:
          self::addCustomUpdate('error_code', '', $params, $update);
          self::addCustomUpdate('error_note', '', $params, $update);
          break;

        case self::STATUS_NOMATCH:
          self::addCustomUpdate('bpk_extern', '', $params, $update);
          self::addCustomUpdate('vbpk', '', $params, $update);
          self::addCustomUpdate('error_code', '', $params, $update);
          self::addCustomUpdate('error_note', '', $params, $update);
          break;

        case self::STATUS_ERROR:
          self::addCustomUpdate('bpk_extern', '', $params, $update);
          self::addCustomUpdate('vbpk', '', $params, $update);
          self::addCustomUpdate('error_note', '', $params, $update);
          break;

        case self::STATUS_AMBIG:
          self::addCustomUpdate('bpk_extern', '', $params, $update);
          self::addCustomUpdate('vbpk', '', $params, $update);
          self::addCustomUpdate('error_note', '', $params, $update);
          break;

        default:
          break;
      }

      // execute the update
      if (!empty($update)) {
        self::saveAsGiven((int) $entityID, $update);
      }
    }
  }

  /**
   * Save bPK fields as given: the fields processCustomHook() clears on edits
   * are kept, e.g. the error code and note of a lookup.
   *
   * @param int $contactId
   * @param array $values
   *   Fields like "bpk.bpk_status"
   */
  public static function saveAsGiven(int $contactId, array $values): void {
    $recursion = \Civi::$statics[__CLASS__]['recursion'] ?? FALSE;
    \Civi::$statics[__CLASS__]['recursion'] = TRUE;
    try {
      Api4\Contact::update(FALSE)
        ->addWhere('id', '=', $contactId)
        ->setValues($values)
        ->execute();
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
          $field = CRM_Core_BAO_CustomField::getField((int) $customFieldData['custom_field_id']);
          // an empty date is NULL
          $update["bpk.{$field['name']}"] = ($value === '' && $field['data_type'] === 'Date') ? NULL : $value;
        }
        return;
      }
    }
  }

  /**
   * get the ID of the bpk group
   */
  public static function getBpkGroupID() {
    return CRM_Core_BAO_CustomGroup::getGroup(['name' => 'bpk'])['id'];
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
