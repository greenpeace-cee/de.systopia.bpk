<?php
/*-------------------------------------------------------+
| SYSTOPIA bPK Extension                                 |
| Copyright (C) 2017 SYSTOPIA                            |
| Author: B. Endres (endres@systopia.de)                 |
|         P. Batroff (batroff@systopia.de)               |
+--------------------------------------------------------+
| This program is released as free software under the    |
| Affero GPL license. You can redistribute it and/or     |
| modify it under the terms of this license which you    |
| can read by viewing the included agpl.txt or online    |
| at www.gnu.org/licenses/agpl.html. Removal of this     |
| copyright header is strictly prohibited without        |
| written permission from the original author(s).        |
+--------------------------------------------------------*/

/**
 * Configurations
 */
class CRM_Bpk_Config {

  /**
   * Contacts per lookup run, unless the run sets a limit.
   *
   * @var int
   */
  private $limit = 200;

  /**
   * Last number used for a submission reference.
   *
   * @var int
   */
  private $id_counter = 0;

  /**
   * @var string|null
   */
  private $reference_salt = NULL;



  /**
   * get the config instance
   */
  public static function singleton() {
    if (!isset(\Civi::$statics[__CLASS__]['singleton'])) {
      \Civi::$statics[__CLASS__]['singleton'] = new CRM_Bpk_Config();
    }
    return \Civi::$statics[__CLASS__]['singleton'];
  }

  /**
   * get bPK settings
   *
   * @return array
   */
  public function getSettings() {
    $settings = Civi::settings()->get('bpk_settings');
    if (!$settings) {
      // TODO: defaults
      return array(
        'soap_header_namespace' => "http://egov.gv.at/pvp1.xsd",
        'soap_server_url'       => "https://pvawp.bmi.gv.at/at.gv.bmi.sz2-n-p/SZR");
    } else {
      return $settings;
    }
  }

  /**
   * The number of contacts a lookup run processes, unless the run sets a limit
   * @return int
   */
  public function getDefaultLimit() {
    return $this->limit;
  }

  public function getSoapHeaderSettings() {
    $settings = Civi::settings()->get('bpk_settings');
    if (!$settings) {
      return array();
    }
    $settings_elements = CRM_Bpk_Form_Settings::getSoapHeaderSettingsParameters();
    foreach ($settings as $key => $value) {
      if (!in_array($key, $settings_elements)) {
        unset($settings[$key]);
      }
    }
    return $settings;
  }

  public function getTableName() {
    return self::getCustomGroupTable('bpk');
  }

  /**
   * The table of one of the extension's custom groups
   *
   * @param string $groupName
   *   "bpk" or "bpk_submission_exclusion"
   */
  public static function getCustomGroupTable(string $groupName): string {
    return CRM_Core_BAO_CustomGroup::getGroup(['name' => $groupName])['table_name'];
  }

  /**
   * set bPK settings
   *
   * @param $settings array
   */
  public function setSettings($settings) {
    Civi::settings()->set('bpk_settings', $settings);
  }

  /**
   * The organisation's uniqe "Finanzamt-Steuer-Nummer"
   */
  public function getFastnr() {
    $settings = $this->getSettings();
    return $settings['fastnr'] ?? '';
  }

  /**
   * The organisation type in terms of tax exception
   */
  public function getOrgType() {
    $settings = $this->getSettings();
    return $settings['fasttype'] ?? '';
  }

  /**
   * Get list of financial types that are deductible from taxes
   *
   * @return array of financial type IDs, or NULL (meaning all)
   */
  public function getDeductibleFinancialTypes() {
    // TODO: Setting?
    return NULL; // all
  }

  /**
   * Get list of contribution statuses that are deductible
   *
   * @return array of contributions status IDs
   */
  public function getDeductibleContributionsStatuses() {
    // TODO: Setting?
    return array('1'); // Completed
  }

  /**
   * Build (AND) where clauses for the contribution selector
   *
   * @return SQL SELECT
   */
  public function getDeductibleContributionWhereClauses($contribution_table_name = 'civicrm_contribution') {
    $where_clauses = array();

    // add NO TEST clause
    $where_clauses[] = "(({$contribution_table_name}.is_test = 0) OR ({$contribution_table_name}.is_test IS NULL))";

    // add financial types clause
    $financial_types = $this->getDeductibleFinancialTypes();
    if (!empty($financial_types)) {
      $financial_type_list = implode(',', $financial_types);
      $where_clauses[] = "({$contribution_table_name}.financial_type_id IN ({$financial_type_list}))";
    }

    // add contribution clauses
    $contribution_statuses = $this->getDeductibleContributionsStatuses();
    if (!empty($contribution_statuses)) {
      $contribution_status_list = implode(',', $contribution_statuses);
      $where_clauses[] = "({$contribution_table_name}.contribution_status_id IN ({$contribution_status_list}))";
    }

    return $where_clauses;
  }

  /**
   * Generates a unique submission message reference
   */
  public function generateSubmissionReference() {
    // TODO: implement config option
    $reference_base   = 'GP-' . date('ymd') . '-';
    $counter          = $this->id_counter; // start with the last value
    $reference_exists = TRUE;
    while ($reference_exists) {
      $counter += 1;
      $proposed_reference = $reference_base . sprintf("%03d", $counter);
      $reference_exists = CRM_Core_DAO::singleValueQuery("SELECT id FROM `civicrm_bmfsa_submission` WHERE reference = %1",
                            array(1 => array($proposed_reference, 'String')));
    }

    $this->id_counter = $counter;
    return $proposed_reference;
  }

  /**
   * Generates a reference for the per-contact
   *  submission record
   */
  public function generateRecordReference($year, $data) {
    if (empty($data->reference)) {
      $salt = $this->getRecordReferenceSalt();
      return "{$year}-" . substr(sha1($salt . $data->bpk), 0, 18);
    } else {
      return $data->reference;
    }
  }

  /**
   * get the salt used for the reference generation
   * from the settings.
   * when called first, it will be generated
   */
  public function getRecordReferenceSalt() {
    if ($this->reference_salt === NULL) {
      $settings = $this->getSettings();
      if (empty($settings['reference_salt'])) {
        // first time: generate reference salt
        $settings['reference_salt'] = sha1(CIVICRM_SITE_KEY . microtime());
        $this->setSettings($settings);
      }
      $this->reference_salt = $settings['reference_salt'];
    }
    return $this->reference_salt;
  }

  /**
   * Returns the IDs of the contact groups that shoulde
   * be excluded from submission
   *
   * CAUTION: has to return at least 1 ID to avoid SQL Syntax error,
   *             send a dummy (e.g. 9999999) if you don't want to exclude any
   *
   * @return string a csv list of ids
   */
  public function getGroupsExcludedFromSubmission() {
    $settings = $this->getSettings();
    if (!empty($settings['exclude_groups']) && is_array($settings['exclude_groups'])) {
      return implode(',', $settings['exclude_groups']);
    } else {
      return '0';
    }
  }

  /**
   * get the limit of records per XML file
   */
  public function getRecordsPerFile() {
    return 10000; // as per XSD (https://www.bmf.gv.at/egovernment/fon/fuer-softwarehersteller/UebermittlungSonderausgaben_2.xsd)
  }

  /**
   * Get a list of years to be eligible for submission
   *
   * @return array with the year in key and value
   */
  public function getEligibleYearsForSubmission() {
    $year_list = array();
    $years = range(date('Y'), 2017);
    foreach ($years as $year) {
      $year_list[$year] = $year;
    }
    return $year_list;
  }

  /**
   * Get the exclusion activity type or '0' if not found
   */
  public static function getExclusionActivityTypeID() {
    return CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_type_id', 'bpk_submission_exclusion') ?: '0';
  }

  /**
   * Get accepted activity status IDs
   *
   * @return array activity status IDs
   */
  public static function getExclusionActivityStatusIDs() {
    return [
      CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_status_id', 'Scheduled'),
      CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_status_id', 'Completed'),
    ];
  }

}
