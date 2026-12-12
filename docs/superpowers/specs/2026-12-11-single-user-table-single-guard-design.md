# Single User Table and Single Guard Design

**Date** 2026-12-11

**Status** Decision-complete — target release `6.0.0`; D1–D5 recorded in the [Decision log](#decision-log)

## Intent

TallPBX authenticates two principal types through two session guards and two tables: `admin` against `admins`, and `web` against `users`. Both models carry the same credential fields, the same profile columns, the same group and permission engine, and the same panel.

This change adopts one `users` table, one session guard, one group pivot, and one authorization path. The `admin` guard and the `admins` table are retired. Existing administrators keep their accounts, group assignments, and audit history through a migrating upgrade.

SlingPBX `1.x` (branch head `6e2d7f5`) already uses this shape. It is cited here as an implementation reference only. The decision rests on TallPBX's own principal model, its unified panel, and the security properties described below; parity with SlingPBX is not a rationale and would not justify the change on its own.

Out of scope: registration policy, SSO and LDAP, the tenant model itself, and how tenant membership is granted. The release introduces no second role system — `admin.*` permissions and system groups remain the authorization vocabulary.

## Current model

- Guards and providers: [`config/auth.php`](../../../config/auth.php#L15-L37) defines `admin` → `Admin` and `web` → `User`, plus a password broker for each.
- Login is already unified in behaviour. Both `/panel/login` and `/panel/login/tenant` render the same view, and [`PanelLoginService`](../../../app/Services/PanelLoginService.php#L41-L68) tries the admin guard first, then the web guard.
- Impersonation keeps both guards authenticated at once: the supervisor stays logged in on `admin` while `web` becomes the target ([`ImpersonationService`](../../../app/Services/ImpersonationService.php#L101-L103)).
- Middleware, the actor resolver, broadcasting, tests, and the audit services all branch on which guard answered ([`AuthPanelMiddleware`](../../../app/Http/Middleware/AuthPanelMiddleware.php#L32-L90), [`PanelActor`](../../../app/Support/PanelActor.php#L29-L50)).
- Five foreign keys reference `admins`: `impersonation_logs.admin_id`, `admin_group.admin_id`, `security_audit_logs.admin_id`, `security_bans.unbanned_by_admin_id`, and `certificate_audit_logs.admin_id`.
- Scale of the change: 136 PHP files reference `App\Models\Admin`, with 281 `Admin::` calls; 69 `Auth::guard('admin')` calls across 32 files; 91 admin-guard references including route middleware and Blade; 47 of 212 test files reference the model.

## Findings that motivate the change

1. **Two identities share one session.** During impersonation the higher-privileged administrator remains authenticated while the application acts as the lower-privileged user. Every authorization site must decide which identity is authoritative, and the decision is easy to get wrong.
2. **Guard-first checks already bypass impersonation scoping.** [`MediaAssetAuthorizationService`](../../../app-modules/file-stores/src/Services/MediaAssetAuthorizationService.php#L46-L63) reads the `admin` guard first, so an impersonation session resolves the supervising administrator, takes the admin branch, and skips the tenant-membership check. Asset UUIDs limit practical exposure, but the behaviour contradicts the documented invariant that impersonation is tenant-user mode. Dozens of module call sites across the panel make comparable guard-based permission or audit decisions. The correction ships as an independent security patch before this merge (D5).
3. **The duplication is structural, not incidental.** Two models reimplement `getPermissionNames()`, `hasPermission()`, `isSuperAdmin()`, `preferredLocale()`, casts, and factories. Profile, theme, and display components branch on `instanceof Admin` only to choose a table or a resolver.
4. **Some dual-guard code is already dead or inconsistent.** The `admin` middleware alias is unused, the admin password broker has no flow, and the testing bridge must sign out the opposite guard so a previous identity cannot leak into the next request.

## Chosen approach

One `users` table, one session guard, one group pivot.

| Concern | Target |
| --- | --- |
| Table | `users` only; `admins` and `admin_group` become inert legacy tables |
| Discriminator | `users.account_type` string(20), default `tenant`, indexed, cast to an enum |
| Guard | One session guard using the `users` provider |
| Login | One `/panel/login`; generic failures, throttle, disabled-account rejection |
| Groups | One `group_user` pivot for administrators and tenant users |
| System vs tenant groups | `groups.tenant_id IS NULL` identifies system groups |
| Tenant membership | `tenant_user` unchanged |
| Actor | `PanelActor` is the single resolver of who is acting |

SlingPBX `1.x` is a useful implementation reference — `models/user.go` (`AccountType`, `IsAdmin()`), `models/rbac.go` (one `group_user`), `tenancy/context.go` (fail-closed tenant resolution), `policies/panel.go` (`IsSystemAdmin`, `HasPermission`), and the `account_type` migration — but the shape is chosen for the reasons in [Discriminator decision](#discriminator-decision), not for parity.

### Related security patch (D5)

The `MediaAssetAuthorizationService` correction ships as a standalone patch before this merge. It resolves the active panel actor first: an impersonation session is treated as the tenant user and must pass the tenant-membership check, while a real administrator keeps the administrator branch. The patch carries its own regression test and does not depend on the schema change, so it can be released without waiting for `6.0.0`.

## Identity and permissions

### `account_type` contract

- Backed enum `AccountType` with `Admin` and `Tenant` cases; stored as `varchar(20)` with an index.
- **Never in `$fillable`.** The column is written only by `InitialAdminProvisioner` and the administrator-account management surface.
- Registration, profile edit, tenant-user CRUD, and Livewire public properties must never accept it.
- Administrator privilege is read from this column only. It is never inferred from tenant absence, group membership, or a missing tenant context.
- **Mutually exclusive.** An administrator account holds no tenant memberships; a tenant account holds no administrator privilege. A human who needs both keeps a tenant account, or an administrator reaches the tenant through audited impersonation. This is the recorded D3 decision.

### Permission loading

- **Administrator:** permissions from system groups (`groups.tenant_id IS NULL`), with the existing Super Administrators shortcut returning every registered permission.
- **Tenant user:** permissions from system groups and from groups scoped to the active tenant, always excluding `admin.*`. A tenant user with no active tenant receives no permissions, preserving current behaviour.
- **Denial is unconditional.** A tenant account never receives an `admin.*` ability, even if a malformed or compromised group assignment contains one. The existing filter in [`User::getPermissionNames()`](../../../app/Models/User.php#L96-L123) becomes the single implementation and is driven by `account_type`, not by the tenant requirement.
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

- `PanelActor::resolve(): ?User` returns the authenticated user, or `null` when disabled. It is the only place that decides who is acting; modules must not call guards directly for authorization.
- `isAdmin()` is true only for an admin account that is not impersonating. An impersonating administrator is treated as a tenant user for every scoping and authorization decision.
- `impersonate(User $target)` requires an authenticated admin who is not already impersonating and who holds `admin.impersonate`. The target must be a tenant account; administrators do not impersonate other administrators.
- Start stores `original_admin_id`, `target_user_id`, and `started_at` in the session, selects the target's first enabled tenant, and replaces the authenticated principal. Stop restores the original administrator only when that account still exists, is enabled, and is an admin; otherwise it ends the session and requires a fresh login.
- The stop action remains reachable even when the target or the supervisor is disabled mid-session.
- Impersonation logs record the original administrator as `admin_id` and the target as `user_id`. Security and certificate audit rows recorded during an impersonation session attribute the action to the original administrator; the impersonated identity is visible through the impersonation log.

## Tenant scoping

- An administrator without a selected tenant operates system-wide; no tenant context is required.
- A tenant account requires an enabled membership. Missing, disabled, or foreign tenant context fails closed with `403`.
- The tenant mutation guard continues to treat impersonation sessions as tenant-scoped and exempts only real administrators.
- The tenant-domain login rule is unchanged: logging in on a tenant host selects that tenant when the account belongs to it.

## Schema and upgrade path

### Additive schema

The upgrade is additive. `MigrationSafetyGuard` blocks `drop`, `dropIfExists`, `dropColumn`, `dropConstrainedForeignId`, and `truncate` inside `up()` ([`MigrationSafetyGuard`](../../../app/Support/MigrationSafetyGuard.php#L17-L32)), so no migration in this release removes the legacy tables or their columns.

### Data migration

1. Add `account_type` and its index to `users`.
2. Run a pre-flight duplicate-email check across both tables. Abort with the conflicting addresses rather than guessing which password wins. The current development database has no duplicates.
3. Copy every `admins` row into `users` with an explicit remapped identifier. The identifier sequences already overlap (administrators 1–17, tenant users 5–10 on the development database), so the mapping must be recorded for the duration of the migration rather than assumed.
4. Merge `admin_group` rows into `group_user` using the mapping, preserving group assignments.
5. Re-point the five foreign keys to `users`. Re-targeting requires dropping and recreating each constraint; both operations are permitted by the safety guard.
6. Rewrite `notifications.notifiable_type` from `App\Models\Admin` and `admin` to the `user` morph alias. Three rows currently need this rewrite.
7. Leave `admins` and `admin_group` in place as inert legacy tables.

### Module-owned foreign keys

`security_audit_logs`, `security_bans`, and `certificate_audit_logs` are module migrations, and module migrations are skipped when a module is disabled. Their re-point migrations belong in `security` and `certificates`, or must be guarded with `Schema::hasTable()` and `Schema::hasColumn()` so a disabled module cannot fail the upgrade.

### Legacy tables

The project precedent is to leave obsolete schema inert rather than dropping it — the `source_ref` column is documented as permanently retained. **D2 is recorded: the same treatment applies here.** `admins` and `admin_group` stay readable but unused; a future release may add an explicit, backed-up prune command. Dropping them in the same release would make rollback depend on a restore.

### Forced re-authentication

Removing the `admin` guard invalidates the `login_admin_*` session key and the admin remember-me cookie. Every administrator signs in once after the upgrade. The release notes state this explicitly; no data is lost.

### Rollback

While the legacy tables and the mapping remain intact, `down()` can reverse the copy and restore the original foreign keys. After a future prune, rollback requires the pre-upgrade backup, which the release notes must state.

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
5. Impersonation is tenant-user mode for scoping, authorization, media access, and audit attribution.
6. Missing or disabled tenant context fails closed.
7. System-only surfaces require `isAdmin()` as well as the permission.
8. Each invariant above has a Pest test that fails if it is broken.

## Compatibility and rule reconciliation

- **D1 is recorded: clean break in `6.0.0`.** `App\Models\Admin` is removed with no compatibility shim. A `custom-modules/` package that type-hints or queries it must migrate; the release notes list this as a breaking change.
- The `admin.can` middleware alias is retained. It already means "panel permission", and renaming it would break every module route and every custom module.
- `/panel/login/tenant` remains as a redirect to `/panel/login` for one release.
- The admin password broker is removed; the tenant reset flow remains. Extending reset to administrator accounts is a separate decision.
- [`.agents/skills/tallpbx-custom/SKILL.md`](../../../.agents/skills/tallpbx-custom/SKILL.md#L865) currently says "Preserve the separate `admin` and `web` guards. Do not merge them into a single model or guard." That guidance, the Auth & Tenancy section above it, and the `AGENTS.md` references must be rewritten in the same change, or future agents will treat this design as a regression.
- [`docs/multi-tenancy.md`](../../multi-tenancy.md) describes administrators and impersonation and must be reviewed for accuracy after the change.

## Verification and release

- **Migration tests:** overlapping identifiers, duplicate-email abort, group-pivot merge, foreign-key integrity, morph rewrite, and a re-run that is safe to repeat.
- **Authentication matrix:** administrator login, tenant login, generic failures, throttle, disabled account at login and mid-session, and no secret leakage in shared props.
- **Privilege escalation:** `account_type` cannot be set through registration, profile update, tenant-user CRUD, or a crafted Livewire payload; a tenant account in a system group still receives no `admin.*` ability; the password reset flow does not resolve administrator accounts.
- **Impersonation:** tenant scoping on list, edit, and media paths; stop recovery when the target or supervisor is disabled; audit attribution to the original administrator.
- **Regression:** targeted suites per phase, then the full Pest suite with `--parallel`, then the browser smoke suite once before the release commit.
- **Release notes:** forced administrator re-authentication, the database migration, and the absence of `.env` or FreeSWITCH changes. `CHANGELOG.md` and `RELEASE-NOTES.md` follow the project rules.

## Decision log

| ID | Decision | Recorded outcome | Rationale |
| --- | --- | --- | --- |
| D1 | Release shape | **Clean break in `6.0.0`; no `Admin` shim.** | Avoids maintaining a second ambiguous model; the custom-module break is explicit in a major release. |
| D2 | Legacy tables | **Leave `admins` and `admin_group` inert.** | Matches the `source_ref` precedent, keeps rollback independent of a backup, and the safety guard forbids dropping them in `up()`. |
| D3 | Discriminator | **`account_type` enum with hard separation.** | Unified panel, no dual-role requirement, a hard non-fillable invariant, and a reversible direction. Parity was explicitly rejected as a rationale; see [Discriminator decision](#discriminator-decision). |
| D4 | Audit identity during impersonation | **Original administrator.** | Preserves supervisor accountability; the target is already recorded in `impersonation_logs`. |
| D5 | Media authorization fix | **Independent security patch before the merge.** | The `MediaAssetAuthorizationService` behaviour violates a documented invariant today; the fix is small, regression-tested, and does not depend on the schema change. |

### Confirmed implementation defaults

These do not change the security model; they are recorded so the implementation plan does not re-open them. Both were confirmed on 2026-12-11:

- **Administrator password reset stays out of scope for `6.0.0`.** The tenant email-reset flow remains, but it must resolve only `account_type = tenant` accounts; administrator recovery continues through `tpbx admin:credentials` (`admin:password`, `admin:user`). Adding an email-based reset for administrators is a separate security decision.
- **`AccountType` lives at `App\Enums\AccountType`.** There is no root enum directory today; module enums live in `Modules\{Module}\Enums`, so a root-level `App\Enums` namespace matches the domain-local pattern.
