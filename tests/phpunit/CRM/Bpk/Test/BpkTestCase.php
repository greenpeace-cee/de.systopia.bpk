<?php

use Civi\Test\HeadlessInterface;

/**
 * Base class for headless bpk tests.
 *
 * All tests share one environment: bpk plus every optional extension in
 * OPTIONAL_EXTENSIONS that is present on disk. Tests that need an optional
 * extension call requireExtension().
 *
 * bPK lookups go to a fake SZR (CRM_Bpk_Test_FakeSzr), configured in the
 * extension's settings.
 *
 * Test classes implement TransactionalInterface unless the code under test
 * runs DDL (which commits the transaction).
 *
 * @group headless
 */
abstract class CRM_Bpk_Test_BpkTestCase extends \PHPUnit\Framework\TestCase implements HeadlessInterface {

  use \Civi\Test\Api3TestTrait;

  /**
   * Extensions bpk integrates with, but does not require, and a class that
   * each of them provides.
   *
   * - de.systopia.xdedupe: bpk provides a resolver ("BPK Picker")
   */
  public const OPTIONAL_EXTENSIONS = [
    'de.systopia.xdedupe' => 'CRM_Xdedupe_Resolver',
  ];

  /**
   * SOAP header values sent with each lookup.
   */
  public const SOAP_HEADER = [
    'soap_header_namespace' => 'http://egov.gv.at/pvp1.xsd',
    'soap_header_participantId' => 'AT:VKZ:XZVR-961128260',
    'soap_header_userId' => 'bpk-test-user',
    'soap_header_cn' => 'bPK Test',
    'soap_header_gvOuId' => 'AT:VKZ:XZVR-961128260',
    'soap_header_gvGid' => 'AT:B:0:bpktest',
    'soap_header_ou' => 'Test OU',
  ];

  /**
   * @var CRM_Bpk_Test_FakeSzr|null
   */
  protected static $szr;

  /**
   * @var string|null
   */
  private $requestUri;

  /**
   * Certificate files created for the SOAP client, removed after the class.
   *
   * @var string[]
   */
  private static $createdFiles = [];

  public function setUpHeadless() {
    $environment = \Civi\Test::headless()
      ->install(self::getAvailableOptionalExtensions())
      ->installMe(__DIR__)
      ->apply();
    // bootstrap.php boots from the test database of the previous run, which
    // makes the classes of its extensions loadable for the whole run.
    foreach (self::OPTIONAL_EXTENSIONS as $key => $class) {
      if (!self::isExtensionInstalled($key) && class_exists($class, FALSE)) {
        throw new RuntimeException("{$key} is not installed, but its classes are still loadable from the previous run. Run the tests again.");
      }
    }
    return $environment;
  }

  /**
   * Optional extensions that are present in the extension directories.
   *
   * Set BPK_TEST_WITHOUT_OPTIONAL_EXTENSIONS=1 to test without them.
   */
  private static function getAvailableOptionalExtensions(): array {
    if (getenv('BPK_TEST_WITHOUT_OPTIONAL_EXTENSIONS')) {
      return [];
    }
    $container = \CRM_Extension_System::singleton()->getFullContainer();
    $available = [];
    foreach (array_keys(self::OPTIONAL_EXTENSIONS) as $key) {
      try {
        $container->getPath($key);
        $available[] = $key;
      }
      catch (\CRM_Extension_Exception_MissingException $e) {
        // not available
      }
    }
    return $available;
  }

  protected static function isExtensionInstalled(string $key): bool {
    return \CRM_Extension_System::singleton()->getManager()->getStatus($key) === \CRM_Extension_Manager::STATUS_INSTALLED;
  }

  protected function requireExtension(string $key): void {
    if (!self::isExtensionInstalled($key)) {
      $this->markTestSkipped("{$key} is not installed");
    }
  }

  public static function tearDownAfterClass(): void {
    if (self::$szr) {
      self::$szr->stop();
      self::$szr = NULL;
    }
    foreach (self::$createdFiles as $file) {
      @unlink($file);
    }
    self::$createdFiles = [];
    parent::tearDownAfterClass();
  }

  public function setUp(): void {
    parent::setUp();
    $this->requestUri = $_SERVER['REQUEST_URI'] ?? NULL;
    self::resetStatics(CRM_Bpk_Config::class, ['singleton' => NULL]);
    self::resetStatics(CRM_Bpk_DataLogic::class, [
      'bpk_group_id' => NULL,
      'recursion' => FALSE,
      'reset_recursion' => FALSE,
      'scheduled_reset' => NULL,
    ]);
    self::resetStatics(CRM_Bpk_CustomData::class, [
      'custom_group2name' => NULL,
      'custom_group2table_name' => NULL,
      'custom_group_cache' => [],
      'custom_group_spec_cache' => [],
      'custom_field_cache' => [],
    ]);
    self::resetStatics(CRM_Bpk_Submission::class, [
      '_cleanupSQLs' => [],
      '_cleanupFiles' => [],
    ]);
    if (self::$szr) {
      self::$szr->reset();
    }
  }

  public function tearDown(): void {
    if (self::$szr) {
      $this->assertSame(0, self::$szr->getQueueLength(), 'all queued SZR responses were requested');
    }
    $_GET = $_POST = $_REQUEST = [];
    $_SERVER['REQUEST_URI'] = $this->requestUri;
    \CRM_Core_Config::singleton()->userPermissionClass->permissions = NULL;
    \CRM_Core_Session::singleton()->reset();
    parent::tearDown();
  }

  /**
   * Set static properties of a class (caches that would leak between tests).
   */
  protected static function resetStatics(string $class, array $values): void {
    \Closure::bind(function () use ($values) {
      foreach ($values as $name => $value) {
        static::${$name} = $value;
      }
    }, NULL, $class)();
  }

  /**
   * Start the fake SZR (once per class) and point the settings at it.
   *
   * The SOAP client needs a certificate and a password file to exist; they are
   * not used for plain HTTP.
   */
  protected function useFakeSzr(): CRM_Bpk_Test_FakeSzr {
    if (!self::$szr) {
      self::$szr = new CRM_Bpk_Test_FakeSzr();
    }
    $persistPath = \Civi::paths()->getPath('[civicrm.files]/persist/bpk');
    \CRM_Utils_File::createDir($persistPath);
    foreach (['certificate.pem' => 'not a certificate', 'pw.txt' => "secret\n"] as $name => $content) {
      $file = $persistPath . '/' . $name;
      if (!file_exists($file)) {
        file_put_contents($file, $content);
        self::$createdFiles[] = $file;
      }
    }
    $this->setBpkSettings(['soap_server_url' => self::$szr->getUrl()] + self::SOAP_HEADER);
    return self::$szr;
  }

  /**
   * Merge values into the extension's settings (bpk_settings).
   */
  protected function setBpkSettings(array $values): void {
    $settings = \Civi::settings()->get('bpk_settings') ?: [];
    \Civi::settings()->set('bpk_settings', $values + $settings);
  }

  /**
   * A bPK as the SZR returns it: 20 bytes, Base64 (28 characters).
   */
  protected static function makeBpk(string $seed): string {
    return base64_encode(sha1($seed, TRUE));
  }

  /**
   * A vbPK for the tax office: 128 bytes, Base64 (172 characters).
   */
  protected static function makeVbpk(string $seed): string {
    $bytes = '';
    for ($i = 0; strlen($bytes) < 128; $i++) {
      $bytes .= hash('sha256', "{$seed}-{$i}", TRUE);
    }
    return base64_encode(substr($bytes, 0, 128));
  }

  protected function createIndividual(array $values = []): int {
    return (int) $this->callAPISuccess('Contact', 'create', $values + [
      'contact_type' => 'Individual',
      'first_name' => 'Maria',
      'last_name' => 'Muster',
      'birth_date' => '1980-05-17',
    ])['id'];
  }

  /**
   * Write a row of the bPK custom group with SQL (no hooks).
   *
   * @param int $contactId
   * @param array $values
   *   Columns bpk_extern, vbpk, status, error_code, error_note, lookup_date;
   *   missing ones are NULL.
   */
  protected function setBpkRow(int $contactId, array $values): void {
    $columns = ['entity_id'];
    $placeholders = ['%1'];
    $params = [1 => [$contactId, 'Integer']];
    foreach (['bpk_extern', 'vbpk', 'status', 'error_code', 'error_note', 'lookup_date'] as $column) {
      if (isset($values[$column])) {
        $columns[] = $column;
        $placeholders[] = '%' . (count($params) + 1);
        $params[] = [(string) $values[$column], 'String'];
      }
    }
    \CRM_Core_DAO::executeQuery('DELETE FROM civicrm_value_bpk WHERE entity_id = %1', [1 => [$contactId, 'Integer']]);
    \CRM_Core_DAO::executeQuery(
      'INSERT INTO civicrm_value_bpk (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')',
      $params
    );
  }

  /**
   * The row of the bPK custom group, read with SQL.
   *
   * @return array|null
   *   Columns bpk_extern, vbpk, status, error_code, error_note, lookup_date.
   */
  protected function getBpkRow(int $contactId): ?array {
    $dao = \CRM_Core_DAO::executeQuery(
      'SELECT bpk_extern, vbpk, status, error_code, error_note, lookup_date FROM civicrm_value_bpk WHERE entity_id = %1',
      [1 => [$contactId, 'Integer']]
    );
    if (!$dao->fetch()) {
      return NULL;
    }
    $row = [];
    foreach (['bpk_extern', 'vbpk', 'status', 'error_code', 'error_note', 'lookup_date'] as $column) {
      $row[$column] = $dao->{$column};
    }
    return $row;
  }

}
