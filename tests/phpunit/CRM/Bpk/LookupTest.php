<?php

/**
 * bPK lookups at the SZR (API3 Bpk.lookup, run by the scheduled job).
 *
 * @group headless
 */
class CRM_Bpk_LookupTest extends CRM_Bpk_Test_BpkTestCase implements \Civi\Test\TransactionalInterface {

  public function testLookupSendsPersonAndCredentials(): void {
    $szr = $this->useFakeSzr();
    $contactId = $this->createIndividual([
      'first_name' => 'Jürgen',
      'last_name' => 'Österreicher & Söhne',
      'birth_date' => '1975-01-31',
    ]);
    $szr->resolve(self::makeBpk('a'), self::makeVbpk('a'));

    $this->callAPISuccess('Bpk', 'lookup', ['contact_id' => $contactId]);

    $requests = $szr->getRequests();
    $this->assertCount(1, $requests);
    $this->assertSame('POST', $requests[0]['method']);
    $this->assertSame('/szr', $requests[0]['uri']);
    $xpath = CRM_Bpk_Test_FakeSzr::xpath($requests[0]['body']);
    $value = function (string $path) use ($xpath): string {
      $nodes = $xpath->query($path);
      $this->assertSame(1, $nodes->length, $path);
      return $nodes->item(0)->textContent;
    };
    $header = "//*[local-name()='Header']//*[local-name()='pvpToken']";
    $this->assertSame('1.8', $xpath->query($header)->item(0)->getAttribute('version'));
    $this->assertSame(self::SOAP_HEADER['soap_header_participantId'], $value("{$header}//*[local-name()='participantId']"));
    $this->assertSame(self::SOAP_HEADER['soap_header_userId'], $value("{$header}//*[local-name()='userId']"));
    $this->assertSame(self::SOAP_HEADER['soap_header_cn'], $value("{$header}//*[local-name()='cn']"));
    $this->assertSame(self::SOAP_HEADER['soap_header_gvOuId'], $value("{$header}//*[local-name()='gvOuId']"));
    $this->assertSame(self::SOAP_HEADER['soap_header_ou'], $value("{$header}//*[local-name()='ou']"));
    $this->assertSame(self::SOAP_HEADER['soap_header_gvGid'], $value("{$header}//*[local-name()='gvGid']"));
    $this->assertSame('2', $value("{$header}//*[local-name()='gvSecClass']"));
    $this->assertSame('szr-bpk-abfrage', $xpath->query("{$header}//*[local-name()='role']")->item(0)->getAttribute('value'));

    $body = "//*[local-name()='Body']/*[local-name()='GetBPK']";
    $this->assertSame('Jürgen', $value("{$body}//*[local-name()='GivenName']"));
    $this->assertSame('Österreicher & Söhne', $value("{$body}//*[local-name()='FamilyName']"));
    $this->assertSame('1975-01-31', $value("{$body}//*[local-name()='DateOfBirth']"));
    $this->assertSame(0, $xpath->query("{$body}//*[local-name()='RegularDomicile']")->length);
    $this->assertSame('urn:publicid:gv.at:wbpk+XZVR+961128260', $value("{$body}/*[local-name()='BereichsKennung']"));
    $this->assertSame('XZVR-961128260', $value("{$body}/*[local-name()='VKZ']"));
    $this->assertSame('urn:publicid:gv.at:cdid+SA', $value("{$body}/*[local-name()='Target']/*[local-name()='BereichsKennung']"));
    $this->assertSame('BMF', $value("{$body}/*[local-name()='Target']/*[local-name()='VKZ']"));
  }

  public function testResolvedLookupIsStored(): void {
    $szr = $this->useFakeSzr();
    $contactId = $this->createIndividual();
    $this->setBpkRow($contactId, [
      'status' => CRM_Bpk_DataLogic::STATUS_ERROR,
      'error_code' => 'F500',
      'error_note' => 'old note',
    ]);
    $bpk = self::makeBpk('resolved');
    $vbpk = self::makeVbpk('resolved');
    $szr->resolve($bpk, $vbpk);
    $before = date('Y-m-d H:i:s');

    $result = $this->callAPISuccess('Bpk', 'lookup', ['contact_id' => $contactId]);

    $this->assertSame("1 contacts resolved successfully, 0 failures. Contacts (IDs) processed: {$contactId}.", $result['values']);
    $row = $this->getBpkRow($contactId);
    $this->assertSame($bpk, $row['bpk_extern']);
    $this->assertSame($vbpk, $row['vbpk']);
    $this->assertSame('3', $row['status']);
    $this->assertSame('', (string) $row['error_code']);
    $this->assertSame('', (string) $row['error_note']);
    $this->assertGreaterThanOrEqual($before, $row['lookup_date']);
  }

  /**
   * Error results of the SZR, as stored. The bPK fields are cleared; the error
   * note (and the code of "no match") is cleared by the extension's custom
   * data hook right after the lookup stored it.
   */
  public static function faultProvider(): array {
    return [
      'no match' => ['F230', '4', ''],
      'ambiguous' => ['F231', '6', 'F231'],
      'other SZR error' => ['F401', '5', 'F401'],
      'retryable SZR error' => ['F500', '5', 'F500'],
    ];
  }

  /**
   * @dataProvider faultProvider
   */
  public function testFaultIsStored(string $code, string $expectedStatus, string $expectedErrorCode): void {
    $szr = $this->useFakeSzr();
    $contactId = $this->createIndividual();
    $this->setBpkRow($contactId, [
      'bpk_extern' => self::makeBpk('old'),
      'vbpk' => self::makeVbpk('old'),
      'status' => CRM_Bpk_DataLogic::STATUS_RESOLVED,
    ]);
    $szr->fault($code, "Fault {$code}");
    $before = date('Y-m-d H:i:s');

    $result = $this->callAPISuccess('Bpk', 'lookup', ['contact_id' => $contactId]);

    $this->assertSame("0 contacts resolved successfully, 1 failures. Contacts (IDs) processed: {$contactId}.", $result['values']);
    $row = $this->getBpkRow($contactId);
    $this->assertSame('', (string) $row['bpk_extern']);
    $this->assertSame('', (string) $row['vbpk']);
    $this->assertSame($expectedStatus, $row['status']);
    $this->assertSame($expectedErrorCode, (string) $row['error_code']);
    $this->assertSame('', (string) $row['error_note']);
    $this->assertGreaterThanOrEqual($before, $row['lookup_date']);
  }

  public function testUnreachableSzrIsStoredAsInternalError(): void {
    $this->useFakeSzr();
    $this->setBpkSettings(['soap_server_url' => 'http://127.0.0.1:1/szr']);
    $contactId = $this->createIndividual();

    $this->callAPISuccess('Bpk', 'lookup', ['contact_id' => $contactId]);

    $row = $this->getBpkRow($contactId);
    $this->assertSame('5', $row['status']);
    $this->assertSame('XXXX', $row['error_code']);
  }

  public function testAmbiguousLookupIsRetriedWithPostalCode(): void {
    $szr = $this->useFakeSzr();
    $contactId = $this->createIndividual();
    $this->callAPISuccess('Address', 'create', [
      'contact_id' => $contactId,
      'location_type_id' => 'Home',
      'is_primary' => 1,
      'postal_code' => '1010',
      'city' => 'Wien',
    ]);
    $this->callAPISuccess('Address', 'create', [
      'contact_id' => $contactId,
      'location_type_id' => 'Work',
      'is_primary' => 0,
      'postal_code' => '8010',
    ]);
    $bpk = self::makeBpk('unique');
    $szr->fault('F231');
    $szr->resolve($bpk, self::makeVbpk('unique'));

    $this->callAPISuccess('Bpk', 'lookup', ['contact_id' => $contactId]);

    $lookups = $szr->getLookups();
    $this->assertCount(2, $lookups);
    $this->assertNull($lookups[0]['PostalCode']);
    $this->assertSame('1010', $lookups[1]['PostalCode']);
    $this->assertSame('Maria', $lookups[1]['GivenName']);
    $row = $this->getBpkRow($contactId);
    $this->assertSame($bpk, $row['bpk_extern']);
    $this->assertSame('3', $row['status']);
  }

  public function testAmbiguousLookupStaysAmbiguousIfRetryFails(): void {
    $szr = $this->useFakeSzr();
    $contactId = $this->createIndividual();
    $this->callAPISuccess('Address', 'create', [
      'contact_id' => $contactId,
      'location_type_id' => 'Home',
      'is_primary' => 1,
      'postal_code' => '1010',
    ]);
    $szr->fault('F231');
    $szr->fault('F230');

    $this->callAPISuccess('Bpk', 'lookup', ['contact_id' => $contactId]);

    $this->assertCount(2, $szr->getRequests());
    $row = $this->getBpkRow($contactId);
    $this->assertSame('6', $row['status']);
    $this->assertSame('F231', $row['error_code']);
  }

  public function testAmbiguousLookupWithoutPostalCodeIsNotRetried(): void {
    $szr = $this->useFakeSzr();
    $contactId = $this->createIndividual();
    $szr->fault('F231');

    $this->callAPISuccess('Bpk', 'lookup', ['contact_id' => $contactId]);

    $this->assertCount(1, $szr->getRequests());
    $this->assertSame('6', $this->getBpkRow($contactId)['status']);
  }

  /**
   * The job looks up eligible individuals: unresolved ones first, then
   * inconsistent records, retryable errors, and failed lookups older than
   * the retry interval (90 days).
   */
  public function testJobSelectsEligibleContactsByPriority(): void {
    $szr = $this->useFakeSzr();
    $recent = date('Y-m-d H:i:s', strtotime('-10 days'));
    $old = date('Y-m-d H:i:s', strtotime('-100 days'));
    $bpk = self::makeBpk('x');
    $vbpk = self::makeVbpk('x');
    $contacts = [
      // priority 1: unknown
      'NoRecord' => [1, NULL],
      'StatusUnknown' => [1, ['status' => 1]],
      'StatusEmpty' => [1, ['status' => '']],
      // priority 2: status and bPK don't match
      'NoMatchWithBpk' => [2, ['status' => 4, 'bpk_extern' => $bpk, 'lookup_date' => $recent]],
      'ManualWithBpk' => [2, ['status' => 2, 'bpk_extern' => $bpk, 'vbpk' => $vbpk, 'lookup_date' => $recent]],
      'ResolvedWithoutVbpk' => [2, ['status' => 3, 'bpk_extern' => $bpk, 'vbpk' => '', 'lookup_date' => $recent]],
      // priority 3: retryable errors
      'InternalError' => [3, ['status' => 5, 'error_code' => 'XXXX', 'lookup_date' => $recent]],
      'ServerError' => [3, ['status' => 5, 'error_code' => 'F504', 'lookup_date' => $recent]],
      // priority 4: retry interval passed
      'OldNoMatch' => [4, ['status' => 4, 'lookup_date' => $old]],
      'OldError' => [4, ['status' => 5, 'error_code' => 'F401', 'lookup_date' => $old]],
      'NoMatchNeverLookedUp' => [4, ['status' => 4]],
      // not eligible
      'Resolved' => [NULL, ['status' => 3, 'bpk_extern' => $bpk, 'vbpk' => $vbpk, 'lookup_date' => $old]],
      'ManualWithoutBpk' => [NULL, ['status' => 2, 'lookup_date' => $old]],
      'RecentNoMatch' => [NULL, ['status' => 4, 'lookup_date' => $recent]],
      'RecentAmbiguous' => [NULL, ['status' => 6, 'error_code' => 'F231', 'lookup_date' => $recent]],
      'RecentError' => [NULL, ['status' => 5, 'error_code' => 'F401', 'lookup_date' => $recent]],
    ];
    $ids = [];
    foreach ($contacts as $name => [$priority, $row]) {
      $ids[$name] = $this->createIndividual(['first_name' => $name]);
      if ($row !== NULL) {
        $this->setBpkRow($ids[$name], $row);
      }
    }
    // not eligible: missing person data, trashed, not an individual
    $this->createIndividual(['first_name' => 'NoBirthDate', 'birth_date' => '']);
    $this->createIndividual(['first_name' => '', 'last_name' => 'NoFirstName']);
    $this->createIndividual(['first_name' => 'NoLastName', 'last_name' => '']);
    $this->createIndividual(['first_name' => 'Trashed', 'is_deleted' => 1]);
    $this->callAPISuccess('Contact', 'create', [
      'contact_type' => 'Organization',
      'organization_name' => 'Organization',
    ]);

    $result = $this->callAPISuccess('Bpk', 'lookup', []);

    // contacts of this test only
    $names = array_merge(array_keys($contacts), ['NoBirthDate', 'NoLastName', 'Trashed']);
    $lookedUp = array_values(array_filter(array_column($szr->getLookups(), 'GivenName'), function ($name) use ($names) {
      return in_array($name, $names, TRUE);
    }));
    $expected = array_filter(array_map(function ($contact) {
      return $contact[0];
    }, $contacts));
    $this->assertEqualsCanonicalizing(array_keys($expected), $lookedUp);
    $priorities = array_map(function ($name) use ($expected) {
      return $expected[$name];
    }, $lookedUp);
    $sorted = $priorities;
    sort($sorted);
    $this->assertSame($sorted, $priorities, 'lookups ordered by priority: ' . implode(', ', $lookedUp));
    $this->assertStringStartsWith('0 contacts resolved successfully, ', $result['values']);
  }

  public function testRetryIntervalIsConfigurable(): void {
    $szr = $this->useFakeSzr();
    \Civi::settings()->set('bpk_lookup_retry_interval', 5);
    $contactId = $this->createIndividual(['first_name' => 'RecentNoMatch']);
    $this->setBpkRow($contactId, ['status' => 4, 'lookup_date' => date('Y-m-d H:i:s', strtotime('-10 days'))]);

    $this->callAPISuccess('Bpk', 'lookup', []);

    $this->assertSame(['RecentNoMatch'], array_column($szr->getLookups(), 'GivenName'));
  }

  /**
   * The "Request Limit" of the settings form has no effect: the default is 200.
   */
  public function testLimitSettingIsIgnored(): void {
    $szr = $this->useFakeSzr();
    $this->setBpkSettings(['limit' => '1']);
    for ($i = 0; $i < 3; $i++) {
      $this->createIndividual(['first_name' => "Contact{$i}"]);
    }

    $this->callAPISuccess('Bpk', 'lookup', []);

    $this->assertCount(3, $szr->getRequests());
  }

  /**
   * A fault code that isn't an option of the error code field stops the run:
   * saving the result fails. The contact keeps its record.
   */
  public function testUnknownFaultCodeStopsRun(): void {
    $szr = $this->useFakeSzr();
    $firstId = $this->createIndividual(['first_name' => 'First']);
    $this->setBpkRow($firstId, ['status' => 1]);
    $secondId = $this->createIndividual(['first_name' => 'Second']);
    $this->setBpkRow($secondId, ['status' => 4, 'lookup_date' => date('Y-m-d H:i:s', strtotime('-100 days'))]);
    $szr->fault(NULL);

    $result = $this->callAPIFailure('Bpk', 'lookup', []);

    $this->assertStringContainsString("'Server' is not a valid option", $result['error_message']);
    $this->assertSame(['First'], array_column($szr->getLookups(), 'GivenName'));
    $this->assertSame('1', $this->getBpkRow($firstId)['status']);
    $this->assertSame('4', $this->getBpkRow($secondId)['status']);
  }

  public function testLimit(): void {
    $szr = $this->useFakeSzr();
    for ($i = 0; $i < 3; $i++) {
      $this->createIndividual(['first_name' => "Contact{$i}"]);
    }

    $this->callAPISuccess('Bpk', 'lookup', ['limit' => 2]);
    $this->assertCount(2, $szr->getRequests());

    // limit_<from>-<to> applies between the given hours
    $szr->reset();
    CRM_Core_DAO::executeQuery('DELETE FROM civicrm_value_bpk');
    $this->callAPISuccess('Bpk', 'lookup', ['limit' => 3, 'limit_0-24' => 1]);
    $this->assertCount(1, $szr->getRequests());

    $szr->reset();
    CRM_Core_DAO::executeQuery('DELETE FROM civicrm_value_bpk');
    $this->callAPISuccess('Bpk', 'lookup', ['limit' => 3, 'limit_24-24' => 1]);
    $this->assertCount(3, $szr->getRequests());
  }

  /**
   * The job is created at installation, inactive.
   */
  public function testScheduledJob(): void {
    CRM_Bpk_Config::installScheduledJob();

    $jobs = $this->callAPISuccess('Job', 'get', ['api_entity' => 'Bpk', 'api_action' => 'lookup'])['values'];
    $this->assertCount(1, $jobs);
    $job = reset($jobs);
    $this->assertSame('Run bPK Lookup', $job['name']);
    $this->assertSame('Hourly', $job['run_frequency']);
    $this->assertSame('0', $job['is_active']);
  }

  public function testContactIdLooksUpAnyIndividual(): void {
    $szr = $this->useFakeSzr();
    $contactId = $this->createIndividual();
    $this->setBpkRow($contactId, [
      'status' => 3,
      'bpk_extern' => self::makeBpk('old'),
      'vbpk' => self::makeVbpk('old'),
      'lookup_date' => date('Y-m-d H:i:s'),
    ]);
    $this->createIndividual(['first_name' => 'Other']);
    $bpk = self::makeBpk('new');
    $szr->resolve($bpk, self::makeVbpk('new'));

    $this->callAPISuccess('Bpk', 'lookup', ['contact_id' => $contactId]);

    $this->assertSame(['Maria'], array_column($szr->getLookups(), 'GivenName'));
    $this->assertSame($bpk, $this->getBpkRow($contactId)['bpk_extern']);
  }

}
