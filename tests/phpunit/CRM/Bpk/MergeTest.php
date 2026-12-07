<?php

use Civi\Test\FormTrait;
use Civi\Test\FormWrapper;

/**
 * Merging contacts: submission records move to the kept contact, and the merge
 * form refuses contacts with different bPKs.
 *
 * @group headless
 */
class CRM_Bpk_MergeTest extends CRM_Bpk_Test_BpkTestCase implements \Civi\Test\TransactionalInterface {

  use FormTrait;

  public function testMergeMovesSubmissionRecords(): void {
    $keepId = $this->createIndividual();
    $removeId = $this->createIndividual();
    CRM_Core_DAO::executeQuery("INSERT INTO civicrm_bmfsa_submission (year, date, reference, amount) VALUES (2024, NOW(), 'GP-TEST-001', 150)");
    $submissionId = (int) CRM_Core_DAO::singleValueQuery('SELECT LAST_INSERT_ID()');
    foreach ([[$keepId, 100], [$removeId, 50]] as [$contactId, $amount]) {
      CRM_Core_DAO::executeQuery(
        "INSERT INTO civicrm_bmfsa_record (submission_id, type, contact_id, year, amount, reference) VALUES (%1, 1, %2, 2024, %3, %4)",
        [
          1 => [$submissionId, 'Integer'],
          2 => [$contactId, 'Integer'],
          3 => [$amount, 'Integer'],
          4 => ["2024-{$contactId}", 'String'],
        ]
      );
    }

    $this->callAPISuccess('Contact', 'merge', [
      'to_keep_id' => $keepId,
      'to_remove_id' => $removeId,
      'mode' => 'aggressive',
    ]);

    $records = CRM_Core_DAO::executeQuery(
      'SELECT contact_id, reference FROM civicrm_bmfsa_record WHERE submission_id = %1 ORDER BY amount',
      [1 => [$submissionId, 'Integer']]
    )->fetchAll();
    $this->assertEquals([
      ['contact_id' => $keepId, 'reference' => "2024-{$removeId}"],
      ['contact_id' => $keepId, 'reference' => "2024-{$keepId}"],
    ], $records);
  }

  public static function mergeFormProvider(): array {
    $bpk = self::makeBpk('one');
    $other = self::makeBpk('two');
    return [
      'different bPKs' => [$bpk, $other, TRUE],
      'same bPK' => [$bpk, $bpk, FALSE],
      'only the first has a bPK' => [$bpk, NULL, FALSE],
      'only the second has a bPK' => [NULL, $other, FALSE],
      'no bPKs' => [NULL, NULL, FALSE],
    ];
  }

  /**
   * @dataProvider mergeFormProvider
   */
  public function testMergeFormRefusesDifferentBpks(?string $firstBpk, ?string $secondBpk, bool $refused): void {
    $firstId = $this->createIndividual();
    $secondId = $this->createIndividual();
    foreach ([$firstId => $firstBpk, $secondId => $secondBpk] as $contactId => $bpk) {
      if ($bpk !== NULL) {
        $this->setBpkRow($contactId, ['bpk_extern' => $bpk, 'status' => CRM_Bpk_DataLogic::STATUS_MANUAL]);
      }
    }

    $form = $this->validateMergeForm($firstId, $secondId);

    $error = 'The selected contacts have different BPKs, meaning they are very likely not the same person. If you\'re 100% sure there is a data error, please remove the BPK from one of the two contacts before trying again.';
    if ($refused) {
      $this->assertSame($error, $form->_errors['_qf_default'] ?? NULL);
    }
    else {
      $this->assertArrayNotHasKey('_qf_default', $form->_errors);
    }
  }

  /**
   * The bPKs are read with permission checks: without "access all custom data"
   * they are empty, and the merge is allowed.
   */
  public function testMergeFormWithoutAccessToCustomData(): void {
    $firstId = $this->createIndividual();
    $secondId = $this->createIndividual();
    $this->setBpkRow($firstId, ['bpk_extern' => self::makeBpk('one'), 'status' => CRM_Bpk_DataLogic::STATUS_RESOLVED]);
    $this->setBpkRow($secondId, ['bpk_extern' => self::makeBpk('two'), 'status' => CRM_Bpk_DataLogic::STATUS_RESOLVED]);
    $userId = $this->createIndividual(['first_name' => 'User']);
    CRM_Core_Session::singleton()->set('userID', $userId);
    CRM_Core_Config::singleton()->userPermissionClass->permissions = [
      'access CiviCRM',
      'merge duplicate contacts',
      'view all contacts',
      'edit all contacts',
      'delete contacts',
    ];

    $form = $this->validateMergeForm($firstId, $secondId);

    $this->assertArrayNotHasKey('_qf_default', $form->_errors);
  }

  private function validateMergeForm(int $firstId, int $secondId): CRM_Contact_Form_Merge {
    $wrapper = $this->getTestForm(CRM_Contact_Form_Merge::class, [], [
      'cid' => $firstId,
      'oid' => $secondId,
      'action' => 'update',
    ])->processForm(FormWrapper::VALIDATED);
    return Closure::bind(function () {
      return $this->form;
    }, $wrapper, FormWrapper::class)();
  }

}
