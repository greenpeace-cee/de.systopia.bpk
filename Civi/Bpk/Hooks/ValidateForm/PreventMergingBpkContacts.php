<?php

namespace Civi\Bpk\Hooks\ValidateForm;

use Civi\Core\Event\GenericHookEvent;
use Civi\Core\Service\AutoSubscriber;
use CRM_Bpk_DataLogic;
use CRM_Contact_Form_Merge;
use CRM_Bpk_ExtensionUtil as E;

/**
 * Checks merges on the merge screen: contacts with different bPKs can't be
 * merged, and the merged contact must keep the name and birth date of the
 * contact whose valid bPK it keeps.
 */
class PreventMergingBpkContacts extends AutoSubscriber {

  /**
   * Contact fields the bPK depends on.
   */
  private const BPK_DATA_FIELDS = ['first_name', 'last_name', 'birth_date'];

  public static function getSubscribedEvents(): array {
    return ['hook_civicrm_validateForm' => ['run', -20]];
  }

  public static function run(GenericHookEvent $event): void {
    if ($event->formName !== CRM_Contact_Form_Merge::class) {
      return;
    }

    $mainContact = self::getContact((int) $event->form->_cid);
    $otherContact = self::getContact((int) $event->form->_oid);
    if ($mainContact === NULL || $otherContact === NULL) {
      return;
    }

    $error = self::checkDifferentBpks($mainContact, $otherContact)
      // the values the merge uses (core drops stale checkbox values)
      ?? self::checkKeptBpkData($mainContact, $otherContact, $event->form->exportValues());
    if ($error === NULL) {
      return;
    }

    if (empty($event->errors)) {
      $event->errors = [];
    }
    $event->errors['_qf_default'] = $error;
  }

  private static function checkDifferentBpks(array $mainContact, array $otherContact): ?string {
    $mainBpk = (string) $mainContact['bpk.bpk_extern'];
    $otherBpk = (string) $otherContact['bpk.bpk_extern'];
    if ($mainBpk === '' || $otherBpk === '' || $mainBpk === $otherBpk) {
      return NULL;
    }
    return E::ts("The selected contacts have different BPKs, meaning they are very likely not the same person. If you're 100% sure there is a data error, please remove the BPK from one of the two contacts before trying again.");
  }

  /**
   * The merged contact's name and birth date must be those of a contact with
   * the kept bPK and a valid status: a bPK is only valid for the data it was
   * looked up with.
   *
   * Users with "administer BPK" can merge anyway by submitting the same merge
   * again within two minutes.
   */
  private static function checkKeptBpkData(array $mainContact, array $otherContact, array $fields): ?string {
    $bpkField = 'move_custom_' . \CRM_Core_BAO_CustomField::getFieldByName('bpk.bpk_extern')['id'];
    $keptBpk = (string) (self::isTicked($fields, $bpkField) ? $otherContact : $mainContact)['bpk.bpk_extern'];
    if ($keptBpk === '') {
      return NULL;
    }

    $holders = array_filter(
      [$mainContact, $otherContact],
      fn (array $contact) => $contact['bpk.bpk_extern'] === $keptBpk
        && in_array((int) $contact['bpk.bpk_status'], CRM_Bpk_DataLogic::VALID_STATUSES, TRUE)
    );
    if (empty($holders)) {
      return NULL;
    }

    $result = [];
    foreach (self::BPK_DATA_FIELDS as $field) {
      $result[$field] = (self::isTicked($fields, "move_$field") ? $otherContact : $mainContact)[$field];
    }
    foreach ($holders as $holder) {
      if (empty(self::getDifferences($holder, $result))) {
        return NULL;
      }
    }

    $holder = reset($holders);
    $params = [
      1 => $holder['display_name'],
      2 => $holder['id'],
      3 => implode(', ', self::getDifferences($holder, $result)),
    ];
    $message = $holder['id'] === $mainContact['id']
      // the name or birth date change resets the bPK (ContactListener)
      ? E::ts('The BPK of %1 (ID %2) belongs to their name and birth date. Keep their %3, or the merge resets the BPK.', $params)
      // taking over the holder's data changes the kept contact's: reset too
      : E::ts('The BPK of %1 (ID %2) belongs to their name and birth date. Keep their %3 (the BPK is then reset and looked up again), or do not move the BPK.', $params);

    if (!\CRM_Core_Permission::check('administer BPK')) {
      return $message;
    }
    $isRepeatedAttempt = CRM_Bpk_DataLogic::isRepeatedUpdateAttempt([
      'form_name' => CRM_Contact_Form_Merge::class,
      'current_bpk' => "{$mainContact['id']}-{$otherContact['id']}",
      'new_bpk' => json_encode([$keptBpk, $result]),
    ], 120);
    if ($isRepeatedAttempt) {
      return NULL;
    }
    return $message . ' ' . E::ts("To merge anyway, please re-submit the form within the next 2 minutes. Only do this if you know what you're doing!");
  }

  /**
   * Labels of the bPK data fields in which the merge result differs from the
   * contact (both as getContact() returns them).
   *
   * @return string[]
   */
  private static function getDifferences(array $contact, array $result): array {
    $labels = [
      'first_name' => E::ts('first name'),
      'last_name' => E::ts('last name'),
      'birth_date' => E::ts('birth date'),
    ];
    $differences = [];
    foreach (self::BPK_DATA_FIELDS as $field) {
      // both from API4: birth dates are Y-m-d
      if ((string) $contact[$field] !== (string) $result[$field]) {
        $differences[] = $labels[$field];
      }
    }
    return $differences;
  }

  /**
   * Whether a "move" checkbox of the merge screen is ticked (an unticked
   * checkbox exports an empty string).
   */
  private static function isTicked(array $fields, string $name): bool {
    return isset($fields[$name]) && $fields[$name] !== '';
  }

  private static function getContact(int $contactId): ?array {
    return \Civi\Api4\Contact::get(FALSE)
      ->addSelect('id', 'display_name', 'first_name', 'last_name', 'birth_date', 'bpk.bpk_extern', 'bpk.bpk_status')
      ->addWhere('id', '=', $contactId)
      ->execute()
      ->first();
  }

}
