<?php

/**
 * The extension's custom groups, option groups and activity type as managed
 * entities.
 *
 * Not transactional: saving the custom fields alters their table.
 *
 * @group headless
 */
class CRM_Bpk_ManagedEntitiesTest extends CRM_Bpk_Test_BpkTestCase {

  private const SOURCE = 'bpk-managed-entities-test';

  public function setUp(): void {
    parent::setUp();
    $this->cleanUp();
  }

  public function tearDown(): void {
    $this->cleanUp();
    // restore the managed records of the extension
    CRM_Core_ManagedEntities::singleton()->reconcile(['de.systopia.bpk']);
    parent::tearDown();
  }

  private function cleanUp(): void {
    CRM_Core_DAO::executeQuery('DELETE FROM civicrm_contact WHERE source = %1', [1 => [self::SOURCE, 'String']]);
  }

  /**
   * Custom groups, option groups and the activity type created by earlier
   * versions (not managed) are taken over with their IDs and data.
   */
  public function testExistingCustomDataIsAdopted(): void {
    $contactId = $this->createIndividual(['source' => self::SOURCE]);
    $this->setBpkRow($contactId, ['bpk_extern' => self::makeBpk('x'), 'status' => 3, 'error_code' => 'F401']);
    $snapshot = function (): array {
      return [
        CRM_Core_DAO::executeQuery("SELECT f.id, f.name, f.column_name, f.option_group_id FROM civicrm_custom_field f INNER JOIN civicrm_custom_group g ON g.id = f.custom_group_id WHERE g.name IN ('bpk', 'bpk_submission_exclusion') ORDER BY f.id")->fetchAll(),
        CRM_Core_DAO::executeQuery("SELECT v.id, v.name, v.value FROM civicrm_option_value v INNER JOIN civicrm_option_group g ON g.id = v.option_group_id WHERE g.name IN ('bpk_status', 'bpk_error_code') OR v.name = 'bpk_submission_exclusion' ORDER BY v.id")->fetchAll(),
      ];
    };
    $before = $snapshot();

    $countManaged = "SELECT COUNT(*) FROM civicrm_managed WHERE module = 'de.systopia.bpk' AND entity_type <> 'Job'";
    $managed = (int) CRM_Core_DAO::singleValueQuery($countManaged);
    CRM_Core_DAO::executeQuery("DELETE FROM civicrm_managed WHERE module = 'de.systopia.bpk' AND entity_type <> 'Job'");
    CRM_Core_ManagedEntities::singleton()->reconcile(['de.systopia.bpk']);
    self::resetStatics(CRM_Bpk_CustomData::class, ['custom_group_cache' => []]);

    $this->assertSame($managed, (int) CRM_Core_DAO::singleValueQuery($countManaged));

    $this->assertSame($before, $snapshot());
    $this->assertSame(self::makeBpk('x'), $this->getBpkRow($contactId)['bpk_extern']);
    $this->assertSame('F401', $this->getBpkRow($contactId)['error_code']);
  }
}
