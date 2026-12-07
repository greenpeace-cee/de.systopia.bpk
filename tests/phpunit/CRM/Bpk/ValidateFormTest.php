<?php

use Civi\Test\FormTrait;
use Civi\Test\FormWrapper;

/**
 * Changes to name or birth date of a contact with a resolved bPK in the inline
 * forms of the contact summary are checked against the SZR.
 *
 * @group headless
 */
class CRM_Bpk_ValidateFormTest extends CRM_Bpk_Test_BpkTestCase implements \Civi\Test\TransactionalInterface {

  use FormTrait;

  private const BYPASS = ' To apply the changes anyway, please re-submit the form within the next 2 minutes. Only do this if you know what you\'re doing!';

  /**
   * @var string
   */
  private $bpk;

  /**
   * @var CRM_Bpk_Test_FakeSzr
   */
  private $fakeSzr;

  public function setUp(): void {
    parent::setUp();
    $this->fakeSzr = $this->useFakeSzr();
    $this->bpk = self::makeBpk('current');
  }

  public function testNameMatchingTheSameBpkIsAccepted(): void {
    $contactId = $this->createResolvedContact();
    $this->fakeSzr->resolve($this->bpk, self::makeVbpk('current'));

    $errors = $this->submitContactName($contactId, ['first_name' => 'Marie', 'last_name' => 'Muster-Huber']);

    $this->assertSame([], $errors);
    $lookups = $this->fakeSzr->getLookups();
    $this->assertCount(1, $lookups);
    $this->assertSame('Marie', $lookups[0]['GivenName']);
    $this->assertSame('Muster-Huber', $lookups[0]['FamilyName']);
    $this->assertSame('1980-05-17', $lookups[0]['DateOfBirth']);
    $this->assertNull($lookups[0]['PostalCode']);
  }

  public function testNameMatchingAnotherBpkIsRejected(): void {
    $this->setPermissions(['access CiviCRM', 'edit all contacts']);
    $contactId = $this->createResolvedContact();
    $other = self::makeBpk('other');

    for ($i = 0; $i < 2; $i++) {
      $this->fakeSzr->resolve($other, self::makeVbpk('other'));
      $errors = $this->submitContactName($contactId, ['first_name' => 'Marie']);
      $this->assertSame(['last_name' => "The provided contact details match with a different BPK entity ({$other})."], $errors);
    }
  }

  public function testNameWithoutMatchIsRejected(): void {
    $this->setPermissions(['access CiviCRM', 'edit all contacts']);
    $contactId = $this->createResolvedContact();
    $this->fakeSzr->fault('F230');

    $errors = $this->submitContactName($contactId, ['last_name' => 'Unbekannt']);

    $this->assertSame(['last_name' => 'Could not find a BPK match for the provided contact details.'], $errors);
  }

  public function testAdministratorsCanConfirmByResubmitting(): void {
    $this->setPermissions(['access CiviCRM', 'edit all contacts', 'administer BPK']);
    $contactId = $this->createResolvedContact();
    $other = self::makeBpk('other');
    $message = "The provided contact details match with a different BPK entity ({$other}).";

    $this->fakeSzr->resolve($other, self::makeVbpk('other'));
    $this->assertSame(['last_name' => $message . self::BYPASS], $this->submitContactName($contactId, ['first_name' => 'Marie']));

    // the same change again
    $this->fakeSzr->resolve($other, self::makeVbpk('other'));
    $this->assertSame([], $this->submitContactName($contactId, ['first_name' => 'Marie']));

    // the confirmation is used up
    $this->fakeSzr->resolve($other, self::makeVbpk('other'));
    $this->assertSame(['last_name' => $message . self::BYPASS], $this->submitContactName($contactId, ['first_name' => 'Marie']));

    // a different outcome needs its own confirmation
    $this->fakeSzr->fault('F230');
    $this->assertSame(
      ['last_name' => 'Could not find a BPK match for the provided contact details.' . self::BYPASS],
      $this->submitContactName($contactId, ['first_name' => 'Marie'])
    );
  }

  /**
   * "administer BPK" declares `implied_by` "administer CiviCRM", which CiviCRM
   * 5.69 ignores.
   */
  public function testAdministerCiviCrmDoesNotAllowConfirmation(): void {
    $this->setPermissions(['access CiviCRM', 'edit all contacts', 'administer CiviCRM']);
    $contactId = $this->createResolvedContact();
    $other = self::makeBpk('other');
    $this->fakeSzr->resolve($other, self::makeVbpk('other'));

    $errors = $this->submitContactName($contactId, ['first_name' => 'Marie']);

    $this->assertSame(['last_name' => "The provided contact details match with a different BPK entity ({$other})."], $errors);
  }

  public function testConfirmationExpiresAfterTwoMinutes(): void {
    $this->setPermissions(['access CiviCRM', 'edit all contacts', 'administer BPK']);
    $contactId = $this->createResolvedContact();
    $other = self::makeBpk('other');

    $this->fakeSzr->resolve($other, self::makeVbpk('other'));
    $this->assertNotEmpty($this->submitContactName($contactId, ['first_name' => 'Marie']));
    $session = CRM_Core_Session::singleton();
    $change = $session->get('bpk_change', 'de.systopia.bpk/CRM_Contact_Form_Inline_ContactName');
    $change['timestamp'] -= 121;
    $session->set('bpk_change', $change, 'de.systopia.bpk/CRM_Contact_Form_Inline_ContactName');

    $this->fakeSzr->resolve($other, self::makeVbpk('other'));
    $this->assertNotEmpty($this->submitContactName($contactId, ['first_name' => 'Marie']));
  }

  public function testSzrErrorDoesNotBlockChanges(): void {
    $this->setPermissions(['access CiviCRM', 'edit all contacts']);
    $contactId = $this->createResolvedContact();
    $this->fakeSzr->fault('F401');

    $this->assertSame([], $this->submitContactName($contactId, ['first_name' => 'Marie']));
    $this->assertCount(1, $this->fakeSzr->getRequests());
  }

  public function testUnresolvedContactsAreNotChecked(): void {
    $contactId = $this->createIndividual();
    $this->setBpkRow($contactId, ['status' => 4, 'error_code' => 'F230']);

    $this->assertSame([], $this->submitContactName($contactId, ['first_name' => 'Marie']));
    $this->assertSame([], $this->fakeSzr->getRequests());
  }

  public function testUnchangedNameIsNotChecked(): void {
    $contactId = $this->createResolvedContact();

    $this->assertSame([], $this->submitContactName($contactId, []));
    $this->assertSame([], $this->fakeSzr->getRequests());
  }

  public function testBirthDateMatchingAnotherBpkIsRejected(): void {
    $this->setPermissions(['access CiviCRM', 'edit all contacts']);
    $contactId = $this->createResolvedContact();
    $other = self::makeBpk('other');
    $this->fakeSzr->resolve($other, self::makeVbpk('other'));

    $errors = $this->processInlineForm(CRM_Contact_Form_Inline_Demographics::class, $contactId, [
      'gender_id' => '',
      'birth_date' => '1980-05-18',
      'is_deceased' => '',
      'deceased_date' => '',
    ]);

    $this->assertSame(['birth_date' => "The provided contact details match with a different BPK entity ({$other})."], $errors);
    $lookups = $this->fakeSzr->getLookups();
    $this->assertSame('1980-05-18', $lookups[0]['DateOfBirth']);
    $this->assertSame('Maria', $lookups[0]['GivenName']);
  }

  private function createResolvedContact(): int {
    $contactId = $this->createIndividual();
    $this->setBpkRow($contactId, [
      'bpk_extern' => $this->bpk,
      'vbpk' => self::makeVbpk('current'),
      'status' => CRM_Bpk_DataLogic::STATUS_RESOLVED,
    ]);
    return $contactId;
  }

  private function setPermissions(array $permissions): void {
    CRM_Core_Config::singleton()->userPermissionClass->permissions = $permissions;
  }

  /**
   * Validate the inline name form of the contact summary.
   *
   * @return array
   *   Validation errors by element name.
   */
  private function submitContactName(int $contactId, array $changes): array {
    return $this->processInlineForm(CRM_Contact_Form_Inline_ContactName::class, $contactId, $changes + [
      'prefix_id' => '',
      'first_name' => 'Maria',
      'middle_name' => '',
      'last_name' => 'Muster',
      'suffix_id' => '',
    ]);
  }

  private function processInlineForm(string $class, int $contactId, array $values): array {
    $values['oplock_ts'] = CRM_Contact_BAO_Contact::getTimestamps($contactId)['modified_date'];
    $wrapper = $this->getTestForm($class, $values, ['cid' => $contactId])
      ->processForm(FormWrapper::VALIDATED);
    $form = Closure::bind(function () {
      return $this->form;
    }, $wrapper, FormWrapper::class)();
    return $form->_errors;
  }

}
