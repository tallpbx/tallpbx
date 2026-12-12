<?php

/**
 * --------------------------------------------------------------------------
 * Module Language Lines: ivr-menus
 * --------------------------------------------------------------------------
 *
 * COLLISION PREVENTION & KEY NAMING RULES:
 * Under TallPBX's multi-path cascading translation architecture, module
 * language files merge directly into the global group dictionary (e.g. 'admin')
 * at runtime.
 *
 * To prevent collisions across modules or with the root dictionary:
 * 1. Every key defined in this file MUST include the module/entity prefix
 *    (e.g. 'ivr-menus_*').
 * 2. Generic keys (e.g. 'save', 'cancel', 'delete', 'enabled', 'disabled')
 *    belong strictly in root lang/{locale}/admin.php and must NEVER be
 *    defined in module language files.
 * 3. Module language files will be rejected at runtime by ModuleServiceProvider
 *    if any collision with root language keys is detected.
 */

return [
    'ivr_menus_title' => 'IVR Menus',
    'ivr_menu' => 'IVR Menu',
    'create_ivr_menu' => 'Create IVR Menu',
    'edit_ivr_menu' => 'Edit IVR Menu',
    'ivr_menu_name' => 'Menu Name',
    'ivr_menu_extension' => 'Extension',
    'ivr_menu_extension_pending' => 'Awaiting extension',
    'ivr_menu_deleted' => 'IVR menu deleted.',
    'ivr_menu_greeting' => 'Greeting',
    'ivr_menu_greeting_placeholder' => 'Welcome message or audio file path',
    'ivr_menu_timeout' => 'Timeout (seconds)',
    'ivr_menu_options' => 'Options',
    'ivr_menu_digit_length' => 'Digit Length',
    'ivr_menu_digits' => 'digits',
    'ivr_menu_variable' => 'Variable',
    'ivr_menu_loop' => 'Loop',
    'no_ivr_menus_found' => 'No IVR menus configured yet.',
    'confirm_delete_ivr_menu' => 'Are you sure you want to delete this IVR menu?',
    'ivr_menu_greeting_tooltip' => 'The audio prompt played to callers when they enter this IVR. Upload a .wav file on the Recordings page.',
    'ivr_menu_timeout_tooltip' => 'How long (in milliseconds) to wait for the caller to press a digit before timing out.',
    'modal_delete_ivr_menu_title' => 'Delete IVR Menu?',
    'modal_delete_ivr_menu_confirm' => 'Delete IVR Menu',
    'modal_delete_ivr_menu_error_title' => 'IVR Menu Cannot Be Deleted',
    'ivr_menu_max_failures' => 'Max Failures',
    'ivr_menu_digit_length_hint' => 'Digit Length (0 = variable)',
    'ivr_editor_extension_help' => 'Enter 1 to 20 digits. Callers can dial this number to open the menu.',
    'ivr_editor_call_settings' => 'Call settings',
    'ivr_editor_inter_digit_timeout' => 'Time between digits (seconds)',
    'ivr_editor_invalid_limit' => 'Invalid attempts allowed',
    'ivr_editor_timeout_limit' => 'No-input attempts allowed',
    'ivr_editor_min_digits' => 'Minimum digit collection length (0 = automatic)',
    'ivr_editor_cid_prefix' => 'Caller ID name prefix',
    'ivr_editor_ringback' => 'Ringback tone',
    'ivr_editor_ringback_default' => 'System default',
    'ivr_editor_ringback_us-ring' => 'United States',
    'ivr_editor_ringback_uk-ring' => 'United Kingdom',
    'ivr_editor_ringback_fr-ring' => 'France',
    'ivr_editor_ringback_de-ring' => 'Germany',
    'ivr_editor_ringback_custom' => 'Custom tone',
    'ivr_editor_custom_tone' => 'FreeSWITCH tone stream',
    'ivr_editor_direct_dial' => 'Allow direct extension dialing',
    'ivr_editor_prompts' => 'Audio prompts',
    'ivr_editor_prompt_greeting' => 'Entry greeting',
    'ivr_editor_prompt_short' => 'Short greeting',
    'ivr_editor_prompt_invalid' => 'Invalid input prompt',
    'ivr_editor_prompt_exit' => 'Exit prompt',
    'ivr_editor_current_source' => 'Current source: :source',
    'ivr_editor_source' => 'Source',
    'ivr_editor_keep_source' => 'Keep the current source',
    'ivr_editor_clear_source' => 'Remove the current prompt',
    'ivr_editor_source_recording' => 'Tenant recording',
    'ivr_editor_source_upload' => 'Private audio upload',
    'ivr_editor_source_sound' => 'FreeSWITCH sound',
    'ivr_editor_sound_help' => 'Enter a file path within the FreeSWITCH sounds directory.',
    'ivr_editor_choose_recording' => 'Choose a recording',
    'ivr_editor_recording_invalid' => 'Choose a playable, enabled recording from this tenant.',
    'ivr_editor_sound_invalid' => 'Enter the path to a playable file in the FreeSWITCH sounds directory.',
    'ivr_editor_greeting_required' => 'Choose a playable entry greeting before saving.',
    'ivr_editor_fallbacks' => 'Fallback destinations',
    'ivr_editor_fallback_exit' => 'On menu exit',
    'ivr_editor_fallback_invalid' => 'After too many invalid attempts',
    'ivr_editor_fallback_timeout' => 'After too many attempts without input',
    'ivr_editor_options_changed' => 'Another administrator changed the keypad options. Reload the menu before saving.',
    'ivr_editor_add_option' => 'Add option',
    'ivr_editor_adding_option' => 'Adding…',
    'ivr_editor_dtmf' => 'Key sequence',
    'ivr_editor_return' => 'Return to this menu',
    'ivr_editor_move_up' => 'Move option up',
    'ivr_editor_move_down' => 'Move option down',
    'ivr_editor_remove_option' => 'Remove option',
    'ivr_editor_destination' => 'Destination type',
    'ivr_editor_choose_destination' => 'Choose a destination type',
    'ivr_editor_destination_invalid' => 'Choose a supported destination type.',
    'ivr_editor_target' => 'Destination',
    'ivr_editor_choose_target' => 'Choose a destination',
    'ivr_editor_saved_target' => 'Saved destination (:target)',
    'ivr_editor_target_invalid' => 'Choose an available destination for this tenant, or enter a valid value for this type.',
    'ivr_editor_legacy_action' => 'Legacy action (:action)',
    'ivr_editor_legacy_action_help' => 'This legacy action needs a supported destination before it can route calls.',
    'ivr_editor_kind_extension' => 'Extension',
    'ivr_editor_kind_ring_group' => 'Ring group',
    'ivr_editor_kind_voicemail' => 'Voicemail',
    'ivr_editor_kind_conference' => 'Conference',
    'ivr_editor_kind_queue' => 'Queue',
    'ivr_editor_kind_external' => 'External number',
    'ivr_editor_kind_playback' => 'Play a tenant recording',
    'ivr_editor_kind_sound' => 'Play a FreeSWITCH sound',
    'ivr_editor_kind_submenu' => 'IVR menu',
    'ivr_editor_kind_back' => 'Previous menu',
    'ivr_editor_kind_top' => 'First menu',
    'ivr_editor_kind_exit' => 'Exit menu',
];
