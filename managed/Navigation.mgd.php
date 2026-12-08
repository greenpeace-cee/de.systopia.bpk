<?php

use CRM_Bpk_ExtensionUtil as E;

return [
  [
    'name' => 'Navigation_bmf_annual',
    'entity' => 'Navigation',
    'cleanup' => 'always',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'domain_id' => 'current_domain',
        'parent_id.name' => 'Contributions',
        'name' => 'bmf_annual',
        'label' => E::ts('BMF Annual Submission'),
        'url' => 'civicrm/bmf/annual',
        'permission' => ['manage BMF submissions'],
        'is_active' => TRUE,
      ],
      'match' => ['domain_id', 'name'],
    ],
  ],
];
