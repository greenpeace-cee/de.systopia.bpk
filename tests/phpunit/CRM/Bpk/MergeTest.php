<?php

use Civi\Test\FormTrait;
use Civi\Test\FormWrapper;

/**
 * Merging contacts: submission records move to the kept contact, and the merge
 * form refuses contacts with different bPKs and merges that keep a bPK without
 * its name and birth date.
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
   * The check doesn't depend on access to custom data.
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

    $this->assertArrayHasKey('_qf_default', $form->_errors);
  }

  public static function keptBpkDataProvider(): array {
    $resolved = ['bpk_extern' => self::makeBpk('one'), 'status' => CRM_Bpk_DataLogic::STATUS_RESOLVED];
    $manual = ['bpk_extern' => self::makeBpk('one'), 'status' => CRM_Bpk_DataLogic::STATUS_MANUAL];
    // a bPK waiting for a new lookup (reset task, or moved without its status)
    $unknown = ['bpk_extern' => self::makeBpk('one'), 'status' => CRM_Bpk_DataLogic::STATUS_UNKNOWN];
    $bpk = ['bpk'];
    $notBpk = ['-bpk'];
    return [
      // the merge screen moves the duplicate's bPK by default
      'duplicate resolved, kept data' => [NULL, $resolved, [], 'first name, birth date'],
      'duplicate resolved, its data' => [NULL, $resolved, ['first_name', 'birth_date'], NULL],
      'duplicate resolved, its first name only' => [NULL, $resolved, ['first_name'], 'birth date'],
      'duplicate resolved, bPK not moved' => [NULL, $resolved, $notBpk, NULL],
      'duplicate manual, kept data' => [NULL, $manual, [], 'first name, birth date'],
      'duplicate unknown, kept data' => [NULL, $unknown, [], NULL],
      'kept resolved, its data' => [$resolved, NULL, [], NULL],
      'kept resolved, duplicate first name' => [$resolved, NULL, ['first_name'], 'first name'],
      'kept resolved, duplicate birth date' => [$resolved, NULL, ['birth_date'], 'birth date'],
      'kept resolved, duplicate last name' => [$resolved, NULL, ['last_name'], 'last name'],
      'kept manual, duplicate first name' => [$manual, NULL, ['first_name'], 'first name'],
      'kept unknown, duplicate first name' => [$unknown, NULL, ['first_name'], NULL],
      // without a bPK on the duplicate, the checkbox moves an empty value
      'kept resolved, empty bPK moved' => [$resolved, NULL, array_merge($bpk, ['first_name']), NULL],
      'same bPK, duplicate data' => [$resolved, $resolved, ['first_name', 'birth_date'], NULL],
      'same bPK, mixed data' => [$resolved, $resolved, ['first_name'], 'first name'],
      'same bPK, duplicate manual, its data' => [$resolved, $manual, ['first_name', 'birth_date'], NULL],
      'same bPK, duplicate unknown, its data' => [$resolved, $unknown, ['first_name', 'birth_date'], 'first name, birth date'],
    ];
  }

  /**
   * The merged contact keeps the name and birth date of the contact whose
   * valid (resolved or manual) bPK it keeps.
   *
   * The kept contact is "Maria Muster", born 1980-05-17, the duplicate "Marie
   * Muster", born 1981-06-18 (or "Maria Huber" for the last name case).
   *
   * @param array|null $keptRow
   * @param array|null $duplicateRow
   * @param string[] $ticks
   *   Checkboxes ticked in addition to the screen's defaults: contact fields,
   *   "bpk" (all bPK fields), "-bpk" (untick all bPK fields).
   * @param string|null $differences
   *   The differences the error names, NULL if the merge is accepted.
   *
   * @dataProvider keptBpkDataProvider
   */
  public function testMergeFormRefusesKeptBpkWithoutItsData(?array $keptRow, ?array $duplicateRow, array $ticks, ?string $differences): void {
    $this->setPermissions(self::MERGE_PERMISSIONS);
    $keepId = $this->createIndividual();
    $duplicate = in_array('last_name', $ticks, TRUE)
      ? ['last_name' => 'Huber']
      : ['first_name' => 'Marie', 'birth_date' => '1981-06-18'];
    $duplicateId = $this->createIndividual($duplicate);
    if ($keptRow) {
      $this->setBpkRow($keepId, $keptRow);
    }
    if ($duplicateRow) {
      $this->setBpkRow($duplicateId, $duplicateRow);
    }

    $form = $this->validateMergeForm($keepId, $duplicateId, $this->getMergeScreenValues($keepId, $duplicateId, $ticks));

    if ($differences === NULL) {
      $this->assertArrayNotHasKey('_qf_default', $form->_errors);
    }
    else {
      $holderId = $keptRow ? $keepId : $duplicateId;
      $holderName = $keptRow ? 'Maria Muster' : 'Marie Muster';
      $this->assertSame(self::keptBpkMessage($holderName, $holderId, $differences, !$keptRow), $form->_errors['_qf_default'] ?? NULL);
    }
  }

  /**
   * The error names the different bPKs first.
   */
  public function testDifferentBpksTakePrecedence(): void {
    $keepId = $this->createIndividual();
    $duplicateId = $this->createIndividual(['first_name' => 'Marie']);
    $this->setBpkRow($keepId, ['bpk_extern' => self::makeBpk('one'), 'status' => CRM_Bpk_DataLogic::STATUS_RESOLVED]);
    $this->setBpkRow($duplicateId, ['bpk_extern' => self::makeBpk('two'), 'status' => CRM_Bpk_DataLogic::STATUS_RESOLVED]);

    $form = $this->validateMergeForm($keepId, $duplicateId, $this->getMergeScreenValues($keepId, $duplicateId, ['first_name']));

    $this->assertStringStartsWith('The selected contacts have different BPKs', $form->_errors['_qf_default']);
  }

  public function testAdministratorsCanConfirmKeptBpkWithoutItsData(): void {
    $this->setPermissions(array_merge(self::MERGE_PERMISSIONS, ['administer BPK']));
    $keepId = $this->createIndividual();
    $duplicateId = $this->createIndividual(['first_name' => 'Marie']);
    $this->setBpkRow($keepId, ['bpk_extern' => self::makeBpk('one'), 'status' => CRM_Bpk_DataLogic::STATUS_RESOLVED]);
    $message = self::keptBpkMessage('Maria Muster', $keepId, 'first name') . ' ' . self::BYPASS;
    $values = $this->getMergeScreenValues($keepId, $duplicateId, ['first_name']);

    $this->assertSame($message, $this->validateMergeForm($keepId, $duplicateId, $values)->_errors['_qf_default'] ?? NULL);

    // the same merge again
    $this->assertArrayNotHasKey('_qf_default', $this->validateMergeForm($keepId, $duplicateId, $values)->_errors);

    // the confirmation is used up
    $this->assertSame($message, $this->validateMergeForm($keepId, $duplicateId, $values)->_errors['_qf_default'] ?? NULL);

    // a different merge result needs its own confirmation
    $this->setLastName($duplicateId, 'Huber');
    $values = $this->getMergeScreenValues($keepId, $duplicateId, ['first_name', 'last_name']);
    $this->assertSame(
      self::keptBpkMessage('Maria Muster', $keepId, 'first name, last name') . ' ' . self::BYPASS,
      $this->validateMergeForm($keepId, $duplicateId, $values)->_errors['_qf_default'] ?? NULL
    );
  }

  public function testWithoutAdministerBpkTheMergeStaysRefused(): void {
    $this->setPermissions(array_merge(self::MERGE_PERMISSIONS, ['administer CiviCRM']));
    $keepId = $this->createIndividual();
    $duplicateId = $this->createIndividual(['first_name' => 'Marie']);
    $this->setBpkRow($keepId, ['bpk_extern' => self::makeBpk('one'), 'status' => CRM_Bpk_DataLogic::STATUS_RESOLVED]);
    $values = $this->getMergeScreenValues($keepId, $duplicateId, ['first_name']);

    for ($i = 0; $i < 2; $i++) {
      $this->assertSame(
        self::keptBpkMessage('Maria Muster', $keepId, 'first name'),
        $this->validateMergeForm($keepId, $duplicateId, $values)->_errors['_qf_default'] ?? NULL
      );
    }
  }

  /**
   * A confirmed merge goes through: the kept contact's bPK is reset, because
   * its name changes.
   */
  public function testConfirmedMergeResetsTheBpk(): void {
    $this->setPermissions(array_merge(self::MERGE_PERMISSIONS, ['administer BPK']));
    $keepId = $this->createIndividual();
    $duplicateId = $this->createIndividual(['first_name' => 'Marie']);
    $this->setBpkRow($keepId, ['bpk_extern' => self::makeBpk('one'), 'status' => CRM_Bpk_DataLogic::STATUS_RESOLVED]);
    $values = $this->getMergeScreenValues($keepId, $duplicateId, ['first_name']);
    $this->validateMergeForm($keepId, $duplicateId, $values);

    $this->getTestForm(CRM_Contact_Form_Merge::class, $values, [
      'cid' => $keepId,
      'oid' => $duplicateId,
      'action' => 'update',
    ])->processForm();

    $this->assertSame('Marie', \Civi\Api4\Contact::get(FALSE)->addWhere('id', '=', $keepId)->execute()->single()['first_name']);
    $this->assertSame(['bpk_extern' => NULL, 'status' => (string) CRM_Bpk_DataLogic::STATUS_UNKNOWN], array_intersect_key($this->getBpkRow($keepId), ['bpk_extern' => 1, 'status' => 1]));
  }

  /**
   * A merge with the duplicate's bPK and the kept contact's data, confirmed by
   * an administrator, keeps the bPK as it is: nothing resets it.
   */
  public function testConfirmedMergeKeepsTheDuplicatesBpk(): void {
    $this->setPermissions(array_merge(self::MERGE_PERMISSIONS, ['administer BPK']));
    $keepId = $this->createIndividual();
    $duplicateId = $this->createIndividual(['first_name' => 'Marie']);
    $bpk = self::makeBpk('one');
    $this->setBpkRow($duplicateId, ['bpk_extern' => $bpk, 'status' => CRM_Bpk_DataLogic::STATUS_RESOLVED]);
    $values = $this->getMergeScreenValues($keepId, $duplicateId, []);
    $this->validateMergeForm($keepId, $duplicateId, $values);

    $this->getTestForm(CRM_Contact_Form_Merge::class, $values, [
      'cid' => $keepId,
      'oid' => $duplicateId,
      'action' => 'update',
    ])->processForm();

    $this->assertSame('Maria', \Civi\Api4\Contact::get(FALSE)->addWhere('id', '=', $keepId)->execute()->single()['first_name']);
    $this->assertSame(['bpk_extern' => $bpk, 'status' => (string) CRM_Bpk_DataLogic::STATUS_RESOLVED], array_intersect_key($this->getBpkRow($keepId), ['bpk_extern' => 1, 'status' => 1]));
  }

  /**
   * Accepted merges do what the check assumes: an unticked bPK stays with the
   * duplicate, and a bPK moved with its holder's data is reset (the name and
   * birth date of the kept contact change).
   */
  public function testAcceptedMergesKeepNoMismatchedBpk(): void {
    $this->setPermissions(self::MERGE_PERMISSIONS);
    $bpk = ['bpk_extern' => self::makeBpk('one'), 'status' => CRM_Bpk_DataLogic::STATUS_RESOLVED];

    $keepId = $this->createIndividual();
    $duplicateId = $this->createIndividual(['first_name' => 'Marie']);
    $this->setBpkRow($duplicateId, $bpk);
    $this->mergeOnScreen($keepId, $duplicateId, ['-bpk']);
    $this->assertNull($this->getBpkRow($keepId)['bpk_extern'] ?? NULL);
    $this->assertSame('Maria', \Civi\Api4\Contact::get(FALSE)->addWhere('id', '=', $keepId)->execute()->single()['first_name']);

    $keepId = $this->createIndividual();
    $duplicateId = $this->createIndividual(['first_name' => 'Marie']);
    $this->setBpkRow($duplicateId, $bpk);
    $this->mergeOnScreen($keepId, $duplicateId, ['first_name']);
    $this->assertSame('Marie', \Civi\Api4\Contact::get(FALSE)->addWhere('id', '=', $keepId)->execute()->single()['first_name']);
    $this->assertSame(['bpk_extern' => NULL, 'status' => (string) CRM_Bpk_DataLogic::STATUS_UNKNOWN], array_intersect_key($this->getBpkRow($keepId), ['bpk_extern' => 1, 'status' => 1]));
  }

  /**
   * Validate and submit the merge screen; the validation must pass.
   */
  private function mergeOnScreen(int $keepId, int $duplicateId, array $ticks): void {
    $values = $this->getMergeScreenValues($keepId, $duplicateId, $ticks);
    $this->assertArrayNotHasKey('_qf_default', $this->validateMergeForm($keepId, $duplicateId, $values)->_errors);
    $this->getTestForm(CRM_Contact_Form_Merge::class, $values, [
      'cid' => $keepId,
      'oid' => $duplicateId,
      'action' => 'update',
    ])->processForm();
  }

  private const MERGE_PERMISSIONS = [
    'access CiviCRM',
    'merge duplicate contacts',
    'view all contacts',
    'edit all contacts',
    'delete contacts',
    'access all custom data',
  ];

  private const BYPASS = 'To merge anyway, please re-submit the form within the next 2 minutes. Only do this if you know what you\'re doing!';

  private static function keptBpkMessage(string $holderName, int $holderId, string $differences, bool $moved = FALSE): string {
    $consequence = $moved ? ' (the BPK is then reset and looked up again), or do not move the BPK' : ', or the merge resets the BPK';
    return "The BPK of {$holderName} (ID {$holderId}) belongs to their name and birth date. Keep their {$differences}{$consequence}.";
  }

  private function setPermissions(array $permissions): void {
    CRM_Core_Config::singleton()->userPermissionClass->permissions = $permissions;
  }

  private function setLastName(int $contactId, string $lastName): void {
    \Civi\Api4\Contact::update(FALSE)
      ->addWhere('id', '=', $contactId)
      ->addValue('last_name', $lastName)
      ->execute();
  }

  /**
   * The values the merge screen submits: its pre-ticked checkboxes, changed by
   * $ticks. Unticked checkboxes submit an empty string, as in a browser (a
   * missing one would count as pre-ticked).
   *
   * @param int $keepId
   * @param int $duplicateId
   * @param string[] $ticks
   *   Contact fields to tick; "bpk" ticks, "-bpk" unticks all bPK fields.
   */
  private function getMergeScreenValues(int $keepId, int $duplicateId, array $ticks): array {
    $bpkFields = [];
    foreach (['bpk_extern', 'vbpk', 'bpk_status', 'bpk_error_code', 'bpk_error_note', 'bpk_lookup_date'] as $name) {
      $bpkFields[] = 'move_' . self::customFieldKey("bpk.{$name}");
    }
    $values = $checkboxes = [];
    foreach (CRM_Dedupe_Merger::getRowsElementsAndInfo($keepId, $duplicateId)['elements'] as $element) {
      $checkboxes[$element[1]] = $element[5];
      $values[$element[1]] = empty($element['is_checked']) ? '' : $element[5];
    }
    foreach ($ticks as $tick) {
      if ($tick === '-bpk') {
        foreach (array_intersect_key($values, array_flip($bpkFields)) as $name => $value) {
          $values[$name] = '';
        }
        continue;
      }
      $names = $tick === 'bpk' ? $bpkFields : ["move_{$tick}"];
      // the screen has a checkbox for every field that differs
      $this->assertArrayHasKey($names[0], $checkboxes);
      foreach ($names as $name) {
        if (isset($checkboxes[$name])) {
          $values[$name] = $checkboxes[$name];
        }
      }
    }
    return $values;
  }

  private function validateMergeForm(int $firstId, int $secondId, array $values = []): CRM_Contact_Form_Merge {
    $wrapper = $this->getTestForm(CRM_Contact_Form_Merge::class, $values, [
      'cid' => $firstId,
      'oid' => $secondId,
      'action' => 'update',
    ])->processForm(FormWrapper::VALIDATED);
    return Closure::bind(function () {
      return $this->form;
    }, $wrapper, FormWrapper::class)();
  }

}
