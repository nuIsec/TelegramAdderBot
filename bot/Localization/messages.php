<?php

declare(strict_types=1);

return [
    'en' => [
        // Main Menu & Transparent Buttons
        'welcome' => "Welcome.\nChoose an action from the menu below:",
        'btn_add_account' => '[ Add Account ]',
        'btn_extract_ids' => '[ Extracting IDs ]',
        'btn_add_members' => '[ Add Members ]',
        'btn_info' => '[ Information ]',
        'btn_lang' => '[ Language ]',
        'btn_admin' => '[ Admin Panel ]',
        'btn_back' => '[ Back ]',
        'btn_next' => '[ Next ]',
        'btn_confirm' => '[ Confirm ]',
        'btn_cancel' => '[ Cancel ]',
        'btn_main_menu' => '[ Main Menu ]',
        'btn_check_sub' => '[ Check Subscription ]',
        'operation_cancelled' => 'Operation cancelled.',
        'maintenance_active' => 'The bot is currently under maintenance. Please try again later.',

        // Language
        'choose_language' => 'Select your preferred language:',
        'language_updated' => 'Language updated to :lang.',

        // Force Subscribe (User Side)
        'force_sub_required' => "Access requires subscribing to the channel(s) below first.\nJoin them, then press [ Check Subscription ].",
        'force_sub_not_joined' => 'You are not subscribed to all required channels yet.',
        'force_sub_verified' => 'Subscription verified. You can now use the bot.',

        // MTProto Config Error
        'mtproto_missing_credentials' => 'Telegram API_ID and API_HASH are not configured in .env.',
        'mtproto_missing_library' => 'MadelineProto is not installed. Run "composer install" on the server to enable user-session MTProto operations.',

        // Add Account
        'add_account_prompt_phone' => "Send the Telegram phone number in international format (e.g. +14155552671):",
        'add_account_invalid_phone' => 'Invalid phone number. Use international format starting with + (e.g. +14155552671).',
        'add_account_already_exists' => 'This phone number is already registered.',
        'add_account_sending_code' => 'Sending verification code via Telegram...',
        'add_account_prompt_code' => 'Enter the verification code sent to your Telegram account:',
        'add_account_invalid_code' => 'Invalid verification code. Please enter the digits you received:',
        'add_account_prompt_2fa' => 'Two-step verification is enabled on this account. Enter your 2FA password:',
        'add_account_invalid_2fa' => 'Incorrect 2FA password. Please try again:',
        'add_account_success' => "Account saved successfully.\nPhone: :phone\nName: :label",
        'add_account_error' => 'Account login failed: :error',
        'no_saved_accounts' => 'No saved Telegram accounts found. Add an account first.',

        // Extracting IDs
        'extract_select_account' => 'Select the saved account to use for extraction:',
        'extract_prompt_target' => 'Send the target Group or Channel (username @name, invite/link, or numeric ID):',
        'extract_invalid_target' => 'Invalid group or channel reference. Send a valid @username, link, or numeric ID.',
        'extract_starting' => 'Preparing extraction...',
        'extract_done' => 'Extracted (:count) ID',
        'extract_csv_caption' => 'Extracted (:count) ID — ids.csv',
        'extract_failed' => 'Extraction failed: :error',

        // Add Members
        'add_members_select_account' => 'Select the saved account that will perform member additions:',
        'add_members_prompt_target' => 'Send the username of the target channel/group you want to add members to (e.g. @targetgroup):',
        'add_members_admin_notice' => "Target selected: :target\n\nNotice: The bot must be an admin in the channel/group in order to verify that member additions succeed.\n\nPress [ Next ] to continue or [ Back ] to change the target.",
        'add_members_prompt_delay' => 'Enter the delay in seconds between each addition and the next (e.g. 5):',
        'add_members_invalid_delay' => 'Invalid delay. Enter a whole number of seconds (0 to 3600).',
        'add_members_confirm_summary' => "Review your configuration:\nAccount: :phone\nTarget: :target\nDelay: :delay seconds\n\nPress [ Confirm ] to start.",
        'add_members_bot_not_admin' => 'Verification failed: the bot is not an admin in :target. Promote the bot as admin in that channel/group and try again.',
        'add_members_prompt_source' => "Confirmed. Now send the ids.csv file (or a source group/channel @username) containing the member IDs to add to :target:",
        'add_members_invalid_csv' => 'Could not read valid user IDs from the provided file or target.',
        'add_members_running' => "Adding members to :target...\nProgress: :bar :percent%",
        'add_members_finished' => "Member addition completed.\nTarget: :target\nAdded: :added\nSkipped/Failed: :failed",
        'add_members_failed' => 'Member addition error: :error',

        // Information
        'info_text' => "Project Concept:\n"
            . "Adapted from Telegram-Members-Adder (saifalisew1508), this PHP bot combines Telegram Bot API menus with MTProto user-session automation.\n"
            . "- Account Manager: Links Telegram accounts via phone + OTP (+ 2FA) and stores isolated user sessions.\n"
            . "- ID Extraction: Connects via your saved session to a target group/channel, streams live 0%-100% progress, sends ids.csv, and deletes the file from server storage immediately.\n"
            . "- Member Addition: Selects a saved account, targets a channel/group (verifying bot admin status), applies your configured delay in seconds, and adds members via MTProto.\n\n"
            . "Commands:\n"
            . "/start - Open main menu\n"
            . "/addaccount - Link a Telegram account\n"
            . "/extract - Extract IDs from a group/channel to ids.csv\n"
            . "/addmembers - Add members to a target group/channel\n"
            . "/info - Project concept & command guide\n"
            . "/lang - Switch language (en, ar, es, ru, zh)\n"
            . "/admin - Admin panel (ADMIN_IDS only)\n"
            . "/help - Show commands",

        // Admin Panel
        'admin_denied' => 'Access denied. Your Telegram ID is not authorized in ADMIN_IDS.',
        'admin_title' => "Admin Panel\nDefault Language: :lang\nMaintenance: :maintenance\nForce-Sub Channels: :channels",
        'admin_status_on' => 'ON',
        'admin_status_off' => 'OFF',
        'admin_btn_force_sub' => '[ Force Subscribe ]',
        'admin_btn_default_lang' => '[ Default Language ]',
        'admin_btn_stats' => '[ Bot Statistics ]',
        'admin_btn_maintenance' => '[ Toggle Maintenance ]',
        'admin_btn_broadcast' => '[ Broadcast Notice ]',
        'admin_btn_fs_add' => '[ Add Channel ]',
        'admin_btn_fs_remove' => '[ Remove Channel ]',
        'admin_fs_menu' => "Force Subscribe Management\nActive channels (:count):\n:list",
        'admin_fs_empty' => 'None configured.',
        'admin_fs_prompt_add' => 'Send the channel @username or numeric ID (-100...). The bot must already be a member/admin in that channel:',
        'admin_fs_bot_not_in_channel' => 'Cannot add channel: the bot is NOT a member or admin of :channel. Add the bot to the channel first and retry.',
        'admin_fs_bot_not_admin_warn' => 'Warning: the bot is only a regular member (not admin) in :channel. Promote the bot to admin for reliable subscription checks.',
        'admin_fs_added' => 'Force Subscribe channel added: :channel',
        'admin_fs_already_added' => 'This channel is already in the Force Subscribe list.',
        'admin_fs_choose_remove' => 'Select a channel to remove:',
        'admin_fs_removed' => 'Channel removed from Force Subscribe.',
        'admin_fs_check_error' => 'Could not verify channel :channel: :error',
        'admin_default_lang_prompt' => 'Select the default language for new users entering the bot:',
        'admin_default_lang_updated' => 'Default language for new users set to :lang.',
        'admin_stats_text' => "Bot Statistics\nUsers: :users\nLinked Accounts: :accounts\nForce-Sub Channels: :channels\nDefault Language: :lang\nMaintenance Mode: :maintenance",
        'admin_maintenance_toggled' => 'Maintenance mode is now :state.',
        'admin_broadcast_prompt' => 'Send the notice text to broadcast to all registered bot users:',
        'admin_broadcast_confirm' => "Broadcast preview:\n\n:message\n\nSend to :count users?",
        'admin_broadcast_done' => "Broadcast completed.\nSent: :sent\nFailed: :failed",
    ],

    'ar' => [
        'welcome' => "مرحباً بك.\nاختر الإجراء المطلوب من القائمة أدناه:",
        'btn_add_account' => '[ إضافة حساب ]',
        'btn_extract_ids' => '[ استخراج IDs ]',
        'btn_add_members' => '[ إضافة أعضاء ]',
        'btn_info' => '[ معلومات ]',
        'btn_lang' => '[ اللغة ]',
        'btn_admin' => '[ لوحة الإدارة ]',
        'btn_back' => '[ رجوع ]',
        'btn_next' => '[ التالي ]',
        'btn_confirm' => '[ تأكيد ]',
        'btn_cancel' => '[ إلغاء ]',
        'btn_main_menu' => '[ القائمة الرئيسية ]',
        'btn_check_sub' => '[ تحقق من الاشتراك ]',
        'operation_cancelled' => 'تم إلغاء العملية.',
        'maintenance_active' => 'البوت قيد الصيانة حالياً. يرجى المحاولة لاحقاً.',

        'choose_language' => 'اختر لغتك المفضلة:',
        'language_updated' => 'تم تغيير اللغة إلى :lang.',

        'force_sub_required' => "يتطلب استخدام البوت الاشتراك في القناة/القنوات التالية أولاً.\nاشترك ثم اضغط على [ تحقق من الاشتراك ].",
        'force_sub_not_joined' => 'لم تشترك في جميع القنوات المطلوبة بعد.',
        'force_sub_verified' => 'تم التحقق من الاشتراك. يمكنك الآن استخدام البوت.',

        'mtproto_missing_credentials' => 'لم يتم ضبط API_ID و API_HASH في ملف .env.',
        'mtproto_missing_library' => 'مكتبة MadelineProto غير مثبتة. قم بتشغيل "composer install" على الخادم لتفعيل جلسات MTProto.',

        'add_account_prompt_phone' => 'أرسل رقم الهاتف بالصيغة الدولية (مثال: +966501234567):',
        'add_account_invalid_phone' => 'رقم هاتف غير صالح. استخدم الصيغة الدولية التي تبدأ بـ +.',
        'add_account_already_exists' => 'هذا الرقم مسجل مسبقاً.',
        'add_account_sending_code' => 'جاري إرسال رمز التحقق عبر تيليجرام...',
        'add_account_prompt_code' => 'أدخل رمز التحقق المرسل إلى حسابك في تيليجرام:',
        'add_account_invalid_code' => 'رمز التحقق غير صحيح. يرجى إدخال الأرقام الصحيحة:',
        'add_account_prompt_2fa' => 'التحقق بخطوتين مفعل على هذا الحساب. أدخل كلمة مرور 2FA:',
        'add_account_invalid_2fa' => 'كلمة مرور 2FA غير صحيحة. حاول مرة أخرى:',
        'add_account_success' => "تم حفظ الحساب بنجاح.\nالرقم: :phone\nالاسم: :label",
        'add_account_error' => 'فشل تسجيل الدخول: :error',
        'no_saved_accounts' => 'لا توجد حسابات تيليجرام محفوظة. قم بإضافة حساب أولاً.',

        'extract_select_account' => 'اختر الحساب المحفوظ لاستخدامه في الاستخراج:',
        'extract_prompt_target' => 'أرسل رابط أو معرف أو يوزر المجموعة أو القناة المستهدفة:',
        'extract_invalid_target' => 'معرف غير صالح. أرسل @username أو رابطاً أو معرفاً رقمياً صحيحاً.',
        'extract_starting' => 'جاري بدء الاستخراج...',
        'extract_done' => 'تم استخراج (:count) ID',
        'extract_csv_caption' => 'تم استخراج (:count) ID — ids.csv',
        'extract_failed' => 'فشل الاستخراج: :error',

        'add_members_select_account' => 'اختر الحساب المحفوظ الذي سيقوم بعملية الإضافة:',
        'add_members_prompt_target' => 'أرسل معرف (username) القناة أو المجموعة المستهدفة لإضافة الأعضاء إليها (مثال: @targetgroup):',
        'add_members_admin_notice' => "تم تحديد الهدف: :target\n\nتنبيه: يجب أن يكون البوت مشرفاً (Admin) في القناة/المجموعة للتحقق من نجاح عمليات إضافة الأعضاء.\n\nاضغط [ التالي ] للمتابعة أو [ رجوع ] للتعديل.",
        'add_members_prompt_delay' => 'أدخل مدة التأخير بالثواني بين كل إضافة والأخرى (مثال: 5):',
        'add_members_invalid_delay' => 'قيمة غير صالحة. أدخل عدداً صحيحاً من الثواني (0 إلى 3600).',
        'add_members_confirm_summary' => "مراجعة الإعدادات:\nالحساب: :phone\nالهدف: :target\nالتأخير: :delay ثانية\n\nاضغط [ تأكيد ] لبدء التنفيذ.",
        'add_members_bot_not_admin' => 'فشل التحقق: البوت ليس مشرفاً في :target. قم بترقية البوت إلى مشرف ثم أعد المحاولة.',
        'add_members_prompt_source' => 'تم التأكيد. أرسل الآن ملف ids.csv (أو معرف مجموعة/قناة مصدر) يحتوي على المعرفات لإضافتها إلى :target:',
        'add_members_invalid_csv' => 'تعذر قراءة معرفات مستخدمين صالحة من الملف أو المصدر.',
        'add_members_running' => "جاري إضافة الأعضاء إلى :target...\nالتقدم: :bar :percent%",
        'add_members_finished' => "اكتملت عملية إضافة الأعضاء.\nالهدف: :target\nتمت الإضافة: :added\nتم التخطي/فشل: :failed",
        'add_members_failed' => 'خطأ أثناء إضافة الأعضاء: :error',

        'info_text' => "فكرة المشروع:\n"
            . "بوت PHP مستوحى ومكيّف من مشروع Telegram-Members-Adder (saifalisew1508)، يجمع بين واجهة Bot API وجلسات MTProto.\n"
            . "- إدارة الحسابات: ربط حسابات تيليجرام عبر الرقم ورمز التحقق (+ 2FA) وحفظ الجلسات بأمان.\n"
            . "- استخراج IDs: الاتصال عبر الجلسة المحفوظة لاستخراج المعرفات مع شريط تقدم حي من 0% إلى 100% وإرسال ملف ids.csv ثم حذفه فوراً من الخادم.\n"
            . "- إضافة الأعضاء: اختيار الحساب وتحديد القناة/المجموعة (مع التحقق من أن البوت مشرف) وتعيين التأخير بالثواني ثم التنفيذ.\n\n"
            . "الأوامر:\n"
            . "/start - القائمة الرئيسية\n"
            . "/addaccount - إضافة حساب تيليجرام\n"
            . "/extract - استخراج IDs إلى ملف ids.csv\n"
            . "/addmembers - إضافة أعضاء إلى قناة/مجموعة\n"
            . "/info - فكرة المشروع والأوامر\n"
            . "/lang - تغيير اللغة\n"
            . "/admin - لوحة الإدارة (للمشرفين فقط)\n"
            . "/help - عرض المساعدة",

        'admin_denied' => 'غير مصرح لك. معرفك غير مدرج في ADMIN_IDS.',
        'admin_title' => "لوحة الإدارة\nاللغة الافتراضية: :lang\nوضع الصيانة: :maintenance\nقنوات الاشتراك الإجباري: :channels",
        'admin_status_on' => 'مفعل',
        'admin_status_off' => 'معطل',
        'admin_btn_force_sub' => '[ الاشتراك الإجباري ]',
        'admin_btn_default_lang' => '[ اللغة الافتراضية ]',
        'admin_btn_stats' => '[ إحصائيات البوت ]',
        'admin_btn_maintenance' => '[ تبديل الصيانة ]',
        'admin_btn_broadcast' => '[ إذاعة إشعار ]',
        'admin_btn_fs_add' => '[ إضافة قناة ]',
        'admin_btn_fs_remove' => '[ حذف قناة ]',
        'admin_fs_menu' => "إدارة الاشتراك الإجباري\nالقنوات المفعلة (:count):\n:list",
        'admin_fs_empty' => 'لا توجد قنوات مضافة.',
        'admin_fs_prompt_add' => 'أرسل معرف القناة (@username) أو الرقمي (-100...). يجب أن يكون البوت عضواً/مشرفاً في القناة أولاً:',
        'admin_fs_bot_not_in_channel' => 'لا يمكن إضافة القناة: البوت ليس عضواً أو مشرفاً في :channel. أضف البوت إلى القناة أولاً ثم أعد المحاولة.',
        'admin_fs_bot_not_admin_warn' => 'تنبيه: البوت عضو عادي فقط (وليس مشرفاً) في :channel. يفضل ترقية البوت لمشرف لضمان دقة التحقق.',
        'admin_fs_added' => 'تمت إضافة قناة الاشتراك الإجباري: :channel',
        'admin_fs_already_added' => 'هذه القناة مضافة بالفعل.',
        'admin_fs_choose_remove' => 'اختر القناة المراد حذفها:',
        'admin_fs_removed' => 'تم حذف القناة من الاشتراك الإجباري.',
        'admin_fs_check_error' => 'تعذر التحقق من القناة :channel: :error',
        'admin_default_lang_prompt' => 'اختر اللغة الافتراضية للمستخدمين الجدد عند دخول البوت:',
        'admin_default_lang_updated' => 'تم تعيين اللغة الافتراضية للمستخدمين الجدد إلى :lang.',
        'admin_stats_text' => "إحصائيات البوت\nالمستخدمون: :users\nالحسابات المربوطة: :accounts\nقنوات الاشتراك الإجباري: :channels\nاللغة الافتراضية: :lang\nوضع الصيانة: :maintenance",
        'admin_maintenance_toggled' => 'حالة الصيانة الآن: :state.',
        'admin_broadcast_prompt' => 'أرسل نص الإشعار المراد إذاعته لجميع مستخدمي البوت:',
        'admin_broadcast_confirm' => "معاينة الإشعار:\n\n:message\n\nإرسال إلى :count مستخدم؟",
        'admin_broadcast_done' => "اكتملت الإذاعة.\nتم الإرسال: :sent\nفشل: :failed",
    ],

    'es' => [
        'welcome' => "Bienvenido.\nElige una opción del menú:",
        'btn_add_account' => '[ Añadir cuenta ]',
        'btn_extract_ids' => '[ Extraer IDs ]',
        'btn_add_members' => '[ Añadir miembros ]',
        'btn_info' => '[ Información ]',
        'btn_lang' => '[ Idioma ]',
        'btn_admin' => '[ Panel Admin ]',
        'btn_back' => '[ Atrás ]',
        'btn_next' => '[ Siguiente ]',
        'btn_confirm' => '[ Confirmar ]',
        'btn_cancel' => '[ Cancelar ]',
        'btn_main_menu' => '[ Menú principal ]',
        'btn_check_sub' => '[ Verificar suscripción ]',
        'operation_cancelled' => 'Operación cancelada.',
        'maintenance_active' => 'El bot está en mantenimiento. Inténtalo más tarde.',

        'choose_language' => 'Selecciona tu idioma preferido:',
        'language_updated' => 'Idioma actualizado a :lang.',

        'force_sub_required' => "Debes suscribirte primero a los siguientes canales.\nÚnete y pulsa [ Verificar suscripción ].",
        'force_sub_not_joined' => 'Aún no estás suscrito a todos los canales requeridos.',
        'force_sub_verified' => 'Suscripción verificada. Ya puedes usar el bot.',

        'mtproto_missing_credentials' => 'API_ID y API_HASH de Telegram no están configurados en .env.',
        'mtproto_missing_library' => 'MadelineProto no está instalado. Ejecuta "composer install" en el servidor.',

        'add_account_prompt_phone' => 'Envía el número de teléfono en formato internacional (ej. +34600112233):',
        'add_account_invalid_phone' => 'Número inválido. Usa el formato internacional con +.',
        'add_account_already_exists' => 'Este número ya está registrado.',
        'add_account_sending_code' => 'Enviando código de verificación por Telegram...',
        'add_account_prompt_code' => 'Introduce el código de verificación enviado a tu cuenta:',
        'add_account_invalid_code' => 'Código inválido. Introduce los dígitos recibidos:',
        'add_account_prompt_2fa' => 'Esta cuenta tiene verificación en dos pasos. Introduce tu contraseña 2FA:',
        'add_account_invalid_2fa' => 'Contraseña 2FA incorrecta. Inténtalo de nuevo:',
        'add_account_success' => "Cuenta guardada correctamente.\nTeléfono: :phone\nNombre: :label",
        'add_account_error' => 'Error de inicio de sesión: :error',
        'no_saved_accounts' => 'No hay cuentas guardadas. Añade una cuenta primero.',

        'extract_select_account' => 'Selecciona la cuenta guardada para la extracción:',
        'extract_prompt_target' => 'Envía el Grupo o Canal objetivo (@usuario, enlace o ID numérico):',
        'extract_invalid_target' => 'Referencia inválida. Envía un @usuario, enlace o ID válido.',
        'extract_starting' => 'Preparando extracción...',
        'extract_done' => 'Se extrajeron (:count) ID',
        'extract_csv_caption' => 'Se extrajeron (:count) ID — ids.csv',
        'extract_failed' => 'Error al extraer: :error',

        'add_members_select_account' => 'Selecciona la cuenta guardada que añadirá los miembros:',
        'add_members_prompt_target' => 'Envía el @usuario del canal o grupo destino (ej. @migrupo):',
        'add_members_admin_notice' => "Destino seleccionado: :target\n\nAviso: El bot debe ser administrador en el canal/grupo para verificar que las incorporaciones tengan éxito.\n\nPulsa [ Siguiente ] para continuar o [ Atrás ] para cambiarlo.",
        'add_members_prompt_delay' => 'Introduce el retraso en segundos entre cada adición (ej. 5):',
        'add_members_invalid_delay' => 'Retraso inválido. Introduce un número entero de segundos (0 a 3600).',
        'add_members_confirm_summary' => "Resumen de configuración:\nCuenta: :phone\nDestino: :target\nRetraso: :delay s\n\nPulsa [ Confirmar ] para iniciar.",
        'add_members_bot_not_admin' => 'Verificación fallida: el bot no es administrador en :target. Promueve el bot a administrador e inténtalo de nuevo.',
        'add_members_prompt_source' => 'Confirmado. Envía ahora el archivo ids.csv (o un @usuario de grupo/canal origen) para añadir miembros a :target:',
        'add_members_invalid_csv' => 'No se pudieron leer IDs válidos del archivo o fuente.',
        'add_members_running' => "Añadiendo miembros a :target...\nProgreso: :bar :percent%",
        'add_members_finished' => "Proceso finalizado.\nDestino: :target\nAñadidos: :added\nOmitidos/Fallidos: :failed",
        'add_members_failed' => 'Error al añadir miembros: :error',

        'info_text' => "Concepto del proyecto:\n"
            . "Adaptado de Telegram-Members-Adder (saifalisew1508), este bot en PHP combina Bot API con sesiones MTProto.\n"
            . "- Gestión de cuentas: Vincula cuentas con teléfono + OTP (+ 2FA).\n"
            . "- Extracción de IDs: Extrae IDs con barra de progreso 0%-100%, envía ids.csv y elimina el archivo del servidor al instante.\n"
            . "- Añadir miembros: Selecciona cuenta, verifica que el bot sea admin en el destino, aplica tu retraso en segundos y añade miembros.\n\n"
            . "Comandos:\n"
            . "/start - Menú principal\n"
            . "/addaccount - Añadir cuenta\n"
            . "/extract - Extraer IDs a ids.csv\n"
            . "/addmembers - Añadir miembros\n"
            . "/info - Información del proyecto\n"
            . "/lang - Cambiar idioma\n"
            . "/admin - Panel de administración\n"
            . "/help - Ayuda",

        'admin_denied' => 'Acceso denegado. Tu ID no está en ADMIN_IDS.',
        'admin_title' => "Panel Admin\nIdioma predeterminado: :lang\nMantenimiento: :maintenance\nCanales obligatorios: :channels",
        'admin_status_on' => 'ACTIVO',
        'admin_status_off' => 'INACTIVO',
        'admin_btn_force_sub' => '[ Suscripción obligatoria ]',
        'admin_btn_default_lang' => '[ Idioma predeterminado ]',
        'admin_btn_stats' => '[ Estadísticas ]',
        'admin_btn_maintenance' => '[ Alternar mantenimiento ]',
        'admin_btn_broadcast' => '[ Difundir aviso ]',
        'admin_btn_fs_add' => '[ Añadir canal ]',
        'admin_btn_fs_remove' => '[ Quitar canal ]',
        'admin_fs_menu' => "Gestión de suscripción obligatoria\nCanales activos (:count):\n:list",
        'admin_fs_empty' => 'Ninguno configurado.',
        'admin_fs_prompt_add' => 'Envía el @usuario o ID (-100...) del canal. El bot ya debe ser miembro/administrador en ese canal:',
        'admin_fs_bot_not_in_channel' => 'No se puede añadir: el bot NO es miembro ni admin en :channel. Añade el bot primero.',
        'admin_fs_bot_not_admin_warn' => 'Aviso: el bot solo es miembro (no admin) en :channel. Conviene hacerlo admin.',
        'admin_fs_added' => 'Canal obligatorio añadido: :channel',
        'admin_fs_already_added' => 'Este canal ya está en la lista.',
        'admin_fs_choose_remove' => 'Selecciona el canal a eliminar:',
        'admin_fs_removed' => 'Canal eliminado de la suscripción obligatoria.',
        'admin_fs_check_error' => 'No se pudo verificar :channel: :error',
        'admin_default_lang_prompt' => 'Elige el idioma predeterminado para los nuevos usuarios:',
        'admin_default_lang_updated' => 'Idioma predeterminado establecido en :lang.',
        'admin_stats_text' => "Estadísticas del Bot\nUsuarios: :users\nCuentas vinculadas: :accounts\nCanales obligatorios: :channels\nIdioma predeterminado: :lang\nMantenimiento: :maintenance",
        'admin_maintenance_toggled' => 'Modo mantenimiento: :state.',
        'admin_broadcast_prompt' => 'Envía el mensaje de aviso para todos los usuarios registrados:',
        'admin_broadcast_confirm' => "Vista previa:\n\n:message\n\n¿Enviar a :count usuarios?",
        'admin_broadcast_done' => "Difusión completada.\nEnviados: :sent\nFallidos: :failed",
    ],

    'ru' => [
        'welcome' => "Добро пожаловать.\nВыберите действие в меню ниже:",
        'btn_add_account' => '[ Добавить аккаунт ]',
        'btn_extract_ids' => '[ Извлечь ID ]',
        'btn_add_members' => '[ Добавить участников ]',
        'btn_info' => '[ Информация ]',
        'btn_lang' => '[ Язык ]',
        'btn_admin' => '[ Панель администратора ]',
        'btn_back' => '[ Назад ]',
        'btn_next' => '[ Далее ]',
        'btn_confirm' => '[ Подтвердить ]',
        'btn_cancel' => '[ Отмена ]',
        'btn_main_menu' => '[ Главное меню ]',
        'btn_check_sub' => '[ Проверить подписку ]',
        'operation_cancelled' => 'Операция отменена.',
        'maintenance_active' => 'Бот находится на техническом обслуживании. Попробуйте позже.',

        'choose_language' => 'Выберите предпочитаемый язык:',
        'language_updated' => 'Язык изменён на :lang.',

        'force_sub_required' => "Для использования бота подпишитесь на канал(ы) ниже.\nЗатем нажмите [ Проверить подписку ].",
        'force_sub_not_joined' => 'Вы ещё не подписаны на все обязательные каналы.',
        'force_sub_verified' => 'Подписка подтверждена. Можете пользоваться ботом.',

        'mtproto_missing_credentials' => 'API_ID и API_HASH не заданы в .env.',
        'mtproto_missing_library' => 'MadelineProto не установлен. Выполните "composer install" на сервере.',

        'add_account_prompt_phone' => 'Отправьте номер телефона в международном формате (например, +79001234567):',
        'add_account_invalid_phone' => 'Неверный формат номера. Используйте международный формат с +.',
        'add_account_already_exists' => 'Этот номер уже зарегистрирован.',
        'add_account_sending_code' => 'Отправка кода подтверждения через Telegram...',
        'add_account_prompt_code' => 'Введите код подтверждения, отправленный в Telegram:',
        'add_account_invalid_code' => 'Неверный код. Введите полученные цифры:',
        'add_account_prompt_2fa' => 'На аккаунте включена двухэтапная аутентификация. Введите пароль 2FA:',
        'add_account_invalid_2fa' => 'Неверный пароль 2FA. Попробуйте ещё раз:',
        'add_account_success' => "Аккаунт успешно сохранён.\nТелефон: :phone\nИмя: :label",
        'add_account_error' => 'Ошибка входа: :error',
        'no_saved_accounts' => 'Нет сохранённых аккаунтов. Сначала добавьте аккаунт.',

        'extract_select_account' => 'Выберите сохранённый аккаунт для извлечения:',
        'extract_prompt_target' => 'Отправьте целевую группу или канал (@username, ссылку или числовой ID):',
        'extract_invalid_target' => 'Некорректная цель. Отправьте @username, ссылку или числовой ID.',
        'extract_starting' => 'Подготовка к извлечению...',
        'extract_done' => 'Извлечено (:count) ID',
        'extract_csv_caption' => 'Извлечено (:count) ID — ids.csv',
        'extract_failed' => 'Ошибка извлечения: :error',

        'add_members_select_account' => 'Выберите сохранённый аккаунт для добавления участников:',
        'add_members_prompt_target' => 'Отправьте @username целевого канала или группы (например, @targetgroup):',
        'add_members_admin_notice' => "Цель выбрана: :target\n\nВажно: Бот должен быть администратором канала/группы, чтобы проверять успешность добавления участников.\n\nНажмите [ Далее ] для продолжения или [ Назад ] для изменения.",
        'add_members_prompt_delay' => 'Введите задержку в секундах между добавлениями (например, 5):',
        'add_members_invalid_delay' => 'Неверная задержка. Введите целое число секунд (от 0 до 3600).',
        'add_members_confirm_summary' => "Проверьте параметры:\nАккаунт: :phone\nЦель: :target\nЗадержка: :delay сек.\n\nНажмите [ Подтвердить ] для запуска.",
        'add_members_bot_not_admin' => 'Проверка не пройдена: бот не является администратором в :target. Назначьте бота администратором и повторите.',
        'add_members_prompt_source' => 'Подтверждено. Отправьте файл ids.csv (или @username исходной группы/канала) для добавления в :target:',
        'add_members_invalid_csv' => 'Не удалось прочитать корректные ID пользователей.',
        'add_members_running' => "Добавление участников в :target...\nПрогресс: :bar :percent%",
        'add_members_finished' => "Добавление завершено.\nЦель: :target\nДобавлено: :added\nПропущено/Ошибки: :failed",
        'add_members_failed' => 'Ошибка добавления: :error',

        'info_text' => "Идея проекта:\n"
            . "Адаптация Telegram-Members-Adder (saifalisew1508) на PHP, объединяющая Telegram Bot API и MTProto-сессии.\n"
            . "- Аккаунты: Вход по номеру и коду (+ 2FA) с сохранением сессий.\n"
            . "- Извлечение ID: Шкала прогресса 0%-100%, отправка ids.csv и мгновенное удаление файла с сервера.\n"
            . "- Добавление участников: Выбор аккаунта, проверка прав администратора бота, задержка в секундах и запуск.\n\n"
            . "Команды:\n"
            . "/start - Главное меню\n"
            . "/addaccount - Добавить аккаунт\n"
            . "/extract - Извлечь ID в ids.csv\n"
            . "/addmembers - Добавить участников\n"
            . "/info - Описание и команды\n"
            . "/lang - Сменить язык\n"
            . "/admin - Панель администратора\n"
            . "/help - Помощь",

        'admin_denied' => 'Доступ запрещён. Ваш ID отсутствует в ADMIN_IDS.',
        'admin_title' => "Панель администратора\nЯзык по умолчанию: :lang\nОбслуживание: :maintenance\nКаналы подписки: :channels",
        'admin_status_on' => 'ВКЛ',
        'admin_status_off' => 'ВЫКЛ',
        'admin_btn_force_sub' => '[ Обязательная подписка ]',
        'admin_btn_default_lang' => '[ Язык по умолчанию ]',
        'admin_btn_stats' => '[ Статистика ]',
        'admin_btn_maintenance' => '[ Режим обслуживания ]',
        'admin_btn_broadcast' => '[ Рассылка уведомления ]',
        'admin_btn_fs_add' => '[ Добавить канал ]',
        'admin_btn_fs_remove' => '[ Удалить канал ]',
        'admin_fs_menu' => "Управление обязательной подпиской\nАктивные каналы (:count):\n:list",
        'admin_fs_empty' => 'Список пуст.',
        'admin_fs_prompt_add' => 'Отправьте @username или ID (-100...) канала. Бот должен уже состоять/быть админом в этом канале:',
        'admin_fs_bot_not_in_channel' => 'Нельзя добавить: бот НЕ является участником или администратором :channel. Сначала добавьте бота в канал.',
        'admin_fs_bot_not_admin_warn' => 'Внимание: бот лишь обычный участник (не админ) в :channel. Рекомендуется выдать права администратора.',
        'admin_fs_added' => 'Канал добавлен в обязательную подписку: :channel',
        'admin_fs_already_added' => 'Этот канал уже добавлен.',
        'admin_fs_choose_remove' => 'Выберите канал для удаления:',
        'admin_fs_removed' => 'Канал удалён из обязательной подписки.',
        'admin_fs_check_error' => 'Не удалось проверить :channel: :error',
        'admin_default_lang_prompt' => 'Выберите язык по умолчанию для новых пользователей:',
        'admin_default_lang_updated' => 'Язык по умолчанию установлен: :lang.',
        'admin_stats_text' => "Статистика бота\nПользователей: :users\nАккаунтов: :accounts\nКаналов подписки: :channels\nЯзык по умолчанию: :lang\nОбслуживание: :maintenance",
        'admin_maintenance_toggled' => 'Режим обслуживания: :state.',
        'admin_broadcast_prompt' => 'Отправьте текст уведомления для рассылки всем пользователям:',
        'admin_broadcast_confirm' => "Предпросмотр:\n\n:message\n\nОтправить :count пользователям?",
        'admin_broadcast_done' => "Рассылка завершена.\nОтправлено: :sent\nОшибок: :failed",
    ],

    'zh' => [
        'welcome' => "欢迎使用。\n请从下方菜单选择操作：",
        'btn_add_account' => '[ 添加账号 ]',
        'btn_extract_ids' => '[ 提取 ID ]',
        'btn_add_members' => '[ 添加成员 ]',
        'btn_info' => '[ 信息 ]',
        'btn_lang' => '[ 语言 ]',
        'btn_admin' => '[ 管理面板 ]',
        'btn_back' => '[ 返回 ]',
        'btn_next' => '[ 下一步 ]',
        'btn_confirm' => '[ 确认 ]',
        'btn_cancel' => '[ 取消 ]',
        'btn_main_menu' => '[ 主菜单 ]',
        'btn_check_sub' => '[ 检查订阅 ]',
        'operation_cancelled' => '操作已取消。',
        'maintenance_active' => '机器人正在维护中，请稍后再试。',

        'choose_language' => '请选择您的首选语言：',
        'language_updated' => '语言已切换为 :lang。',

        'force_sub_required' => "使用前请先订阅以下频道。\n加入后请点击 [ 检查订阅 ]。",
        'force_sub_not_joined' => '您尚未订阅所有必需频道。',
        'force_sub_verified' => '订阅验证通过，现在可以使用机器人了。',

        'mtproto_missing_credentials' => '.env 中未配置 Telegram API_ID 和 API_HASH。',
        'mtproto_missing_library' => '未安装 MadelineProto。请在服务器上运行 "composer install"。',

        'add_account_prompt_phone' => '请发送国际格式的手机号（例如 +8613800138000）：',
        'add_account_invalid_phone' => '手机号格式无效，请使用以 + 开头的国际格式。',
        'add_account_already_exists' => '该手机号已注册。',
        'add_account_sending_code' => '正在通过 Telegram 发送验证码...',
        'add_account_prompt_code' => '请输入 Telegram 收到的验证码：',
        'add_account_invalid_code' => '验证码无效，请重新输入数字验证码：',
        'add_account_prompt_2fa' => '该账号已开启两步验证，请输入 2FA 密码：',
        'add_account_invalid_2fa' => '2FA 密码错误，请重试：',
        'add_account_success' => "账号保存成功。\n手机号: :phone\n名称: :label",
        'add_account_error' => '登录失败：:error',
        'no_saved_accounts' => '暂无已保存的 Telegram 账号，请先添加账号。',

        'extract_select_account' => '选择用于提取的已保存账号：',
        'extract_prompt_target' => '请发送目标群组或频道（@用户名、邀请链接或数字 ID）：',
        'extract_invalid_target' => '目标格式无效，请发送有效的 @用户名、链接或数字 ID。',
        'extract_starting' => '正在准备提取...',
        'extract_done' => '已提取 (:count) ID',
        'extract_csv_caption' => '已提取 (:count) ID — ids.csv',
        'extract_failed' => '提取失败：:error',

        'add_members_select_account' => '选择用于执行添加操作的已保存账号：',
        'add_members_prompt_target' => '请发送目标频道或群组的用户名（例如 @targetgroup）：',
        'add_members_admin_notice' => "已选择目标：:target\n\n提示：机器人必须是该频道/群组的管理员，才能验证成员是否添加成功。\n\n点击 [ 下一步 ] 继续，或点击 [ 返回 ] 修改。",
        'add_members_prompt_delay' => '请输入每次添加之间的间隔秒数（例如 5）：',
        'add_members_invalid_delay' => '间隔无效，请输入 0 到 3600 之间的整数秒数。',
        'add_members_confirm_summary' => "请确认配置：\n账号：:phone\n目标：:target\n间隔：:delay 秒\n\n点击 [ 确认 ] 开始执行。",
        'add_members_bot_not_admin' => '验证失败：机器人不是 :target 的管理员。请将机器人设为管理员后再试。',
        'add_members_prompt_source' => '已确认。请发送包含待添加成员 ID 的 ids.csv 文件（或源群组/频道 @用户名）以添加到 :target：',
        'add_members_invalid_csv' => '无法从文件或来源读取有效的用户 ID。',
        'add_members_running' => "正在向 :target 添加成员...\n进度：:bar :percent%",
        'add_members_finished' => "成员添加完成。\n目标：:target\n成功添加：:added\n跳过/失败：:failed",
        'add_members_failed' => '添加成员出错：:error',

        'info_text' => "项目说明：\n"
            . "本 PHP 机器人改编自 Telegram-Members-Adder (saifalisew1508)，结合 Bot API 菜单与 MTProto 用户会话。\n"
            . "- 账号管理：通过手机号与验证码（及 2FA）登录并保存独立会话。\n"
            . "- 提取 ID：实时更新 0%-100% 进度条，发送 ids.csv 后立即从服务器删除文件。\n"
            . "- 添加成员：选择账号、设置目标（验证机器人管理员身份）与间隔秒数后执行。\n\n"
            . "指令列表：\n"
            . "/start - 打开主菜单\n"
            . "/addaccount - 添加账号\n"
            . "/extract - 提取 ID 到 ids.csv\n"
            . "/addmembers - 添加成员到群组/频道\n"
            . "/info - 查看项目说明与指令\n"
            . "/lang - 切换语言\n"
            . "/admin - 管理面板（仅限 ADMIN_IDS）\n"
            . "/help - 帮助",

        'admin_denied' => '拒绝访问。您的用户 ID 未列在 ADMIN_IDS 中。',
        'admin_title' => "管理面板\n默认语言：:lang\n维护模式：:maintenance\n强制订阅频道：:channels",
        'admin_status_on' => '开启',
        'admin_status_off' => '关闭',
        'admin_btn_force_sub' => '[ 强制订阅 ]',
        'admin_btn_default_lang' => '[ 默认语言 ]',
        'admin_btn_stats' => '[ 机器人统计 ]',
        'admin_btn_maintenance' => '[ 切换维护模式 ]',
        'admin_btn_broadcast' => '[ 群发通知 ]',
        'admin_btn_fs_add' => '[ 添加频道 ]',
        'admin_btn_fs_remove' => '[ 移除频道 ]',
        'admin_fs_menu' => "强制订阅管理\n已启用频道 (:count)：\n:list",
        'admin_fs_empty' => '暂无配置频道。',
        'admin_fs_prompt_add' => '请发送频道 @用户名 或数字 ID (-100...)。机器人必须已是该频道成员/管理员：',
        'admin_fs_bot_not_in_channel' => '无法添加：机器人不是 :channel 的成员或管理员。请先将机器人加入频道。',
        'admin_fs_bot_not_admin_warn' => '警告：机器人在 :channel 中仅是普通成员（非管理员），建议设为管理员。',
        'admin_fs_added' => '已添加强制订阅频道：:channel',
        'admin_fs_already_added' => '该频道已在强制订阅列表中。',
        'admin_fs_choose_remove' => '选择要移除的频道：',
        'admin_fs_removed' => '已从强制订阅中移除该频道。',
        'admin_fs_check_error' => '无法验证频道 :channel：:error',
        'admin_default_lang_prompt' => '请选择新用户进入机器人时的默认语言：',
        'admin_default_lang_updated' => '新用户默认语言已设置为 :lang。',
        'admin_stats_text' => "机器人统计\n用户数：:users\n已绑定账号：:accounts\n强制订阅频道：:channels\n默认语言：:lang\n维护模式：:maintenance",
        'admin_maintenance_toggled' => '维护模式当前状态：:state。',
        'admin_broadcast_prompt' => '请发送要群发给所有已注册用户的通知内容：',
        'admin_broadcast_confirm' => "群发预览：\n\n:message\n\n确定发送给 :count 位用户？",
        'admin_broadcast_done' => "群发完成。\n成功：:sent\n失败：:failed",
    ],
];
