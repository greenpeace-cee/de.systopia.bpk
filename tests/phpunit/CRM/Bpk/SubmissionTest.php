<?php

/**
 * Annual submission of tax-deductible donations to the BMF: the XML files
 * (as a ZIP download) and the submission records.
 *
 * Not transactional: the submission creates and drops tables. Each test
 * removes the records it created.
 *
 * @group headless
 */
class CRM_Bpk_SubmissionTest extends CRM_Bpk_Test_BpkTestCase {

  use \Civi\Test\FormTrait;

  private const SALT = 'test-salt';

  private const XMLNS = 'https://finanzonline.bmf.gv.at/fon/ws/uebermittlungSonderausgaben';

  /**
   * Contact source of all contacts the tests create (for the cleanup).
   */
  private const SOURCE = 'bpk-submission-test';

  /**
   * @var int[]
   */
  private $groupIds = [];

  /**
   * @var mixed
   */
  private $previousSettings;

  public function setUp(): void {
    parent::setUp();
    $this->cleanUp();
    $this->previousSettings = Civi::settings()->get('bpk_settings');
    $this->setBpkSettings([
      'fastnr' => '123456789',
      'fasttype' => 'NT',
      'reference_salt' => self::SALT,
      'exclude_groups' => [],
    ]);
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
  }

  public function tearDown(): void {
    CRM_Core_Session::singleton()->reset();
    $this->cleanUp();
    foreach ($this->groupIds as $groupId) {
      $this->callAPISuccess('Group', 'delete', ['id' => $groupId]);
    }
    Civi::settings()->set('bpk_settings', $this->previousSettings);
    unset($_SERVER['HTTP_USER_AGENT']);
    parent::tearDown();
  }

  /**
   * Remove the contacts the tests created, with their contributions and
   * activities, and all submissions.
   */
  private function cleanUp(): void {
    $contactIds = CRM_Core_DAO::executeQuery(
      'SELECT id FROM civicrm_contact WHERE source = %1',
      [1 => [self::SOURCE, 'String']]
    )->fetchMap('id', 'id');
    foreach ($contactIds as $contactId) {
      $contributions = $this->callAPISuccess('Contribution', 'get', ['contact_id' => $contactId, 'return' => 'id', 'options' => ['limit' => 0]]);
      foreach (array_keys($contributions['values']) as $contributionId) {
        $this->callAPISuccess('Contribution', 'delete', ['id' => $contributionId]);
      }
      $activityIds = CRM_Core_DAO::executeQuery(
        'SELECT activity_id FROM civicrm_activity_contact WHERE contact_id = %1',
        [1 => [$contactId, 'Integer']]
      )->fetchMap('activity_id', 'activity_id');
      foreach ($activityIds as $activityId) {
        $this->callAPISuccess('Activity', 'delete', ['id' => $activityId]);
      }
      $this->callAPISuccess('Contact', 'delete', ['id' => $contactId, 'skip_undelete' => 1]);
    }
    CRM_Core_DAO::executeQuery('DELETE FROM civicrm_bmfsa_record');
    CRM_Core_DAO::executeQuery('DELETE FROM civicrm_bmfsa_submission');
  }

  public function testFirstSubmissionContainsDeductibleDonations(): void {
    $userId = $this->createDonor('User', NULL);
    CRM_Core_Session::singleton()->set('userID', $userId);

    $resolved = $this->createDonor('Resolved');
    $this->addContribution($resolved, 100, '2024-03-01');
    $this->addContribution($resolved, 50, '2024-12-31 23:59:59', ['non_deductible_amount' => 10]);
    // recognised in another year
    $this->addContribution($resolved, 30, '2024-06-01', ['revenue_recognition_date' => '2025-01-01']);
    // not deductible
    $this->addContribution($resolved, 20, '2024-06-01', ['contribution_status_id' => 'Pending']);
    $this->addContribution($resolved, 40, '2024-06-01', ['is_test' => 1]);
    $this->addContribution($resolved, 60, '2023-06-01');

    $manual = $this->createDonor('Manual', ['status' => 2]);
    $this->addContribution($manual, 25, '2025-01-05', ['revenue_recognition_date' => '2024-12-01']);

    // not submitted
    $this->addContribution($this->createDonor('ShortVbpk', ['vbpk' => substr(self::makeVbpk('short'), 0, 171)]), 10, '2024-05-05');
    $this->addContribution($this->createDonor('NoMatch', ['status' => 4]), 10, '2024-05-05');
    $this->addContribution($this->createDonor('NoBpk', NULL), 10, '2024-05-05');

    [$output, $exited] = $this->generateYear(2024);

    $this->assertTrue($exited);
    $files = $this->unzip($output);
    $this->assertCount(1, $files);
    $reference = 'GP-' . date('ymd') . '-001';
    $this->assertSame(["{$reference}.xml"], array_keys($files));
    $xml = $this->parse($files["{$reference}.xml"]);
    $this->assertSame('123456789', $this->text($xml, '/b:SonderausgabenUebermittlung/b:Info_Daten/b:Fastnr_Fon_Tn'));
    $this->assertSame('123456789', $this->text($xml, '/b:SonderausgabenUebermittlung/b:Info_Daten/b:Fastnr_Org'));
    $this->assertSame($reference, $this->text($xml, '//b:MessageSpec/b:MessageRefId'));
    $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d$/', $this->text($xml, '//b:MessageSpec/b:Timestamp'));
    $this->assertSame('NT', $this->text($xml, '//b:MessageSpec/b:Uebermittlungsart'));
    $this->assertSame('2024', $this->text($xml, '//b:MessageSpec/b:Zeitraum'));
    $this->assertEqualsCanonicalizing([
      ['E', $this->recordReference(2024, 'Resolved'), '140.00', self::makeVbpk('Resolved')],
      ['E', $this->recordReference(2024, 'Manual'), '25.00', self::makeVbpk('Manual')],
    ], $this->entries($xml));

    $submission = CRM_Core_DAO::executeQuery('SELECT year, reference, amount, created_by FROM civicrm_bmfsa_submission')->fetchAll();
    $this->assertEquals([['year' => 2024, 'reference' => $reference, 'amount' => '165.00', 'created_by' => $userId]], $submission);
    $this->assertEqualsCanonicalizing([
      ['type' => 1, 'contact_id' => $resolved, 'year' => 2024, 'amount' => '140.00', 'reference' => $this->recordReference(2024, 'Resolved')],
      ['type' => 1, 'contact_id' => $manual, 'year' => 2024, 'amount' => '25.00', 'reference' => $this->recordReference(2024, 'Manual')],
    ], $this->getRecords());
  }

  public function testExcludedContactsAreNotSubmitted(): void {
    $groupId = (int) $this->callAPISuccess('Group', 'create', ['title' => 'No tax submission'])['id'];
    $this->groupIds[] = $groupId;
    $this->setBpkSettings(['exclude_groups' => [(string) $groupId]]);

    $inGroup = $this->createDonor('InGroup');
    $this->callAPISuccess('GroupContact', 'create', ['group_id' => $groupId, 'contact_id' => $inGroup]);
    $removedFromGroup = $this->createDonor('RemovedFromGroup');
    $this->callAPISuccess('GroupContact', 'create', ['group_id' => $groupId, 'contact_id' => $removedFromGroup]);
    $this->callAPISuccess('GroupContact', 'create', ['group_id' => $groupId, 'contact_id' => $removedFromGroup, 'status' => 'Removed']);

    $excluded = $this->createDonor('Excluded');
    $this->addExclusion($excluded, 2023, 2024, 'Completed');
    $scheduled = $this->createDonor('Scheduled');
    $this->addExclusion($scheduled, 2024, 2024, 'Scheduled');
    $cancelled = $this->createDonor('Cancelled');
    $this->addExclusion($cancelled, 2024, 2024, 'Cancelled');
    $otherYears = $this->createDonor('OtherYears');
    $this->addExclusion($otherYears, 2020, 2023, 'Completed');

    foreach ([$inGroup, $removedFromGroup, $excluded, $scheduled, $cancelled, $otherYears] as $contactId) {
      $this->addContribution($contactId, 10, '2024-05-05');
    }

    [$output] = $this->generateYear(2024);

    $entries = $this->entries($this->parse(current($this->unzip($output))));
    $this->assertEqualsCanonicalizing([
      $this->recordReference(2024, 'RemovedFromGroup'),
      $this->recordReference(2024, 'Cancelled'),
      $this->recordReference(2024, 'OtherYears'),
    ], array_column($entries, 1));
  }

  public function testUnchangedYearIsNotSubmittedAgain(): void {
    $this->addContribution($this->createDonor('Donor'), 100, '2024-03-01');
    $this->generateYear(2024);

    [$output, $exited] = $this->generateYear(2024);

    $this->assertFalse($exited);
    $this->assertSame('', $output);
    $this->assertSame(['No changes to submit.'], array_column(CRM_Core_Session::singleton()->getStatus(TRUE), 'text'));
    $this->assertSame(1, (int) CRM_Core_DAO::singleValueQuery('SELECT COUNT(*) FROM civicrm_bmfsa_submission'));
  }

  public function testChangesAreSubmittedAsCorrectionAndCancellation(): void {
    $changed = $this->createDonor('Changed');
    $this->addContribution($changed, 100, '2024-03-01');
    $cancelled = $this->createDonor('Cancelled');
    $contributionId = $this->addContribution($cancelled, 70, '2024-03-01');
    $unchanged = $this->createDonor('Unchanged');
    $this->addContribution($unchanged, 10, '2024-03-01');
    $this->generateYear(2024);

    $this->addContribution($changed, 20, '2024-04-01');
    $this->callAPISuccess('Contribution', 'create', ['id' => $contributionId, 'contribution_status_id' => 'Refunded']);
    [$output] = $this->generateYear(2024);

    $files = $this->unzip($output);
    $this->assertSame(['GP-' . date('ymd') . '-002.xml'], array_keys($files));
    $this->assertEqualsCanonicalizing([
      ['A', $this->recordReference(2024, 'Changed'), '120.00', NULL],
      ['S', $this->recordReference(2024, 'Cancelled'), NULL, NULL],
    ], $this->entries($this->parse(current($files))));
    $submissionId = (int) CRM_Core_DAO::singleValueQuery("SELECT id FROM civicrm_bmfsa_submission WHERE reference LIKE '%-002'");
    $this->assertEqualsCanonicalizing([
      ['type' => 2, 'contact_id' => $changed, 'year' => 2024, 'amount' => '120.00', 'reference' => $this->recordReference(2024, 'Changed')],
      ['type' => 3, 'contact_id' => $cancelled, 'year' => 2024, 'amount' => '0.00', 'reference' => $this->recordReference(2024, 'Cancelled')],
    ], $this->getRecords($submissionId));

    // a cancellation is sent once; new donations are a new initial submission
    [$output, $exited] = $this->generateYear(2024);
    $this->assertFalse($exited);
    $this->addContribution($cancelled, 5, '2024-05-01');
    [$output] = $this->generateYear(2024);
    $this->assertSame(
      [['E', $this->recordReference(2024, 'Cancelled'), '5.00', self::makeVbpk('Cancelled')]],
      $this->entries($this->parse(current($this->unzip($output))))
    );
  }

  public function testAnnualSubmissionForm(): void {
    $this->addContribution($this->createDonor('Donor'), 10, '2024-03-01');

    [$output, $exited] = $this->capture(function () {
      $form = $this->getTestForm(CRM_Bpk_Form_AnnualSubmission::class, ['year' => '2024'])->processForm();
      // 6.21's form wrapper keeps an exit from postProcess(); 5.69's throws it
      if (method_exists($form, 'getException') && $form->getException()) {
        throw $form->getException();
      }
    });

    $this->assertTrue($exited);
    $this->assertSame(
      [$this->recordReference(2024, 'Donor')],
      array_column($this->entries($this->parse(current($this->unzip($output)))), 1)
    );
  }

  public function testSubmitTaskSubmitsSelectedContactsOnly(): void {
    $selected = $this->createDonor('Selected');
    $this->addContribution($selected, 10, '2024-03-01');
    $this->addContribution($this->createDonor('Other'), 10, '2024-03-01');

    [$output] = $this->capture(function () use ($selected) {
      $_POST = ['year' => '2024'];
      $form = new CRM_Bpk_Form_Task_Submit();
      $form->controller = new CRM_Core_Controller_Simple(CRM_Bpk_Form_Task_Submit::class, 'task');
      $form->_contactIds = [$selected];
      $form->buildQuickForm();
      $form->_submitValues = ['year' => '2024'];
      $form->postProcess();
    });

    $this->assertSame(
      [$this->recordReference(2024, 'Selected')],
      array_column($this->entries($this->parse(current($this->unzip($output)))), 1)
    );
  }

  public function testDuplicateBpksBlockSubmission(): void {
    $first = $this->createDonor('Twin');
    $this->addContribution($first, 10, '2024-03-01');
    $second = $this->createDonor('Twin2', ['bpk_extern' => self::makeBpk('Twin')]);
    $this->addContribution($second, 10, '2018-03-01');
    // contributions before 2017 and trashed contacts don't count
    $old = $this->createDonor('Old', ['bpk_extern' => self::makeBpk('Twin')]);
    $this->addContribution($old, 10, '2016-03-01');
    $trashed = $this->createDonor('Trashed', ['bpk_extern' => self::makeBpk('Twin')]);
    $this->addContribution($trashed, 10, '2024-03-01');
    $this->callAPISuccess('Contact', 'delete', ['id' => $trashed]);

    [$output, $exited] = $this->generateYear(2024);

    $this->assertFalse($exited);
    $this->assertSame('', $output);
    $status = CRM_Core_Session::singleton()->getStatus(TRUE);
    $this->assertCount(1, $status);
    $this->assertSame('Duplicate BPKs!', $status[0]['title']);
    $this->assertStringStartsWith('There are still 1 duplicates (identical BPK) in the system. Please resolve these first: <ul><li>', $status[0]['text']);
    $this->assertStringContainsString('<code>' . self::makeBpk('Twin') . "</code> ({$first}, {$second})", $status[0]['text']);
    // the merge link starts with fixed contact IDs; the last ones count
    $this->assertMatchesRegularExpression(
      "#<a href=\"[^\"]*civicrm/contact/merge(\\?|&amp;)reset=1&amp;cid=13&amp;oid=592557&amp;cid={$first}&amp;oid={$second}\" target=\"_blank\"#",
      $status[0]['text']
    );
    $this->assertSame(0, (int) CRM_Core_DAO::singleValueQuery('SELECT COUNT(*) FROM civicrm_bmfsa_submission'));
  }

  /**
   * An individual with a bPK record derived from $name.
   *
   * @param string $name
   * @param array|null $bpkRow
   *   Values for the bPK row (default: resolved). NULL for no row.
   */
  private function createDonor(string $name, ?array $bpkRow = []): int {
    $contactId = $this->createIndividual(['first_name' => $name, 'source' => self::SOURCE]);
    if ($bpkRow !== NULL) {
      $this->setBpkRow($contactId, $bpkRow + [
        'bpk_extern' => self::makeBpk($name),
        'vbpk' => self::makeVbpk($name),
        'status' => CRM_Bpk_DataLogic::STATUS_RESOLVED,
      ]);
    }
    return $contactId;
  }

  private function addContribution(int $contactId, float $amount, string $receiveDate, array $values = []): int {
    return (int) $this->callAPISuccess('Contribution', 'create', $values + [
      'contact_id' => $contactId,
      'financial_type_id' => 'Donation',
      'total_amount' => $amount,
      'receive_date' => $receiveDate,
      'contribution_status_id' => 'Completed',
    ])['id'];
  }

  private function addExclusion(int $contactId, int $from, int $to, string $status): void {
    $this->callAPISuccess('Activity', 'create', [
      'activity_type_id' => 'bpk_submission_exclusion',
      'source_contact_id' => $this->createDonor('Recorder', NULL),
      'target_id' => $contactId,
      'status_id' => $status,
      CRM_Bpk_CustomData::getCustomFieldKey('bpk_submission_exclusion', 'bpk_exclusion_from') => $from,
      CRM_Bpk_CustomData::getCustomFieldKey('bpk_submission_exclusion', 'bpk_exclusion_to') => $to,
    ]);
  }

  /**
   * Run the submission like the forms do.
   *
   * @return array
   *   The output, and whether the request ended (download sent).
   */
  private function generateYear(int $year, ?array $contactIds = NULL): array {
    return $this->capture(function () use ($year, $contactIds) {
      CRM_Bpk_Submission::generateYear($year, $contactIds);
    });
  }

  /**
   * Run code that may send a download and end the request.
   *
   * @return array
   *   The output, and whether the request ended.
   */
  private function capture(callable $code): array {
    $this->assertFalse(headers_sent());
    // as in a new request
    self::resetStatics(CRM_Bpk_Submission::class, ['_cleanupSQLs' => [], '_cleanupFiles' => []]);
    ob_start();
    try {
      $code();
      $exited = FALSE;
    }
    catch (CRM_Core_Exception_PrematureExitException $e) {
      $exited = TRUE;
    }
    finally {
      $output = ob_get_clean();
    }
    return [$output, $exited];
  }

  /**
   * @return string[]
   *   File contents by name.
   */
  private function unzip(string $data): array {
    $file = tempnam(sys_get_temp_dir(), 'bpk-test-zip');
    file_put_contents($file, $data);
    $zip = new ZipArchive();
    $this->assertTrue($zip->open($file), 'output is a ZIP file');
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
      $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
    }
    $zip->close();
    unlink($file);
    return $files;
  }

  private function parse(string $xml): DOMXPath {
    $document = new DOMDocument();
    $this->assertTrue($document->loadXML($xml));
    $this->assertSame('UTF-8', strtoupper($document->xmlEncoding));
    $xpath = new DOMXPath($document);
    $xpath->registerNamespace('b', self::XMLNS);
    return $xpath;
  }

  private function text(DOMXPath $xpath, string $query): string {
    $nodes = $xpath->query($query);
    $this->assertSame(1, $nodes->length, $query);
    return $nodes->item(0)->textContent;
  }

  /**
   * @return array[]
   *   [type, RefNr, Betrag, vbPK] per Sonderausgaben element; NULL if missing.
   */
  private function entries(DOMXPath $xpath): array {
    $entries = [];
    foreach ($xpath->query('/b:SonderausgabenUebermittlung/b:Sonderausgaben') as $node) {
      $entry = [$node->getAttribute('Uebermittlungs_Typ')];
      foreach (['RefNr', 'Betrag', 'vbPK'] as $element) {
        $child = $xpath->query("b:{$element}", $node);
        $entry[] = $child->length ? $child->item(0)->textContent : NULL;
      }
      $entries[] = $entry;
    }
    return $entries;
  }

  private function recordReference(int $year, string $name): string {
    return "{$year}-" . substr(sha1(self::SALT . self::makeBpk($name)), 0, 18);
  }

  private function getRecords(?int $submissionId = NULL): array {
    $where = $submissionId ? 'WHERE submission_id = ' . $submissionId : '';
    return CRM_Core_DAO::executeQuery("SELECT type, contact_id, year, amount, reference FROM civicrm_bmfsa_record {$where}")->fetchAll();
  }

}
