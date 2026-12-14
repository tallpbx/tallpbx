# TallPBX Feature and Function Parity: FusionPBX & FreePBX®

This document provides a detailed feature-by-feature and architectural comparison between **TallPBX**, **FusionPBX**, and **FreePBX®**.

- **FusionPBX Baseline**: [github.com/fusionpbx/fusionpbx](https://github.com/fusionpbx/fusionpbx) (FreeSWITCH-based, multi-tenant)
- **FreePBX Baseline**: [github.com/FreePBX](https://github.com/FreePBX) (Asterisk-based, traditionally single-tenant)
- **TallPBX Baseline**: Core application + 60 first-party modules under `app-modules/` (FreeSWITCH® 1.11, multi-tenant, Laravel 13, Livewire 4)

---

## 1. Executive Parity Summary

| Feature | TallPBX | FusionPBX | FreePBX® |
| :--- | :--- | :--- | :--- |
| **Telephony Engine** | **FreeSWITCH 1.11** (`mod_sofia`, `mod_callcenter`) | **FreeSWITCH 1.11** | **Asterisk 20+** (PJSIP, chan_sip) |
| **Core Web Stack** | **Laravel 13, Livewire 4, Tailwind v4** | Custom procedural/OOP PHP (legacy) | BMO (custom procedural PHP framework) |
| **Database Support** | **MariaDB / MySQL** (SQLite in testing) | PostgreSQL / SQLite / MariaDB | MariaDB / MySQL |
| **Configuration Model** | **Dynamic `mod_xml_curl`** (No static XML on disk) | Dynamic `mod_xml_curl` (PHP scripts) | Static `.conf` files written to disk (`#include`) |
| **Multi-Tenancy** | **Native Multi-Tenant** (isolated contexts or domains) | **Native Multi-Tenant** (domain only) | **Single-Tenant Core** |
| **User Impersonation** | **1-Click Native Impersonation** (Instant tenant user perspective, persistent recovery banner & audit trail) | Limited (Domain switching only, no direct user session impersonation) | None (Separate UCP logins, no multi-tenant user impersonation) |
| **Multi-Language Support** | **Native Multi-Lingual** (English, Spanish, French with instant topbar switcher, locale routing, & per-user email locale) | Partial / Community arrays (`app_languages.php`) | Partial gettext / PO files (often incomplete, English-centric) |
| **User Interface & Themes** | **Dual Layouts & Switchable Themes**: Collapsible mini-rail sidebar (`w-16` / `w-64`), horizontal topbar dropdowns, and instant switchable Light/Dark/System themes with per-user database persistence & zero-flicker client caching | Fixed top navbar (legacy procedural HTML, static light theme; no dynamic dark mode) | Fixed top navbar (classic FreePBX theme, static light theme, no native dark mode) |
| **Firewall & Intrusion Defense** | **Native `nftables` Kernel Engine + Real-Time Intrusion Defense (Phones, Web & Server)** (Kernel sets, ESL SIP auth hook, zero-lockout protection) | Fail2ban / `iptables` scripts (Delayed log scraping, prone to desync) | Basic `iptables` / Fail2ban (Requires commercial System Admin for advanced features) |
| **Host Command & CLI Security** | **Strict Bounded Sudoers Architecture** (Discrete argument arrays, non-interactive root helpers, zero web shells or raw SQL runners) | Vulnerable (`app/exec` web shell, `app/database` raw SQL runner, unescaped shell strings) | Complex sudoers entries for Asterisk/Apache, historical CWE-78 vulnerabilities |
| **Automated Testing** | **2,900+ Pest tests incl. Pest Browser tests** | Minimal / community scripts | Minimal unit tests |
| **Licensing** | **Apache 2.0** (100% open source) | MPL 1.1 (Open source) | GPLv3 (Core) + Commercial closed modules |

| Metric / Feature Category | TallPBX | FusionPBX Equivalent | FreePBX Equivalent | Parity Assessment |
| :--- | :--- | :--- | :--- | :---: |
| **Total Analyzed Feature Areas** | **60** | **58** | **54** | High Convergence |
| **Functional / Feature Parity** | **58 (96.7%)** | 58 (100%) | 51 (94.4%) | 🟢 **Core Parity Met** |
| **Architecturally Superior in TallPBX** | **11 capabilities** (OAuth, Limits, Event Rate Limits, Backups, Local Spooling, Security Firewall, Bounded CLI Security, Layouts & Themes, TLS Certificate Management) | Legacy PHP scripts | Commercial closed modules | 🚀 **Substantial Advantage** |
| **Intentionally Excluded (Security)** | **2 modules** (Web DB client, Web shell) | Exposes `app/database`, `app/exec` | None in core | 🛡️ **Superior Security** |

---

## 2. Domain-by-Domain Parity Breakdown

### 2.1 Extensions, Users & Device Provisioning

| Feature / Capability | TallPBX Module | FusionPBX Equivalent | FreePBX Equivalent | Parity Assessment |
| :--- | :--- | :--- | :--- | :---: |
| **Extensions** | `extensions`, `sip-accounts` | `app/extensions` | `core` (extensions) | 🟢 **Full Parity** |
| **User Management** | `admin` (Users, Groups, Permissions) | `core/users`, `core/groups` | `userman` | 🟢 **Full Parity** |
| **User Impersonation** | `admin` (1-click tenant user impersonation with persistent restore banner) | Limited (`core/users` domain switch only) | *None* | 🚀 **Superior in TallPBX** |
| **Device Directory** | `devices` (SIP account association) | `app/devices` | `core` (devices) | 🟢 **Full Parity** |
| **Extension Settings** | `extension-settings` (Directory XML overrides) | `app/extension_settings` | `customcontexts` | 🟢 **Full Parity** |
| **Auto-Provisioning** | `provision` (Templates, HTTP/TFTP, CIDR/Basic auth) | `app/provision` | `endpoint` (commercial) / OSS PBX End Point | 🟢 **Functional Parity** |
| **Hot Desking** | `hot-desking` (`*11` login, `*12` logout, dynamic bridge) | `app/hot_desking` (Feature code login/logout) | `hotelstyle` / commercial / Device & User mode | 🟢 **Full Parity** |

---

### 2.2 SIP Connectivity & Call Routing

| Feature / Capability | TallPBX Module | FusionPBX Equivalent | FreePBX Equivalent | Parity Assessment |
| :--- | :--- | :--- | :--- | :---: |
| **SIP Gateways / Trunks** | `gateways`, `sip-trunks` | `app/gateways` | `core` (Trunks) | 🟢 **Full Parity** |
| **SIP Profiles (Sofia)** | `sip-profiles` (`internal`, `external`, custom) | `app/sip_profiles` | `sipsettings` | 🟢 **Full Parity** |
| **Inbound Routes (DID)** | `inbound-routes` (DID regex, destination targets) | `app/dialplan_inbound` | `core` (Inbound Routes) | 🟢 **Full Parity** |
| **Outbound Routes** | `outbound-routes` (Prefix/length patterns, gateways) | `app/dialplan_outbound` | `core` (Outbound Routes) | 🟢 **Full Parity** |
| **Number Translations** | `number-translations` (Inbound/Outbound digit rewrites) | Dialplan regex actions | `core` (Dial Rules) | 🟢 **Full Parity** |
| **Bridges & Destinations**| `bridges`, `destinations` | `app/bridges`, `app/destinations` | `customappsreg`, `miscapps` | 🟢 **Full Parity** |
| **Access Control Lists (ACL)** | `acl` (FreeSWITCH application-level `acl.conf.xml` for SIP/ESL trust) | `app/access_controls` | `sipsettings` / Asterisk ACLs (`permit/deny`) | 🟢 **Full Parity** |

---

### 2.3 PBX Call Handling & Feature Suite

| Feature / Capability | TallPBX Module | FusionPBX Equivalent | FreePBX Equivalent | Parity Assessment |
| :--- | :--- | :--- | :--- | :---: |
| **Ring Groups** | `ring-groups` (simultaneous, sequence, enterprise) | `app/ring_groups` | `ringgroups` | 🟢 **Full Parity** |
| **IVR / Auto Attendant** | [IVR Menus](ivr-menus.md) supports dialable extensions, reusable prompts, keypad routes, direct dial, nested menus, and fallbacks. A public IVR option can place a billable outbound call subject to the tenant’s configured outbound routes and gateway rules. | `app/ivr_menus` | `ivr` | 🟢 **Core call flows verified on FreeSWITCH 1.11.4-dev.** Audio options can resume digit collection. Extension and ring-group options can replay the entry greeting once after the destination hangs up, returns busy, or reaches the switch’s ringing timeout while the caller stays connected. [Live SIP results](ivr-live-verification.md) |
| **Voicemail** | `voicemails`, `voicemail-messages` | `app/voicemails`, `app/voicemail_messages` | `voicemail` | 🟢 **Full Parity** |
| **Conferences** | `conferences`, `conference-centers` (PINs, member limits) | `app/conferences`, `app/conference_centers` | `conferences` | 🟢 **Full Parity** |
| **Call Centers / Queues** | `call-centers` (`mod_callcenter`, strategies, tiers) | `app/call_centers` | `queues`, `queuemetrics` | 🟢 **Full Parity** |
| **Time Conditions** | `time-conditions` (schedule, timezone, match/no-match) | `app/time_conditions` | `timeconditions` | 🟢 **Full Parity** |
| **Call Flows (Day/Night)**| `call-flows` (manual toggle via star code) | `app/call_flows` | `daynight` | 🟢 **Full Parity** |
| **Call Forwarding** | `call-forwards` (unconditional, busy, no-answer) | `app/call_forward` | `callforward` | 🟢 **Full Parity** |
| **Follow Me** | `follow-me` (sequential multi-destination ringing) | `app/follow_me` | `findmefollow` | 🟢 **Full Parity** |
| **Call Blocking** | `call-blocks` (caller ID pattern blocking) | `app/call_block` | `blacklist` | 🟢 **Full Parity** |
| **PIN Numbers** | `pin-numbers` (account codes for outbound routes) | `app/pin_numbers` | `pinsets` | 🟢 **Full Parity** |
| **Feature Codes** | `feature-codes` (`*97`, `*732`, customizable star codes) | `app/dialplans` | `featurecodeadmin` | 🟢 **Full Parity** |

---

### 2.4 Media Management, Recordings & Messaging

| Feature / Capability | TallPBX Module | FusionPBX Equivalent | FreePBX Equivalent | Parity Assessment |
| :--- | :--- | :--- | :--- | :---: |
| **Custom Audio** | `recordings` (prompts, greetings, announcements) | `app/recordings` | `recordings` | 🟢 **Full Parity** |
| **Music on Hold (MOH)** | `music-on-hold` (dynamic `local_stream.conf`) | `app/music_on_hold` | `music` | 🟢 **Full Parity** |
| **Call Recordings** | `call-recordings`, `file-stores` | `app/call_recordings` | `callrecording` | 🚀 **Superior in TallPBX** (Local spool + verified remote archive transfer with checksum verification) |
| **Fax Services** | `fax` (T.38 / Spandsp, PDF/TIFF, inbox, send) | `app/fax` | `fax`, `faxpro` (commercial) | 🟢 **Full Parity** |
| **Call Broadcast** | `call-broadcast` (loopback originate, recipient lists) | `app/call_broadcast` | `broadcast` (commercial) | 🟢 **Full Parity** |
| **Click to Call** | `click-to-call` (web originate) | `app/click_to_call` | `phonebook` / AMI click-to-call | 🟢 **Full Parity** |
| **Speech & Transcription**| `speech` (TTS), `transcribe` (STT) | `app/azure` | `tts` / commercial add-ons | 🟢 **Full Parity** |
| **AI Receptionist** | `robo-receptionist` *(planned architecture)* | *None* | *None* | 🚀 **Future Advantage** |

---

### 2.5 Real-Time Operations & Monitoring

| Feature / Capability | TallPBX Module | FusionPBX Equivalent | FreePBX Equivalent | Parity Assessment |
| :--- | :--- | :--- | :--- | :---: |
| **Operator Panel** | `operator-panel` (real-time extension statuses, originate) | `app/operator_panel` | `fop2` (third-party/commercial) | 🟢 **Full Parity** |
| **Active Calls** | `active-calls` (live calls, hangup, transfer) | `app/calls_active` | `asteriskinfo` | 🟢 **Full Parity** |
| **Active Conferences** | `active-conferences` (live participants, mute, kick) | `app/conferences_active` | `conferences` live view | 🟢 **Full Parity** |
| **Active Call Center** | `call-center-active` (agent status, pause/resume, logout)| `app/call_center_active` | `queues` FOP2 view | 🟢 **Full Parity** |
| **SIP Status / Regs** | `sip-status`, `registrations` (real-time registrations) | `app/sip_status`, `app/registrations` | `core` registrations / `sipsettings` | 🟢 **Full Parity** |
| **Call Detail Records** | `call-detail-records` (JSON CDR ingestion via mod_json_cdr and Redis Stream, dual-leg reporting, recording playback, and CSV export) | `app/xml_cdr` | `cdr`, `cel` | 🟢 **Full Parity** |
| **Event Rate Limits** | `event-rate-limits` (event flood protection) | `app/event_guard` (Event Guard) | `firewall` (Fail2ban IP only) | 🟢 **Full Parity** |

---

### 2.6 System Administration & Security

| Feature / Capability | TallPBX Module | FusionPBX Equivalent | FreePBX Equivalent | Parity Assessment |
| :--- | :--- | :--- | :--- | :---: |
| **Backups & Restores** | `backups` (GPG encrypted, SQL, media, config, restore helper) | `app/backup` | `backup` | 🟢 **Full Parity** |
| **SMTP Delivery** | `email-connector` (standard username/password SMTP & OAuth 2.0 via Google, Microsoft, or custom) | Basic PHP mailer / settings | Postfix / `sysadmin` (commercial) | 🚀 **Superior in TallPBX** |
| **Software Updates** | `admin` (Git update flow with preflight & asset rollback) | `app/upgrade` (Git pull script) | `moduleadmin` | 🟢 **Full Parity** |
| **Panel Layout Modes** | `admin` (collapsible mini "icon rail" sidebar + switchable horizontal topbar with per-user persistence) | Fixed top navbar only | Fixed top navbar only | 🚀 **Superior in TallPBX** |
| **Theme & Dark Mode Support** | Core / `admin` (instant switchable Light, Dark, and System theme with zero-flicker local caching & per-user database persistence) | Static light theme (manual CSS edits/skins required; no native dynamic dark mode toggle or system sync) | Static light theme (classic FreePBX skin; no dark mode or system auto-detection) | 🚀 **Superior in TallPBX** |
| **Multi-Language (i18n)** | Core localization (`en`, `es`, `fr` dictionaries, topbar switcher, locale routing) | Monolithic `app_languages.php` | Gettext PO/MO files (often untranslated) | 🚀 **Superior in TallPBX** |
| **Tenant Limits** | `tenant-limits` (soft & hard resource capping per tenant) | Dialplan limits only | *Not applicable* | 🚀 **Superior in TallPBX** |
| **Firewall & Threat Defense** | `security` (Native Linux kernel `nftables`, dynamic kernel sets, dedicated pure-drop Geo-Blocking perimeter, automated VoIPBL threat feeds, real-time SIP ESL `sofia::failed_auth`, Web login, and SSH brute-force defense, zero-lockout protection) | Fail2ban log scraper + `iptables` rules (no built-in geo-blocking or threat feeds) | `firewall` / `sysadmin` (commercial module required for geo-blocking/threat feeds) + Fail2ban | 🚀 **Superior in TallPBX** |
| **TLS Certificate Management** | `certificates` (Let's Encrypt HTTP-01/DNS-01 ACME, custom PEM modulus match, self-signed CA, dual Nginx & FreeSWITCH TLS/WSS auto-deploy) | Manual CLI / certbot scripts (no unified Sofia/Nginx deployer) | `certman` (Certificate Manager, Let's Encrypt / custom) | 🚀 **Superior in TallPBX** |
| **Privileged Host Execution** | Core Architecture: Dedicated bounded helper (`/usr/local/sbin/tallpbx-security`), strict regex whitelisting, non-interactive, discrete argument arrays, zero wildcard sudoers | Unhardened: direct shell commands, web shell (`app/exec`), raw SQL runner (`app/database`) | Unhardened: Asterisk/Apache sudo access, shell scripts with variable interpolation | 🛡️ **Superior Security** |
| **Dangerous Tools** | *Intentionally Omitted* | `app/database` (raw SQL web runner), `app/exec` (web shell) | *None in core* | 🛡️ **Intentionally excluded for security** |

---

## 3. Key Advantages of TallPBX

1. **Modern Codebase & Maintainability**:
   - Built on **Laravel 13**, **Livewire 4**, and **Tailwind CSS v4** with clean architectural boundaries (`App\Support\ModuleServiceProvider`, `BaseListComponent`, `BaseEditComponent`).
   - FusionPBX and FreePBX are 15–20 year-old procedural PHP codebases with deeply nested global state, direct SQL string concatenation, and minimal test coverage.
2. **Quality & Test Automation**:
   - **2,900+ Pest tests incl. Pest Browser tests** run in CI and locally. Any regression in tenant isolation, routing, or XML generation is caught immediately before deployment.
3. **Multi-Tenant Security Model**:
   - Multi-tenant defense-in-depth:
     - `TenantMutationGuard` enforces data boundary checks on model lifecycle events.
     - `EnforcePanelLivewireActionPermissions` verifies permissions on all `/livewire/update` calls.
     - `PrimaryDatabaseSafety` prevents accidental `migrate:fresh` or destructive queries on production databases.
4. **Local-First Media Storage with Verified Remote Archival**:
   - TallPBX keeps audio locally for immediate playback, spooling recordings and faxes until a verified background transfer matches byte count and SHA-256 checksum on remote storage (S3/off-server).
5. **Comprehensive Email Authentication (Standard SMTP & OAuth 2.0)**:
   - FreePBX and FusionPBX rely on basic SMTP username/password authentication. TallPBX supports standard username/password SMTP authentication (including app passwords) as well as native token-based OAuth 2.0 support for Google (Gmail), Microsoft 365, and custom OAuth 2.0 providers without third-party dependencies.
6. **Modern UI, Collapsible Navigation & Switchable Themes**:
   - Customizable workspace ergonomics: collapse the sidebar into a 64px mini icon rail to maximize screen space for wide CDR and routing tables, or switch to a horizontal top-bar dropdown layout.
   - Built-in Light, Dark, and System theme switching with zero layout shift and instant per-user persistence.
7. **Seamless 1-Click User Impersonation**:
   - System administrators can troubleshoot tenant issues from the user's perspective with one click. The session is strictly scoped to the tenant user's permissions, marked by a persistent banner with an instant "Stop Impersonating" return button.
8. **Native Multi-Language Architecture (i18n)**:
   - Full out-of-the-box localization for English, Spanish, and French across public pages and the management panel. Language selections persist to user profiles, ensuring transactional emails (voicemail notifications, password resets) match each user's chosen language.
9. **Native Kernel Firewall (`nftables`) & Real-Time Threat Defense**:
   - Replaces legacy log scrapers (Fail2ban) with in-kernel packet filtering. Tracks authentication failures in Redis across SIP, web logins, and SSH, applying kernel bans in sub-seconds.
   - Built-in zero-lockout protection prevents administrators from severing their own connections or local database services during firewall updates.
10. **Hardened Host Command Execution (Bounded Sudoers)**:
    - Protects the host system against command injection (CWE-78). Web processes run under unprivileged `www-data`. Privileged operations run through a dedicated root helper (`/usr/local/sbin/tallpbx-security`) with strict parameter whitelisting. Dangerous tools from legacy platforms (web shells, raw SQL runners) are intentionally excluded.
11. **Unified TLS Certificate Lifecycle (HTTPS & SIP/WSS)**:
    - Centralized web and telephony certificate management. Issue Let's Encrypt certificates (HTTP-01 or DNS-01 Cloudflare wildcards) or import commercial PEM certificates, with automatic simultaneous deployment to Nginx (HTTPS :443) and FreeSWITCH (SIP TLS :5061, WebRTC WSS :7443).
