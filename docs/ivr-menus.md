# Configure IVR menus

An interactive voice response (IVR) menu answers calls, plays a greeting, and routes callers based on the keys they press. Use an IVR as an auto attendant for a public number or give it an extension that staff can dial.

## Create a menu

1. Open **Call Routing → IVR Menus** and select **Create IVR Menu**. Choose the owning tenant.
2. Enter a name and a unique extension of 1 to 20 digits. Keep any leading zeroes. Use a number that is free in the tenant's dialplan.
3. Choose a playable **Entry greeting**. You can also set a short greeting for repeat prompts, an invalid-input prompt, and an exit prompt.
4. Under **Options**, assign each key sequence a destination. Use 1 to 10 characters from `0`–`9`, `*`, and `#`. Each sequence must be unique in the menu. Options can route to destinations such as extensions, ring groups, queues, voicemail, or another IVR. Use **Previous menu** and **First menu** in submenus to let callers move back up the menu tree.
5. Set the timeouts, retry limits, and fallback destinations. **On menu exit** handles normal exits. The invalid-input and no-input fallbacks run when their retry limit is reached and use the exit destination if their own destination is empty or unavailable.
6. Save the menu and call its extension to test the greeting and each option. To make the menu public, open the applicable **Inbound Route**, choose **IVR Menu** under **Action**, and enter the menu UUID in **Action Data**. The UUID is the part of the menu's edit address between `/ivr-menus/` and `/edit`. The route also accepts the current menu name or a preserved legacy name. Use the UUID to keep the route valid after a rename. Call the public number to verify the route.

A menu with no usable keypad options and direct dialing turned off plays its entry greeting once, then follows its exit destination or hangs up. Turning on **Allow direct extension dialing** lets callers enter eligible extensions in the owning tenant. An exact keypad option takes precedence over the same extension number. A configured option whose target no longer resolves keeps its digit reserved and follows the invalid-input fallback; it is not treated as a direct-dial number. A shorter key sequence can wait for the configured time between digits.

Reserve each IVR extension when assigning numbers to other destinations. Assigning the same number to a phone afterward can cause calls to reach the IVR.

## Choose and reuse prompt audio

| Source | When to use it |
| --- | --- |
| Tenant recording | Reuse an enabled recording in the owning tenant. Available when the Recordings module is enabled. Deleting the menu leaves the shared recording available. |
| Private audio upload | Upload a WAV, MP3, or OGG file for one prompt. This works with the IVR Menus module's required File Stores module. |
| FreeSWITCH sound | Enter a path to a readable file under the switch's sounds directory. |

Each prompt has its own source. Choose **Keep the current source** to preserve it. Leaving the upload field empty also keeps the saved source. You can remove an optional prompt from its source selector.

## Return to the menu and external calls

- For a recording or FreeSWITCH sound, **Return to this menu** plays the audio and then listens for the next option.
- For an extension or ring-group option, **Return to this menu** replays the menu's entry greeting once when the destination hangs up, returns busy, or reaches the switch's ringing timeout and the caller is still connected. A caller hangup ends the call. A downstream SIP `408 Request Timeout` can also end the call.
- Direct extension dialing, voicemail, queues, conferences, and external calls leave the menu. Submenus use their own navigation choices.

A public IVR option can place a billable call when it uses an **External number** destination. The call is subject to the owning tenant's configured outbound routes and gateway rules. Review those rules before exposing an external option on a public number.

## Upgrade an existing IVR

These steps apply to an existing TallPBX 5.x installation.

1. Run `tpbx migrate` to add the IVR fields and prompt revision storage, then run `tpbx optimize:clear`.
2. Open **IVR Menus** and assign numbers to entries marked **Awaiting extension** when you next save those menus. The upgrade preserves the original menu name as an alias. An existing inbound route that points to the menu by record or original name continues to reach it when you assign an extension, change the extension, or rename the menu.
3. Review options marked **Legacy action** and any custom routes that use raw FreeSWITCH application arguments. Select a supported destination for each retained option. Re-select managed IVRs, queues, and conferences using the panel's destination types wherever possible.
4. Place a test call through each affected public number and confirm the prompt, digit routes, and fallbacks. Use the [live verification record](ivr-live-verification.md) for the cases already exercised on the tested build.

A legacy `playback` option can appear as **Play a tenant recording**, marked **Legacy action**, with the old path under **Saved destination**. To restore the keypad route, select **Play a FreeSWITCH sound** for a file in the switch's sounds directory, or import the audio into Recordings and select the tenant recording.

If custom FreeSWITCH configuration needs raw runtime names, transfer to `ivr_entry_<menu UUID>` in the owning tenant's internal context. Map queues to `queue_<queue UUID>@default` and recreate manual tier assignments with the same agents, levels, and positions under the new queue name. Map conference destinations to `bridge_<bridge UUID>` or `conference_<room UUID>`, with the configured profile and PIN where applicable. Confirm the owning tenant before mapping a legacy name shared by multiple tenants.

## Audit raw runtime references before the queue and conference cutover

Run these read-only queries before the switch reload that follows the upgrade. Resolve every returned row through the panel or a supported destination, and confirm the owning tenant when a name is shared.

```sql
-- IVR options that still use raw switch applications or runtime names.
SELECT m.tenant_id, m.name AS menu, o.digit, o.action, o.action_data
FROM ivr_menu_options o
JOIN ivr_menus m ON m.id = o.ivr_menu_id
WHERE o.action IN ('queue', 'conference', 'bridge', 'callcenter', 'custom')
   OR o.action_data LIKE 'queue\_%'
   OR o.action_data LIKE 'bridge\_%'
   OR o.action_data LIKE 'conference\_%';

-- Inbound routes that still point at an IVR by name or raw transfer.
SELECT id, tenant_id, name, action, action_data
FROM inbound_routes
WHERE action IN ('ivr', 'ivr_menu', 'transfer')
  AND action_data IS NOT NULL;

-- Custom dialplan details that name a queue, bridge, or conference.
SELECT dialplan_id, tag, field, expression, action, data
FROM dialplan_details
WHERE action IN ('callcenter', 'conference', 'bridge')
   OR data LIKE 'queue\_%'
   OR data LIKE 'bridge\_%'
   OR data LIKE 'conference\_%';

-- Feature codes that reference a raw queue, bridge, or conference.
SELECT tenant_id, code, application, application_data
FROM feature_codes
WHERE application IN ('callcenter', 'conference', 'bridge')
   OR application_data LIKE 'queue\_%'
   OR application_data LIKE 'bridge\_%'
   OR application_data LIKE 'conference\_%';
```

Record the current manual queue tiers with `callcenter_config tier list` before the reload, then recreate them under `queue_<queue UUID>@default` with the same agents, levels, and positions. Change the database records and reapply the XML; do not edit the switch's runtime names directly.
