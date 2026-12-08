<?php

use Civi\Api4\Contact;
use Civi\Test\FormTrait;
use Civi\Test\FormWrapper;

/**
 * User interface: contact summary integration, pages, forms and tasks.
 *
 * @group headless
 */
class CRM_Bpk_UiTest extends CRM_Bpk_Test_BpkTestCase implements \Civi\Test\TransactionalInterface {

  use FormTrait;

  public function testContactTabCountsSubmissionRecords(): void {
    $this->loginWithPermissions(['access CiviCRM', 'access CiviContribute']);
    $contactId = $this->createIndividual();
    $submissionId = $this->addSubmission(2024, 'GP-240101-001');
    $this->addRecord($submissionId, $contactId, 2024, 1, 100);
    $this->addRecord($submissionId, $contactId, 2023, 1, 50);

    $tabs = [];
    CRM_Utils_Hook::tabset('civicrm/contact/view', $tabs, ['contact_id' => $contactId]);

    $tab = $this->findBy($tabs, 'id', 'bmfsa');
    $this->assertSame('BMF Submissions', $tab['title']);
    $this->assertEquals(2, $tab['count']);
    $this->assertStringContainsString('civicrm/bmf/submissions', $tab['url']);
    $this->assertStringContainsString("cid={$contactId}", html_entity_decode($tab['url']));
  }

  public function testContactTabNeedsAccessCiviContribute(): void {
    $this->loginWithPermissions(['access CiviCRM', 'view all contacts']);
    $tabs = [];
    CRM_Utils_Hook::tabset('civicrm/contact/view', $tabs, ['contact_id' => $this->createIndividual()]);

    $this->assertNotContains('bmfsa', array_column($tabs, 'id'));
  }

  public function testSubmissionTabShowsRecordsAndExclusions(): void {
    $this->loginWithPermissions(['access CiviCRM', 'access CiviContribute']);
    $contactId = $this->createIndividual();
    $groupId = (int) $this->callAPISuccess('Group', 'create', ['title' => 'Tax Exclusion'])['id'];
    $this->callAPISuccess('Group', 'create', ['title' => 'Other Exclusion']);
    $this->setBpkSettings(['exclude_groups' => [(string) $groupId]]);
    $this->callAPISuccess('GroupContact', 'create', ['group_id' => $groupId, 'contact_id' => $contactId]);
    $this->callAPISuccess('Activity', 'create', [
      'activity_type_id' => 'bpk_submission_exclusion',
      'source_contact_id' => CRM_Core_Session::getLoggedInContactID(),
      'target_id' => $contactId,
      'status_id' => 'Completed',
      CRM_Bpk_CustomData::getCustomFieldKey('bpk_submission_exclusion', 'bpk_exclusion_from') => 2021,
      CRM_Bpk_CustomData::getCustomFieldKey('bpk_submission_exclusion', 'bpk_exclusion_to') => 2022,
    ]);
    $this->callAPISuccess('Contribution', 'create', [
      'contact_id' => $contactId,
      'financial_type_id' => 'Donation',
      'total_amount' => 100,
      'receive_date' => '2024-03-01',
      'contribution_status_id' => 'Completed',
    ]);
    // counts for the year of its revenue recognition date
    $this->callAPISuccess('Contribution', 'create', [
      'contact_id' => $contactId,
      'financial_type_id' => 'Donation',
      'total_amount' => 20,
      'receive_date' => '2025-01-10',
      'revenue_recognition_date' => '2024-12-31',
      'contribution_status_id' => 'Completed',
    ]);
    $first = $this->addSubmission(2024, 'GP-250101-001', '2025-01-01 10:00:00');
    $this->addRecord($first, $contactId, 2024, 1, 100, '2024-firstref');
    $second = $this->addSubmission(2024, 'GP-250201-001', '2025-02-01 10:00:00');
    $this->addRecord($second, $contactId, 2024, 2, 120, '2024-firstref');
    $third = $this->addSubmission(2023, 'GP-240101-001', '2024-01-01 10:00:00');
    $this->addRecord($third, $contactId, 2023, 1, 50, '2023-ref');

    $html = $this->renderSnippet('civicrm/bmf/submissions', ['cid' => $contactId, 'snippet' => 1, 'reset' => 1, 'force' => 1]);

    $rows = $this->tableRows($html);
    $this->assertCount(3, $rows);
    $this->assertStringContainsString('bmfsa-current', $rows[0]['class']);
    $this->assertSame(['2024', 'GP-250201-001', '2024-firstref', 'A'], [$rows[0]['cells'][0], $rows[0]['cells'][3], $rows[0]['cells'][2], $rows[0]['cells'][4]]);
    $this->assertStringContainsString('120.00', $rows[0]['cells'][5]);
    $this->assertStringContainsString('120.00', $rows[0]['cells'][6]);
    $this->assertStringContainsString('bmfsa-corrected', $rows[1]['class']);
    $this->assertSame(['2024', 'GP-250101-001', 'E', ''], [$rows[1]['cells'][0], $rows[1]['cells'][3], $rows[1]['cells'][4], $rows[1]['cells'][6]]);
    $this->assertStringContainsString('bmfsa-changed', $rows[2]['class']);
    $this->assertSame(['2023', 'GP-240101-001', '2023-ref'], [$rows[2]['cells'][0], $rows[2]['cells'][3], $rows[2]['cells'][2]]);
    $this->assertStringContainsString('0.00', $rows[2]['cells'][6]);

    $this->assertStringContainsString('This contact is member of 1 of the excluding groups ("Tax Exclusion"). <strong>No contributions will be submitted!</strong>', $html);
    $this->assertStringContainsString('This contact further has <strong>excluded the following years from submission : 2021, 2022</strong>', $html);
    $activityTypeId = CRM_Bpk_Config::getExclusionActivityTypeID();
    $this->assertMatchesRegularExpression('#href="[^"]*civicrm/activity/add[^"]*cid=' . $contactId . '(&amp;|&)atype=' . $activityTypeId . '"#', $html);
  }

  public function testSubmissionTabWithoutSubmissionsOrExclusions(): void {
    $this->loginWithPermissions(['access CiviCRM', 'access CiviContribute']);
    $contactId = $this->createIndividual();
    $groupId = (int) $this->callAPISuccess('Group', 'create', ['title' => 'Tax Exclusion'])['id'];
    $this->setBpkSettings(['exclude_groups' => [(string) $groupId]]);

    $html = $this->renderSnippet('civicrm/bmf/submissions', ['cid' => $contactId, 'snippet' => 1]);

    $this->assertStringContainsString('This contact has no recorded submissions to the BMF.', $html);
    $this->assertStringContainsString('This contact is <strong>not</strong> member of any of the excluding groups ("Tax Exclusion").', $html);
    $this->assertStringContainsString('This contact currently has no further individual exclusions via activity.', $html);
  }

  public function testSubmissionTabNeedsAccessCiviContribute(): void {
    $this->loginWithPermissions(['access CiviCRM', 'view all contacts']);
    $contactId = $this->createIndividual();

    try {
      $this->renderSnippet('civicrm/bmf/submissions', ['cid' => $contactId, 'snippet' => 1]);
      $this->fail('access denied');
    }
    catch (CRM_Core_Exception $e) {
      $this->assertSame('You do not have permission to access this page.', $e->getMessage());
    }
  }

  public function testUpdateActionOnContactSummary(): void {
    $contactId = $this->createIndividual();
    $actions = [];
    CRM_Utils_Hook::summaryActions($actions, $contactId);

    $action = $this->findBy($actions, 'ref', 'bpk-update');
    $this->assertSame($action, $actions['bpk_update']);
    $this->assertSame('Update BPK', $action['title']);
    $this->assertSame(['edit all contacts'], $action['permissions']);
    $this->assertStringContainsString('civicrm/bpk/update', $action['href']);
    $this->assertStringContainsString("cid={$contactId}", html_entity_decode($action['href']));
  }

  public function testRefreshButtonOnContactSummary(): void {
    $contactId = $this->createIndividual();
    $_GET['cid'] = $_REQUEST['cid'] = $contactId;
    $page = new CRM_Contact_Page_View_Summary();

    CRM_Utils_Hook::pageRun($page);

    $vars = CRM_Core_Resources::singleton()->getSettings()['vars']['bpk'];
    $this->assertSame((string) CRM_Bpk_CustomData::getGroupID('bpk'), (string) $vars['bpk_group_id']);
    $this->assertStringContainsString('civicrm/bpk/update', $vars['resolve_url']);
    $this->assertStringContainsString("cid={$contactId}", html_entity_decode($vars['resolve_url']));
    $this->assertNotNull(CRM_Core_Region::instance('page-footer')->get('de.systopia.bpk:js/summary_view_button.js'));
  }

  public function testSearchTasks(): void {
    $classes = [CRM_Bpk_Form_Task_Submit::class, CRM_Bpk_Form_Task_Reset::class, CRM_Bpk_Form_Task_Resolve::class];
    $tasksFor = function (array $permissions) use ($classes): array {
      $this->loginWithPermissions($permissions);
      $tasks = [];
      CRM_Utils_Hook::searchTasks('contact', $tasks);
      return array_filter(array_column($tasks, 'class', 'title'), fn($class) => in_array($class, $classes, TRUE));
    };

    $this->assertSame([
      'Reset BPKs' => CRM_Bpk_Form_Task_Reset::class,
      'Look up BPKs' => CRM_Bpk_Form_Task_Resolve::class,
    ], $tasksFor(['access CiviCRM', 'edit all contacts']));
    $this->assertSame([
      'Generate Tax Submission XML' => CRM_Bpk_Form_Task_Submit::class,
    ], $tasksFor(['access CiviCRM', 'view all contacts', 'manage BMF submissions']));
    $this->assertSame([], $tasksFor(['access CiviCRM', 'view all contacts']));
  }

  public function testAnnualSubmissionNeedsPermission(): void {
    $this->loginWithPermissions(['access CiviCRM', 'manage BMF submissions']);
    $this->assertStringContainsString('name="year"', $this->renderRoute('civicrm/bmf/annual', ['reset' => 1]));

    $this->loginWithPermissions(['access CiviCRM', 'administer CiviCRM']);
    try {
      $this->renderRoute('civicrm/bmf/annual', ['reset' => 1]);
      $this->fail('access denied');
    }
    catch (CRM_Core_Exception $e) {
      $this->assertSame('You do not have permission to access this page.', $e->getMessage());
    }
  }

  public function testNavigationItem(): void {
    $menu = CRM_Core_BAO_Navigation::buildNavigationTree();
    CRM_Utils_Hook::navigationMenu($menu);
    CRM_Core_BAO_Navigation::fixNavigationMenu($menu);

    $item = $this->findNavigationItem($menu, 'civicrm/bmf/annual', []);
    $this->assertNotNull($item);
    $this->assertSame('BMF Annual Submission', $item['label']);
    $this->assertSame('manage BMF submissions', $item['permission']);
    $this->assertSame(['Contributions'], $item['parents']);
  }

  public function testUpdatePageLooksUpContact(): void {
    $this->loginWithPermissions(['access CiviCRM', 'edit all contacts']);
    $szr = $this->useFakeSzr();
    $contactId = $this->createIndividual();
    $bpk = self::makeBpk('page');
    $szr->resolve($bpk, self::makeVbpk('page'));

    $url = $this->renderRedirect('civicrm/bpk/update', $this->getUpdateLinkParams($contactId));

    $this->assertStringContainsString('civicrm/contact/view', $url);
    $this->assertStringContainsString("cid={$contactId}", $url);
    $this->assertSame($bpk, $this->getBpkRow($contactId)['bpk_extern']);
    $this->assertSame([['BPK updated.', 'Success']], $this->getStatuses());

    $szr->fault('F230');
    $this->renderRedirect('civicrm/bpk/update', $this->getUpdateLinkParams($contactId));
    $this->assertSame([['BPK update failed.', 'Failed']], $this->getStatuses());
  }

  public function testUpdatePageReportsErrors(): void {
    $this->loginWithPermissions(['access CiviCRM', 'edit all contacts']);
    $this->useFakeSzr();
    $contactId = (int) $this->callAPISuccess('Contact', 'create', ['contact_type' => 'Organization', 'organization_name' => 'Org'])['id'];

    $this->renderRedirect('civicrm/bpk/update', $this->getUpdateLinkParams($contactId));

    $this->assertSame([['BPK update failed: Contact needs at least first name, last name and birthday for bPK lookup.', 'Failed']], $this->getStatuses());
  }

  public function testUpdatePageNeedsSessionKey(): void {
    $this->loginWithPermissions(['access CiviCRM', 'edit all contacts']);
    $szr = $this->useFakeSzr();
    $contactId = $this->createIndividual();

    foreach ([['cid' => $contactId], ['cid' => $contactId, 'key' => 'invalid']] as $params) {
      try {
        $this->renderRoute('civicrm/bpk/update', $params);
        $this->fail('invalid key');
      }
      catch (CRM_Core_Exception $e) {
        $this->assertSame(419, $e->getCode());
      }
    }
    $this->assertSame([], $szr->getRequests());
  }

  public function testUpdatePageNeedsEditAllContacts(): void {
    $this->loginWithPermissions(['access CiviCRM', 'view all contacts']);
    $szr = $this->useFakeSzr();
    $contactId = $this->createIndividual();

    try {
      $this->renderRoute('civicrm/bpk/update', $this->getUpdateLinkParams($contactId));
      $this->fail('access denied');
    }
    catch (CRM_Core_Exception $e) {
      $this->assertSame('You do not have permission to access this page.', $e->getMessage());
    }
    $this->assertSame([], $szr->getRequests());
  }

  public function testSettingsFormSavesSettings(): void {
    $groupId = (int) $this->callAPISuccess('Group', 'create', ['title' => 'Tax Exclusion'])['id'];
    $this->setBpkSettings(['reference_salt' => 'salt', 'fastnr' => 'old']);
    $values = [
      'exclude_groups' => [(string) $groupId],
      'fastnr' => '987654321',
      'fasttype' => 'SO',
      'soap_server_url' => 'https://example.org/szr',
      'soap_header_namespace' => 'http://egov.gv.at/pvp1.xsd',
      'soap_header_participantId' => 'participant',
      'soap_header_userId' => 'user',
      'soap_header_cn' => 'cn',
      'soap_header_gvOuId' => 'ouid',
      'soap_header_gvGid' => 'gid',
      'soap_header_ou' => 'ou',
    ];

    $this->getTestForm(CRM_Bpk_Form_Settings::class, $values)->processForm();

    $this->assertEquals($values + ['reference_salt' => 'salt'], array_intersect_key(Civi::settings()->get('bpk_settings'), $values + ['reference_salt' => 1]));
    $this->assertSame('salt', CRM_Bpk_Config::singleton()->getRecordReferenceSalt());
    $this->assertSame('987654321', CRM_Bpk_Config::singleton()->getFastnr());
    $this->assertSame('SO', CRM_Bpk_Config::singleton()->getOrgType());
    $this->assertSame((string) $groupId, CRM_Bpk_Config::singleton()->getGroupsExcludedFromSubmission());
  }

  public function testSettingsFormShowsCurrentSettings(): void {
    $this->setBpkSettings(['fastnr' => '111', 'soap_header_ou' => 'my ou']);

    $form = new CRM_Bpk_Form_Settings();
    $defaults = $form->setDefaultValues();

    $this->assertSame('111', $defaults['fastnr']);
    $this->assertSame('my ou', $defaults['soap_header_ou']);
  }

  public function testAnnualSubmissionYears(): void {
    $wrapper = $this->getTestForm(CRM_Bpk_Form_AnnualSubmission::class, [])->processForm(FormWrapper::BUILT);
    $form = Closure::bind(function () {
      return $this->form;
    }, $wrapper, FormWrapper::class)();

    $options = [];
    foreach ($form->getElement('year')->_options as $option) {
      $options[$option['attr']['value']] = $option['text'];
    }
    $year = (int) date('Y');
    $this->assertSame($year, (int) array_key_first($options));
    $this->assertSame(2017, (int) array_key_last($options));
    $this->assertSame("{$year} - Submission period not yet reached", $options[$year]);
    $this->assertSame((string) ($year - 1), (string) $options[$year - 1]);
    $this->assertSame((string) ($year - 5), (string) $options[$year - 5]);
    $this->assertSame(($year - 6) . ' - Submission period expired', $options[$year - 6]);
  }

  public function testResetTaskResetsBpks(): void {
    $contactIds = [$this->createIndividual(), $this->createIndividual()];
    foreach ($contactIds as $contactId) {
      $this->setBpkRow($contactId, [
        'bpk_extern' => self::makeBpk('x'),
        'vbpk' => self::makeVbpk('x'),
        'status' => 3,
        'lookup_date' => '2026-01-01 10:00:00',
      ]);
    }

    $this->runTask(CRM_Bpk_Form_Task_Reset::class, $contactIds, []);

    foreach ($contactIds as $contactId) {
      $this->assertSame([
        'bpk_extern' => '',
        'vbpk' => '',
        'status' => '1',
        'error_code' => '',
        'error_note' => 'reset: ' . date('Y-m-d'),
        'lookup_date' => '2026-01-01 10:00:00',
      ], array_map('strval', $this->getBpkRow($contactId)));
    }
    $this->assertSame([['BPKs for 2 contacts reset', 'Success']], $this->getStatuses());
  }

  public function testResolveTaskLooksUpEachContact(): void {
    $szr = $this->useFakeSzr();
    $contactId = $this->createIndividual();
    $this->callAPISuccess('Address', 'create', [
      'contact_id' => $contactId,
      'location_type_id' => 'Home',
      'is_primary' => 1,
      'postal_code' => '1010',
    ]);
    $organizationId = (int) $this->callAPISuccess('Contact', 'create', ['contact_type' => 'Organization', 'organization_name' => 'Org'])['id'];
    $bpk = self::makeBpk('task');
    $szr->resolve($bpk, self::makeVbpk('task'));

    $this->runTask(CRM_Bpk_Form_Task_Resolve::class, [$contactId, $organizationId], []);

    $this->assertSame([NULL], array_column($szr->getLookups(), 'PostalCode'));
    $this->assertSame($bpk, $this->getBpkRow($contactId)['bpk_extern']);
    $this->assertSame([['1 of 2 contacts queried.', 'Success']], $this->getStatuses());
  }

  private function addSubmission(int $year, string $reference, string $date = '2025-01-01 10:00:00'): int {
    CRM_Core_DAO::executeQuery(
      'INSERT INTO civicrm_bmfsa_submission (year, date, reference, amount) VALUES (%1, %2, %3, 0)',
      [1 => [$year, 'Integer'], 2 => [$date, 'String'], 3 => [$reference, 'String']]
    );
    return (int) CRM_Core_DAO::singleValueQuery('SELECT LAST_INSERT_ID()');
  }

  private function addRecord(int $submissionId, int $contactId, int $year, int $type, float $amount, string $reference = 'ref'): void {
    CRM_Core_DAO::executeQuery(
      'INSERT INTO civicrm_bmfsa_record (submission_id, type, contact_id, year, amount, reference) VALUES (%1, %2, %3, %4, %5, %6)',
      [
        1 => [$submissionId, 'Integer'],
        2 => [$type, 'Integer'],
        3 => [$contactId, 'Integer'],
        4 => [$year, 'Integer'],
        5 => [$amount, 'Float'],
        6 => [$reference, 'String'],
      ]
    );
  }

  private function loginWithPermissions(array $permissions): void {
    $contactId = Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'User')
      ->addValue('last_name', implode(', ', $permissions) ?: 'none')
      ->execute()
      ->single()['id'];
    CRM_Core_Session::singleton()->set('userID', $contactId);
    CRM_Core_Config::singleton()->userPermissionClass->permissions = $permissions;
  }

  private function renderRoute(string $path, array $params): string {
    $_GET = $_REQUEST = ['q' => $path] + $params;
    $_SERVER['REQUEST_URI'] = '/' . $path . '?' . http_build_query($params);
    $level = ob_get_level();
    ob_start();
    try {
      // without the exception handling of invoke(), which ends the process
      CRM_Core_Invoke::_invoke(explode('/', $path));
    }
    finally {
      $html = '';
      while (ob_get_level() > $level) {
        $html = ob_get_clean() . $html;
      }
    }
    return $html;
  }

  /**
   * Render a page that ends the request (snippets, access denied).
   */
  private function renderSnippet(string $path, array $params): string {
    $_GET = $_REQUEST = ['q' => $path] + $params;
    $_SERVER['REQUEST_URI'] = '/' . $path . '?' . http_build_query($params);
    $html = NULL;
    $level = ob_get_level();
    ob_start();
    try {
      CRM_Core_Invoke::_invoke(explode('/', $path));
    }
    catch (CRM_Core_Exception_PrematureExitException $e) {
      $html = '';
      while (ob_get_level() > $level) {
        $html = ob_get_clean() . $html;
      }
    }
    finally {
      while (ob_get_level() > $level) {
        ob_end_clean();
      }
    }
    $this->assertNotNull($html, 'request ended');
    return $html;
  }

  /**
   * Run a page that redirects.
   *
   * @return string
   *   The URL it redirects to.
   */
  private function renderRedirect(string $path, array $params): string {
    CRM_Core_Session::singleton()->getStatus(TRUE);
    try {
      $this->renderRoute($path, $params);
    }
    catch (CRM_Core_Exception_PrematureExitException $e) {
    }
    $this->assertNotNull($e ?? NULL, 'page redirects');
    return html_entity_decode($e->errorData['url'] ?? '');
  }

  /**
   * The parameters of the Update BPK link of the contact summary.
   */
  private function getUpdateLinkParams(int $contactId): array {
    $actions = [];
    CRM_Utils_Hook::summaryActions($actions, $contactId);
    parse_str(parse_url(html_entity_decode($actions['bpk_update']['href']), PHP_URL_QUERY), $params);
    unset($params['q']);
    return $params;
  }

  /**
   * Status messages (text, title) since the last call.
   */
  private function getStatuses(): array {
    return array_map(function ($status) {
      return [$status['text'], $status['title']];
    }, CRM_Core_Session::singleton()->getStatus(TRUE) ?: []);
  }

  /**
   * Build and submit a contact search task for the given contacts.
   */
  private function runTask(string $class, array $contactIds, array $values): void {
    CRM_Core_Session::singleton()->getStatus(TRUE);
    $_POST = $values;
    /** @var CRM_Contact_Form_Task $form */
    $form = new $class();
    $form->controller = new CRM_Core_Controller_Simple($class, 'task');
    $form->_contactIds = $contactIds;
    $form->buildQuickForm();
    $form->_submitValues = $values;
    $form->postProcess();
  }

  private function findBy(array $items, string $key, $value): array {
    foreach ($items as $item) {
      if (($item[$key] ?? NULL) === $value) {
        return $item;
      }
    }
    $this->fail("No item with {$key} = {$value}");
  }

  private function findNavigationItem(array $nodes, string $url, array $parents): ?array {
    foreach ($nodes as $node) {
      if (strpos($node['attributes']['url'] ?? '', $url) === 0) {
        return $node['attributes'] + ['parents' => $parents];
      }
      if (!empty($node['child'])) {
        $found = $this->findNavigationItem($node['child'], $url, array_merge($parents, [$node['attributes']['name']]));
        if ($found) {
          return $found;
        }
      }
    }
    return NULL;
  }

  /**
   * @return array[]
   *   Rows of the first table body: class and cell texts.
   */
  private function tableRows(string $html): array {
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
    $rows = [];
    foreach ((new DOMXPath($document))->query('//table//tbody/tr') as $tr) {
      $cells = [];
      foreach ($tr->getElementsByTagName('td') as $td) {
        $cells[] = trim($td->textContent);
      }
      $rows[] = ['class' => $tr->getAttribute('class'), 'cells' => $cells];
    }
    return $rows;
  }

}
