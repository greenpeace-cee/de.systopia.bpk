<?php

use CRM_Bpk_ExtensionUtil as E;

return [
  [
    'name' => 'OptionValue_activity_type_bpk_submission_exclusion',
    'entity' => 'OptionValue',
    'cleanup' => 'never',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'option_group_id.name' => 'activity_type',
        'name' => 'bpk_submission_exclusion',
        'label' => E::ts('BMF Submission Exclusion'),
        'filter' => 0,
        'is_reserved' => FALSE,
        'is_active' => TRUE,
      ],
      'match' => ['option_group_id', 'name'],
    ],
  ],
  [
    'name' => 'CustomGroup_bpk_submission_exclusion',
    'entity' => 'CustomGroup',
    'cleanup' => 'never',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'bpk_submission_exclusion',
        'title' => E::ts('bPK Exclusion Activity'),
        'extends' => 'Activity',
        'style' => 'Inline',
        'table_name' => 'civicrm_value_bpk_exclusion',
        'extends_entity_column_value:name' => ['bpk_submission_exclusion'],
      ],
      'match' => ['name'],
    ],
  ],
  [
    'name' => 'CustomGroup_bpk_submission_exclusion_CustomField_bpk_exclusion_to',
    'entity' => 'CustomField',
    'cleanup' => 'never',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'custom_group_id.name' => 'bpk_submission_exclusion',
        'name' => 'bpk_exclusion_to',
        'weight' => 2,
        'label' => E::ts('Exclude year to'),
        'data_type' => 'Int',
        'html_type' => 'Text',
        'is_required' => TRUE,
        'is_searchable' => TRUE,
        'in_selector' => TRUE,
        'column_name' => 'bpk_exclusion_to',
      ],
      'match' => ['custom_group_id', 'name'],
    ],
  ],
  [
    'name' => 'CustomGroup_bpk_submission_exclusion_CustomField_bpk_exclusion_from',
    'entity' => 'CustomField',
    'cleanup' => 'never',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'custom_group_id.name' => 'bpk_submission_exclusion',
        'name' => 'bpk_exclusion_from',
        'weight' => 1,
        'label' => E::ts('Exclude year from'),
        'data_type' => 'Int',
        'html_type' => 'Text',
        'is_required' => TRUE,
        'is_searchable' => TRUE,
        'in_selector' => TRUE,
        'column_name' => 'bpk_exclusion_from',
      ],
      'match' => ['custom_group_id', 'name'],
    ],
  ],
];
