# Release Checklist

A release ships only after every item below has been executed **on the appliance
that will run the code**. Run the release commands from `/var/www/tallpbx`.
The CI workflow (`.github/workflows/tests.yml`) is a manual environment-parity
check, not the gate; it is dispatched by hand and its result does not replace the
local run.

## 1. Scope

Record what the release contains in one or two sentences, and list the audit
findings or modules it closes (for example `C01`, `C02`, `O01`–`O08`).

- Release version: `vX.Y.Z`
- Series branch: `<branch>` (for example `5.x`)
- Scope summary:

## 2. Commit under test

```bash
git branch --show-current
git status --porcelain        # must be empty
git rev-parse HEAD            # record the full SHA below
```

- SHA under test:
- The tag must point at this exact SHA (`git rev-parse vX.Y.Z^{commit}`).

## 3. Commands run

Run each command once in this order:

```bash
tpbx optimize:clear
./vendor/bin/pint --dirty --test
tpbx test --compact --parallel
./vendor/bin/pest tests/Browser   # only for packages that change a rendered journey
```

- [ ] Every command was executed against the SHA above.
- [ ] No command was skipped "because it passed earlier".

## 4. Environment record

- PHP version (`php -v`):
- Database engine and version (`mariadb --version`):
- Redis version (`redis-server --version`):
- FreeSWITCH version (`freeswitch -version`):

## 5. Results

Record the pass/fail counts printed by each command. A red run is a stop; fix
and restart from step 2 with the new SHA.

| Command | Result | Passed | Failed | Skipped |
| :--- | :--- | :--- | :--- | :--- |
| `pint --dirty --test` | | — | — | — |
| `tpbx test --compact --parallel` | | | | |
| `pest tests/Browser` | | | | |

## 6. Disposable MariaDB exercise

Required for any change that touches restore, backup, or CDR ingestion. On a
disposable database (never the production schema):

- [ ] A backup was taken and restored into the disposable database.
- [ ] `backups:reconcile-restore-journal` recreated the projected operation row.
- [ ] `sudo tallpbx-restore-status` reported the operation without a database
  connection when the database was stopped.
- [ ] A deliberately rejected CDR row was quarantined while its neighbours
  committed.

## 7. Tagging

```bash
# After the changelog cut is committed on the series branch:
git tag -a vX.Y.Z -m "TallPBX vX.Y.Z"
git push origin <branch> --follow-tags
```

- [ ] `CHANGELOG.md` has a dated `## [X.Y.Z] - YYYY-MM-DD` section.
- [ ] `RELEASE-NOTES.md` has the matching `## vX.Y.Z (YYYY-MM-DD)` section.
- [ ] `scripts/release-notes.sh` accepts the tag locally (it refuses tags that
  are missing from either file).

## 8. Statement

Verification is local. The appliance run above is the release evidence; the CI
workflow is optional parity checking. Attach this checklist (or its filled
values) to the release record so the tested SHA, environment, and results stay
traceable.

## Completed verification record — v5.5.0

Recorded 2026-12-13; the evidence was accepted and the release tagged on
2026-12-14. The v5.5.0 changelog and release notes were prepared on 2026-12-12.

| Item | Value |
| --- | --- |
| Tested code tree | `59ae851a94f083f38bd0e891c20bce5e65b54c93` |
| Series branch | `5.x` |
| Working tree at tested SHA | clean (`git status --porcelain` empty) |
| PHP | 8.5.12 |
| MariaDB | 11.8.9 |
| Redis | 8.0.2 |
| FreeSWITCH | 1.11.4-dev (`b791f28d01`) |
| `tpbx optimize:clear` | passed |
| `./vendor/bin/pint --dirty --test` | passed |
| `tpbx test --compact --parallel` | 3,763 passed; 25,948 assertions; 2 notices; 1 skipped; 0 failed; 506.97s; 4 processes |
| `tests/Browser/IvrMenusEditorBrowserTest.php` | 1 passed; 23 assertions |
| Focused IVR suites | module 26/187; Livewire 27/194; XML fixture 3/43; observer 2/8; XML validation 2/17; destination integration 1/11; fast path 8/19; Octane parity 7/39 |

Notes:

- This verification record is a docs-only commit that follows the tested code
tree; the code is unchanged. If the release is tagged, tag this record commit
or `59ae851` so the code and the record travel together.
- `bash scripts/release-notes.sh v5.5.0` printed the v5.5.0 release-notes section
before tagging.
- On 2026-12-14 the maintainer explicitly accepted the FreeSWITCH `1.11.4-dev`
live evidence for the v5.5.0 IVR parity claim. The `1.11.5-release` re-run remains
future verification, not a release blocker. The tag `v5.5.0` points at this
acceptance-record commit; the tested code tree is `59ae851`.
- The live matrix lacks a returning-playback row and a multi-attempt retry
counter case; both are covered at the XML level. They are post-release
verification items, not release blockers.
- `tests/Browser` was run only for the new IVR journey, not the full browser
suite; this change does not overhaul navigation.
