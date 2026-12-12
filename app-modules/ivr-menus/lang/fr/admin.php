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
    'ivr_menus_title' => 'Menus IVR',
    'ivr_menu' => 'Menu IVR',
    'create_ivr_menu' => 'Créer un Menu IVR',
    'edit_ivr_menu' => 'Modifier le Menu IVR',
    'ivr_menu_name' => 'Nom du Menu',
    'ivr_menu_extension' => 'Poste',
    'ivr_menu_extension_pending' => 'En attente d’un numéro de poste',
    'ivr_menu_deleted' => 'Le menu SVI a été supprimé.',
    'ivr_menu_greeting' => 'Message d\'accueil',
    'ivr_menu_greeting_placeholder' => 'Message de bienvenue ou chemin du fichier audio',
    'ivr_menu_timeout' => 'Délai d\'attente (secondes)',
    'ivr_menu_options' => 'Options',
    'ivr_menu_digit_length' => 'Longueur des Chiffres',
    'ivr_menu_digits' => 'chiffres',
    'ivr_menu_variable' => 'Variable',
    'ivr_menu_loop' => 'Boucle',
    'no_ivr_menus_found' => 'Aucun menu IVR configuré pour le moment.',
    'confirm_delete_ivr_menu' => 'Êtes-vous sûr de vouloir supprimer ce menu IVR ?',
    'ivr_menu_greeting_tooltip' => 'Le message audio diffusé aux appelants lorsqu\'ils entrent dans cet IVR. Téléversez un fichier .wav sur la page Enregistrements.',
    'ivr_menu_timeout_tooltip' => 'Combien de temps (en millisecondes) attendre que l\'appelant appuie sur une touche avant l\'expiration du délai.',
    'modal_delete_ivr_menu_title' => 'Supprimer le menu IVR ?',
    'modal_delete_ivr_menu_confirm' => 'Supprimer le menu IVR',
    'modal_delete_ivr_menu_error_title' => 'Le menu IVR ne peut pas être supprimé',
    'ivr_menu_max_failures' => 'Échecs Maximaux',
    'ivr_menu_digit_length_hint' => 'Longueur des Chiffres (0 = variable)',
    'ivr_editor_extension_help' => 'Saisissez de 1 à 20 chiffres. Les appelants peuvent composer ce numéro pour accéder au menu.',
    'ivr_editor_call_settings' => 'Paramètres d’appel',
    'ivr_editor_inter_digit_timeout' => 'Délai entre les chiffres (secondes)',
    'ivr_editor_invalid_limit' => 'Nombre de saisies non valides autorisées',
    'ivr_editor_timeout_limit' => 'Nombre de tentatives sans saisie autorisées',
    'ivr_editor_min_digits' => 'Longueur minimale de saisie (0 = automatique)',
    'ivr_editor_cid_prefix' => 'Préfixe du nom de l’appelant',
    'ivr_editor_ringback' => 'Tonalité de retour d’appel',
    'ivr_editor_ringback_default' => 'Valeur par défaut du système',
    'ivr_editor_ringback_us-ring' => 'États-Unis',
    'ivr_editor_ringback_uk-ring' => 'Royaume-Uni',
    'ivr_editor_ringback_fr-ring' => 'France',
    'ivr_editor_ringback_de-ring' => 'Allemagne',
    'ivr_editor_ringback_custom' => 'Tonalité personnalisée',
    'ivr_editor_custom_tone' => 'Séquence de tonalités FreeSWITCH',
    'ivr_editor_direct_dial' => 'Autoriser la composition directe des postes',
    'ivr_editor_prompts' => 'Messages audio',
    'ivr_editor_prompt_greeting' => 'Message d’accueil',
    'ivr_editor_prompt_short' => 'Message d’accueil court',
    'ivr_editor_prompt_invalid' => 'Message de saisie non valide',
    'ivr_editor_prompt_exit' => 'Message de sortie',
    'ivr_editor_current_source' => 'Source actuelle : :source',
    'ivr_editor_source' => 'Source',
    'ivr_editor_keep_source' => 'Conserver la source actuelle',
    'ivr_editor_clear_source' => 'Retirer le message actuel',
    'ivr_editor_source_recording' => 'Enregistrement du locataire',
    'ivr_editor_source_upload' => 'Fichier audio privé',
    'ivr_editor_source_sound' => 'Son FreeSWITCH',
    'ivr_editor_sound_help' => 'Saisissez un chemin de fichier dans le répertoire des sons de FreeSWITCH.',
    'ivr_editor_choose_recording' => 'Choisir un enregistrement',
    'ivr_editor_recording_invalid' => 'Choisissez un enregistrement activé et lisible de ce locataire.',
    'ivr_editor_sound_invalid' => 'Saisissez le chemin d’un fichier lisible dans le répertoire des sons de FreeSWITCH.',
    'ivr_editor_greeting_required' => 'Choisissez un message d’accueil lisible avant d’enregistrer.',
    'ivr_editor_fallbacks' => 'Destinations de repli',
    'ivr_editor_fallback_exit' => 'À la sortie du menu',
    'ivr_editor_fallback_invalid' => 'Après trop de saisies non valides',
    'ivr_editor_fallback_timeout' => 'Après trop de tentatives sans saisie',
    'ivr_editor_options_changed' => 'Un autre administrateur a modifié les options du clavier. Rechargez le menu avant d’enregistrer.',
    'ivr_editor_add_option' => 'Ajouter une option',
    'ivr_editor_adding_option' => 'Ajout en cours…',
    'ivr_editor_dtmf' => 'Séquence de touches',
    'ivr_editor_return' => 'Revenir à ce menu',
    'ivr_editor_move_up' => 'Déplacer l’option vers le haut',
    'ivr_editor_move_down' => 'Déplacer l’option vers le bas',
    'ivr_editor_remove_option' => 'Retirer l’option',
    'ivr_editor_destination' => 'Type de destination',
    'ivr_editor_choose_destination' => 'Choisir un type de destination',
    'ivr_editor_destination_invalid' => 'Choisissez un type de destination pris en charge.',
    'ivr_editor_target' => 'Destination',
    'ivr_editor_choose_target' => 'Choisir une destination',
    'ivr_editor_saved_target' => 'Destination enregistrée (:target)',
    'ivr_editor_target_invalid' => 'Choisissez une destination disponible pour ce locataire ou saisissez une valeur valide pour ce type.',
    'ivr_editor_legacy_action' => 'Action héritée (:action)',
    'ivr_editor_legacy_action_help' => 'Cette action héritée nécessite une destination prise en charge pour acheminer les appels.',
    'ivr_editor_kind_extension' => 'Poste',
    'ivr_editor_kind_ring_group' => 'Groupe de sonnerie',
    'ivr_editor_kind_voicemail' => 'Messagerie vocale',
    'ivr_editor_kind_conference' => 'Conférence',
    'ivr_editor_kind_queue' => 'File d’attente',
    'ivr_editor_kind_external' => 'Numéro externe',
    'ivr_editor_kind_playback' => 'Lire un enregistrement du locataire',
    'ivr_editor_kind_sound' => 'Lire un son FreeSWITCH',
    'ivr_editor_kind_submenu' => 'Menu SVI',
    'ivr_editor_kind_back' => 'Menu précédent',
    'ivr_editor_kind_top' => 'Premier menu',
    'ivr_editor_kind_exit' => 'Quitter le menu',
];
