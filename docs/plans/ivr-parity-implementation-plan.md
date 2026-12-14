# IVR Parity Implementation Plan

> Execute the tasks in order using the implementation workflow agreed for the change. Each task has a test or evidence gate. Keep each planned commit runnable on the TallPBX `5.x` series.

**Goal**

Give TallPBX administrators interactive auto-attendants with typed destinations, reusable prompts, and tenant-safe call routing while preserving existing announcement menus and inbound routes.

**Architecture**

FreeSWITCH's native IVR collects digits and manages navigation and retries. A TallPBX dialplan entry starts the menu. FreeSWITCH asks TallPBX's XML Handler for that call's menu tree, and generated dialplan actions route the call in the owning tenant's context. Announcement-only menus play once and follow their exit action or hang up.

**Tech stack**

Laravel 13, Livewire 4, Pest 4, MariaDB, FreeSWITCH 1.11, SIPp.

**Design**

[IVR parity design](../specs/2026-11-27-ivr-parity-design.md)

## Global constraints

- Follow `AGENTS.md`, including the existing UI and permission conventions, strict types, PHPDoc, focused Pint and Pest checks, and `tpbx optimize:clear` after code changes.
- Serve routing artifacts through the XML Handler and `mod_xml_curl`. Escape XML attributes with `ENT_XML1 | ENT_QUOTES` and validate FreeSWITCH arguments for their own format. Keep `ivr.conf` entry arguments concrete.
- Apply an explicit tenant constraint whenever bypassing a tenant scope. When a child row lacks `tenant_id`, scope through its parent. UUIDs identify records and the call's verified tenant context determines access.
- Keep `file-stores` as the hard IVR module dependency. Keep media in managed local files. Allow tenant recordings as an optional shared source and support inline uploads for installs without the recordings module.
- Require a digit-only extension of at most 20 characters on newly saved menus. Enforce menu-to-menu uniqueness with a database constraint and check other dialable records before saving. Keep existing menus reachable during the upgrade.
- Keep PHP-FPM's fast XML Handler and the optional [Laravel Octane](https://laravel.com/docs/octane) XML worker on the same runtime contract. The fast handler can fall back to the full application on an exception. Use the existing XML route and test representative requests through the serving paths. [Operations guide](../operations.md#octane-xml-worker-optional-performance-mode)
- Add matching English, Spanish, and French keys with the UI that uses them. Use `AdminSeeder` for panel test permissions.
- Add and pass the panel browser journey for editor changes. Livewire tests do not replace the rendered-page check.

## Acceptance cases

| Case | Required result | Task |
| --- | --- | --- |
| Existing menu with no extension and a named inbound route | Upgrade preserves the route and the greeting plays once. A later extension assignment keeps stored typed routes valid. | 1, 4, 7 |
| Inbound caller dials an extension or a digit that overlaps direct dial | Only an enabled, eligible extension in the owning tenant can be reached. A configured option wins for its exact sequence. | 3, 4, 7 |
| Destination answers and hangs up, is busy, or never answers | Destination types that support return replay the IVR once if the caller is still connected. A downstream SIP 408 can end the call instead of returning. Terminal destinations leave the menu. | 4, 7 |
| Menu has no effective entries, invalid input, or no input | An announcement plays once. An interactive menu exhausts the selected counter and invokes one applicable fallback or exits cleanly. The counter is proven with more than one attempt before release. | 4, 7 |
| Tenant uses a shared realm or requests another tenant's menu, recording, or destination | The PBX-provided tenant context determines access. Other tenants' records stay out of the response and cannot be reached. | 0, 2–4, 7 |
| An option target disappears or a prompt upload fails partway | A stale target is omitted. A failed write leaves earlier menu, option, and prompt data playable. Retired files can be cleaned up safely on retry. | 2–4, 7 |
| Returning playback option | The recording or host sound plays through the native menu action and the caller remains in the menu. | 3, 4, 7 |
| Administrator creates, renumbers, or deletes a menu | The editor requires a number and playable greeting, keeps the four prompt sources, and the list reflects the save and deletion. | 5, 6, 8 |
| Two tenants reuse the same queue or conference display name | Each menu reaches its own tenant's runtime identity; raw switch references are inventoried and mapped before cutover. | 3, 7 |

---

### Task 0 — Record the native IVR request and call semantics

**Inputs**

`app/Http/Controllers/Api/XmlHandlerController.php`, `app/Services/DialplanContext.php`, and the installed FreeSWITCH build.

- [x] Capture native `mod_xml_curl` requests from internal and inbound calls through the authenticated XML Handler.
- [x] Confirm the tenant context on both call paths and check that the temporary fixture returns empty menus when it cannot establish ownership.
- [x] Record the FreeSWITCH build, request shape, terminal transfer, bridge return, and timeout fallback.

**Lab evidence, 2026-12-10**

The disposable Debian 13 lab ran TallPBX at `3b74d357` with a temporary fixture after XML Handler authentication. FreeSWITCH was `1.11.5-release` from `4bd5e80854`. Internal probes used FreeSWITCH loopback channels with queued digits. SIPp 3.7.3 placed single inbound calls on the external SIP profile.

Both paths sent a form-encoded `POST` with these fields:

| Field | Observed value |
| --- | --- |
| `section` | `configuration` |
| `tag_name` | `configuration` |
| `key_name` | `name` |
| `key_value` | `ivr.conf` |
| `Menu-Name` | `ivr_task0_probe` |
| `Caller-Context` | `tenant_<synthetic-id>_internal` after the inbound transfer, or `public` when the transfer was deliberately omitted |

- Digit `1` transferred to the terminal destination on both paths. The inbound SIPp scenario observed an answer and a switch-initiated hangup, with one successful call and zero failed calls. A destination marker confirmed the transfer.
- Digit `2` reached an answered bridge target, resumed after that leg hung up, and entered the source menu again. The return produced a new configuration request.
- No input reached the configured timeout destination. A second inbound probe that stayed in `public` reached the menu lookup and received empty menus. Authenticated fixture requests with missing context or conflicting ownership also received empty menus.

The controller was restored and the lab had zero active channels after cleanup. Task 4 should reproduce the observed POST fields, cover GET as a supported request shape, and verify production ownership with real tenant records. Use the same FreeSWITCH build for Task 7's live acceptance calls. **Build note:** Task 7's functional matrix completed on `1.11.4-dev` (`b791f28d01`), not this `1.11.5-release` build; the live record qualifies the verdicts accordingly until the matrix is repeated on `1.11.5-release`. [FreeSWITCH IVR request source](https://github.com/signalwire/freeswitch/blob/4bd5e80854/src/mod/applications/mod_dptools/mod_dptools.c#L2156-L2189)

### Task 1 — Add backward-compatible schema and menu identifiers

**Files**

`app-modules/ivr-menus/database/migrations/`, `app-modules/ivr-menus/src/Models/IvrMenu.php`, `app-modules/ivr-menus/src/Models/IvrMenuOption.php`, and their factories.

- [x] Add `IvrMenuModelTest.php` with a pre-upgrade fixture. Assert its name is copied to `legacy_name`, its extension remains nullable, and its greeting, enabled state, and options survive. Assert that different tenants may share extension `2600` and that the database rejects two menus with that extension in one tenant.
- [x] Run `./vendor/bin/pest app-modules/ivr-menus/tests/IvrMenuModelTest.php` and confirm the new checks fail before the migration.
- [x] Add the menu and option columns and defaults in the design, including the composite unique index on `tenant_id, extension`. Copy the old name to `legacy_name` for rows present during migration. Keep new rows' `legacy_name` null and keep it outside panel input. Add casts and deterministic factories. Keep the existing `mediaAsset()` relation and current XML callers working at this checkpoint.
- [x] Audit stored custom IVR option values and references in the target 5.x upgrade fixtures. Convert only known legacy actions with equivalent typed behavior and record any entries requiring explicit operator mapping before cutover. Preserve all original rows until they are mapped.
- [x] Re-run the model tests, existing greeting storage test, and IVR XML fixtures. Commit the additive schema.

The development database had zero stored IVR options. The load-test seeder creates an announcement with no options. The XML fixtures exercise raw transfer and file playback. Before cutover, resolve a transfer's number and context to a verified typed destination and map raw playback paths to a tenant recording, managed upload, or approved host sound. Keep the original option if its destination needs operator review. The schema migration preserves the legacy option values.

### Task 2 — Save options and prompt sources with recoverable media handling

**Files**

`app-modules/ivr-menus/src/Services/IvrMenuService.php` and its interface, new `IvrMenuPrompt` model, migration and cleanup job, and the IVR prompt categories and permission mapping in `app-modules/file-stores/src/`.

**Service contract**

`create(array $data, array $options = [], array $promptUploads = []): IvrMenu` and `update(IvrMenu $menu, array $data, ?array $options = null, array $promptUploads = [], ?string $optionsRevision = null): IvrMenu`. An option row contains `digit`, `action`, `action_data`, `description`, `return_to_menu`, `order`, and `enabled`. Omitted options preserve existing rows. An explicit empty list clears them. Uploads are keyed by prompt slot and contain the validated local source path, original filename, and MIME type.

- [x] Add `IvrMenuServiceWriteTest.php` and extend `IvrGreetingStorageTest.php`. Cover omitted versus empty options, model events for option-only saves and deletes, retention of stable option IDs for unchanged digits, two stored prompt categories on one menu, and replacement of only one category. Induce a failure after staging an upload and confirm the previous menu, options, and prompt bytes survive. Induce a cleanup failure and verify retry marks the retired asset `Missing` and removes its file.
- [x] Test one shared tenant recording used by two menus. Assert that deleting either menu leaves that recording available, another tenant's recording cannot be selected, and a disabled or deleted recording never falls back to a stale filename.
- [x] Run the two targeted tests and confirm failures in the new behavior.
- [x] Keep the existing one-asset-per-owner contract in `file-stores`. Give each private prompt upload an immutable `IvrMenuPrompt` owner UUID with a tenant, slot, nullable menu link, and lifecycle state. Store the local file as pending. In the outer menu transaction, lock the menu for update, save the menu and options, attach the pending revision, and retire the previous private revision for that slot. Keep each referenced recording as a recording UUID in the menu's `prompt_recordings` mapping.
- [x] Use the existing local managed store and the retryable media deletion job for retired assets. Record retirement in the transaction and schedule cleanup after commit. Reconcile pending uploads abandoned by a failed or interrupted save and retired uploads whose cleanup dispatch failed. Check state under a lock before cleanup, and keep replaced files available for the active routing-cache lifetime so cached actions can finish lookup. When deleting a menu, record retirement before removing it and keep sufficient durable metadata for cleanup to finish. Preserve the old greeting relation and its legacy-path read until the runtime reads in Task 4 use the new prompt resolver.
- [x] Validate dialable numbers in the service. Check enabled and disabled records in the tenant for reserved numbers, including extensions, feature codes, call flows, other menus and their legacy aliases, and exact dialable destinations already claimed by a higher-priority routing contributor. The scanner guard is excluded because it matches user-agent signatures rather than destination numbers. Reserve a menu's legacy name against reuse by another menu in the same tenant. Report the conflicting type. Exercise the database constraint for simultaneous menu writes. The form exposes and validates the extension in Task 5.
- [x] Re-run the media and service tests and `tests/Feature/Observers/RoutingCacheObserverTest.php`. Commit the write and cleanup behavior.

An interrupted pending upload becomes eligible for cleanup after one hour. The scheduler scans for due prompt revisions every five minutes. A replaced or deleted revision stays available for the longer of the dialplan and contributor cache lifetimes. Menu-owned greetings still serve the current XML renderer while a private upload or shared recording takes their place in the new resolver. Retire these superseded legacy assets when Task 4 switches the readers.

### Task 3 — Define typed, tenant-safe destination actions

**Files**

New `app-modules/ivr-menus/src/Enums/IvrDestinationKind.php` and `app-modules/ivr-menus/src/Support/IvrDestinationRenderer.php`, `app/Services/DestinationResolver.php`, and the affected call-center and bridge runtime producers.

- [x] Add `IvrDestinationRendererTest.php` and extend `tests/Feature/Pbx/Services/PbxRoutingServicesTest.php`. Cover every kind, deleted/disabled and foreign-tenant targets, nested IVR validation, recording UUIDs versus separately selected host-approved sound paths, and an unavailable optional module. Assert that same-name queues and conference bridges from two tenants resolve to distinct runtime identities. Assert that a queue's resolved name exactly matches its `callcenter.conf` registration and ordinary dialplan route.
- [x] Run the tests and observe failures for missing typed rendering and the bare queue name.
- [x] Define `IvrDestinationKind` for extension, ring group, voicemail, conference, queue, external number, playback, a separate host-approved sound, submenu, and menu navigation. In `IvrDestinationRenderer::resolve(IvrDestinationKind $kind, string $identifier, int $tenantId): ?array`, produce an allowlisted FreeSWITCH application/data pair for executable targets and return null for invalid or unavailable targets. Resolve navigation and submenu entries explicitly. Reuse the tenant-scoped route resolver where its output matches the target's runtime contract. Catch expected stale-target lookup failures and log the menu or option ID and kind without the private destination data.
- [x] For IVR extension and ring-group bridges, resolve tenant-correct dial strings and preserve target eligibility. For voicemail, use the target tenant's correct local mailbox/domain binding. For external destinations, accept only validated phone numbers and use the tenant's normal outbound route and gateway rules.
- [x] Use UUID-based FreeSWITCH queue and conference-room identifiers wherever names can collide. Update the configuration renderer, normal callers, and resolver together for each changed identifier, including any queue membership or agent consumers found by the call-site audit. Preserve display names, profiles, and PIN behavior. Inventory any saved raw FreeSWITCH references that need a mapping, then cover the existing direct queue or conference route in the same change.
- [x] Re-run the renderer, routing, and affected module tests. Commit the matching configuration and consumers together.

The development database had one queue and one conference room, with no saved raw queue or conference references in the audited dialplan, IVR options, destinations, inbound routes, or feature codes. The Laravel agent and tier tables and the lab switch's tier list had no entries. The active monitors use UUID-based names to scope managed queues and rooms while showing their configured labels.

Before upgrading an appliance with custom FreeSWITCH references, inventory `callcenter` and `conference` action data and use `callcenter_config tier list` to record the current queue, agent, level, and position. Once calls have drained, reload the XML and map each old queue name to `queue_<queue UUID>@default`. Recreate manual tier assignments under the new queue identity with the existing agent, level, and position. Confirm tenant ownership before mapping a legacy queue name shared by multiple tenants. The Laravel tier schema already stores queue UUIDs. Typed routes retain their existing destination identifiers. Raw conference callers and controls use `bridge_<bridge UUID>` or `conference_<room UUID>` as the room name, with the configured profile and numeric PIN where applicable. Use the read-only audit queries in [Configure IVR menus](../ivr-menus.md#audit-raw-runtime-references-before-the-queue-and-conference-cutover) to find saved raw references before the reload. [FreeSWITCH call center and tier reference](https://developer.signalwire.com/freeswitch/applications/call-queues/) · [FreeSWITCH conference arguments](https://developer.signalwire.com/freeswitch/applications/conferencing/)

### Task 4 — Switch dialplan and scoped `ivr.conf` rendering together

**Files**

`app-modules/ivr-menus/src/Services/IvrMenuService.php`, `app/Http/Controllers/Api/XmlHandlerController.php`, `app/Services/Xml/SofiaConfigXmlBuilder.php`, `app/Services/DestinationResolver.php`, and `app-modules/call-flows/src/Services/CallFlowService.php`.

- [x] Write failing tests in `app-modules/ivr-menus/tests/IvrDialplanXmlTest.php`, `tests/Feature/Http/XmlHandlerFixtureTest.php`, `tests/Feature/Pbx/PbxXmlValidationTest.php`, and `tests/Feature/Pbx/DialplanDestinationIntegrationTest.php`. Test the captured GET and POST request data, known and mismatched context, two tenants with shared realm and identical menu names, nesting, disabled menus, stale targets, and absence of `${` in entry arguments. Assert that a known caller gets only its root and reachable same-tenant submenus. Assert other configuration keys retain their behavior.
- [x] Add XML assertions for the older named inbound route, numeric dialing, renumbering, literal option versus direct dial, invalid/timeout versus general exit, missing greeting, one-shot announcement, and a returning bridge. Assert the exact action order and transfer context. Cover `CallFlowService` in both tenant contexts for the transfer affected by this change.
- [x] Assert the rendered `max-failures`, `max-timeouts`, `greet-short`, `invalid-sound`, exit prompt, `ivr_menu_terminator`, and custom ringback values. Add an `ivr.conf` byte-equality check to `tests/Feature/Http/XmlHandlerFastPathTest.php` and `tests/Feature/Http/XmlHandlerOctaneParityTest.php`.
- [x] Run `./vendor/bin/pest app-modules/ivr-menus/tests/IvrDialplanXmlTest.php tests/Feature/Http/XmlHandlerFixtureTest.php tests/Feature/Pbx/PbxXmlValidationTest.php tests/Feature/Pbx/DialplanDestinationIntegrationTest.php` and observe the legacy output failures.
- [x] Render a stable `ivr_entry_<menu UUID>` entry plus exact matches for the assigned extension and pre-upgrade name alias. Quote legacy names as literal regex values before XML escaping. Resolve existing stored identifiers by UUID, then legacy name, then current name. Return `transfer ivr_entry_<uuid> XML <tenant internal context>` even when an upgraded menu has no number. Normalize the affected call-flow transfer to the correct tenant context. Verify the original name alias still works after renaming or renumbering the menu.
- [x] In the XML Handler, special-case only `ivr.conf` and resolve the requested root inside the tenant established by Task 0. Return its reachable enabled same-tenant submenus and bound traversal with a visited set. Return an empty valid configuration on unknown, disabled, mismatched, or unscoped requests. Add no cross-tenant fallback or switch-wide cache. Take account of the routing-cache revision for generated dialplan when an option, destination, recording, or prompt changes.
- [x] Build terminal entries and both retry-exhaustion hooks as a single transfer to a tenant-scoped action extension. Require a channel marker set by the owning IVR entry or an equivalent dialplan condition that proves the call entered this tenant's IVR. Each retry hook executes its menu's resolved destination, then falls back to that menu's general exit or hangup only when the retry destination is missing or stale. End cleanly when a terminal application returns. Normal native exit and one-shot announcements use the general exit once. A fallback transfer leaves the menu and owns the call's next action.
- [x] Allow return for playback and resolvable extension or ring-group bridges. Playback uses `menu-play-sound`. A bridge return action sets `hangup_after_bridge=false` and permits continuation for the supported busy/no-answer outcomes, bridges once, then transfers back to the option's source menu if the caller is still connected. Never chain two transfers in one extension. Submenu navigation uses native back/top actions and the return flag is unavailable for terminal destinations. A submenu with no effective entries plays once through its announcement entry.
- [x] Build direct dial from exact, eligible tenant extension numbers, excluding every enabled configured option digit, including a stale target's digit. A stale option must not fall through to direct dial. Target the tenant internal route. Use the length of the longest effective option or eligible number as the minimum `digit-len` and test shorter input at the inter-digit timeout. Keep numeric options and supported DTMF navigation keys consistent with FreeSWITCH's terminator setting. Escape and order all emitted values deterministically.
- [x] Use the same effective menu data in both generators. For an option-less menu with direct dial off, or a menu whose effective entries all disappeared, play the greeting once and run its exit or hangup without invoking `ivr`. Handle a missing or unreadable greeting deterministically with its configured exit or hangup. Retain an interactive menu's invalid and timeout retry controls once entries exist. Set presentation settings on entry without stacking the CID prefix on a return.
- [x] Re-run the XML, routing, and cache observer tests. Commit the runtime switch as one unit.

Direct-dial entries transfer to protected actions in the tenant's internal context. Those actions bridge to the verified account using its registration username and realm. The ordinary dialplan can use a different realm and can exclude short extension numbers. Existing raw DTMF actions need review and mapping to supported destinations. Superseded menu-owned greetings remain available for the routing-cache lifetime before cleanup.

An isolated local FreeSWITCH 1.11.4-dev instance selected `22` with `2200` also configured, collecting the shorter sequence after the configured one-second inter-digit wait. A direct call to the same protected action was rejected without the tenant IVR marker. Task 7 covers the deployed application and target build.

The focused routing and cache suite passed 262 tests. The XML hot-path smoke suite passed 271 tests. The module dependency and PHPDoc checks reported existing findings that also occur on the Task 3 baseline. The full feature suite is deferred until the remaining implementation tasks are complete.

### Task 5 — Expose menu, prompt, and option editing

**Files**

`app-modules/ivr-menus/src/Livewire/IvrMenusEdit.php`, `app-modules/ivr-menus/src/Livewire/Validation/IvrMenuValidation.php`, `app-modules/ivr-menus/resources/views/ivr-menus-edit.blade.php`, and module translations.

- [x] Add `tests/Feature/Pbx/Livewire/IvrMenusEditorTest.php` and `tests/Feature/Pbx/Livewire/IvrOptionsEditorTest.php`. Cover legacy hydration and numbering, collisions with extensions, feature codes, call flows, and menus, fallback validation, distinct prompt sources, omitted uploads, duplicate digit strings, absent or foreign targets, row removal and reordering, and which destinations support return. Reject a stale editor save when another administrator changed the options. Verify option-only saves trigger the appropriate routing invalidation after commit. Use the repository's `AdminSeeder` setup for panel actors.
- [x] Run the two files and confirm the new behavior fails.
- [x] Inspect existing peer forms and use their DaisyUI sizes, semantic colors, tooltip/error treatments and loading feedback. Add the extension, timeout/retry controls, direct-dial toggle, ringback preset including the `default` unset value and the approved custom tone stream, CID prefix, exit/invalid/timeout selectors, and repeatable option rows. Use the design's preset values for both ringback variables. Enforce destination-specific input rules, supported DTMF lengths, valid prompt sources, and digit uniqueness against the persisted owner. An entry greeting must be playable on new saves.
- [x] Offer an enabled recording from the current tenant when the module is available, a private audio upload, or a host-approved FreeSWITCH sound/path for each prompt. Show its current source and keep it when the replacement is omitted. Add matching `en`, `es`, and `fr` translations with the form.
- [x] Re-run both tests and `tests/Feature/Architecture/TranslationParityTest.php`. Commit the form and its translations together.

### Task 6 — Show extension and deletion state in the list

**Files**

`app-modules/ivr-menus/src/Livewire/IvrMenusList.php`, `app-modules/ivr-menus/resources/views/ivr-menus-list.blade.php`, and module translations.

- [x] Add `tests/Feature/Pbx/Livewire/IvrMenusListTest.php` covering the extension column, a visible label for upgraded menus awaiting a number, option count, and removal of a deleted menu from subsequent XML lookups. Confirm post-commit routing invalidation and scheduling of any required switch reload.
- [x] Run the test and see the new assertions fail.
- [x] Add the extension column and translated state using standard badges and loading feedback. Send reload work after commit only where needed for dependent switch configuration. A new IVR lookup must reflect the deletion through database state and routing invalidation.
- [x] Re-run the list and translation tests. Commit the list UI and its translations together.

### Task 7 — Prove the feature through live SIP calls

**Files**

`app/Console/Commands/PbxLoadTestSeedCommand.php`, `tests/Feature/Pbx/PbxLoadTestValidationTest.php`, new scenarios in `load-testing/tools/sipp/`, `load-testing/scripts/pbx-sipp-validate.sh`, and `docs/load-testing-guide.md`.

- [x] Follow the [harness guide](../../load-testing/README.md). Seed two separately owned fixtures, keeping the announcement on `2600` with no options and using `2601` for an interactive menu. Seed repeatably with the existing fixture ownership and reset rules. Assert both fixtures and option mappings in Pest.
- [x] Deliver negotiated DTMF to the interactive fixture. For the queue option, assert the exact queue-join event correlated to the tested call, or require an expected destination SIP leg to receive and answer its INVITE. Assert that the same scenario fails when the digit-to-target mapping is removed or wrong. Keep the announcement scenario's one-prompt and server hangup check separate.
- [x] Add a live functional IVR mode to the SIPp harness and document its setup, fixtures, verdicts, and artifacts. Preserve the existing standard comparison matrix as a separate benchmark contract and keep `-nostdin` for SIPp. Exercise shell and XML syntax checks before the lab run.
- [x] On the recorded lab build (`1.11.4-dev`, build `b791f28d01`; see the build provenance note in the live record), verify internal and inbound digit routing, a returning answered bridge and busy/no-answer path, literal precedence, direct dial, nested back/top, isolated same-name targets, voicemail, invalid and no-input fallbacks including a multi-word destination, general exit, a stale destination, and a pre-upgrade announcement route. Record destination-specific evidence and verify that a caller hangup during a bridge prevents re-entry.
- [x] Record the tested SHA, commands, switch version, case verdicts and log artifacts. A SIP response from the IVR itself establishes that the menu answered. A named destination verdict establishes that the option routed. Successful live verdicts are required before a parity claim or release.
- [x] Re-run `./vendor/bin/pest tests/Feature/Pbx/PbxLoadTestValidationTest.php`, run `bash -n load-testing/scripts/pbx-sipp-validate.sh`, and run `xmllint --noout` on all new scenarios. Commit the fixtures, harness, and guide.

[Live SIP verdicts and evidence](../ivr-live-verification.md)

### Task 8 — Document administrator impact and verify the change

**Files**

`docs/parity-comparison.md`, `CHANGELOG.md`, and the IVR administrator documentation referenced by the parity comparison.

- [x] Explain prompt reuse, dialable extensions, and the handling of upgraded menus and legacy aliases. Record `tpbx migrate` and any required operator mapping for previously raw IVR or named runtime destinations. Document in the parity row and changelog that a public IVR option can place a billable outbound call subject to the tenant's configured outbound rules. Base the parity row on live results and state the supported return behaviors precisely.
- [x] Run the focused verification gate on the completed implementation: `tpbx optimize:clear`, `./vendor/bin/pint --dirty`, the focused Pest files, `tpbx route:list --name=ivr-menus`, and `tpbx app:test --smoke`.
- [x] Run the full parallel suite once on the verification tree and record the result before tagging. The tree passed 3,763 tests with 25,948 assertions, two notices, one skip, and zero failures (506.97s, four processes). The tested commit is `59ae851`; the full record is in the release checklist.

```bash
tpbx optimize:clear
./vendor/bin/pint --dirty
./vendor/bin/pest app-modules/ivr-menus tests/Feature/Pbx tests/Feature/Http/XmlHandlerFixtureTest.php tests/Feature/Observers/RoutingCacheObserverTest.php tests/Feature/Architecture/TranslationParityTest.php
tpbx route:list --name=ivr-menus
tpbx app:test --smoke
./vendor/bin/pest tests/Browser/IvrMenusEditorBrowserTest.php
tpbx test --compact --parallel
```

- [x] Add and pass the panel browser journey in `tests/Browser/IvrMenusEditorBrowserTest.php`: create a menu with a host sound, assign a number to an upgraded menu, and delete through the confirmation modal. The test copies the checked-in `tests/Fixtures/audio/ivr-test-prompt.wav` into the sounds directory and skips when that directory is not writable.
- [x] Verify the three existing authorized IVR panel routes, check the recorded live verdicts from Task 7, and commit the evidence-backed documentation. Use the [release checklist](../release-checklist.md) when the change ships.

**Verification results**

The single full parallel run used `2710892` with the new panel route authorization test. It recorded 3,751 passes, eight failures, and one skip. The follow-up fixes addressed all eight failed checks. The focused run on `f1e2ad4` with the route test passed 337 tests, including those checks. The XML hot-path smoke run passed 271 tests. All three panel routes passed their HTTP authorization checks, and the Task 7 live verdicts were rechecked. The expanded focused suite passed: 26 module tests / 187 assertions, 27 Livewire / 194, 3 XML fixture / 43, 2 observer / 8, 2 `PbxXmlValidationTest` / 17, 1 `DialplanDestinationIntegrationTest` / 11, 8 fast-path / 19, and 7 Octane parity / 39. The `tests/Browser/IvrMenusEditorBrowserTest.php` journey passed with 1 test / 23 assertions.

The release gate is green on the verification tree: 3,763 passed, 25,948 assertions, two notices, one skip, zero failures (506.97s, four processes). The tested commit is `59ae851`. On 2026-12-14 the maintainer explicitly accepted the `1.11.4-dev` live evidence for the v5.5.0 IVR parity claim. The `1.11.5-release` re-run remains future verification, not a release blocker. The `v5.5.0` tag points at the acceptance-record commit, whose code tree is `59ae851`.

## Open verification gaps

- **Build provenance (accepted 2026-12-14):** the live matrix ran on FreeSWITCH `1.11.4-dev` while Task 0 captured the request shape on `1.11.5-release`. The maintainer explicitly accepted the `1.11.4-dev` evidence for the v5.5.0 parity claim; a `1.11.5-release` re-run remains future verification. (`accepted`)
- **Live coverage:** the matrix does not yet contain a returning-playback row or a multi-attempt retry-counter case. The prompt-slot and retry attributes are covered at the XML level; add the live rows in the next verification run. (`P2`, post-release)
