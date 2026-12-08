<?php
declare(strict_types = 1);

use CRM_Bpk_ExtensionUtil as E;

final class CRM_Bpk_BAO_BmfsaRecord extends CRM_Bpk_DAO_BmfsaRecord {

  /**
   * Record types: initial submission, correction, cancellation.
   */
  public static function getTypes(): array {
    return [
      ['id' => 1, 'name' => 'E', 'label' => E::ts('Initial')],
      ['id' => 2, 'name' => 'A', 'label' => E::ts('Correction')],
      ['id' => 3, 'name' => 'S', 'label' => E::ts('Cancellation')],
    ];
  }

}
