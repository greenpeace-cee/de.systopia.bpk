<?php

use Civi\Api4\Contact;

/**
 * Names that other code relies on: the custom groups with their tables and
 * fields, the option group "bpk_status" and the exclusion activity type.
 *
 * @group headless
 */
class CRM_Bpk_ContractTest extends CRM_Bpk_Test_BpkTestCase implements \Civi\Test\TransactionalInterface {

  public function testBpkIsReadableThroughApi4(): void {
    $bpk = self::makeBpk('api4');
    $contactId = $this->createIndividual();
    $this->setBpkRow($contactId, ['bpk_extern' => $bpk, 'status' => 3]);
    $otherId = $this->createIndividual();
    $this->setBpkRow($otherId, ['bpk_extern' => self::makeBpk('other'), 'status' => 3]);

    $contact = Contact::get(FALSE)
      ->addSelect('first_name', 'bpk.bpk_extern')
      ->addWhere('id', '=', $contactId)
      ->execute()
      ->single();
    $this->assertSame($bpk, $contact['bpk.bpk_extern']);

    $found = Contact::get(FALSE)
      ->addSelect('id')
      ->addWhere('bpk.bpk_extern', '=', $bpk)
      ->execute()
      ->column('id');
    $this->assertSame([$contactId], $found);
  }

  /**
   * Finding contacts by bPK with API3: the field ID by name, then an exact
   * match on custom_N (all contacts sharing the bPK).
   */
  public function testContactsAreFoundByBpkThroughApi3(): void {
    $bpk = self::makeBpk('api3');
    $ids = [$this->createIndividual(), $this->createIndividual()];
    foreach ($ids as $contactId) {
      $this->setBpkRow($contactId, ['bpk_extern' => $bpk, 'status' => 3]);
    }
    $this->setBpkRow($this->createIndividual(), ['bpk_extern' => substr($bpk, 0, 27), 'status' => 3]);

    $fieldId = civicrm_api3('CustomField', 'getvalue', [
      'return' => 'id',
      'custom_group_id' => 'bpk',
      'name' => 'bpk_extern',
      'check_permissions' => 0,
    ]);
    $contacts = civicrm_api3('Contact', 'get', [
      'return' => ['id'],
      'custom_' . $fieldId => $bpk,
      'options' => ['limit' => 0],
      'check_permissions' => 0,
    ]);

    $this->assertEqualsCanonicalizing($ids, array_map('intval', array_column($contacts['values'], 'id')));
  }

  /**
   * Whether the extension is installed, by key.
   */
  public function testExtensionIsFoundByKey(): void {
    $this->assertSame(1, civicrm_api3('Extension', 'getcount', [
      'full_name' => 'de.systopia.bpk',
      'status' => 'installed',
    ]));
  }

  /**
   * Exclusions are read with SQL: activity type by name, years from the
   * custom table.
   */
  public function testExclusionIsReadableWithSql(): void {
    $contactId = $this->createIndividual();
    $activityId = (int) $this->callAPISuccess('Activity', 'create', [
      'activity_type_id' => 'bpk_submission_exclusion',
      'source_contact_id' => $contactId,
      'target_id' => $contactId,
      'status_id' => 'Completed',
      CRM_Bpk_CustomData::getCustomFieldKey('bpk_submission_exclusion', 'bpk_exclusion_from') => 2020,
      CRM_Bpk_CustomData::getCustomFieldKey('bpk_submission_exclusion', 'bpk_exclusion_to') => 2023,
    ])['id'];

    $row = CRM_Core_DAO::executeQuery(
      "SELECT a.activity_type_id, ov.value, be.bpk_exclusion_from, be.bpk_exclusion_to
       FROM civicrm_activity a
       INNER JOIN civicrm_value_bpk_exclusion be ON be.entity_id = a.id
       INNER JOIN civicrm_option_group og ON og.name = 'activity_type'
       INNER JOIN civicrm_option_value ov ON ov.option_group_id = og.id AND ov.name = 'bpk_submission_exclusion'
       WHERE a.id = %1",
      [1 => [$activityId, 'Integer']]
    )->fetchAll();
    $this->assertCount(1, $row);
    $this->assertSame($row[0]['value'], $row[0]['activity_type_id']);
    $this->assertSame(['2020', '2023'], [$row[0]['bpk_exclusion_from'], $row[0]['bpk_exclusion_to']]);
  }

  /**
   * Enabling the extension again keeps the custom fields, options and data.
   */
  public function testEnableKeepsCustomData(): void {
    $contactId = $this->createIndividual();
    $this->setBpkRow($contactId, ['bpk_extern' => self::makeBpk('x'), 'status' => 3, 'error_code' => 'F401']);
    $snapshot = function (): array {
      return [
        CRM_Core_DAO::executeQuery("SELECT f.id, f.name, f.column_name, f.option_group_id FROM civicrm_custom_field f INNER JOIN civicrm_custom_group g ON g.id = f.custom_group_id WHERE g.name IN ('bpk', 'bpk_submission_exclusion') ORDER BY f.id")->fetchAll(),
        CRM_Core_DAO::executeQuery("SELECT v.id, v.name, v.value FROM civicrm_option_value v INNER JOIN civicrm_option_group g ON g.id = v.option_group_id WHERE g.name IN ('bpk_status', 'bpk_error_code') OR v.name = 'bpk_submission_exclusion' ORDER BY v.id")->fetchAll(),
      ];
    };
    $before = $snapshot();

    bpk_civicrm_enable();
    self::resetStatics(CRM_Bpk_CustomData::class, ['custom_group_cache' => []]);

    $this->assertSame($before, $snapshot());
    $this->assertSame(self::makeBpk('x'), $this->getBpkRow($contactId)['bpk_extern']);
    $this->assertSame('F401', $this->getBpkRow($contactId)['error_code']);
  }

  /**
   * Checking for a resolved bPK through the status field and the option value
   * named "resolved".
   */
  public function testResolvedStatusIsFoundByName(): void {
    $contactId = $this->createIndividual();
    $this->setBpkRow($contactId, ['bpk_extern' => self::makeBpk('x'), 'status' => 3]);

    $field = CRM_Core_BAO_CustomField::getCustomFieldID('bpk_status', 'bpk', TRUE);
    $resolved = civicrm_api3('OptionValue', 'getsingle', [
      'return' => ['value'],
      'option_group_id' => 'bpk_status',
      'name' => 'resolved',
    ]);
    $contact = civicrm_api3('Contact', 'getsingle', [
      'id' => $contactId,
      'return' => ['id', 'display_name', $field],
    ]);

    $this->assertSame('3', $resolved['value']);
    $this->assertEquals($resolved['value'], $contact[$field]);
    $this->assertSame('3', CRM_Core_DAO::singleValueQuery(
      "SELECT ov.value FROM civicrm_option_value ov
       INNER JOIN civicrm_option_group og ON og.id = ov.option_group_id AND og.name = 'bpk_status'
       WHERE ov.name = 'resolved'"
    ));
  }

}
