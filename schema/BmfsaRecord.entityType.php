<?php
use CRM_Bpk_ExtensionUtil as E;

return [
  'name' => 'BmfsaRecord',
  'table' => 'civicrm_bmfsa_record',
  'class' => 'CRM_Bpk_DAO_BmfsaRecord',
  'getInfo' => fn() => [
    'title' => E::ts('BMF Submission Record'),
    'title_plural' => E::ts('BMF Submission Records'),
    'description' => E::ts('The submitted amount of one contact and year in a BMF submission'),
    'log' => TRUE,
  ],
  'getFields' => fn() => [
    'id' => [
      'title' => E::ts('ID'),
      'sql_type' => 'int unsigned',
      'input_type' => 'Number',
      'required' => TRUE,
      'description' => E::ts('Unique BMF Submission Record ID'),
      'primary_key' => TRUE,
      'auto_increment' => TRUE,
    ],
    'submission_id' => [
      'title' => E::ts('Submission ID'),
      'sql_type' => 'int unsigned',
      'input_type' => 'EntityRef',
      'required' => TRUE,
      'description' => E::ts('the submission this record belongs to'),
      'entity_reference' => [
        'entity' => 'BmfsaSubmission',
        'key' => 'id',
        'on_delete' => 'CASCADE',
      ],
    ],
    'type' => [
      'title' => E::ts('Type'),
      'sql_type' => 'tinyint',
      'input_type' => 'Select',
      'required' => TRUE,
      'description' => E::ts('record type: 1=initial, 2=correction, 3=cancellation'),
      'pseudoconstant' => [
        'callback' => ['CRM_Bpk_BAO_BmfsaRecord', 'getTypes'],
      ],
    ],
    'contact_id' => [
      'title' => E::ts('Contact ID'),
      'sql_type' => 'int unsigned',
      'input_type' => 'EntityRef',
      'description' => E::ts('contact this submission is for'),
      'entity_reference' => [
        'entity' => 'Contact',
        'key' => 'id',
        // records stay when contacts are deleted; merges move them
        'fk' => FALSE,
      ],
    ],
    'reference' => [
      'title' => E::ts('Reference'),
      'sql_type' => 'varchar(23)',
      'input_type' => 'Text',
      'description' => E::ts('record reference'),
    ],
    'year' => [
      'title' => E::ts('Year'),
      'sql_type' => 'smallint unsigned',
      'input_type' => 'Number',
      'data_type' => 'Int',
      'required' => TRUE,
      'description' => E::ts('submission year'),
    ],
    'amount' => [
      'title' => E::ts('Amount'),
      'sql_type' => 'decimal(20,2)',
      'input_type' => 'Text',
      'data_type' => 'Money',
      'required' => TRUE,
      'description' => E::ts('submitted amount for this contact'),
    ],
  ],
  'getIndices' => fn() => [
    'contact_id' => [
      'fields' => [
        'contact_id' => TRUE,
      ],
    ],
    'year' => [
      'fields' => [
        'year' => TRUE,
      ],
    ],
    'reference' => [
      'fields' => [
        'reference' => TRUE,
      ],
    ],
  ],
  'getPaths' => fn() => [],
];
