<?php

use Civi\Api4\BPK;

/**
 * API4 BPK.query: a lookup at the SZR without a contact.
 *
 * @group headless
 */
class CRM_Bpk_QueryTest extends CRM_Bpk_Test_BpkTestCase implements \Civi\Test\TransactionalInterface {

  public function testQueryReturnsBpk(): void {
    $szr = $this->useFakeSzr();
    $bpk = self::makeBpk('query');
    $vbpk = self::makeVbpk('query');
    $szr->resolve($bpk, $vbpk);

    $result = BPK::query(FALSE)
      ->setFirstName('Maria')
      ->setLastName('Muster')
      ->setBirthDate('17.05.1980')
      ->setPostalCode('1010')
      ->execute();

    $this->assertSame([
      [
        'bpk_extern' => $bpk,
        'vbpk' => $vbpk,
        'bpk_status' => 3,
        'bpk_error_code' => '',
        'bpk_error_note' => '',
      ],
    ], (array) $result);
    $this->assertSame([
      [
        'GivenName' => 'Maria',
        'FamilyName' => 'Muster',
        'DateOfBirth' => '1980-05-17',
        'PostalCode' => '1010',
      ],
    ], $szr->getLookups());
    $this->assertSame(0, (int) CRM_Core_DAO::singleValueQuery('SELECT COUNT(*) FROM civicrm_value_bpk'));
  }

  public function testQueryReturnsError(): void {
    $szr = $this->useFakeSzr();
    $szr->fault('F231', 'More than one person found');

    $result = BPK::query(FALSE)
      ->setFirstName('Maria')
      ->setLastName('Muster')
      ->setBirthDate('1980-05-17')
      ->execute()
      ->single();

    $this->assertSame([
      'bpk_extern' => '',
      'vbpk' => '',
      'bpk_status' => 6,
      'bpk_error_code' => 'F231',
      'bpk_error_note' => 'More than one person found',
    ], $result);
    $this->assertSame([NULL], array_column($szr->getLookups(), 'PostalCode'));
  }

  public function testQueryNeedsPersonData(): void {
    $this->useFakeSzr();
    $this->expectException(CRM_Core_Exception::class);
    BPK::query(FALSE)
      ->setFirstName('Maria')
      ->setLastName('Muster')
      ->execute();
  }

}
