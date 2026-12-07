<?php

use Civi\Api4\Contact;

/**
 * Automatic changes to the bPK record: reset when the person data changes, and
 * fields cleared depending on the status.
 *
 * @group headless
 */
class CRM_Bpk_DataLogicTest extends CRM_Bpk_Test_BpkTestCase implements \Civi\Test\TransactionalInterface {

  private const RESOLVED_ROW = [
    'bpk_extern' => 'hvfkN/qlp/zhXR3cuerq6jd2Z7g=',
    'vbpk' => 'vbpk',
    'status' => '3',
    'error_code' => 'F401',
    'error_note' => 'note',
    'lookup_date' => '2026-01-01 10:00:00',
  ];

  public static function relevantChangeProvider(): array {
    return [
      'first name' => [['first_name' => 'Marie']],
      'last name' => [['last_name' => 'Musterfrau']],
      'birth date' => [['birth_date' => '1980-05-18']],
    ];
  }

  /**
   * Changes through API3 Contact.create with string values.
   *
   * @dataProvider relevantChangeProvider
   */
  public function testRelevantChangeResetsBpk(array $change): void {
    // twice, to make sure no state is kept between saves
    for ($i = 0; $i < 2; $i++) {
      $contactId = $this->createIndividual();
      $this->setBpkRow($contactId, self::RESOLVED_ROW);

      $this->callAPISuccess('Contact', 'create', ['id' => $contactId] + $change);

      $this->assertResetRow($contactId);
    }
  }

  /**
   * @dataProvider relevantChangeProvider
   */
  public function testRelevantChangeThroughApi4ResetsBpk(array $change): void {
    $contactId = $this->createIndividual();
    $this->setBpkRow($contactId, self::RESOLVED_ROW);

    Contact::update(FALSE)
      ->addWhere('id', '=', $contactId)
      ->setValues($change)
      ->execute();

    $this->assertResetRow($contactId);
  }

  public function testUnchangedPersonDataKeepsBpk(): void {
    $contactId = $this->createIndividual();
    $this->setBpkRow($contactId, self::RESOLVED_ROW);

    $this->callAPISuccess('Contact', 'create', [
      'id' => $contactId,
      'first_name' => 'Maria',
      'last_name' => 'Muster',
      'birth_date' => '17.05.1980',
      'middle_name' => 'Anna',
      'job_title' => 'Tester',
    ]);

    $this->assertSame(self::RESOLVED_ROW, $this->getBpkRow($contactId));
  }

  public function testOrganizationsAreIgnored(): void {
    $contactId = (int) $this->callAPISuccess('Contact', 'create', [
      'contact_type' => 'Organization',
      'organization_name' => 'Org',
    ])['id'];
    $this->setBpkRow($contactId, self::RESOLVED_ROW);

    $this->callAPISuccess('Contact', 'create', ['id' => $contactId, 'organization_name' => 'Renamed']);

    $this->assertSame(self::RESOLVED_ROW, $this->getBpkRow($contactId));
  }

  /**
   * Fields the custom data hook clears when the status is saved.
   */
  public static function statusProvider(): array {
    $cleared = function (array $columns): array {
      $row = self::RESOLVED_ROW;
      foreach ($columns as $column) {
        $row[$column] = '';
      }
      return $row;
    };
    return [
      'unknown' => ['1', $cleared(['bpk_extern', 'vbpk', 'error_code', 'error_note', 'lookup_date'])],
      'manual' => ['2', $cleared(['error_code', 'error_note', 'lookup_date'])],
      'resolved' => ['3', $cleared(['error_code', 'error_note'])],
      'no match' => ['4', $cleared(['bpk_extern', 'vbpk', 'error_code', 'error_note'])],
      'error' => ['5', $cleared(['bpk_extern', 'vbpk', 'error_note'])],
      'ambiguous' => ['6', $cleared(['bpk_extern', 'vbpk', 'error_note'])],
    ];
  }

  /**
   * @dataProvider statusProvider
   */
  public function testSavingStatusClearsFields(string $status, array $expected): void {
    $contactId = $this->createIndividual();
    $expected['status'] = $status;

    Contact::update(FALSE)
      ->addWhere('id', '=', $contactId)
      ->setValues([
        'bpk.bpk_extern' => self::RESOLVED_ROW['bpk_extern'],
        'bpk.vbpk' => self::RESOLVED_ROW['vbpk'],
        'bpk.bpk_status' => $status,
        'bpk.bpk_error_code' => self::RESOLVED_ROW['error_code'],
        'bpk.bpk_error_note' => self::RESOLVED_ROW['error_note'],
        'bpk.bpk_lookup_date' => self::RESOLVED_ROW['lookup_date'],
      ])
      ->execute();

    $this->assertSame($expected, array_map('strval', $this->getBpkRow($contactId)));
  }

  /**
   * With API3 Contact.create and custom_N keys. Only fields saved together with
   * the status are cleared.
   */
  public function testSavingStatusThroughApi3ClearsFieldsSavedWithIt(): void {
    $contactId = $this->createIndividual();
    $this->setBpkRow($contactId, self::RESOLVED_ROW);

    $this->callAPISuccess('Contact', 'create', [
      'id' => $contactId,
      CRM_Bpk_CustomData::getCustomFieldKey('bpk', 'bpk_status') => '4',
      CRM_Bpk_CustomData::getCustomFieldKey('bpk', 'bpk_extern') => self::RESOLVED_ROW['bpk_extern'],
      CRM_Bpk_CustomData::getCustomFieldKey('bpk', 'bpk_error_code') => 'F230',
    ]);

    $row = array_map('strval', $this->getBpkRow($contactId));
    $this->assertSame('4', $row['status']);
    $this->assertSame('', $row['bpk_extern']);
    $this->assertSame('', $row['error_code']);
    $this->assertSame(self::RESOLVED_ROW['vbpk'], $row['vbpk']);
    $this->assertSame(self::RESOLVED_ROW['error_note'], $row['error_note']);
  }

  /**
   * The reset clears the bPK and the error, and sets the status to unknown.
   * The lookup date is kept.
   */
  private function assertResetRow(int $contactId): void {
    $row = $this->getBpkRow($contactId);
    $this->assertSame('1', $row['status']);
    foreach (['bpk_extern', 'vbpk', 'error_code', 'error_note'] as $column) {
      $this->assertSame('', (string) $row[$column], $column);
    }
    $this->assertSame(self::RESOLVED_ROW['lookup_date'], $row['lookup_date']);
  }

}
