<?php

use CRM_Bpk_ExtensionUtil as E;

return [
  'bpk_settings' => [
    'name' => 'bpk_settings',
    'type' => 'Array',
    'default' => [],
    'title' => E::ts('bPK Settings'),
    'description' => E::ts('SZR connection and tax submission settings, edited on the bPK settings page.'),
    'is_domain' => 1,
    'is_contact' => 0,
  ],
  'bpk_lookup_retry_interval' => [
    'name' => 'bpk_lookup_retry_interval',
    'type' => 'Integer',
    'html_type' => 'text',
    'default' => 90,
    'title' => E::ts('BPK Lookup Retry Interval'),
    'description' => E::ts('Days after which lookups without a result are retried.'),
    'is_domain' => 1,
    'is_contact' => 0,
  ],
];
