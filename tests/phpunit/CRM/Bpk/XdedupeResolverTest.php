<?php

use Civi\Api4\Contact;

/**
 * The "BPK Picker" resolver for xdedupe.
 *
 * @group headless
 */
class CRM_Bpk_XdedupeResolverTest extends CRM_Bpk_Test_BpkTestCase implements \Civi\Test\TransactionalInterface {

  private const RESOLVER = 'CRM_Xdedupe_Resolver_BPKResolver';

  public function setUp(): void {
    parent::setUp();
    $this->requireExtension('de.systopia.xdedupe');
  }

  public function testResolverIsRegistered(): void {
    $this->assertContains(self::RESOLVER, CRM_Xdedupe_Resolver::getResolvers());
    $this->assertSame('BPK Picker', CRM_Xdedupe_Resolver::getResolverList()[self::RESOLVER]);
  }

  public function testBpkOfOtherContactMovesToMainContact(): void {
    $mainId = $this->createIndividual(['first_name' => 'Maria', 'birth_date' => '1980-05-17']);
    $otherId = $this->createIndividual(['first_name' => 'Marie', 'birth_date' => '1980-05-18']);
    $bpk = self::makeBpk('other');
    $vbpk = self::makeVbpk('other');
    $this->setBpkRow($otherId, ['bpk_extern' => $bpk, 'vbpk' => $vbpk, 'status' => 3]);

    $stats = $this->merge($mainId, $otherId);

    $this->assertSame(1, $stats['contacts_merged'], json_encode($stats));
    $this->assertSame(1, $stats['conflicts_resolved']);
    $this->assertPerson($mainId, 'Marie', '1980-05-18');
    $row = $this->getBpkRow($mainId);
    $this->assertSame($bpk, $row['bpk_extern']);
    $this->assertSame($vbpk, $row['vbpk']);
    $this->assertSame('3', $row['status']);
    $this->assertNull($this->getBpkRow($otherId));
  }

  public function testMainContactKeepsItsVbpk(): void {
    $mainId = $this->createIndividual();
    $otherId = $this->createIndividual();
    $this->setBpkRow($mainId, ['vbpk' => 'main-vbpk', 'status' => 1]);
    $bpk = self::makeBpk('other');
    $this->setBpkRow($otherId, ['bpk_extern' => $bpk, 'vbpk' => self::makeVbpk('other'), 'status' => 2]);

    $stats = $this->merge($mainId, $otherId);

    $this->assertSame(1, $stats['contacts_merged'], json_encode($stats));
    $row = $this->getBpkRow($mainId);
    $this->assertSame($bpk, $row['bpk_extern']);
    $this->assertSame('main-vbpk', $row['vbpk']);
    $this->assertSame('2', $row['status']);
  }

  public function testBpkOfMainContactWins(): void {
    $mainId = $this->createIndividual(['first_name' => 'Maria']);
    $otherId = $this->createIndividual(['first_name' => 'Marie']);
    $bpk = self::makeBpk('main');
    $this->setBpkRow($mainId, ['bpk_extern' => $bpk, 'vbpk' => self::makeVbpk('main'), 'status' => 3]);
    $this->setBpkRow($otherId, ['status' => 4, 'error_code' => 'F230']);

    $stats = $this->merge($mainId, $otherId);

    $this->assertSame(1, $stats['contacts_merged'], json_encode($stats));
    $this->assertPerson($mainId, 'Maria', '1980-05-17');
    $this->assertSame($bpk, $this->getBpkRow($mainId)['bpk_extern']);
    $this->assertSame('3', $this->getBpkRow($mainId)['status']);
  }

  public function testSameBpkIsMerged(): void {
    $mainId = $this->createIndividual();
    $otherId = $this->createIndividual();
    $bpk = self::makeBpk('same');
    $this->setBpkRow($mainId, ['bpk_extern' => $bpk, 'vbpk' => self::makeVbpk('same'), 'status' => 3]);
    $this->setBpkRow($otherId, ['bpk_extern' => $bpk, 'vbpk' => self::makeVbpk('same'), 'status' => 2]);

    $stats = $this->merge($mainId, $otherId);

    $this->assertSame(1, $stats['contacts_merged'], json_encode($stats));
    $this->assertSame('3', $this->getBpkRow($mainId)['status']);
  }

  public function testConflictingBpksAreNotMerged(): void {
    $mainId = $this->createIndividual();
    $otherId = $this->createIndividual();
    $this->setBpkRow($mainId, ['bpk_extern' => self::makeBpk('main'), 'status' => 3]);
    $this->setBpkRow($otherId, ['bpk_extern' => self::makeBpk('other'), 'status' => 3]);

    $stats = $this->merge($mainId, $otherId);

    $this->assertSame(0, $stats['contacts_merged']);
    $this->assertSame(['Cannot merge conflicting BPKs'], $stats['errors']);
    $this->assertSame(self::makeBpk('other'), $this->getBpkRow($otherId)['bpk_extern']);
  }

  public function testContactsWithoutValidBpkAreLeftAlone(): void {
    $mainId = $this->createIndividual(['first_name' => 'Maria']);
    $otherId = $this->createIndividual(['first_name' => 'Marie']);
    // a bPK with a status other than resolved or manual doesn't count
    $this->setBpkRow($otherId, ['bpk_extern' => self::makeBpk('other'), 'status' => 4]);

    $stats = $this->merge($mainId, $otherId);

    $this->assertSame(0, $stats['conflicts_resolved']);
    $this->assertSame(0, $stats['contacts_merged']);
    $this->assertPerson($otherId, 'Marie', '1980-05-17');
  }

  private function merge(int $mainId, int $otherId): array {
    $merge = new CRM_Xdedupe_Merge(['resolvers' => self::RESOLVER]);
    $merge->multiMerge($mainId, [$otherId]);
    return $merge->getStats();
  }

  private function assertPerson(int $contactId, string $firstName, string $birthDate): void {
    $contact = Contact::get(FALSE)
      ->addSelect('first_name', 'birth_date', 'is_deleted')
      ->addWhere('id', '=', $contactId)
      ->execute()
      ->single();
    $this->assertSame($firstName, $contact['first_name']);
    $this->assertSame($birthDate, $contact['birth_date']);
    $this->assertFalse($contact['is_deleted']);
  }

}
