# Single User Table and Single Guard Design

**Date** 2026-12-11

**Status** Design decisions recorded for `6.0.0`. See the [Decision log](#decision-log). Amended 2026-12-13: the guard naming rationale is recorded under [Guard naming](#guard-naming-panel), and the middleware, broadcasting, environment, and morph-map reconciliation is integrated below.

## Intent

TallPBX authenticates two principal types through two session guards and two tables: `admin` against `admins`, and `web` against `users`. Both models carry the same credential fields, the same profile columns, the same group and permission engine, and the same panel.

This change adopts one `users` table, one session guard, one group pivot, and one authorization path. The `admin` guard and the `admins` table are retired. Existing administrators keep their accounts, group assignments, and audit history through a migrating upgrade.

SlingPBX `1.x` (branch head `6e2d7f5`) already uses this shape. It is cited here as an implementation reference only. The decision rests on TallPBX's own principal model, its unified panel, and the security properties described below; parity with SlingPBX is not a rationale and would not justify the change on its own.

Out of scope: registration policy, SSO and LDAP, the tenant model itself, and how tenant membership is granted. The release introduces no second role system — `admin.*` permissions and system groups remain the authorization vocabulary.

## Current model

- Guards and providers: [`config/auth.php`](../../config/auth.php#L15-L37) defines `admin` → `Admin` and `web` → `User`, plus a password broker for each.
- Login is already unified in behaviour. Both `/panel/login` and `/panel/login/tenant` render the same view, and [`PanelLoginService`](../../app/Services/PanelLoginService.php#L41-L68) tries the admin guard first, then the web guard.
- Impersonation keeps both guards authenticated at once: the supervisor stays logged in on `admin` while `web` becomes the target ([`ImpersonationService`](../../app/Services/ImpersonationService.php#L101-L103)).
- Middleware, the actor resolver, broadcasting, tests, and the audit services all branch on which guard answered ([`AuthPanelMiddleware`](../../app/Http/Middleware/AuthPanelMiddleware.php#L32-L90), [`PanelActor`](../../app/Support/PanelActor.php#L29-L50)).
- Five foreign keys reference `admins`: `impersonation_logs.admin_id`, `admin_group.admin_id`, `security_audit_logs.admin_id`, `security_bans.unbanned_by_admin_id`, and `certificate_audit_logs.admin_id`.
- Scale of the change: 136 PHP files reference `App\Models\Admin`, with 281 `Admin::` calls; 69 `Auth::guard('admin')` calls across 32 files; 91 admin-guard references including route middleware and Blade; 47 of 212 test files reference the model. The change also touches 27 `Auth::guard('web')` call sites and 12 `auth()->guard('admin')` calls in the layout components, the `AUTH_GUARD` and `SESSION_COOKIE` environment keys, both guard lists in [`routes/channels.php`](../../routes/channels.php), and the middleware aliases in [`bootstrap/app.php`](../../bootstrap/app.php).

## Findings that motivate the change

1. **Two identities share one session.** During impersonation the higher-privileged administrator remains authenticated while the application acts as the lower-privileged user. Every authorization site must decide which identity is authoritative, and the decision is easy to get wrong.
2. **Guard-first checks can bypass impersonation scoping.** Before D5, [`MediaAssetAuthorizationService`](../../app-modules/file-stores/src/Services/MediaAssetAuthorizationService.php) read the `admin` guard first. During impersonation, this selected the supervising administrator and skipped the tenant-membership check. The standalone D5 patch corrects media authorization on 5.x before the guard merge. Other guard-based permission and audit decisions across the panel still need review during the merge.
3. **The duplication is structural, not incidental.** Two models reimplement `getPermissionNames()`, `hasPermission()`, `isSuperAdmin()`, `preferredLocale()`, casts, and factories. Profile, theme, and display components branch on `instanceof Admin` only to choose a table or a resolver.
4. **Some dual-guard code is already dead or inconsistent.** The `admin` middleware alias is unused, the admin password broker has no flow, and the testing bridge must sign out the opposite guard so a previous identity cannot leak into the next request.

## Chosen approach

One `users` table, one session guard, one group pivot.

| Concern | Target |
| --- | --- |
| Table | `users` only; `admins` and `admin_group` become inert legacy tables |
| Discriminator | `users.account_type` string(20), default `tenant`, indexed, cast to an enum |
| Guard | One `panel` session guard using the `users` provider (see [Guard naming](#guard-naming-panel)) |
| Login | One `/panel/login`; generic failures, throttle, disabled-account rejection |
| Groups | One `group_user` pivot for administrators and tenant users |
| System vs tenant groups | `groups.tenant_id IS NULL` identifies system groups |
| Tenant membership | `tenant_user` unchanged |
| Actor | `PanelActor` is the single resolver of who is acting |

SlingPBX `1.x` is a useful implementation reference — `models/user.go` (`AccountType`, `IsAdmin()`), `models/rbac.go` (one `group_user`), `tenancy/context.go` (fail-closed tenant resolution), `policies/panel.go` (`IsSystemAdmin`, `HasPermission`), and the `account_type` migration — but the shape is chosen for the reasons in [Discriminator decision](#discriminator-decision), not for parity.

### Guard naming: `panel`

The single session guard is named `panel`, not `web` and not `portal`. The name is part of the design because Laravel exposes it in session state and because every developer, test, and custom module reads it.

- **Clarity.** In 5.x, `web` means *tenant user*, because the `admin` guard answered first for administrators. After the merge, a guard called `web` would silently mean "the only guard, administrators included", while 27 call sites and every custom module still read it as the tenant guard. `panel` names the context the guard protects — the panel session — rather than the transport.
- **Consistency.** `panel` already names the surface and its actors: the `/panel` route prefix, `panel.*` route names, [`AuthPanelMiddleware`](../../app/Http/Middleware/AuthPanelMiddleware.php), [`PanelActor`](../../app/Support/PanelActor.php), [`PanelLoginService`](../../app/Services/PanelLoginService.php), and `EnforcePanelLivewireActionPermissions`. The guard joins that vocabulary instead of adding a fifth name for the same concept.
- **Disambiguation.** `portal` is already a load-bearing term for the tenant-facing product: the tenant module's manifest declares *Tenant Portal* ("Tenant-facing portal shell") in [`module.json`](../../app-modules/tenant/module.json), [`MenuService`](../../app/Services/MenuService.php) distinguishes admin and portal layouts, and [`ImpersonationException::notPortalUser()`](../../app/Exceptions/ImpersonationException.php) plus the panel tests use "portal" for the tenant side. Naming the unified guard `portal` would make the term mean both "every panel session" and "the tenant side" — the exact ambiguity this design removes. The guard is also separate from the `web` middleware group, which keeps its name and has nothing to do with the guard.
- **Cutover.** Laravel derives the session login key (`login_{guard}_{sha1}`) and the remember-me cookie name (`remember_{guard}_{sha1}`) from the guard name. The rename therefore invalidates every 5.x session and remember-me cookie structurally, without rotating `APP_KEY` (which would invalidate encrypted FreeSWITCH credentials). This is the mechanism D6 relies on.
- The choice is not parity-driven. SlingPBX uses a single guard, but its name and framework differ, so parity neither requires nor supplies this name.

The operational consequences are recorded in [Forced re-authentication](#forced-re-authentication) and [Compatibility and rule reconciliation](#compatibility-and-rule-reconciliation).

### Related security patch (D5)

The `MediaAssetAuthorizationService` correction ships as a standalone patch on the two-guard release before this merge. Every panel request that serves the asset must authorize the effective actor through `PanelActor` before serving bytes, using the permission required by the asset category.

- A tenant actor, including an impersonated user, may access an asset only when its tenant matches the active tenant, the tenant is enabled, and the actor currently belongs to it. Resolve the active tenant server-side. Membership in the asset's tenant alone is insufficient.
- Deny when the actor is unavailable, the active tenant is missing, disabled, or foreign to the actor, or the category permission is absent. An impersonated request uses the target's permissions and tenant context throughout.
- A real system administrator retains cross-tenant access with the required category permission.
- Regression tests cover an allowed asset in the active tenant, denial for another assigned tenant and an unassigned tenant, missing and disabled tenant context, a removed membership, an invalid impersonation supervisor, and missing category permission. Exercise ordinary tenant, impersonated, and real administrator requests through both the stream and download HTTP routes. Assert that denied requests return no asset bytes.

## Identity and permissions

### `account_type` contract

- Backed enum `AccountType` with `Admin` and `Tenant` cases; stored as `varchar(20)` with an index.
- **Never in `$fillable`.** The migration sets the type when copying administrators. Runtime writes that set the administrator type are limited to explicit administrator provisioning and account creation. Existing accounts keep their type.
- Registration, profile edit, tenant-user CRUD, and Livewire public properties must never accept it.
- Administrator privilege is read from this column only. It is never inferred from tenant absence, group membership, or a missing tenant context.
- **Mutually exclusive.** An administrator account holds no tenant memberships; a tenant account holds no administrator privilege. A human who needs both keeps a tenant account, or an administrator reaches the tenant through audited impersonation. This is the recorded D3 decision.

### Account management boundary

- Scope account lists, lookups, and target validation to the expected type. Tenant-account workflows, including edit, password changes, deletion, tenant ownership and membership, and account-side group assignment, accept only tenant accounts. Administrator management and credential recovery accept only administrator accounts. Administrator group assignment accepts only system groups.
- Enforce the target type in server-side services and actions before any write, including when a target is resolved again on a Livewire save or delete. Apply the same rule when assigning members from the tenant or group side. The discriminator's mass-assignment protection covers writes to the type field. The lookup and service checks protect existing accounts.
- Preserve the current Super Administrator edit and assignment restrictions, the last Super Administrator deletion guard, and administrator self-disable and self-delete protections. Verify these restrictions through the normal account management entry points and direct service calls.

### Permission loading

- **Administrator:** permissions from system groups (`groups.tenant_id IS NULL`), with the existing Super Administrators shortcut returning every registered permission.
- **Tenant user:** permissions from system groups and from groups scoped to the active tenant, always excluding `admin.*`. A tenant user with no active tenant receives no permissions, preserving current behaviour.
- **Denial is unconditional.** A tenant account never receives an `admin.*` ability, even if a malformed or compromised group assignment contains one. The existing filter in [`User::getPermissionNames()`](../../app/Models/User.php#L96-L123) becomes the single implementation and is driven by `account_type`, not by the tenant requirement.
- **System surfaces require both.** Routes that must never be tenant-reachable check `isAdmin()` in addition to the `admin.*` permission, so a permission mistake alone cannot expose a system-only surface.

### Discriminator decision

The discriminator was decided on TallPBX's requirements, not on SlingPBX parity. Four models were considered:

| Model | Meaning | Outcome |
| --- | --- | --- |
| **A — Hard separation** | One account is either an administrator or a tenant user. | **Selected.** |
| **B′ — One account, admin-wins** | An account may hold both; administrator privilege always wins and tenant memberships stay dormant until demotion. | Rejected for now. |
| **C — Mode-aware dual role** | An account switches between system and tenant scope inside a session. | Rejected. |
| **D — Pure group grants** | No discriminator column; administrator means membership in a protected system group. | Rejected. |

Peer practice is split and does not settle the question:

- **FreePBX** keeps one `userman_users` record and grants administration through per-user and per-group `pbx_login` and `pbx_admin` settings, so the same user can be a UCP user and an administrator.
- **FusionPBX** keeps one `v_users` record per domain, treats `superadmin` as a group, and grants cross-domain access through permissions such as `domain_select` and `user_all`. No impersonation feature was found.
- **WHMCS** separates staff administrators from customer users and client accounts, and bridges the two with "Login as Client" impersonation.

A is selected for four TallPBX-specific reasons:

1. **The unified panel has no mode.** Both principals share one route tree and layout. Hard separation preserves "one hat per session" without adding a mode to permissions, scoping, audit, and UI — the cost that makes model C the riskiest option.
2. **No dual-role requirement exists.** Nothing in the product currently needs one human to be both a system administrator and a tenant member. B′ and C solve a problem that has not been stated, and YAGNI applies.
3. **The invariant stays hard.** "A tenant account never receives administrator privilege" is a non-fillable column check, not a rule over mutable group data (D) or a mode-dependent rule (B′/C).
4. **The choice is reversible.** Moving from A to B′ later is additive: allow tenant memberships on administrator accounts and define admin-wins. Moving from B′ to A requires splitting accounts, which is the harder direction.

A is reopened if a concrete requirement appears for one login that is both a system administrator and a tenant member. In that case B′ is the preferred replacement, not C.

## Actor resolution and impersonation

- `PanelActor::resolve(): ?User` is the sole resolver for authorization, including Livewire, policies, and private channels. For an ordinary session it returns the enabled authenticated user. During impersonation it returns the enabled tenant target only while the authenticated principal matches the stored target ID and the original supervisor still exists, is enabled, is an administrator, and holds `admin.impersonate`. Invalid impersonation state resolves to `null` for ordinary requests, with no fallback to a supervisor identity.
- Private channel authorization follows the same guard. Both definitions in [`routes/channels.php`](../../routes/channels.php) currently pass `['guards' => ['web', 'admin']]`; they must pass `['guards' => ['panel']]`, or omit the option and rely on the default guard. Update the `security.alerts` comment, which documents the web-guard-first behaviour, and verify that an impersonated session authorizes the tenant telephony channel through the target account while a real administrator still reaches the global channel.
- `isAdmin()` requires an effective administrator actor. During impersonation, authorization and tenant scoping use the target account.
- Start requires an authorized administrator outside an impersonation session and an enabled tenant target with at least one enabled tenant membership. If the target is ineligible, reject the request before changing the administrator session and tell the administrator why impersonation could not start. Start selects the target's first enabled tenant and binds the target ID, supervisor's unified user ID, start time, and identity snapshots in server-side session state under a new versioned key.
- Start and stop replace the guard principal, regenerate the session ID and CSRF token, clear the shared remember-me cookie and any queued replacement, and sign in the replacement principal without remember-me. Clear the prior tenant selection on both transitions.
- Use a CSRF-protected stop action that remains reachable with valid current-format session state when the target loses membership, is disabled, or is deleted. Restore the supervisor only when the current session still belongs to that impersonation and the supervisor passes the same eligibility checks as above. A deleted target may leave the guard without a model, so the stop action checks the session's stored guard principal ID against the bound target ID. Invalid or mismatched state or an ineligible supervisor ends the session and requires a fresh login. Logout clears the impersonation state and ends the session without restoring the supervisor.
- Impersonation logs record the supervisor in `admin_user_id`, the target in `target_user_id`, and the session-start snapshots in `admin_name` and `user_email`. Record stop for a session bound to the stored target even when either account has been deleted. Use a null foreign key for the missing account and retain its snapshot. Security and certificate audit rows recorded during impersonation attribute the action to the supervisor. Audit attribution supplies no authorization privileges.

## Tenant scoping

- An administrator without a selected tenant operates system-wide; no tenant context is required.
- A tenant account requires an enabled membership. Missing, disabled, or foreign tenant context fails closed with `403`.
- The tenant mutation guard continues to treat impersonation sessions as tenant-scoped and exempts only real administrators.
- The tenant-domain login rule is unchanged: logging in on a tenant host selects that tenant when the account belongs to it.

## Schema and upgrade path

### Additive references

`MigrationSafetyGuard` rejects the `ALTER TABLE … DROP FOREIGN KEY` SQL generated by Laravel on the protected database. Add new foreign keys to `users.id` alongside the old columns and constraints. After cutover, application code reads and writes the new columns. [Migration guard](../../app/Support/MigrationSafetyGuard.php#L429)

| Table | Legacy column | Unified column | Delete rule |
| --- | --- | --- | --- |
| `impersonation_logs` | `admin_id` | `admin_user_id` | Set null |
| `impersonation_logs` | `user_id` | `target_user_id` | Set null |
| `security_audit_logs` | `admin_id` | `admin_user_id` | Set null |
| `security_bans` | `unbanned_by_admin_id` | `unbanned_by_user_id` | Set null |
| `certificate_audit_logs` | `admin_id` | `admin_user_id` | Set null |

Make both legacy impersonation references nullable and retain their constraints. After validating the copied references for a batch, clear both legacy columns in the same transaction so the old cascading constraints cannot delete migrated logs. New rows leave both legacy columns empty. Add the corresponding index for the new security audit actor column. Keep `admins` and `admin_group` inert under D2. The `admin_group.admin_id` constraint continues to reference `admins.id`. Fresh 6.0 installs create empty legacy tables through the existing baseline migrations and apply the same additive schema.

### Cutover and data migration

1. Use a dedicated 5.x-to-6.0 cutover and acquire an exclusive upgrade lock before quiescing the application. Quiesce panel traffic and stop producers of affected work, including scheduled jobs. Let queued and in-flight work that carries legacy identity references or depends on the old schema finish on 5.x before taking the backup. If such work cannot finish, abort before migration. This includes backup restore operations and retries because the restore runner resolves a persisted legacy administrator ID. Preserve completed requester snapshots as historical records. Stop workers before migration and resume them only after cutover validation. Verify a restorable pre-upgrade backup and check for duplicate emails under the destination table's uniqueness rules before changing the database. Abort with the conflicting addresses for operator resolution. The normal Git updater must direct operators to this cutover before switching a 5.x installation to 6.0.
2. Add `users.account_type` and its index. Create a durable mapping keyed by old administrator ID with a unique unified user ID. Copy administrator rows with new database-assigned IDs, preserving password hashes, profile data, timestamps and enabled state. Leave `email_verified_at` null for copied administrators because 5.x recorded no verification for them. Commit each account copy and its mapping together. Preserve existing tenant user IDs and use the recorded map on retry.
3. Copy administrator group memberships to `group_user` idempotently, preserving assignments and pivot timestamps. Add and backfill the new administrator references using the mapping. Copy impersonation target IDs unchanged into `target_user_id`. Preserve existing snapshots and leave missing historical snapshots null. Verify both copies before clearing the legacy impersonation references. On retry, treat rows with cleared legacy references as already migrated. Keep null audit actors null and stop on an unmappable non-null actor.
4. For each administrator notification with type `App\Models\Admin` or `admin`, update **both** `notifiable_type` to `user` and `notifiable_id` to the mapped user ID in the same database update. Select rows by their legacy type so retries never remap converted notifications. Preserve tenant notifications and stop on an administrator notification whose owner is unmappable. The conversion target `'user'` is already defined in [`AppServiceProvider`](../../app/Providers/AppServiceProvider.php)'s enforced morph map; remove the legacy `'admin' => Admin::class` entry in the same release. Leaving it would resolve any missed row to a removed class, so verify after conversion that no `notifiable_type = 'admin'` rows remain.
5. Verify the copied accounts, groups, and notification owners against the legacy data and mapping while writes are still quiesced. Confirm actor-reference backfill checks passed before legacy impersonation references were cleared, and verify that no impersonation rows still use the legacy columns. Verify the session cutover and exercise sign-in and tenant scoping before reopening affected traffic and resuming writers. Retain the mapping for later module reconciliation and recovery evidence.

Record completion per stage. MariaDB commits schema changes independently of the surrounding data transaction. On retry, verify the actual schema and constraints before applying each pending change, including when a change committed just before its checkpoint was recorded. Resume with the same mapping and repeatable writes. Keep traffic quiesced until validation succeeds.

### Module-owned schema

Run the actor-reference upgrade for existing Security and Certificates tables even when the owning module is disabled. Check the actual schema and reconcile installed tables independently of provider registration. If a table has never been installed, its first installation or enablement must run the owning module's schema migrations and establish the unified references before the module can serve routes, start workers, or write audit rows. Fail activation if that reconciliation fails. Fresh installs and later activation converge on the same constraints and column nullability.

### Forced re-authentication

Before reopening panel traffic, configure only the `panel` session guard and switch Laravel to a new session cookie name through `SESSION_COOKIE`. Laravel uses the guard name in both its session login key and its remember-me cookie name, so the rename described in [Guard naming](#guard-naming-panel) is the primary cutover mechanism; the new `SESSION_COOKIE` value is defence in depth and discards the old session cookie outright.

Change the `env('AUTH_GUARD', ...)` fallback in [`config/auth.php`](../../config/auth.php) to `panel` and remove the `AUTH_GUARD` override from the environment, or set it to `panel`. A surviving `AUTH_GUARD=web` — or an unset key with the old `web` fallback — resolves to a guard that no longer exists and fails the first `auth()` call. Update the `AUTH_GUARD` and `SESSION_COOKIE` entries in [`docs/env-reference.md`](../env-reference.md). `.env.example` does not define `SESSION_COOKIE` today, so add it if the new value must be explicit rather than derived from `APP_NAME`. The installer writes neither key, so update the deployment templates rather than expecting an installer change.

Clear every account's `remember_token` during cutover. The renamed cookie already makes old tokens unreachable; clearing them removes the replay surface entirely.

Use only the versioned impersonation session key and initialize tenant selection after sign-in. Existing session records may expire normally. Every panel account signs in again, and in-flight 5.x impersonation ends at cutover.

### Rollback

Before the first database mutation, abort and reopen on 5.x. Once migration writes begin, keep the application quiesced and resume the failed stage in place after correcting its cause. To return to 5.x after that point, restore the verified pre-upgrade backup with the matching 5.x code and dependencies, and invalidate authentication state before reopening. Changes made after the backup require separate reconciliation if they must be preserved. Legacy tables and the mapping support verification and forward recovery. The cutover has no supported `down()` reversal, and the updater's code-only rollback cannot restore a usable 5.x appliance after a partial migration.

## Options considered

| Approach | Trade-off |
| --- | --- |
| Status quo plus targeted hardening | Lowest risk; keeps two identities and leaves the guard-order failure class in place. |
| One table, two guards | Removes duplicate columns and factories, but keeps dual session state and every guard branch. No security gain. |
| One table, one guard (proposed) | Removes the ambiguity class and the duplication. Moves the boundary into a protected discriminator that must be enforced and tested. |

Peer practice is split. FreePBX and FusionPBX keep one user record and grant administrator rights as a group or user attribute; WHMCS keeps staff and customer identities separate and bridges them with impersonation. Neither pattern is universally correct. TallPBX shares credentials, profile, lifecycle, and UI across both principals, so the real boundary is the `admin.*` permission namespace plus policies. The merge trades one layer of physical separation for a single, testable authorization path; the [Discriminator decision](#discriminator-decision) records why the hard-separation variant was chosen over the dual-role variants.

## Security invariants

1. `account_type` is never mass assignable and is written only through explicit provisioning or administrator-account management.
2. Administrator privilege is never inferred from tenant absence or group state alone.
3. A tenant account never receives an `admin.*` ability, regardless of database state.
4. `PanelActor` is the only actor resolver; module code does not authorize by reading a guard directly.
5. Impersonation uses the tenant actor for scoping, authorization, and media access. Audit entries covered by D4 identify the supervising administrator.
6. Missing or disabled tenant context fails closed.
7. System-only surfaces require `isAdmin()` as well as the permission.
8. Account management validates the type of the target account on every mutation. Tenant assignment and ownership require a tenant account.
9. Legacy credentials and impersonation state cannot authenticate or restore an identity in the unified guard.
10. Each invariant above has a Pest test that fails if it is broken.

## Compatibility and rule reconciliation

- **D1 is recorded: clean break in `6.0.0`.** `App\Models\Admin` is removed with no compatibility shim. A `custom-modules/` package that type-hints or queries it must migrate; the release notes list this as a breaking change.
- The `admin.can` middleware alias is retained. It already means "panel permission", and renaming it would break every module route and every custom module. Register `panel.can` as an additional alias for [`AdminAuthorize`](../../app/Http/Middleware/AdminAuthorize.php) in `6.0.0`, document it as the preferred name for new code, and keep `admin.can` as a deprecated alias for the rest of the 6.x series.
- The guard-specific `admin` alias ([`AdminMiddleware`](../../app/Http/Middleware/AdminMiddleware.php), unused) and `admin.guest` alias ([`RedirectIfAdmin`](../../app/Http/Middleware/RedirectIfAdmin.php), which checks both guards) are removed with the guards they serve. `RedirectIfAdmin` becomes obsolete because the single panel guard answers `check()` directly.
- The custom `auth.panel` alias ([`AuthPanelMiddleware`](../../app/Http/Middleware/AuthPanelMiddleware.php)) is retained, because renaming it would break every module route and custom module for the same reason as `admin.can`. With a guard named `panel`, the framework's `auth:panel` middleware also becomes valid and resolves a different class (`Authenticate`) with different behaviour. Route files must use `auth.panel` only, and an architecture test must assert that `auth:panel` never appears in a route file, so a one-character typo cannot silently bypass impersonation and tenant resolution.
- `AUTH_GUARD` is removed from the environment or set to `panel`, and `SESSION_COOKIE` changes for the cutover. See [Forced re-authentication](#forced-re-authentication).
- `/panel/login/tenant` remains as a redirect to `/panel/login` for one release.
- The admin password broker is removed; the tenant reset flow remains. Extending reset to administrator accounts is a separate decision.
- [`.agents/skills/tallpbx-custom/SKILL.md`](../../.agents/skills/tallpbx-custom/SKILL.md#L865) currently says "Preserve the separate `admin` and `web` guards. Do not merge them into a single model or guard." That guidance, the Auth & Tenancy section above it, and the `AGENTS.md` references must be rewritten in the same change, or future agents will treat this design as a regression.
- [`docs/multi-tenancy.md`](../multi-tenancy.md) describes administrators and impersonation and must be reviewed for accuracy after the change.

## Verification and release

- **Migration tests:** use overlapping legacy administrator and tenant IDs. Verify duplicate-email preflight leaves the database untouched, copied accounts keep their credentials and groups, all actor references point to the correct unified IDs, and nullable audit actors stay null. Verify notifications using either legacy type resolve to the mapped administrator and existing tenant notifications retain their owner. Verify that deleting either impersonation participant clears only its unified reference and keeps the row and snapshots, including for logs migrated from 5.x.
- **MariaDB upgrade rehearsal:** run with the production migration guard enabled. Inject interruptions after schema creation, after committing account copies and mappings, and during reference backfill. Resume each attempt and verify stable IDs, correct ownership and no duplicated accounts or group memberships. Rehearse restoring the pre-upgrade backup and matching 5.x code. Cover fresh install, disabled modules with existing tables, and modules first installed or enabled after cutover. Verify unresolved legacy queued work blocks cutover before database writes and completed restore requester snapshots remain readable.
- **Authentication matrix:** cover administrator and tenant login, generic failures, throttling, disabled accounts, and secret-free shared props. Replay legacy sessions and remember-me cookies from administrators, tenants, and in-flight impersonations. None may authenticate to 6.0 or restore a supervisor through stop.
- **Guard and alias cutover:** verify `AUTH_GUARD` is absent or `panel`, `auth()->check()` resolves the `panel` guard, and a 5.x `remember_web_*` cookie is rejected. Verify `panel.can` and `admin.can` both resolve to `AdminAuthorize`, while `admin` and `admin.guest` no longer resolve. Verify every panel route uses `auth.panel` and no route file contains `auth:panel`. Verify both private channels authorize for a real administrator, a tenant user, and an impersonated tenant, and deny a cross-tenant tenant user. Assert the morph map has no `admin` alias and no `notifiable_type = 'admin'` rows remain.
- **Account management and permissions:** reject writes to `account_type` through registration, profile changes, CRUD, and forged Livewire requests. Reject attempts to edit passwords, change groups, assign tenancy or tenant ownership, or delete through workflows for the other account type. Verify Super Administrator safeguards, the `admin.*` denial for tenant accounts with system groups, and tenant-only lookup for both password-reset stages.
- **Impersonation:** cover session and CSRF rotation, clearing a pre-existing remember-me cookie, target ID mismatch, supervisor permission revocation, and target or supervisor disablement and deletion. Verify start rejects ineligible targets without changing the session. Verify stop recovery and its audit row when an account is deleted, logout without restoration, tenant scoping on list, edit, and media paths, and supervisor audit attribution. D5 runs its own regression cases on 5.x before the merge.
- **Regression:** targeted suites per phase, then the full Pest suite with `--parallel`, then the browser smoke suite once before the release commit.
- **Release documentation:** record the dedicated database cutover, backup and recovery procedure, forced re-authentication for all panel accounts, and termination of in-flight impersonation. `CHANGELOG.md` and `RELEASE-NOTES.md` follow the project rules.

## Decision log

| ID | Decision | Recorded outcome | Rationale |
| --- | --- | --- | --- |
| D1 | Release shape | **Clean break in `6.0.0`; no `Admin` shim.** | Avoids maintaining a second ambiguous model; the custom-module break is explicit in a major release. |
| D2 | Legacy tables | **Leave `admins` and `admin_group` inert.** | Matches the `source_ref` precedent and preserves the original data for migration verification. Returning to 5.x after migration writes begin requires the pre-upgrade backup. |
| D3 | Discriminator | **`account_type` enum with hard separation.** | Unified panel, no dual-role requirement, a hard non-fillable invariant, and a reversible direction. Parity was explicitly rejected as a rationale; see [Discriminator decision](#discriminator-decision). |
| D4 | Audit identity during impersonation | **Original administrator.** | Preserves supervisor accountability; the target is already recorded in `impersonation_logs`. |
| D5 | Media authorization fix | **Independent security patch before the merge.** | `MediaAssetAuthorizationService` must enforce the effective actor's category permission and active enabled tenant. The patch and its regression tests can ship on 5.x. |
| D6 | Session cutover (I1–I2) | **Use `panel` and require fresh sign-in for all users.** | The release can end 5.x sessions and impersonation. New Laravel session and remember-me identifiers provide the cutover boundary. |
| D7 | Impersonation retention (I3, I5) | **Keep the log and its snapshots after either account is deleted.** | Nullable unified references preserve history and allow recovery to record stop when an account is missing. |
| D8 | Start eligibility (I4) | **Require an enabled tenant target with an enabled tenant membership.** | The new session must have a valid tenant context at start. |
| D9 | Fresh installs (I6) | **Create empty legacy tables through the existing baseline.** | Fresh installs and upgrades run the same additive migrations. |
| D10 | Email verification (I7) | **Leave copied administrators’ `email_verified_at` null.** | 5.x recorded no verification for administrator email addresses. |
| D11 | Guard name | **`panel`, not `web` or `portal`.** | `web` was the tenant guard; `portal` is the established name for the tenant-facing product; `panel` matches the route prefix, middleware, and actor vocabulary. The rename also changes the session key and remember-me cookie, which is the D6 cutover boundary. See [Guard naming](#guard-naming-panel). |

### Confirmed implementation defaults

These do not change the security model; they are recorded so the implementation plan does not re-open them. Both were confirmed on 2026-12-11:

- **Administrator password reset stays out of scope for `6.0.0`.** The tenant email-reset flow remains, but it must resolve only `account_type = tenant` accounts; administrator recovery continues through `tpbx admin:credentials` (`admin:password`, `admin:user`). Adding an email-based reset for administrators is a separate security decision.
- **`AccountType` lives at `App\Enums\AccountType`.** There is no root enum directory today; module enums live in `Modules\{Module}\Enums`, so a root-level `App\Enums` namespace matches the domain-local pattern.
