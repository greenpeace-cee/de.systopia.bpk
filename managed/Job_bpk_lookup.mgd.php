<?php

use CRM_Bpk_ExtensionUtil as E;

// Taking over an existing job writes the declared values into it. A job
// created by earlier versions keeps its settings: only its ID and the fields
// that identify it are declared then. New jobs are inactive.
$values = [
  'api_entity' => 'Bpk',
  'api_action' => 'lookup',
];
$existing = \Civi\Api4\Job::get(FALSE)
  ->addSelect('id')
  ->addWhere('api_entity', '=', 'Bpk')
  ->addWhere('api_action', '=', 'lookup')
  ->addOrderBy('id')
  ->execute()
  ->first();
if ($existing) {
  $values['id'] = $existing['id'];
}
else {
  $values += [
    'name' => 'BPK Lookup',
    'description' => E::ts("Looks up the bPK of contacts that don't have one"),
    'run_frequency' => 'Hourly',
    'is_active' => FALSE,
  ];
}

return [
  [
    'name' => 'Job_bpk_lookup',
    'entity' => 'Job',
    'cleanup' => 'always',
    'update' => 'never',
    'params' => [
      'version' => 4,
      'values' => $values,
      'match' => ['api_entity', 'api_action'],
    ],
  ],
];
