# de.systopia.bpk

[![Run unit tests](https://github.com/greenpeace-cee/de.systopia.bpk/actions/workflows/unit-tests.yml/badge.svg)](https://github.com/greenpeace-cee/de.systopia.bpk/actions/workflows/unit-tests.yml)

![Screenshot](/images/screenshot.png)

Looks up the bPK (bereichsspezifisches Personenkennzeichen) of contacts at the Austrian SZR (Stammzahlenregister),
and generates the annual submission of tax-deductible donations to the BMF (Sonderausgaben).

The extension is licensed under [AGPL-3.0](LICENSE.txt).

## Requirements

* PHP 8.5+ with the `soap` extension
* CiviCRM 6.21+

## Installation (CLI, Git)

Sysadmins and developers may clone the [Git](https://en.wikipedia.org/wiki/Git) repo for this extension and
install it with the command-line tool [cv](https://github.com/civicrm/cv).

```bash
git clone https://github.com/greenpeace-cee/de.systopia.bpk.git
cv en de.systopia.bpk
```

## Configuration

* Settings page `civicrm/admin/bpk/settings` (Administration Console, CiviContribute): SZR server URL and SOAP
  header (PVP token) values, the organisation's tax number and type, and groups excluded from submissions.
* Client certificate for the SZR: `certificate.pem` and `pw.txt` (its password) in
  `[civicrm.files]/persist/bpk/`.
* Scheduled job "BPK Lookup" (`Bpk.lookup`, inactive after installation): looks up 200 contacts per run, or
  `limit`. Parameters like `limit_1-3=500` set the limit between 1:00 and 3:00.
* Lookups without a result are retried after 90 days (setting `bpk_lookup_retry_interval`); internal and server
  errors (`XXXX`, `F5…`) on every run.
* Permissions: "administer BPK" (confirm name or birth date changes that don't match the bPK, also when merging),
  "manage BMF submissions" (annual submission, search task "Generate Tax Submission XML").

## Data and APIs

* Custom group `bpk` (table `civicrm_value_bpk`) on contacts: bPK, vbPK, status (option group `bpk_status`), error
  code (option group `bpk_error_code`), error note, lookup date.
* Activity type `bpk_submission_exclusion` with custom group `bpk_submission_exclusion`: years excluded from
  submissions.
* Entities `BmfsaSubmission` and `BmfsaRecord`: submitted files and the amount per contact and year (API4).
* API4 `BPK.query`: looks up a bPK by name, birth date and postal code, without a contact.
* API3 `Bpk.lookup`: runs the lookup (used by the scheduled job).
* Merge screen: refuses contacts with different bPKs, and merges whose name or birth date differ from those of the
  contact whose resolved or manual bPK is kept.
* Optional: a "BPK Picker" resolver for [xdedupe](https://github.com/systopia/de.systopia.xdedupe): keeps the
  resolved or manual bPK and copies its contact's name and birth date to the merged contact.

## Development

Run the tests in a buildkit/civibuild environment:

```bash
CIVICRM_UF=UnitTests phpunit9
```

Tests for the optional integration with xdedupe run if that extension is available. Set
`BPK_TEST_WITHOUT_OPTIONAL_EXTENSIONS=1` to run the tests without it.
