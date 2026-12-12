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
    'ivr_menus_title' => 'Menús IVR',
    'ivr_menu' => 'Menú IVR',
    'create_ivr_menu' => 'Crear Menú IVR',
    'edit_ivr_menu' => 'Editar Menú IVR',
    'ivr_menu_name' => 'Nombre del Menú',
    'ivr_menu_extension' => 'Extensión',
    'ivr_menu_extension_pending' => 'Pendiente de extensión',
    'ivr_menu_deleted' => 'Se eliminó el menú IVR.',
    'ivr_menu_greeting' => 'Saludo',
    'ivr_menu_greeting_placeholder' => 'Mensaje de bienvenida o ruta de archivo de audio',
    'ivr_menu_timeout' => 'Tiempo de espera (segundos)',
    'ivr_menu_options' => 'Opciones',
    'ivr_menu_digit_length' => 'Longitud de Dígitos',
    'ivr_menu_digits' => 'dígitos',
    'ivr_menu_variable' => 'Variable',
    'ivr_menu_loop' => 'Bucle',
    'no_ivr_menus_found' => 'No hay menús IVR configurados aún.',
    'confirm_delete_ivr_menu' => '¿Está seguro de que desea eliminar este menú IVR?',
    'ivr_menu_greeting_tooltip' => 'El mensaje de audio que se reproduce para los llamantes cuando ingresan a este IVR. Suba un archivo .wav en la página Grabaciones.',
    'ivr_menu_timeout_tooltip' => 'Cuánto tiempo (en milisegundos) esperar a que el llamante presione un dígito antes de que se agote el tiempo de espera.',
    'modal_delete_ivr_menu_title' => '¿Eliminar menú IVR?',
    'modal_delete_ivr_menu_confirm' => 'Eliminar menú IVR',
    'modal_delete_ivr_menu_error_title' => 'El menú IVR no se puede eliminar',
    'ivr_menu_max_failures' => 'Máximo de Fallos',
    'ivr_menu_digit_length_hint' => 'Longitud de Dígitos (0 = variable)',
    'ivr_editor_extension_help' => 'Ingrese de 1 a 20 dígitos. Los usuarios pueden marcar este número para acceder al menú.',
    'ivr_editor_call_settings' => 'Configuración de llamadas',
    'ivr_editor_inter_digit_timeout' => 'Tiempo entre dígitos (segundos)',
    'ivr_editor_invalid_limit' => 'Intentos no válidos permitidos',
    'ivr_editor_timeout_limit' => 'Intentos sin entrada permitidos',
    'ivr_editor_min_digits' => 'Longitud mínima de entrada (0 = automática)',
    'ivr_editor_cid_prefix' => 'Prefijo del nombre del identificador de llamada',
    'ivr_editor_ringback' => 'Tono de llamada',
    'ivr_editor_ringback_default' => 'Predeterminado del sistema',
    'ivr_editor_ringback_us-ring' => 'Estados Unidos',
    'ivr_editor_ringback_uk-ring' => 'Reino Unido',
    'ivr_editor_ringback_fr-ring' => 'Francia',
    'ivr_editor_ringback_de-ring' => 'Alemania',
    'ivr_editor_ringback_custom' => 'Tono personalizado',
    'ivr_editor_custom_tone' => 'Secuencia de tonos de FreeSWITCH',
    'ivr_editor_direct_dial' => 'Permitir marcar extensiones directamente',
    'ivr_editor_prompts' => 'Mensajes de audio',
    'ivr_editor_prompt_greeting' => 'Saludo de entrada',
    'ivr_editor_prompt_short' => 'Saludo breve',
    'ivr_editor_prompt_invalid' => 'Mensaje de entrada no válida',
    'ivr_editor_prompt_exit' => 'Mensaje de salida',
    'ivr_editor_current_source' => 'Fuente actual: :source',
    'ivr_editor_source' => 'Fuente',
    'ivr_editor_keep_source' => 'Conservar la fuente actual',
    'ivr_editor_clear_source' => 'Quitar el mensaje actual',
    'ivr_editor_source_recording' => 'Grabación del inquilino',
    'ivr_editor_source_upload' => 'Archivo de audio privado',
    'ivr_editor_source_sound' => 'Sonido de FreeSWITCH',
    'ivr_editor_sound_help' => 'Introduzca una ruta de archivo dentro del directorio de sonidos de FreeSWITCH.',
    'ivr_editor_choose_recording' => 'Seleccione una grabación',
    'ivr_editor_recording_invalid' => 'Seleccione una grabación habilitada y reproducible de este inquilino.',
    'ivr_editor_sound_invalid' => 'Introduzca la ruta de un archivo reproducible en el directorio de sonidos de FreeSWITCH.',
    'ivr_editor_greeting_required' => 'Seleccione un saludo de entrada reproducible antes de guardar.',
    'ivr_editor_fallbacks' => 'Destinos alternativos',
    'ivr_editor_fallback_exit' => 'Al salir del menú',
    'ivr_editor_fallback_invalid' => 'Tras demasiados intentos no válidos',
    'ivr_editor_fallback_timeout' => 'Tras demasiados intentos sin entrada',
    'ivr_editor_options_changed' => 'Otro administrador cambió las opciones del teclado. Vuelva a cargar el menú antes de guardar.',
    'ivr_editor_add_option' => 'Agregar opción',
    'ivr_editor_adding_option' => 'Agregando…',
    'ivr_editor_dtmf' => 'Secuencia de teclas',
    'ivr_editor_return' => 'Volver a este menú',
    'ivr_editor_move_up' => 'Subir opción',
    'ivr_editor_move_down' => 'Bajar opción',
    'ivr_editor_remove_option' => 'Quitar opción',
    'ivr_editor_destination' => 'Tipo de destino',
    'ivr_editor_choose_destination' => 'Seleccione un tipo de destino',
    'ivr_editor_destination_invalid' => 'Seleccione un tipo de destino compatible.',
    'ivr_editor_target' => 'Destino',
    'ivr_editor_choose_target' => 'Seleccione un destino',
    'ivr_editor_saved_target' => 'Destino guardado (:target)',
    'ivr_editor_target_invalid' => 'Seleccione un destino disponible de este inquilino o introduzca un valor válido para este tipo.',
    'ivr_editor_legacy_action' => 'Acción heredada (:action)',
    'ivr_editor_legacy_action_help' => 'Esta acción heredada necesita un destino compatible para poder enrutar llamadas.',
    'ivr_editor_kind_extension' => 'Extensión',
    'ivr_editor_kind_ring_group' => 'Grupo de timbrado',
    'ivr_editor_kind_voicemail' => 'Buzón de voz',
    'ivr_editor_kind_conference' => 'Conferencia',
    'ivr_editor_kind_queue' => 'Cola',
    'ivr_editor_kind_external' => 'Número externo',
    'ivr_editor_kind_playback' => 'Reproducir una grabación del inquilino',
    'ivr_editor_kind_sound' => 'Reproducir un sonido de FreeSWITCH',
    'ivr_editor_kind_submenu' => 'Menú IVR',
    'ivr_editor_kind_back' => 'Menú anterior',
    'ivr_editor_kind_top' => 'Menú inicial',
    'ivr_editor_kind_exit' => 'Salir del menú',
];
