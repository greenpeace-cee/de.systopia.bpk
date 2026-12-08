<?php
use CRM_Bpk_ExtensionUtil as E;

return [
  'name' => 'BmfsaSubmission',
  'table' => 'civicrm_bmfsa_submission',
  'class' => 'CRM_Bpk_DAO_BmfsaSubmission',
  'getInfo' => fn() => [
    'title' => E::ts('BMF Submission'),
    'title_plural' => E::ts('BMF Submissions'),
    'description' => E::ts('A file of tax-deductible donations generated for the BMF'),
    'log' => TRUE,
  ],
  'getFields' => fn() => [
    'id' => [
      'title' => E::ts('ID'),
      'sql_type' => 'int unsigned',
      'input_type' => 'Number',
      'required' => TRUE,
      'description' => E::ts('Unique BMF Submission ID'),
      'primary_key' => TRUE,
      'auto_increment' => TRUE,
    ],
    'year' => [
      'title' => E::ts('Year'),
      'sql_type' => 'smallint unsigned',
      'input_type' => 'Number',
      'data_type' => 'Int',
      'description' => E::ts('submission year'),
    ],
    'date' => [
      'title' => E::ts('Date'),
      'sql_type' => 'datetime',
      'input_type' => 'Select Date',
      'required' => TRUE,
      'description' => E::ts('submission generation/upload timestamp'),
      'input_attrs' => [
        'format_type' => 'activityDateTime',
      ],
    ],
    'reference' => [
      'title' => E::ts('Reference'),
      'sql_type' => 'varchar(255)',
      'input_type' => 'Text',
      'description' => E::ts('public submission reference'),
    ],
    'amount' => [
      'title' => E::ts('Amount'),
      'sql_type' => 'decimal(20,2)',
      'input_type' => 'Text',
      'data_type' => 'Money',
      'required' => TRUE,
      'description' => E::ts('total submitted amount (verification only)'),
    ],
    'created_by' => [
      'title' => E::ts('Created By'),
      'sql_type' => 'int unsigned',
      'input_type' => 'EntityRef',
      'description' => E::ts('contact who created this submission'),
      'entity_reference' => [
        'entity' => 'Contact',
        'key' => 'id',
        'on_delete' => 'SET NULL',
      ],
    ],
  ],
  'getIndices' => fn() => [
    'reference' => [
      'fields' => [
        'reference' => TRUE,
      ],
      'unique' => TRUE,
    ],
    'year' => [
      'fields' => [
        'year' => TRUE,
      ],
    ],
    'date' => [
      'fields' => [
        'date' => TRUE,
      ],
    ],
  ],
  'getPaths' => fn() => [],
];
