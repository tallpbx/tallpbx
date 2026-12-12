# Single User Table and Single Guard Design

**Date** 2026-12-11

**Status** Design review — target release `6.0.0`; D1–D5 recorded in the [Decision log](#decision-log); seven implementation-shaping investigations remain open in [Open design investigations](#open-design-investigations)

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
- Scale of the change: 136 PHP files reference `App\Models\Admin`, with 281 `Admin::` calls; 69 `Auth::guard('admin')` calls across 32 files; 91 admin-guard references including route middleware and Blade; 47 of 212 test files reference the model.

## Findings that motivate the change

1. **Two identities share one session.** During impersonation the higher-privileged administrator remains authenticated while the application acts as the lower-privileged user. Every authorization site must decide which identity is authoritative, and the decision is easy to get wrong.
2. **Guard-first checks already bypass impersonation scoping.** [`MediaAssetAuthorizationService`](../../app-modules/file-stores/src/Services/MediaAssetAuthorizationService.php#L46-L63) reads the `admin` guard first, so an impersonation session resolves the supervising administrator, takes the admin branch, and skips the tenant-membership check. Asset UUIDs limit practical exposure, but the behaviour contradicts the documented invariant that impersonation is tenant-user mode. Dozens of module call sites across the panel make comparable guard-based permission or audit decisions. The correction ships as an independent security patch before this merge (D5).
3. **The duplication is structural, not incidental.** Two models reimplement `getPermissionNames()`, `hasPermission()`, `isSuperAdmin()`, `preferredLocale()`, casts, and factories. Profile, theme, and display components branch on `instanceof Admin` only to choose a table or a resolver.
4. **Some dual-guard code is already dead or inconsistent.** The `admin` middleware alias is unused, the admin password broker has no flow, and the testing bridge must sign out the opposite guard so a previous identity cannot leak into the next request.

## Chosen approach

One `users` table, one session guard, one group pivot.

| Concern | Target |
| --- | --- |
| Table | `users` only; `admins` and `admin_group` become inert legacy tables |
| Discriminator | `users.account_type` string(20), default `tenant`, indexed, cast to an enum |
| Guard | One session guard using the `users` provider; the guard name is under investigation (I1) |
| Login | One `/panel/login`; generic failures, throttle, disabled-account rejection |
| Groups | One `group_user` pivot for administrators and tenant users |
| System vs tenant groups | `groups.tenant_id IS NULL` identifies system groups |
| Tenant membership | `tenant_user` unchanged |
| Actor | `PanelActor` is the single resolver of who is acting |

SlingPBX `1.x` is a useful implementation reference — `models/user.go` (`AccountType`, `IsAdmin()`), `models/rbac.go` (one `group_user`), `tenancy/context.go` (fail-closed tenant resolution), `policies/panel.go` (`IsSystemAdmin`, `HasPermission`), and the `account_type` migration — but the shape is chosen for the reasons in [Discriminator decision](#discriminator-decision), not for parity.

### Related security patch (D5)

The `MediaAssetAuthorizationService` correction ships as a standalone patch on the two-guard release before this merge. Every panel request that serves the asset must authorize the effective actor through `PanelActor` before serving bytes, using the permission required by the asset category.

- A tenant actor, including an impersonated user, may access an asset only when its tenant matches the active tenant, the tenant is enabled, and the actor currently belongs to it. Resolve the active tenant server-side. Membership in the asset's tenant alone is insufficient.
- Deny when the actor is unavailable, the active tenant is missing, disabled, or foreign to the actor, or the category permission is absent. An impersonated request uses the target's permissions and tenant context throughout.
- A real system administrator retains cross-tenant access with the required category permission.
- Regression tests cover an allowed asset in the active tenant, denial for another assigned tenant and an unassigned tenant, missing and disabled tenant context, a removed membership, an invalid impersonation supervisor, and missing category permission. Exercise both ordinary tenant and impersonated requests, as well as the real administrator allow and deny cases. Assert that denied requests return no asset bytes.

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
- `isAdmin()` requires an effective administrator actor. During impersonation, authorization and tenant scoping use the target account.
- Start requires an authorized administrator outside an impersonation session. Whether it must also require an enabled tenant target with an enabled tenant membership is under investigation (I4). Start selects the target's first enabled tenant and binds the target ID, supervisor's unified user ID, and start time in server-side session state under a new versioned key.
- Start and stop replace the guard principal, regenerate the session ID and CSRF token, clear the shared remember-me cookie and any queued replacement, and sign in the replacement principal without remember-me. Clear the prior tenant selection on both transitions.
- Use a CSRF-protected stop action that remains reachable with valid current-format session state when the target loses membership, is disabled, or is deleted. Restore the supervisor only when the current session still belongs to that impersonation and the supervisor passes the same eligibility checks as above. A deleted target may leave the guard without a model, so the stop action checks the session's stored guard principal ID against the bound target ID. Invalid or mismatched state or an ineligible supervisor ends the session and requires a fresh login. Logout clears the impersonation state and ends the session without restoring the supervisor.
- Impersonation logs record the supervisor in `admin_user_id` and the target in `user_id`. Whether the existing `admin_name` and `user_email` snapshots are populated for new rows, and how legacy rows are treated, is under investigation (I5). Security and certificate audit rows recorded during impersonation attribute the action to the supervisor. The impersonation log identifies the target. Audit attribution supplies no authorization privileges.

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
| `impersonation_logs` | `admin_id` | `admin_user_id` | Cascade (under investigation — I3) |
| `security_audit_logs` | `admin_id` | `admin_user_id` | Set null |
| `security_bans` | `unbanned_by_admin_id` | `unbanned_by_user_id` | Set null |
| `certificate_audit_logs` | `admin_id` | `admin_user_id` | Set null |

Make the legacy `impersonation_logs.admin_id` column nullable while retaining its constraint, so new rows can leave it empty. Require a non-null `impersonation_logs.admin_user_id` after backfill. Add the corresponding index for the new security audit actor column. Keep `admins` and `admin_group` inert under D2. The `admin_group.admin_id` constraint continues to reference `admins.id`. The legacy schema remains available for migration verification and a future backed-up prune. A fresh 6.0 install has no legacy data; whether it still creates the empty legacy tables is under investigation (I6).

### Cutover and data migration

1. Use a dedicated 5.x-to-6.0 cutover. Quiesce panel traffic and processes that write affected data, including queued work and scheduled jobs. Hold an exclusive upgrade lock, verify a restorable pre-upgrade backup, and check for duplicate emails under the destination table's uniqueness rules before changing the database. Abort with the conflicting addresses for operator resolution. The normal Git updater must direct operators to this cutover before switching a 5.x installation to 6.0.
2. Add `users.account_type` and its index. Create a durable mapping keyed by old administrator ID with a unique unified user ID. Copy administrator rows with new database-assigned IDs, preserving password hashes, profile data, timestamps and enabled state. Whether copied rows receive an `email_verified_at` value is under investigation (I7). Commit each account copy and its mapping together. Preserve existing tenant user IDs and use the recorded map on retry.
3. Copy administrator group memberships to `group_user` idempotently, preserving assignments and pivot timestamps. Add and backfill the new actor references using the mapping. Keep null audit actors null and stop on an unmappable non-null actor.
4. For each administrator notification with type `App\Models\Admin` or `admin`, update **both** `notifiable_type` to `user` and `notifiable_id` to the mapped user ID in the same database update. Select rows by their legacy type so retries never remap converted notifications. Preserve tenant notifications and stop on an administrator notification whose owner is unmappable.
5. Verify the copied accounts, groups, references, and notification owners against the legacy data and mapping while writes are still quiesced. Verify the session cutover and exercise sign-in and tenant scoping before reopening affected traffic and resuming writers. Retain the mapping for later module reconciliation and recovery evidence.

Record completion per stage. MariaDB commits schema changes independently of the surrounding data transaction. On retry, verify the actual schema and constraints before applying each pending change, including when a change committed just before its checkpoint was recorded. Resume with the same mapping and repeatable writes. Keep traffic quiesced until validation succeeds.

### Module-owned schema

Run the actor-reference upgrade for existing Security and Certificates tables even when the owning module is disabled. Check the actual schema and reconcile installed tables independently of provider registration. If a table has never been installed, its first installation or enablement must run the owning module's schema migrations and establish the unified references before the module can serve routes, start workers, or write audit rows. Fail activation if that reconciliation fails. Fresh installs and later activation converge on the same constraints and column nullability.

### Forced re-authentication

The unified guard must establish a fresh authentication namespace before the application serves panel requests. What 'fresh' means in Laravel — which session key, remember-me cookie, and session-store action are required — is under investigation (I2). The cutover must discard legacy `admin` and `web` authentication state, both remember-me cookies, legacy impersonation keys, and selected tenant state; legacy values are never imported into the new namespace or read by the stop action. Whether both administrators and tenant users must sign in again depends on the guard-name investigation (I1). In-flight 5.x impersonation sessions end at cutover.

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
- The `admin.can` middleware alias is retained. It already means "panel permission", and renaming it would break every module route and every custom module.
- `/panel/login/tenant` remains as a redirect to `/panel/login` for one release.
- The admin password broker is removed; the tenant reset flow remains. Extending reset to administrator accounts is a separate decision.
- [`.agents/skills/tallpbx-custom/SKILL.md`](../../.agents/skills/tallpbx-custom/SKILL.md#L865) currently says "Preserve the separate `admin` and `web` guards. Do not merge them into a single model or guard." That guidance, the Auth & Tenancy section above it, and the `AGENTS.md` references must be rewritten in the same change, or future agents will treat this design as a regression.
- [`docs/multi-tenancy.md`](../multi-tenancy.md) describes administrators and impersonation and must be reviewed for accuracy after the change.

## Verification and release

- **Migration tests:** use overlapping legacy administrator and tenant IDs. Verify duplicate-email preflight leaves the database untouched, copied accounts keep their credentials and groups, all actor references point to the correct unified IDs, and nullable audit actors stay null. Verify notifications using either legacy type resolve to the mapped administrator and existing tenant notifications retain their owner. Exercise the resulting foreign-key delete rules.
- **MariaDB upgrade rehearsal:** run with the production migration guard enabled. Inject interruptions after schema creation, after committing account copies and mappings, and during reference backfill. Resume each attempt and verify stable IDs, correct ownership and no duplicated accounts or group memberships. Rehearse restoring the pre-upgrade backup and matching 5.x code. Cover fresh install, disabled modules with existing tables, and modules first installed or enabled after cutover.
- **Authentication matrix:** cover administrator and tenant login, generic failures, throttling, disabled accounts, and secret-free shared props. Replay legacy sessions and remember-me cookies from administrators, tenants, and in-flight impersonations. None may authenticate to 6.0 or restore a supervisor through stop.
- **Account management and permissions:** reject writes to `account_type` through registration, profile changes, CRUD, and forged Livewire requests. Reject attempts to edit passwords, change groups, assign tenancy or tenant ownership, or delete through workflows for the other account type. Verify Super Administrator safeguards, the `admin.*` denial for tenant accounts with system groups, and tenant-only lookup for both password-reset stages.
- **Impersonation:** cover session and CSRF rotation, clearing a pre-existing remember-me cookie, target ID mismatch, supervisor permission revocation, and target or supervisor disablement and deletion. Verify the stop recovery path, logout without restoration, tenant scoping on list, edit, and media paths, and supervisor audit attribution. D5 runs its own regression cases on 5.x before the merge.
- **Regression:** targeted suites per phase, then the full Pest suite with `--parallel`, then the browser smoke suite once before the release commit.
- **Release documentation:** record the dedicated database cutover, backup and recovery procedure, forced re-authentication for all panel accounts, and termination of in-flight impersonation. `CHANGELOG.md` and `RELEASE-NOTES.md` follow the project rules.

## Open design investigations

D1–D5 settle the security model and the merge shape. The items below are not settled by them. Each is recorded as an investigation: the question, the assumption currently written into this document, the available evidence, and the trade-offs. None is adopted as a direction here, and the implementation plan must not lock a task that depends on an open investigation until that investigation records an outcome.

### I1 — Unified guard name and tenant re-authentication

**Question.** Should the single guard keep Laravel's `web` name, or be renamed to `panel`, `portal`, or another name?

**Current assumption.** The earlier draft named `panel`. The [Chosen approach](#chosen-approach) table now marks the name under investigation, and the re-authentication scope in [Forced re-authentication](#forced-re-authentication) depends on the outcome.

**Evidence.** The tenant guard is `web` today and is referenced 33 times in PHP and Blade, including `auth:web` on the tenant-switch route and `['guards' => ['web', 'admin']]` on two broadcast channels. A Laravel session guard's session key is `login_<guard>_<sha1>`, and its remember-me cookie name includes the guard name and model class. Keeping `web` preserves tenant sessions through the merge; renaming invalidates them. `panel` aligns with the `/panel` route prefix and the existing `auth.panel` middleware alias. `portal` aligns with tenant-facing language but describes only one of the two principal types. `web` is the Laravel default and the current tenant guard name.

**Trade-offs.** Keeping `web` minimizes the cutover blast radius and the rename surface, but leaves a guard name that does not describe the unified panel and retains the old `admin` guard's sibling name. Renaming clarifies the model and gives the cutover a clean authentication namespace, but forces every tenant user to sign in again and turns 33+ call sites, route middleware, broadcast guards, and tests into rename work. A missed explicit `guard('web')` call would silently authorize against the wrong guard, so a rename must be exhaustive and test-enforced.

**Decision required.** The guard name; whether tenant re-authentication is acceptable; and, if renamed, whether a transition alias or a one-release compatibility path is needed for custom modules and broadcasting.

### I2 — Session and remember-me invalidation mechanism

**Question.** What must the cutover actually do to invalidate 5.x authentication state?

**Current assumption.** [Forced re-authentication](#forced-re-authentication) requires a fresh authentication namespace but does not yet name the Laravel mechanism that establishes it.

**Evidence.** Laravel's session cookie is global (`config/session.php` uses the Redis session driver and a single `SESSION_COOKIE`); guards do not own a session cookie. The session guard stores the authenticated identifier under a guard-specific session key, and the remember-me cookie name is guard- and model-specific. Renaming the guard makes the old keys and cookies unreachable without touching the session cookie. Purging the session store (`session:flush` or the Redis session database) invalidates every session, including any non-panel session if one exists; changing the session cookie name has the same effect for browsers that present the old cookie.

**Trade-offs.** Relying on the guard rename alone is the least destructive and already prevents old credentials from authenticating, but old session payloads remain until they expire. A full session purge is simpler to reason about and removes stale impersonation keys, but logs out every session and needs a verified rollback path. The phrases 'session credential' and 'cookie namespace' are not native Laravel terminology and can lead an implementer to look for a per-guard cookie that does not exist.

**Decision required.** Whether the guard rename alone is sufficient or a full session-store purge is required; the exact mechanism and its ordering against the database cutover; and how the mechanism is verified by replaying old session cookies and remember-me cookies.

### I3 — Impersonation log retention on supervisor deletion

**Question.** Should `impersonation_logs.admin_user_id` cascade on delete, or set null and retain the log?

**Current assumption.** The [Additive references](#additive-references) table preserves the current `Cascade` rule.

**Evidence.** The existing `impersonation_logs.admin_id` is non-null and cascades on administrator deletion; the table also stores an `admin_name` snapshot. The other actor references (`security_audit_logs.admin_id`, `security_bans.unbanned_by_admin_id`, `certificate_audit_logs.admin_id`) are nullable and set null on delete. Impersonation logs are therefore the only actor history that disappears with the supervisor.

**Trade-offs.** Cascade preserves current behavior, avoids nullable actor columns, and guarantees no orphaned references. Set null retains the audit trail and the `admin_name` snapshot when a supervisor is deleted, but requires a nullable `admin_user_id` and a rule for rows whose supervisor no longer exists. The merge is the point where the reference is recreated, so changing the rule later means a second migration.

**Decision required.** The retention policy for impersonation history; whether `admin_user_id` is nullable; and whether the existing `admin_name` snapshot is the retention mechanism when the reference is cleared.

### I4 — Impersonation start eligibility

**Question.** Should impersonation start require the target to have an enabled tenant membership?

**Current assumption.** The earlier draft required an enabled tenant target with an enabled tenant membership. The [Actor resolution](#actor-resolution-and-impersonation) section now marks that requirement under investigation.

**Evidence.** The current `ImpersonationService` accepts any `User`. The tenant-scoping middleware fails closed with `403` when a tenant user has no enabled tenant. The stop path already handles a target that loses membership, is disabled, or is deleted mid-session. Requiring membership at start avoids creating a session that immediately fails closed, but it also blocks an administrator from starting an impersonation to inspect a user whose tenant has been disabled.

**Trade-offs.** Requiring membership is fail-fast and keeps the session from entering a state that cannot render tenant-scoped pages. Allowing start without membership preserves operational access for support and lets the existing `403` and stop handling manage the session, but it may present an error page or a partial shell to the administrator. A third option is a support mode that starts the session but restricts it to non-tenant views; that is a new capability, not a migration detail.

**Decision required.** The start eligibility rule; the error surfaced when the target has no enabled tenant; and whether support access to a disabled-tenant user is a requirement.

### I5 — Impersonation snapshot columns

**Question.** Should new impersonation rows populate `admin_name` and `user_email`, and how are legacy rows treated?

**Current assumption.** The [Actor resolution](#actor-resolution-and-impersonation) section names only `admin_user_id` and `user_id`.

**Evidence.** `impersonation_logs` already stores `admin_name` and `user_email` as nullable snapshots alongside the foreign keys. The snapshots preserve readability if the referenced account is renamed or deleted. The migration copies administrator rows to new IDs, so legacy `admin_name` values remain valid for legacy rows but the new `admin_user_id` points at a different identifier space.

**Trade-offs.** Populating the snapshots duplicates data but keeps the log readable after renames and deletions. Omitting them makes the log depend on joins that may fail after deletion. Backfilling legacy snapshots is unnecessary if the existing values are already present; the question is whether new rows and the migrated administrator rows follow the same rule.

**Decision required.** Whether snapshots are mandatory for new rows; whether they are backfilled where missing; and whether the snapshots are part of the retention policy in I3.

### I6 — Fresh-install handling of the legacy tables

**Question.** On a fresh 6.0 install, should the baseline create empty `admins` and `admin_group` tables so the existing Security and Certificates migrations can reference `admins.id`, or should those migrations be changed to reference `users` only?

**Current assumption.** The [Additive references](#additive-references) and [Module-owned schema](#module-owned-schema) sections keep the legacy tables inert for upgrades but do not state what a fresh install creates.

**Evidence.** `admins` and `admin_group` are created by baseline migrations. The Security, Certificates, and `impersonation_logs` migrations declare foreign keys to `admins.id`. Module migrations are skipped when a module is disabled. On an upgrade the tables exist and the additive references work; on a fresh 6.0 install there is no legacy data, but the baseline migrations still run unless they are changed.

**Trade-offs.** Keeping empty legacy tables is the smallest change, keeps all existing module migrations valid, and matches the inert-schema precedent, but leaves dead tables on every new appliance and keeps `admins.id` in the schema forever. Rewriting the affected module migrations to target `users` removes the dead schema but changes shipped migrations, needs a separate fresh-install path from the upgrade path, and must keep the upgrade path's additive references working. A hybrid — remove the baseline tables and add module migrations that create the unified references — has the same divergence cost.

**Decision required.** What a fresh 6.0 install creates; whether the legacy tables are part of the 6.0 schema baseline; and how the fresh-install path is tested against the upgrade path.

### I7 — Copied administrator email verification state

**Question.** Should administrator rows copied into `users` receive an `email_verified_at` value?

**Current assumption.** Not stated. The cutover copies password hashes, profile data, timestamps, and enabled state.

**Evidence.** `users.email_verified_at` is nullable; `admins` has no equivalent column; the application has no administrator email-verification flow. Any future flow that gates on `email_verified_at` would treat copied administrators differently depending on the value chosen.

**Trade-offs.** Leaving it null is conservative and does not assert a verification that never happened, but a future verified-only gate would block administrators. Setting it to the migration time asserts a verification the system did not perform. A third option is a dedicated `verified_at` only for tenant accounts, which changes the schema contract.

**Decision required.** The value for copied rows; whether any current or planned flow reads `email_verified_at` for administrators; and whether the answer is recorded in the migration or left to the application.

## Decision log

| ID | Decision | Recorded outcome | Rationale |
| --- | --- | --- | --- |
| D1 | Release shape | **Clean break in `6.0.0`; no `Admin` shim.** | Avoids maintaining a second ambiguous model; the custom-module break is explicit in a major release. |
| D2 | Legacy tables | **Leave `admins` and `admin_group` inert.** | Matches the `source_ref` precedent and preserves the original data for migration verification. Returning to 5.x after migration writes begin requires the pre-upgrade backup. |
| D3 | Discriminator | **`account_type` enum with hard separation.** | Unified panel, no dual-role requirement, a hard non-fillable invariant, and a reversible direction. Parity was explicitly rejected as a rationale; see [Discriminator decision](#discriminator-decision). |
| D4 | Audit identity during impersonation | **Original administrator.** | Preserves supervisor accountability; the target is already recorded in `impersonation_logs`. |
| D5 | Media authorization fix | **Independent security patch before the merge.** | `MediaAssetAuthorizationService` must enforce the effective actor's category permission and active enabled tenant. The patch and its regression tests can ship on 5.x. |

### Confirmed implementation defaults

These do not change the security model; they are recorded so the implementation plan does not re-open them. Both were confirmed on 2026-12-11:

- **Administrator password reset stays out of scope for `6.0.0`.** The tenant email-reset flow remains, but it must resolve only `account_type = tenant` accounts; administrator recovery continues through `tpbx admin:credentials` (`admin:password`, `admin:user`). Adding an email-based reset for administrators is a separate security decision.
- **`AccountType` lives at `App\Enums\AccountType`.** There is no root enum directory today; module enums live in `Modules\{Module}\Enums`, so a root-level `App\Enums` namespace matches the domain-local pattern.
