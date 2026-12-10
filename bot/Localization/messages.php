<?php

declare(strict_types=1);

return [
    'en' => [
        // Main Menu & Navigation Buttons
        'welcome' => "👋 Welcome to Telegram Adder Bot!\nChoose an action from the menu below:",
        'btn_add_account' => '➕ Add Account',
        'btn_accounts' => '📱 Scan Accounts',
        'btn_verify' => '🔍 Verify :phone',
        'btn_scan_all' => '🔎 Scan All Accounts',
        'btn_monitor_on' => '⏱️ 30s Auto-Verify: ON',
        'btn_monitor_off' => '⏱️ 30s Auto-Verify: OFF',
        'btn_extract_ids' => '🆔 Extract IDs',
        'btn_add_members' => '👥 Add Members',
        'btn_add_extracted' => '👥 Add Extracted (:count)',
        'btn_use_last_extracted' => '🆔 Use Last Extracted (:count)',
        'btn_info' => 'ℹ️ Info',
        'btn_lang' => '🌐 Language',
        'btn_admin' => '🛠️ Admin Panel',
        'btn_back' => '⬅️ Back',
        'btn_next' => '➡️ Next',
        'btn_confirm' => '✅ Confirm',
        'btn_cancel' => '❌ Cancel',
        'btn_pause' => '⏸️ Pause',
        'btn_resume' => '▶️ Resume',
        'btn_stop' => '⏹️ Stop',
        'btn_main_menu' => '🏠 Main Menu',
        'btn_check_sub' => '🔄 Check Subscription',
        'operation_cancelled' => '❌ Operation cancelled.',
        'maintenance_active' => '🚧 The bot is currently under maintenance. Please try again later.',

        // Language
        'choose_language' => '🌐 Select your preferred language:',
        'language_updated' => '✅ Language updated to :lang.',

        // Force Subscribe (User Side)
        'force_sub_required' => "📢 Access requires subscribing to the channel(s) below first.\nJoin them, then tap 🔄 Check Subscription.",
        'force_sub_not_joined' => '⚠️ You are not subscribed to all required channels yet.',
        'force_sub_verified' => '✅ Subscription verified! You can now use the bot.',

        // MTProto Config Error
        'mtproto_missing_credentials' => '⚠️ Telegram API_ID and API_HASH are not configured in .env.',
        'mtproto_missing_library' => '⚠️ MadelineProto is not installed. Run "composer install" on the server to enable MTProto sessions.',

        // Add Account
        'add_account_prompt_phone' => "📱 Send the Telegram phone number in international format (e.g. +14155552671):",
        'add_account_invalid_phone' => '⚠️ Invalid phone number. Use international format starting with + (e.g. +14155552671).',
        'add_account_already_exists' => 'ℹ️ This phone number is already registered.',
        'add_account_sending_code' => '⏳ Sending verification code via Telegram...',
        'add_account_prompt_code' => '🔑 Enter the verification code sent to your Telegram account:',
        'add_account_verifying_code' => '⏳ Verifying code with Telegram...',
        'add_account_invalid_code' => '⚠️ Invalid verification code. Please enter the digits you received:',
        'add_account_prompt_2fa' => '🔐 Two-step verification is enabled on this account. Enter your 2FA password:',
        'add_account_verifying_2fa' => '⏳ Verifying 2FA password...',
        'add_account_invalid_2fa' => '⚠️ Incorrect 2FA password. Please try again:',
        'add_account_success' => "✅ Account saved successfully!\n📱 Phone: :phone\n👤 Name: :label",
        'add_account_error' => '❌ Account login failed: :error',
        'no_saved_accounts' => '⚠️ No saved Telegram accounts found. Add an account first.',

        // Accounts Scan & 30s Session Verification
        'accounts_menu_title' => "📱 Registered Accounts & Session Scan\n⏱️ 30s Auto-Verify: :monitor\n\n:list\n\nTap 🔍 Verify to check an account session now:",
        'accounts_status_active' => '✅ Active',
        'accounts_status_logged_out' => '🔴 Logged Out',
        'accounts_status_disconnected' => '⚠️ Disconnected',
        'accounts_last_checked_never' => 'Never',
        'accounts_verify_ok' => '✅ Session active for :phone (:label).',
        'accounts_verify_logged_out' => '🔴 Session for :phone has been logged out! Please re-add it via ➕ Add Account.',
        'accounts_verify_disconnected' => '⚠️ Session disconnected for :phone: :error',
        'accounts_verify_error' => '⚠️ Verification check failed for :phone: :error',
        'accounts_scan_summary' => "🔎 Account Scan Complete:\n✅ Active: :active\n🔴 Logged Out: :logged_out\n⚠️ Errors: :errors",
        'session_logged_out_alert' => "🚨 Session Alert!\n\n📱 Account :phone has been logged out of its Telegram session.\nTap ➕ Add Account to sign in again.",
        'session_disconnected_alert' => "🚨 Session Disconnected!\n\n📱 Account :phone session was interrupted or disconnected.\n⚠️ Details: :error\n\nOpen 📱 Scan Accounts and tap 🔍 Verify to check again.",

        // Extracting IDs
        'extract_select_account' => '📱 Select the saved account to use for extraction:',
        'extract_prompt_target' => '🎯 Send the target Group or Channel (@username, t.me link, invite link, or numeric ID):',
        'extract_invalid_target' => '⚠️ Invalid group or channel reference. Send a valid @username, link, or numeric ID.',
        'extract_starting' => '⏳ Preparing extraction...',
        'extract_done' => "✅ Extracted :count members (with user_id & access_hash).\n📄 Sending ids.csv...",
        'extract_csv_caption' => '📄 Extracted :count members (user_id + access_hash) — ids.csv',
        'extract_next_hint' => "🆔 Saved :count extracted members for direct adding.\nTap 👥 Add Extracted below or return to 🏠 Main Menu.",
        'extract_failed' => '❌ Extraction failed: :error',

        // Add Members
        'add_members_select_account' => '📱 Select the saved account that will perform member additions:',
        'add_members_prompt_target' => '🎯 Send the target channel/group @username or numeric ID you want to add members to (e.g. @targetgroup):',
        'add_members_admin_notice' => "🎯 Target selected: :target\n\n⚠️ Notice: The bot must be an admin in the channel/group to verify that member additions succeed.\n\nTap ➡️ Next to continue or ⬅️ Back to change the target.",
        'add_members_prompt_delay' => '⏱️ Enter the delay in seconds between each addition and the next (e.g. 5):',
        'add_members_invalid_delay' => '⚠️ Invalid delay. Enter a whole number of seconds (0 to 3600).',
        'add_members_confirm_summary' => "📋 Review your configuration:\n📱 Account: :phone\n🎯 Target: :target\n⏱️ Delay: :delay seconds\n\nTap ✅ Confirm to continue.",
        'add_members_bot_not_admin' => '⚠️ Verification failed: the bot is not an admin in :target. Promote the bot to admin in that channel/group and try again.',
        'add_members_prompt_source' => "✅ Confirmed!\nNow tap 🆔 Use Last Extracted (if available), send an ids.csv file, or send a source group/channel @username to add members to :target:",
        'add_members_invalid_csv' => '⚠️ Could not read valid user IDs or access hashes from the provided file or source.',
        'add_members_no_extracted' => '⚠️ No recent extracted member list found. Send ids.csv or a source group @username.',
        'add_members_running' => "🚀 Adding members to :target...\n📊 Progress: :bar :percent%",
        'add_counter_running' => 'Adding :added::total',
        'add_counter_paused' => '⏸️ Paused :added::total',
        'add_counter_stopped' => '⏹️ Stopped :added::total',
        'add_members_finished' => "✅ Member addition completed!\n🎯 Target: :target\n➕ Added: :added\nℹ️ Already in group: :already_in\n🔒 Privacy restricted: :privacy\n⚠️ Failed/Skipped: :failed",
        'add_members_stopped_by_user' => "\n\n⏹️ Stopped by user.",
        'add_members_stopped_reason' => "\n\n🛑 Stopped early due to Telegram limit/error: :reason",
        'add_members_failed' => '❌ Member addition error: :error',

        // Information
        'info_text' => "ℹ️ About This Bot\n\n"
            . "Built for Telegram account management, live session verification, ID/access_hash extraction, and automated member adding via MTProto.\n"
            . "• ➕ Add Account: Links Telegram accounts via phone + OTP (+ 2FA) with encrypted MySQL storage.\n"
            . "• 📱 Scan Accounts: Live session check via 🔍 Verify plus ⏱️ 30-second auto-verification with instant logout alerts.\n"
            . "• 🆔 Extract IDs: Scrapes public or hidden-member groups/channels, captures user_id & access_hash, sends UTF-8 ids.csv, and cleans up disk files immediately.\n"
            . "• 👥 Add Members: Uses extracted access_hash targets or uploaded ids.csv directly with configurable delays and Telegram RPC error protection.\n\n"
            . "📌 Commands:\n"
            . "/start — Open Main Menu\n"
            . "/addaccount — Link a Telegram account\n"
            . "/accounts — Scan & verify registered sessions\n"
            . "/extract — Extract IDs & access_hash to ids.csv\n"
            . "/addmembers — Add members to a target group/channel\n"
            . "/info — Guide & commands\n"
            . "/lang — Switch language (en, ar, es, ru, zh)\n"
            . "/admin — Admin Panel (ADMIN_IDS only)\n"
            . "/help — Show help",

        // Admin Panel
        'admin_denied' => '⛔ Access denied. Your Telegram ID is not authorized in ADMIN_IDS.',
        'admin_title' => "🛠️ Admin Panel\n🌐 Default Language: :lang\n🚧 Maintenance: :maintenance\n📢 Force-Sub Channels: :channels",
        'admin_status_on' => 'ON',
        'admin_status_off' => 'OFF',
        'admin_btn_force_sub' => '📢 Force Subscribe',
        'admin_btn_default_lang' => '🌐 Default Language',
        'admin_btn_stats' => '📊 Bot Statistics',
        'admin_btn_maintenance' => '🚧 Toggle Maintenance',
        'admin_btn_broadcast' => '📣 Broadcast Notice',
        'admin_btn_fs_add' => '➕ Add Channel',
        'admin_btn_fs_remove' => '🗑️ Remove Channel',
        'admin_fs_menu' => "📢 Force Subscribe Management\nActive channels (:count):\n:list",
        'admin_fs_empty' => 'None configured.',
        'admin_fs_prompt_add' => '📢 Send the channel @username or numeric ID (-100...). The bot must already be a member/admin in that channel:',
        'admin_fs_bot_not_in_channel' => '⚠️ Cannot add channel: the bot is NOT a member or admin of :channel. Add the bot to the channel first and retry.',
        'admin_fs_bot_not_admin_warn' => '⚠️ Warning: the bot is only a regular member (not admin) in :channel. Promote the bot to admin for reliable subscription checks.',
        'admin_fs_added' => '✅ Force Subscribe channel added: :channel',
        'admin_fs_already_added' => 'ℹ️ This channel is already in the Force Subscribe list.',
        'admin_fs_choose_remove' => '🗑️ Select a channel to remove:',
        'admin_fs_removed' => '✅ Channel removed from Force Subscribe.',
        'admin_fs_check_error' => '⚠️ Could not verify channel :channel: :error',
        'admin_default_lang_prompt' => '🌐 Select the default language for new users entering the bot:',
        'admin_default_lang_updated' => '✅ Default language for new users set to :lang.',
        'admin_stats_text' => "📊 Bot Statistics\n👤 Users: :users\n📱 Linked Accounts: :accounts\n📢 Force-Sub Channels: :channels\n🌐 Default Language: :lang\n🚧 Maintenance Mode: :maintenance",
        'admin_maintenance_toggled' => '🚧 Maintenance mode is now :state.',
        'admin_broadcast_prompt' => '📣 Send the notice text to broadcast to all registered bot users:',
        'admin_broadcast_confirm' => "📣 Broadcast Preview:\n\n:message\n\nSend to :count users?",
        'admin_broadcast_done' => "✅ Broadcast completed!\n📤 Sent: :sent\n⚠️ Failed: :failed",
    ],

    'ar' => [
        'welcome' => "👋 مرحباً بك في بوت إدارة وإضافة أعضاء تيليجرام!\nاختر الإجراء المطلوب من القائمة أدناه:",
        'btn_add_account' => '➕ إضافة حساب',
        'btn_accounts' => '📱 فحص الحسابات',
        'btn_verify' => '🔍 تحقق :phone',
        'btn_scan_all' => '🔎 فحص جميع الحسابات',
        'btn_monitor_on' => '⏱️ الفحص كل 30ث: مفعل',
        'btn_monitor_off' => '⏱️ الفحص كل 30ث: معطل',
        'btn_extract_ids' => '🆔 استخراج IDs',
        'btn_add_members' => '👥 إضافة أعضاء',
        'btn_add_extracted' => '👥 إضافة المستخرجين (:count)',
        'btn_use_last_extracted' => '🆔 استخدام آخر استخراج (:count)',
        'btn_info' => 'ℹ️ معلومات',
        'btn_lang' => '🌐 اللغة',
        'btn_admin' => '🛠️ لوحة الإدارة',
        'btn_back' => '⬅️ رجوع',
        'btn_next' => '➡️ التالي',
        'btn_confirm' => '✅ تأكيد',
        'btn_cancel' => '❌ إلغاء',
        'btn_pause' => '⏸️ إيقاف مؤقت',
        'btn_resume' => '▶️ استئناف',
        'btn_stop' => '⏹️ إيقاف كامل',
        'btn_main_menu' => '🏠 القائمة الرئيسية',
        'btn_check_sub' => '🔄 تحقق من الاشتراك',
        'operation_cancelled' => '❌ تم إلغاء العملية.',
        'maintenance_active' => '🚧 البوت قيد الصيانة حالياً. يرجى المحاولة لاحقاً.',

        'choose_language' => '🌐 اختر لغتك المفضلة:',
        'language_updated' => '✅ تم تغيير اللغة إلى :lang.',

        'force_sub_required' => "📢 يتطلب استخدام البوت الاشتراك في القناة/القنوات التالية أولاً.\nاشترك ثم اضغط على 🔄 تحقق من الاشتراك.",
        'force_sub_not_joined' => '⚠️ لم تشترك في جميع القنوات المطلوبة بعد.',
        'force_sub_verified' => '✅ تم التحقق من الاشتراك! يمكنك الآن استخدام البوت.',

        'mtproto_missing_credentials' => '⚠️ لم يتم ضبط API_ID و API_HASH في ملف .env.',
        'mtproto_missing_library' => '⚠️ مكتبة MadelineProto غير مثبتة. قم بتشغيل "composer install" على الخادم لتفعيل جلسات MTProto.',

        'add_account_prompt_phone' => '📱 أرسل رقم الهاتف بالصيغة الدولية (مثال: +966501234567):',
        'add_account_invalid_phone' => '⚠️ رقم هاتف غير صالح. استخدم الصيغة الدولية التي تبدأ بـ +.',
        'add_account_already_exists' => 'ℹ️ هذا الرقم مسجل مسبقاً.',
        'add_account_sending_code' => '⏳ جاري إرسال رمز التحقق عبر تيليجرام...',
        'add_account_prompt_code' => '🔑 أدخل رمز التحقق المرسل إلى حسابك في تيليجرام:',
        'add_account_verifying_code' => '⏳ جاري التحقق من الرمز عبر تيليجرام...',
        'add_account_invalid_code' => '⚠️ رمز التحقق غير صحيح. يرجى إدخال الأرقام الصحيحة:',
        'add_account_prompt_2fa' => '🔐 التحقق بخطوتين مفعل على هذا الحساب. أدخل كلمة مرور 2FA:',
        'add_account_verifying_2fa' => '⏳ جاري التحقق من كلمة مرور 2FA...',
        'add_account_invalid_2fa' => '⚠️ كلمة مرور 2FA غير صحيحة. حاول مرة أخرى:',
        'add_account_success' => "✅ تم حفظ الحساب بنجاح!\n📱 الرقم: :phone\n👤 الاسم: :label",
        'add_account_error' => '❌ فشل تسجيل الدخول: :error',
        'no_saved_accounts' => '⚠️ لا توجد حسابات تيليجرام محفوظة. قم بإضافة حساب أولاً.',

        'accounts_menu_title' => "📱 الحسابات المسجلة وفحص الجلسات\n⏱️ الفحص التلقائي كل 30 ثانية: :monitor\n\n:list\n\nاضغط 🔍 تحقق لفحص جلسة أي حساب الآن:",
        'accounts_status_active' => '✅ نشط',
        'accounts_status_logged_out' => '🔴 مسجل خروج',
        'accounts_status_disconnected' => '⚠️ منقطع',
        'accounts_last_checked_never' => 'لم يُفحص بعد',
        'accounts_verify_ok' => '✅ الجلسة نشطة للحساب :phone (:label).',
        'accounts_verify_logged_out' => '🔴 تم تسجيل الخروج من جلسة الحساب :phone! يرجى إعادة إضافته عبر ➕ إضافة حساب.',
        'accounts_verify_disconnected' => '⚠️ الجلسة منقطعة للحساب :phone: :error',
        'accounts_verify_error' => '⚠️ تعذر التحقق من :phone: :error',
        'accounts_scan_summary' => "🔎 اكتمل فحص الحسابات:\n✅ نشط: :active\n🔴 مسجل خروج: :logged_out\n⚠️ أخطاء: :errors",
        'session_logged_out_alert' => "🚨 تنبيه الجلسة!\n\n📱 الحساب :phone تم تسجيل الخروج من جلسته على تيليجرام.\nاضغط ➕ إضافة حساب لتسجيل الدخول مجدداً.",
        'session_disconnected_alert' => "🚨 انقطاع الجلسة!\n\n📱 الحساب :phone انقطع اتصاله بالجلسة أو توقفت الجلسة.\n⚠️ التفاصيل: :error\n\nافتح 📱 فحص الحسابات واضغط 🔍 تحقق للفحص مرة أخرى.",

        'extract_select_account' => '📱 اختر الحساب المحفوظ لاستخدامه في الاستخراج:',
        'extract_prompt_target' => '🎯 أرسل رابط أو معرف أو يوزر المجموعة أو القناة المستهدفة:',
        'extract_invalid_target' => '⚠️ معرف غير صالح. أرسل @username أو رابطاً أو معرفاً رقمياً صحيحاً.',
        'extract_starting' => '⏳ جاري بدء الاستخراج...',
        'extract_done' => "✅ تم استخراج :count عضو (مع user_id و access_hash).\n📄 جاري إرسال ملف ids.csv...",
        'extract_csv_caption' => '📄 تم استخراج :count عضو (user_id + access_hash) — ids.csv',
        'extract_next_hint' => "🆔 تم حفظ :count عضو مستخرج للإضافة المباشرة.\nاضغط 👥 إضافة المستخرجين بالأسفل أو عد إلى 🏠 القائمة الرئيسية.",
        'extract_failed' => '❌ فشل الاستخراج: :error',

        'add_members_select_account' => '📱 اختر الحساب المحفوظ الذي سيقوم بعملية الإضافة:',
        'add_members_prompt_target' => '🎯 أرسل معرف (@username) أو ID القناة أو المجموعة المستهدفة لإضافة الأعضاء إليها (مثال: @targetgroup):',
        'add_members_admin_notice' => "🎯 تم تحديد الهدف: :target\n\n⚠️ تنبيه: يجب أن يكون البوت مشرفاً (Admin) في القناة/المجموعة للتحقق من نجاح عمليات إضافة الأعضاء.\n\nاضغط ➡️ التالي للمتابعة أو ⬅️ رجوع للتعديل.",
        'add_members_prompt_delay' => '⏱️ أدخل مدة التأخير بالثواني بين كل إضافة والأخرى (مثال: 5):',
        'add_members_invalid_delay' => '⚠️ قيمة غير صالحة. أدخل عدداً صحيحاً من الثواني (0 إلى 3600).',
        'add_members_confirm_summary' => "📋 مراجعة الإعدادات:\n📱 الحساب: :phone\n🎯 الهدف: :target\n⏱️ التأخير: :delay ثانية\n\nاضغط ✅ تأكيد للمتابعة.",
        'add_members_bot_not_admin' => '⚠️ فشل التحقق: البوت ليس مشرفاً في :target. قم بترقية البوت إلى مشرف ثم أعد المحاولة.',
        'add_members_prompt_source' => '✅ تم التأكيد! اختر 🆔 استخدام آخر استخراج (إن وُجد)، أو أرسل ملف ids.csv، أو أرسل معرف مجموعة/قناة مصدر لإضافة الأعضاء إلى :target:',
        'add_members_invalid_csv' => '⚠️ تعذر قراءة معرفات مستخدمين أو access_hash صالحة من الملف أو المصدر.',
        'add_members_no_extracted' => '⚠️ لا توجد قائمة مستخرجة محفوظة حالياً. أرسل ملف ids.csv أو معرف المجموعة المصدر.',
        'add_members_running' => "🚀 جاري إضافة الأعضاء إلى :target...\n📊 التقدم: :bar :percent%",
        'add_counter_running' => 'جاري الإضافة :added::total',
        'add_counter_paused' => '⏸️ متوقف مؤقتاً :added::total',
        'add_counter_stopped' => '⏹️ متوقف بالكامل :added::total',
        'add_members_finished' => "✅ اكتملت عملية إضافة الأعضاء!\n🎯 الهدف: :target\n➕ تمت الإضافة: :added\nℹ️ موجود مسبقاً: :already_in\n🔒 مقيد بالخصوصية: :privacy\n⚠️ فشل/تخطي: :failed",
        'add_members_stopped_by_user' => "\n\n⏹️ تم الإيقاف الكامل بواسطة المستخدم.",
        'add_members_stopped_reason' => "\n\n🛑 توقفت العملية مبكراً بسبب قيد من تيليجرام: :reason",
        'add_members_failed' => '❌ خطأ أثناء إضافة الأعضاء: :error',

        'info_text' => "ℹ️ حول البوت\n\n"
            . "بوت لإدارة حسابات تيليجرام، فحص الجلسات، استخراج المعرفات مع access_hash، وإضافة الأعضاء تلقائياً عبر MTProto.\n"
            . "• ➕ إضافة حساب: ربط الحسابات عبر الرقم ورمز التحقق (+ 2FA) مع تشفير الجلسات في MySQL.\n"
            . "• 📱 فحص الحسابات: زر 🔍 تحقق وفحص تلقائي كل 30 ثانية مع إشعار فوري عند تسجيل خروج أي حساب.\n"
            . "• 🆔 استخراج IDs: سحب الأعضاء (حتى من المجموعات المخفية عبر الرسائل) مع حفظ user_id و access_hash وإرسال ids.csv بترميز UTF-8 ثم حذفه فوراً.\n"
            . "• 👥 إضافة أعضاء: إضافة مباشرة من نتائج الاستخراج أو ملف ids.csv مع احترام التأخير وحماية الحسابات من قيود تيليجرام.\n\n"
            . "📌 الأوامر:\n"
            . "/start — القائمة الرئيسية\n"
            . "/addaccount — إضافة حساب تيليجرام\n"
            . "/accounts — فحص والتحقق من الجلسات المسجلة\n"
            . "/extract — استخراج IDs و access_hash\n"
            . "/addmembers — إضافة أعضاء لقناة/مجموعة\n"
            . "/info — الشرح والأوامر\n"
            . "/lang — تغيير اللغة\n"
            . "/admin — لوحة الإدارة (للمشرفين فقط)\n"
            . "/help — المساعدة",

        'admin_denied' => '⛔ غير مصرح لك. معرفك غير مدرج في ADMIN_IDS.',
        'admin_title' => "🛠️ لوحة الإدارة\n🌐 اللغة الافتراضية: :lang\n🚧 وضع الصيانة: :maintenance\n📢 قنوات الاشتراك الإجباري: :channels",
        'admin_status_on' => 'مفعل',
        'admin_status_off' => 'معطل',
        'admin_btn_force_sub' => '📢 الاشتراك الإجباري',
        'admin_btn_default_lang' => '🌐 اللغة الافتراضية',
        'admin_btn_stats' => '📊 إحصائيات البوت',
        'admin_btn_maintenance' => '🚧 تبديل الصيانة',
        'admin_btn_broadcast' => '📣 إذاعة إشعار',
        'admin_btn_fs_add' => '➕ إضافة قناة',
        'admin_btn_fs_remove' => '🗑️ حذف قناة',
        'admin_fs_menu' => "📢 إدارة الاشتراك الإجباري\nالقنوات المفعلة (:count):\n:list",
        'admin_fs_empty' => 'لا توجد قنوات مضافة.',
        'admin_fs_prompt_add' => '📢 أرسل معرف القناة (@username) أو الرقمي (-100...). يجب أن يكون البوت عضواً/مشرفاً في القناة أولاً:',
        'admin_fs_bot_not_in_channel' => '⚠️ لا يمكن إضافة القناة: البوت ليس عضواً أو مشرفاً في :channel. أضف البوت إلى القناة أولاً ثم أعد المحاولة.',
        'admin_fs_bot_not_admin_warn' => '⚠️ تنبيه: البوت عضو عادي فقط (وليس مشرفاً) في :channel. يفضل ترقية البوت لمشرف لضمان دقة التحقق.',
        'admin_fs_added' => '✅ تمت إضافة قناة الاشتراك الإجباري: :channel',
        'admin_fs_already_added' => 'ℹ️ هذه القناة مضافة بالفعل.',
        'admin_fs_choose_remove' => '🗑️ اختر القناة المراد حذفها:',
        'admin_fs_removed' => '✅ تم حذف القناة من الاشتراك الإجباري.',
        'admin_fs_check_error' => '⚠️ تعذر التحقق من القناة :channel: :error',
        'admin_default_lang_prompt' => '🌐 اختر اللغة الافتراضية للمستخدمين الجدد عند دخول البوت:',
        'admin_default_lang_updated' => '✅ تم تعيين اللغة الافتراضية للمستخدمين الجدد إلى :lang.',
        'admin_stats_text' => "📊 إحصائيات البوت\n👤 المستخدمون: :users\n📱 الحسابات المربوطة: :accounts\n📢 قنوات الاشتراك الإجباري: :channels\n🌐 اللغة الافتراضية: :lang\n🚧 وضع الصيانة: :maintenance",
        'admin_maintenance_toggled' => '🚧 حالة الصيانة الآن: :state.',
        'admin_broadcast_prompt' => '📣 أرسل نص الإشعار المراد إذاعته لجميع مستخدمي البوت:',
        'admin_broadcast_confirm' => "📣 معاينة الإشعار:\n\n:message\n\nإرسال إلى :count مستخدم؟",
        'admin_broadcast_done' => "✅ اكتملت الإذاعة!\n📤 تم الإرسال: :sent\n⚠️ فشل: :failed",
    ],

    'es' => [
        'welcome' => "👋 ¡Bienvenido a Telegram Adder Bot!\nElige una opción del menú:",
        'btn_add_account' => '➕ Añadir Cuenta',
        'btn_accounts' => '📱 Escanear Cuentas',
        'btn_verify' => '🔍 Verificar :phone',
        'btn_scan_all' => '🔎 Escanear Todas',
        'btn_monitor_on' => '⏱️ Verificación 30s: ON',
        'btn_monitor_off' => '⏱️ Verificación 30s: OFF',
        'btn_extract_ids' => '🆔 Extraer IDs',
        'btn_add_members' => '👥 Añadir Miembros',
        'btn_add_extracted' => '👥 Añadir Extraídos (:count)',
        'btn_use_last_extracted' => '🆔 Usar Última Extracción (:count)',
        'btn_info' => 'ℹ️ Información',
        'btn_lang' => '🌐 Idioma',
        'btn_admin' => '🛠️ Panel Admin',
        'btn_back' => '⬅️ Atrás',
        'btn_next' => '➡️ Siguiente',
        'btn_confirm' => '✅ Confirmar',
        'btn_cancel' => '❌ Cancelar',
        'btn_pause' => '⏸️ Pausar',
        'btn_resume' => '▶️ Reanudar',
        'btn_stop' => '⏹️ Detener',
        'btn_main_menu' => '🏠 Menú Principal',
        'btn_check_sub' => '🔄 Verificar Suscripción',
        'operation_cancelled' => '❌ Operación cancelada.',
        'maintenance_active' => '🚧 El bot está en mantenimiento. Inténtalo más tarde.',

        'choose_language' => '🌐 Selecciona tu idioma preferido:',
        'language_updated' => '✅ Idioma actualizado a :lang.',

        'force_sub_required' => "📢 Debes suscribirte primero a los siguientes canales.\nÚnete y pulsa 🔄 Verificar Suscripción.",
        'force_sub_not_joined' => '⚠️ Aún no estás suscrito a todos los canales requeridos.',
        'force_sub_verified' => '✅ ¡Suscripción verificada! Ya puedes usar el bot.',

        'mtproto_missing_credentials' => '⚠️ API_ID y API_HASH de Telegram no están configurados en .env.',
        'mtproto_missing_library' => '⚠️ MadelineProto no está instalado. Ejecuta "composer install" en el servidor.',

        'add_account_prompt_phone' => '📱 Envía el número de teléfono en formato internacional (ej. +34600112233):',
        'add_account_invalid_phone' => '⚠️ Número inválido. Usa el formato internacional con +.',
        'add_account_already_exists' => 'ℹ️ Este número ya está registrado.',
        'add_account_sending_code' => '⏳ Enviando código de verificación por Telegram...',
        'add_account_prompt_code' => '🔑 Introduce el código de verificación enviado a tu cuenta:',
        'add_account_verifying_code' => '⏳ Verificando código con Telegram...',
        'add_account_invalid_code' => '⚠️ Código inválido. Introduce los dígitos recibidos:',
        'add_account_prompt_2fa' => '🔐 Esta cuenta tiene verificación en dos pasos. Introduce tu contraseña 2FA:',
        'add_account_verifying_2fa' => '⏳ Verificando contraseña 2FA...',
        'add_account_invalid_2fa' => '⚠️ Contraseña 2FA incorrecta. Inténtalo de nuevo:',
        'add_account_success' => "✅ ¡Cuenta guardada correctamente!\n📱 Teléfono: :phone\n👤 Nombre: :label",
        'add_account_error' => '❌ Error de inicio de sesión: :error',
        'no_saved_accounts' => '⚠️ No hay cuentas guardadas. Añade una cuenta primero.',

        'accounts_menu_title' => "📱 Cuentas Registradas y Escaneo\n⏱️ Verificación automática 30s: :monitor\n\n:list\n\nPulsa 🔍 Verificar para comprobar una sesión:",
        'accounts_status_active' => '✅ Activa',
        'accounts_status_logged_out' => '🔴 Sesión cerrada',
        'accounts_status_disconnected' => '⚠️ Desconectada',
        'accounts_last_checked_never' => 'Nunca',
        'accounts_verify_ok' => '✅ Sesión activa para :phone (:label).',
        'accounts_verify_logged_out' => '🔴 ¡La sesión de :phone fue cerrada! Añádela de nuevo con ➕ Añadir Cuenta.',
        'accounts_verify_disconnected' => '⚠️ Sesión desconectada para :phone: :error',
        'accounts_verify_error' => '⚠️ Error al verificar :phone: :error',
        'accounts_scan_summary' => "🔎 Escaneo completado:\n✅ Activas: :active\n🔴 Cerradas: :logged_out\n⚠️ Errores: :errors",
        'session_logged_out_alert' => "🚨 ¡Alerta de Sesión!\n\n📱 La cuenta :phone cerró sesión en Telegram.\nPulsa ➕ Añadir Cuenta para iniciar sesión de nuevo.",
        'session_disconnected_alert' => "🚨 ¡Sesión Desconectada!\n\n📱 La sesión de la cuenta :phone se interrumpió o desconectó.\n⚠️ Detalles: :error\n\nAbre 📱 Escanear Cuentas y pulsa 🔍 Verificar.",

        'extract_select_account' => '📱 Selecciona la cuenta guardada para la extracción:',
        'extract_prompt_target' => '🎯 Envía el Grupo o Canal objetivo (@usuario, enlace t.me o ID numérico):',
        'extract_invalid_target' => '⚠️ Referencia inválida. Envía un @usuario, enlace o ID válido.',
        'extract_starting' => '⏳ Preparando extracción...',
        'extract_done' => "✅ Se extrajeron :count miembros (con user_id y access_hash).\n📄 Enviando ids.csv...",
        'extract_csv_caption' => '📄 Extraídos :count miembros (user_id + access_hash) — ids.csv',
        'extract_next_hint' => "🆔 Se guardaron :count miembros extraídos para añadirlos directamente.\nPulsa 👥 Añadir Extraídos abajo o vuelve al 🏠 Menú Principal.",
        'extract_failed' => '❌ Error al extraer: :error',

        'add_members_select_account' => '📱 Selecciona la cuenta guardada que añadirá los miembros:',
        'add_members_prompt_target' => '🎯 Envía el @usuario o ID del canal o grupo destino (ej. @migrupo):',
        'add_members_admin_notice' => "🎯 Destino seleccionado: :target\n\n⚠️ Aviso: El bot debe ser administrador en el canal/grupo para verificar que las incorporaciones tengan éxito.\n\nPulsa ➡️ Siguiente para continuar o ⬅️ Atrás para cambiarlo.",
        'add_members_prompt_delay' => '⏱️ Introduce el retraso en segundos entre cada adición (ej. 5):',
        'add_members_invalid_delay' => '⚠️ Retraso inválido. Introduce un número entero de segundos (0 a 3600).',
        'add_members_confirm_summary' => "📋 Resumen de configuración:\n📱 Cuenta: :phone\n🎯 Destino: :target\n⏱️ Retraso: :delay s\n\nPulsa ✅ Confirmar para continuar.",
        'add_members_bot_not_admin' => '⚠️ Verificación fallida: el bot no es administrador en :target. Promueve el bot a administrador e inténtalo de nuevo.',
        'add_members_prompt_source' => '✅ ¡Confirmado! Pulsa 🆔 Usar Última Extracción (si está disponible), envía el archivo ids.csv o un @usuario de grupo/canal origen para añadir miembros a :target:',
        'add_members_invalid_csv' => '⚠️ No se pudieron leer IDs o access_hash válidos del archivo o fuente.',
        'add_members_no_extracted' => '⚠️ No hay una lista extraída guardada. Envía ids.csv o un grupo origen.',
        'add_members_running' => "🚀 Añadiendo miembros a :target...\n📊 Progreso: :bar :percent%",
        'add_counter_running' => 'Añadiendo :added::total',
        'add_counter_paused' => '⏸️ Pausado :added::total',
        'add_counter_stopped' => '⏹️ Detenido :added::total',
        'add_members_finished' => "✅ ¡Proceso finalizado!\n🎯 Destino: :target\n➕ Añadidos: :added\nℹ️ Ya estaban: :already_in\n🔒 Privacidad restringida: :privacy\n⚠️ Fallidos/Omitidos: :failed",
        'add_members_stopped_by_user' => "\n\n⏹️ Detenido por el usuario.",
        'add_members_stopped_reason' => "\n\n🛑 Detenido antes por límite/error de Telegram: :reason",
        'add_members_failed' => '❌ Error al añadir miembros: :error',

        'info_text' => "ℹ️ Información del Bot\n\n"
            . "Bot de gestión de cuentas de Telegram, verificación de sesiones, extracción de IDs con access_hash y adición de miembros vía MTProto.\n"
            . "• ➕ Añadir Cuenta: Vincula cuentas con teléfono + OTP (+ 2FA) con sesiones cifradas en MySQL.\n"
            . "• 📱 Escanear Cuentas: Botón 🔍 Verificar y comprobación automática cada 30s con alerta inmediata si cierra sesión.\n"
            . "• 🆔 Extraer IDs: Extrae miembros (incluso ocultos vía historial), guarda user_id y access_hash, envía ids.csv en UTF-8 y elimina el archivo temporal al instante.\n"
            . "• 👥 Añadir Miembros: Añade directamente desde la extracción o ids.csv con retraso configurable y protección contra errores RPC.\n\n"
            . "📌 Comandos:\n"
            . "/start — Menú principal\n"
            . "/addaccount — Añadir cuenta\n"
            . "/accounts — Escanear y verificar cuentas\n"
            . "/extract — Extraer IDs y access_hash a ids.csv\n"
            . "/addmembers — Añadir miembros\n"
            . "/info — Información y guía\n"
            . "/lang — Cambiar idioma\n"
            . "/admin — Panel de administración\n"
            . "/help — Ayuda",

        'admin_denied' => '⛔ Acceso denegado. Tu ID no está en ADMIN_IDS.',
        'admin_title' => "🛠️ Panel Admin\n🌐 Idioma predeterminado: :lang\n🚧 Mantenimiento: :maintenance\n📢 Canales obligatorios: :channels",
        'admin_status_on' => 'ACTIVO',
        'admin_status_off' => 'INACTIVO',
        'admin_btn_force_sub' => '📢 Suscripción Obligatoria',
        'admin_btn_default_lang' => '🌐 Idioma Predeterminado',
        'admin_btn_stats' => '📊 Estadísticas',
        'admin_btn_maintenance' => '🚧 Alternar Mantenimiento',
        'admin_btn_broadcast' => '📣 Difundir Aviso',
        'admin_btn_fs_add' => '➕ Añadir Canal',
        'admin_btn_fs_remove' => '🗑️ Quitar Canal',
        'admin_fs_menu' => "📢 Gestión de Suscripción Obligatoria\nCanales activos (:count):\n:list",
        'admin_fs_empty' => 'Ninguno configurado.',
        'admin_fs_prompt_add' => '📢 Envía el @usuario o ID (-100...) del canal. El bot ya debe ser miembro/administrador en ese canal:',
        'admin_fs_bot_not_in_channel' => '⚠️ No se puede añadir: el bot NO es miembro ni admin en :channel. Añade el bot primero.',
        'admin_fs_bot_not_admin_warn' => '⚠️ Aviso: el bot solo es miembro (no admin) en :channel. Conviene hacerlo admin.',
        'admin_fs_added' => '✅ Canal obligatorio añadido: :channel',
        'admin_fs_already_added' => 'ℹ️ Este canal ya está en la lista.',
        'admin_fs_choose_remove' => '🗑️ Selecciona el canal a eliminar:',
        'admin_fs_removed' => '✅ Canal eliminado de la suscripción obligatoria.',
        'admin_fs_check_error' => '⚠️ No se pudo verificar :channel: :error',
        'admin_default_lang_prompt' => '🌐 Elige el idioma predeterminado para los nuevos usuarios:',
        'admin_default_lang_updated' => '✅ Idioma predeterminado establecido en :lang.',
        'admin_stats_text' => "📊 Estadísticas del Bot\n👤 Usuarios: :users\n📱 Cuentas vinculadas: :accounts\n📢 Canales obligatorios: :channels\n🌐 Idioma predeterminado: :lang\n🚧 Mantenimiento: :maintenance",
        'admin_maintenance_toggled' => '🚧 Modo mantenimiento: :state.',
        'admin_broadcast_prompt' => '📣 Envía el mensaje de aviso para todos los usuarios registrados:',
        'admin_broadcast_confirm' => "📣 Vista previa:\n\n:message\n\n¿Enviar a :count usuarios?",
        'admin_broadcast_done' => "✅ ¡Difusión completada!\n📤 Enviados: :sent\n⚠️ Fallidos: :failed",
    ],

    'ru' => [
        'welcome' => "👋 Добро пожаловать в Telegram Adder Bot!\nВыберите действие в меню ниже:",
        'btn_add_account' => '➕ Добавить аккаунт',
        'btn_accounts' => '📱 Сканировать аккаунты',
        'btn_verify' => '🔍 Проверить :phone',
        'btn_scan_all' => '🔎 Проверить все аккаунты',
        'btn_monitor_on' => '⏱️ Автопроверка 30с: ВКЛ',
        'btn_monitor_off' => '⏱️ Автопроверка 30с: ВЫКЛ',
        'btn_extract_ids' => '🆔 Извлечь ID',
        'btn_add_members' => '👥 Добавить участников',
        'btn_add_extracted' => '👥 Добавить извлечённых (:count)',
        'btn_use_last_extracted' => '🆔 Использовать последний сбор (:count)',
        'btn_info' => 'ℹ️ Информация',
        'btn_lang' => '🌐 Язык',
        'btn_admin' => '🛠️ Панель админа',
        'btn_back' => '⬅️ Назад',
        'btn_next' => '➡️ Далее',
        'btn_confirm' => '✅ Подтвердить',
        'btn_cancel' => '❌ Отмена',
        'btn_pause' => '⏸️ Пауза',
        'btn_resume' => '▶️ Продолжить',
        'btn_stop' => '⏹️ Стоп',
        'btn_main_menu' => '🏠 Главное меню',
        'btn_check_sub' => '🔄 Проверить подписку',
        'operation_cancelled' => '❌ Операция отменена.',
        'maintenance_active' => '🚧 Бот находится на техническом обслуживании. Попробуйте позже.',

        'choose_language' => '🌐 Выберите предпочитаемый язык:',
        'language_updated' => '✅ Язык изменён на :lang.',

        'force_sub_required' => "📢 Для использования бота подпишитесь на канал(ы) ниже.\nЗатем нажмите 🔄 Проверить подписку.",
        'force_sub_not_joined' => '⚠️ Вы ещё не подписаны на все обязательные каналы.',
        'force_sub_verified' => '✅ Подписка подтверждена! Можете пользоваться ботом.',

        'mtproto_missing_credentials' => '⚠️ API_ID и API_HASH не заданы в .env.',
        'mtproto_missing_library' => '⚠️ MadelineProto не установлен. Выполните "composer install" на сервере.',

        'add_account_prompt_phone' => '📱 Отправьте номер телефона в международном формате (например, +79001234567):',
        'add_account_invalid_phone' => '⚠️ Неверный формат номера. Используйте международный формат с +.',
        'add_account_already_exists' => 'ℹ️ Этот номер уже зарегистрирован.',
        'add_account_sending_code' => '⏳ Отправка кода подтверждения через Telegram...',
        'add_account_prompt_code' => '🔑 Введите код подтверждения, отправленный в Telegram:',
        'add_account_verifying_code' => '⏳ Проверка кода в Telegram...',
        'add_account_invalid_code' => '⚠️ Неверный код. Введите полученные цифры:',
        'add_account_prompt_2fa' => '🔐 На аккаунте включена двухэтапная аутентификация. Введите пароль 2FA:',
        'add_account_verifying_2fa' => '⏳ Проверка пароля 2FA...',
        'add_account_invalid_2fa' => '⚠️ Неверный пароль 2FA. Попробуйте ещё раз:',
        'add_account_success' => "✅ Аккаунт успешно сохранён!\n📱 Телефон: :phone\n👤 Имя: :label",
        'add_account_error' => '❌ Ошибка входа: :error',
        'no_saved_accounts' => '⚠️ Нет сохранённых аккаунтов. Сначала добавьте аккаунт.',

        'accounts_menu_title' => "📱 Зарегистрированные аккаунты и проверка сессий\n⏱️ Автопроверка каждые 30 сек: :monitor\n\n:list\n\nНажмите 🔍 Проверить для мгновенной проверки:",
        'accounts_status_active' => '✅ Активна',
        'accounts_status_logged_out' => '🔴 Вышел из сессии',
        'accounts_status_disconnected' => '⚠️ Отключена',
        'accounts_last_checked_never' => 'Не проверялся',
        'accounts_verify_ok' => '✅ Сессия активна для :phone (:label).',
        'accounts_verify_logged_out' => '🔴 Сессия :phone завершилась (выход)! Добавьте аккаунт заново через ➕ Добавить аккаунт.',
        'accounts_verify_disconnected' => '⚠️ Сессия :phone отключена: :error',
        'accounts_verify_error' => '⚠️ Ошибка проверки :phone: :error',
        'accounts_scan_summary' => "🔎 Сканирование завершено:\n✅ Активных: :active\n🔴 Вышли: :logged_out\n⚠️ Ошибок: :errors",
        'session_logged_out_alert' => "🚨 Уведомление о сессии!\n\n📱 Аккаунт :phone вышел из сессии Telegram.\nНажмите ➕ Добавить аккаунт, чтобы войти снова.",
        'session_disconnected_alert' => "🚨 Сессия отключена!\n\n📱 Сессия аккаунта :phone была прервана или отключена.\n⚠️ Детали: :error\n\nОткройте 📱 Сканировать аккаунты и нажмите 🔍 Проверить.",

        'extract_select_account' => '📱 Выберите сохранённый аккаунт для извлечения:',
        'extract_prompt_target' => '🎯 Отправьте целевую группу или канал (@username, ссылку t.me или числовой ID):',
        'extract_invalid_target' => '⚠️ Некорректная цель. Отправьте @username, ссылку или числовой ID.',
        'extract_starting' => '⏳ Подготовка к извлечению...',
        'extract_done' => "✅ Извлечено :count участников (с user_id и access_hash).\n📄 Отправка файла ids.csv...",
        'extract_csv_caption' => '📄 Извлечено :count участников (user_id + access_hash) — ids.csv',
        'extract_next_hint' => "🆔 Сохранено :count извлечённых участников для быстрого добавления.\nНажмите 👥 Добавить извлечённых ниже или вернитесь в 🏠 Главное меню.",
        'extract_failed' => '❌ Ошибка извлечения: :error',

        'add_members_select_account' => '📱 Выберите сохранённый аккаунт для добавления участников:',
        'add_members_prompt_target' => '🎯 Отправьте @username или ID целевого канала/группы (например, @targetgroup):',
        'add_members_admin_notice' => "🎯 Цель выбрана: :target\n\n⚠️ Важно: Бот должен быть администратором канала/группы для проверки успешности добавления участников.\n\nНажмите ➡️ Далее для продолжения или ⬅️ Назад для изменения.",
        'add_members_prompt_delay' => '⏱️ Введите задержку в секундах между добавлениями (например, 5):',
        'add_members_invalid_delay' => '⚠️ Неверная задержка. Введите целое число секунд (от 0 до 3600).',
        'add_members_confirm_summary' => "📋 Проверьте параметры:\n📱 Аккаунт: :phone\n🎯 Цель: :target\n⏱️ Задержка: :delay сек.\n\nНажмите ✅ Подтвердить для продолжения.",
        'add_members_bot_not_admin' => '⚠️ Проверка не пройдена: бот не является администратором в :target. Назначьте бота администратором и повторите.',
        'add_members_prompt_source' => '✅ Подтверждено! Нажмите 🆔 Использовать последний сбор (если доступен), отправьте файл ids.csv или @username исходной группы/канала для добавления в :target:',
        'add_members_invalid_csv' => '⚠️ Не удалось прочитать корректные ID или access_hash пользователей.',
        'add_members_no_extracted' => '⚠️ Сохранённый список извлечённых участников не найден. Отправьте ids.csv или группу-источник.',
        'add_members_running' => "🚀 Добавление участников в :target...\n📊 Прогресс: :bar :percent%",
        'add_counter_running' => 'Добавление :added::total',
        'add_counter_paused' => '⏸️ Пауза :added::total',
        'add_counter_stopped' => '⏹️ Остановлено :added::total',
        'add_members_finished' => "✅ Добавление завершено!\n🎯 Цель: :target\n➕ Добавлено: :added\nℹ️ Уже в группе: :already_in\n🔒 Ограничено приватностью: :privacy\n⚠️ Ошибки/Пропущено: :failed",
        'add_members_stopped_by_user' => "\n\n⏹️ Остановлено пользователем.",
        'add_members_stopped_reason' => "\n\n🛑 Остановлено досрочно из-за ограничения Telegram: :reason",
        'add_members_failed' => '❌ Ошибка добавления: :error',

        'info_text' => "ℹ️ О боте\n\n"
            . "Бот для управления аккаунтами Telegram, проверки сессий, извлечения ID с access_hash и добавления участников через MTProto.\n"
            . "• ➕ Добавить аккаунт: Вход по номеру и коду (+ 2FA) с шифрованием сессий в MySQL.\n"
            . "• 📱 Сканировать аккаунты: Кнопка 🔍 Проверить и автопроверка каждые 30 секунд с мгновенным уведомлением о выходе.\n"
            . "• 🆔 Извлечь ID: Сбор участников (включая скрытых по истории сообщений) с сохранением user_id и access_hash, отправкой UTF-8 ids.csv и мгновенным удалением файла.\n"
            . "• 👥 Добавить участников: Добавление напрямую из результатов сбора или ids.csv с настраиваемой задержкой и обработкой ошибок Telegram RPC.\n\n"
            . "📌 Команды:\n"
            . "/start — Главное меню\n"
            . "/addaccount — Добавить аккаунт\n"
            . "/accounts — Проверить сессии аккаунтов\n"
            . "/extract — Извлечь ID и access_hash\n"
            . "/addmembers — Добавить участников\n"
            . "/info — Описание и команды\n"
            . "/lang — Сменить язык\n"
            . "/admin — Панель администратора\n"
            . "/help — Помощь",

        'admin_denied' => '⛔ Доступ запрещён. Ваш ID отсутствует в ADMIN_IDS.',
        'admin_title' => "🛠️ Панель администратора\n🌐 Язык по умолчанию: :lang\n🚧 Обслуживание: :maintenance\n📢 Каналы подписки: :channels",
        'admin_status_on' => 'ВКЛ',
        'admin_status_off' => 'ВЫКЛ',
        'admin_btn_force_sub' => '📢 Обязательная подписка',
        'admin_btn_default_lang' => '🌐 Язык по умолчанию',
        'admin_btn_stats' => '📊 Статистика',
        'admin_btn_maintenance' => '🚧 Режим обслуживания',
        'admin_btn_broadcast' => '📣 Рассылка уведомления',
        'admin_btn_fs_add' => '➕ Добавить канал',
        'admin_btn_fs_remove' => '🗑️ Удалить канал',
        'admin_fs_menu' => "📢 Управление обязательной подпиской\nАктивные каналы (:count):\n:list",
        'admin_fs_empty' => 'Список пуст.',
        'admin_fs_prompt_add' => '📢 Отправьте @username или ID (-100...) канала. Бот должен уже состоять/быть админом в этом канале:',
        'admin_fs_bot_not_in_channel' => '⚠️ Нельзя добавить: бот НЕ является участником или администратором :channel. Сначала добавьте бота в канал.',
        'admin_fs_bot_not_admin_warn' => '⚠️ Внимание: бот лишь обычный участник (не админ) в :channel. Рекомендуется выдать права администратора.',
        'admin_fs_added' => '✅ Канал добавлен в обязательную подписку: :channel',
        'admin_fs_already_added' => 'ℹ️ Этот канал уже добавлен.',
        'admin_fs_choose_remove' => '🗑️ Выберите канал для удаления:',
        'admin_fs_removed' => '✅ Канал удалён из обязательной подписки.',
        'admin_fs_check_error' => '⚠️ Не удалось проверить :channel: :error',
        'admin_default_lang_prompt' => '🌐 Выберите язык по умолчанию для новых пользователей:',
        'admin_default_lang_updated' => '✅ Язык по умолчанию установлен: :lang.',
        'admin_stats_text' => "📊 Статистика бота\n👤 Пользователей: :users\n📱 Аккаунтов: :accounts\n📢 Каналов подписки: :channels\n🌐 Язык по умолчанию: :lang\n🚧 Обслуживание: :maintenance",
        'admin_maintenance_toggled' => '🚧 Режим обслуживания: :state.',
        'admin_broadcast_prompt' => '📣 Отправьте текст уведомления для рассылки всем пользователям:',
        'admin_broadcast_confirm' => "📣 Предпросмотр:\n\n:message\n\nОтправить :count пользователям?",
        'admin_broadcast_done' => "✅ Рассылка завершена!\n📤 Отправлено: :sent\n⚠️ Ошибок: :failed",
    ],

    'zh' => [
        'welcome' => "👋 欢迎使用 Telegram Adder Bot！\n请从下方菜单选择操作：",
        'btn_add_account' => '➕ 添加账号',
        'btn_accounts' => '📱 扫描账号',
        'btn_verify' => '🔍 验证 :phone',
        'btn_scan_all' => '🔎 扫描全部账号',
        'btn_monitor_on' => '⏱️ 30秒自动验证：开启',
        'btn_monitor_off' => '⏱️ 30秒自动验证：关闭',
        'btn_extract_ids' => '🆔 提取 ID',
        'btn_add_members' => '👥 添加成员',
        'btn_add_extracted' => '👥 添加已提取成员 (:count)',
        'btn_use_last_extracted' => '🆔 使用上次提取列表 (:count)',
        'btn_info' => 'ℹ️ 信息',
        'btn_lang' => '🌐 语言',
        'btn_admin' => '🛠️ 管理面板',
        'btn_back' => '⬅️ 返回',
        'btn_next' => '➡️ 下一步',
        'btn_confirm' => '✅ 确认',
        'btn_cancel' => '❌ 取消',
        'btn_pause' => '⏸️ 暂停',
        'btn_resume' => '▶️ 继续',
        'btn_stop' => '⏹️ 停止',
        'btn_main_menu' => '🏠 主菜单',
        'btn_check_sub' => '🔄 检查订阅',
        'operation_cancelled' => '❌ 操作已取消。',
        'maintenance_active' => '🚧 机器人正在维护中，请稍后再试。',

        'choose_language' => '🌐 请选择您的首选语言：',
        'language_updated' => '✅ 语言已切换为 :lang。',

        'force_sub_required' => "📢 使用前请先订阅以下频道。\n加入后请点击 🔄 检查订阅。",
        'force_sub_not_joined' => '⚠️ 您尚未订阅所有必需频道。',
        'force_sub_verified' => '✅ 订阅验证通过！现在可以使用机器人了。',

        'mtproto_missing_credentials' => '⚠️ .env 中未配置 Telegram API_ID 和 API_HASH。',
        'mtproto_missing_library' => '⚠️ 未安装 MadelineProto。请在服务器上运行 "composer install"。',

        'add_account_prompt_phone' => '📱 请发送国际格式的手机号（例如 +8613800138000）：',
        'add_account_invalid_phone' => '⚠️ 手机号格式无效，请使用以 + 开头的国际格式。',
        'add_account_already_exists' => 'ℹ️ 该手机号已注册。',
        'add_account_sending_code' => '⏳ 正在通过 Telegram 发送验证码...',
        'add_account_prompt_code' => '🔑 请输入 Telegram 收到的验证码：',
        'add_account_verifying_code' => '⏳ 正在向 Telegram 验证验证码...',
        'add_account_invalid_code' => '⚠️ 验证码无效，请重新输入数字验证码：',
        'add_account_prompt_2fa' => '🔐 该账号已开启两步验证，请输入 2FA 密码：',
        'add_account_verifying_2fa' => '⏳ 正在验证 2FA 密码...',
        'add_account_invalid_2fa' => '⚠️ 2FA 密码错误，请重试：',
        'add_account_success' => "✅ 账号保存成功！\n📱 手机号: :phone\n👤 名称: :label",
        'add_account_error' => '❌ 登录失败：:error',
        'no_saved_accounts' => '⚠️ 暂无已保存的 Telegram 账号，请先添加账号。',

        'accounts_menu_title' => "📱 已注册账号与会话扫描\n⏱️ 每 30 秒自动验证：:monitor\n\n:list\n\n点击 🔍 验证 立即检测会话状态：",
        'accounts_status_active' => '✅ 在线有效',
        'accounts_status_logged_out' => '🔴 已退出登录',
        'accounts_status_disconnected' => '⚠️ 连接已断开',
        'accounts_last_checked_never' => '从未检查',
        'accounts_verify_ok' => '✅ 账号 :phone (:label) 会话正常。',
        'accounts_verify_logged_out' => '🔴 账号 :phone 已退出登录！请点击 ➕ 添加账号 重新登录。',
        'accounts_verify_disconnected' => '⚠️ 账号 :phone 会话已断开：:error',
        'accounts_verify_error' => '⚠️ 验证 :phone 时出错：:error',
        'accounts_scan_summary' => "🔎 账号扫描完成：\n✅ 正常：:active\n🔴 已退出：:logged_out\n⚠️ 错误：:errors",
        'session_logged_out_alert' => "🚨 会话警报！\n\n📱 账号 :phone 的 Telegram 会话已退出登录。\n请点击 ➕ 添加账号 重新登录。",
        'session_disconnected_alert' => "🚨 会话连接中断！\n\n📱 账号 :phone 的会话已中断或断开连接。\n⚠️ 详情：:error\n\n请前往 📱 扫描账号 并点击 🔍 验证 重新检测。",

        'extract_select_account' => '📱 选择用于提取的已保存账号：',
        'extract_prompt_target' => '🎯 请发送目标群组或频道（@用户名、t.me 链接、邀请链接或数字 ID）：',
        'extract_invalid_target' => '⚠️ 目标格式无效，请发送有效的 @用户名、链接或数字 ID。',
        'extract_starting' => '⏳ 正在准备提取...',
        'extract_done' => "✅ 已提取 :count 位成员（含 user_id 与 access_hash）。\n📄 正在发送 ids.csv...",
        'extract_csv_caption' => '📄 已提取 :count 位成员 (user_id + access_hash) — ids.csv',
        'extract_next_hint' => "🆔 已保存 :count 位提取成员用于直接添加。\n点击下方 👥 添加已提取成员，或返回 🏠 主菜单。",
        'extract_failed' => '❌ 提取失败：:error',

        'add_members_select_account' => '📱 选择用于执行添加操作的已保存账号：',
        'add_members_prompt_target' => '🎯 请发送目标频道或群组的 @用户名或数字 ID（例如 @targetgroup）：',
        'add_members_admin_notice' => "🎯 已选择目标：:target\n\n⚠️ 提示：机器人必须是该频道/群组的管理员，才能验证成员是否添加成功。\n\n点击 ➡️ 下一步继续，或点击 ⬅️ 返回修改。",
        'add_members_prompt_delay' => '⏱️ 请输入每次添加之间的间隔秒数（例如 5）：',
        'add_members_invalid_delay' => '⚠️ 间隔无效，请输入 0 到 3600 之间的整数秒数。',
        'add_members_confirm_summary' => "📋 请确认配置：\n📱 账号：:phone\n🎯 目标：:target\n⏱️ 间隔：:delay 秒\n\n点击 ✅ 确认继续。",
        'add_members_bot_not_admin' => '⚠️ 验证失败：机器人不是 :target 的管理员。请将机器人设为管理员后再试。',
        'add_members_prompt_source' => '✅ 已确认！请点击 🆔 使用上次提取列表（如有），发送 ids.csv 文件，或发送源群组/频道 @用户名以添加到 :target：',
        'add_members_invalid_csv' => '⚠️ 无法从文件或来源读取有效的用户 ID 或 access_hash。',
        'add_members_no_extracted' => '⚠️ 暂无已保存的提取列表，请发送 ids.csv 或源群组。',
        'add_members_running' => "🚀 正在向 :target 添加成员...\n📊 进度：:bar :percent%",
        'add_counter_running' => '正在添加 :added::total',
        'add_counter_paused' => '⏸️ 已暂停 :added::total',
        'add_counter_stopped' => '⏹️ 已停止 :added::total',
        'add_members_finished' => "✅ 成员添加完成！\n🎯 目标：:target\n➕ 成功添加：:added\nℹ️ 已在群内：:already_in\n🔒 隐私限制：:privacy\n⚠️ 失败/跳过：:failed",
        'add_members_stopped_by_user' => "\n\n⏹️ 已被用户停止。",
        'add_members_stopped_reason' => "\n\n🛑 因 Telegram 限制/错误提前停止：:reason",
        'add_members_failed' => '❌ 添加成员出错：:error',

        'info_text' => "ℹ️ 关于本机器人\n\n"
            . "支持 Telegram 账号管理、实时会话验证、自动提取 user_id 与 access_hash，以及通过 MTProto 自动添加成员。\n"
            . "• ➕ 添加账号：通过手机号与验证码（及 2FA）登录，并使用加密 MySQL 存储会话。\n"
            . "• 📱 扫描账号：支持 🔍 验证 按钮与每 30 秒自动巡检，会话掉线立即通知。\n"
            . "• 🆔 提取 ID：支持公开与隐藏成员群组（消息发送者扫描），捕获 user_id 和 access_hash，发送 UTF-8 ids.csv 并立即从磁盘删除。\n"
            . "• 👥 添加成员：支持直接使用提取结果或上传 ids.csv，可配置延迟并妥善处理 Telegram RPC 限制。\n\n"
            . "📌 指令列表：\n"
            . "/start — 打开主菜单\n"
            . "/addaccount — 添加账号\n"
            . "/accounts — 扫描并验证已保存账号\n"
            . "/extract — 提取 ID 与 access_hash\n"
            . "/addmembers — 添加成员到群组/频道\n"
            . "/info — 查看说明与指令\n"
            . "/lang — 切换语言\n"
            . "/admin — 管理面板（仅限 ADMIN_IDS）\n"
            . "/help — 帮助",

        'admin_denied' => '⛔ 拒绝访问。您的用户 ID 未列在 ADMIN_IDS 中。',
        'admin_title' => "🛠️ 管理面板\n🌐 默认语言：:lang\n🚧 维护模式：:maintenance\n📢 强制订阅频道：:channels",
        'admin_status_on' => '开启',
        'admin_status_off' => '关闭',
        'admin_btn_force_sub' => '📢 强制订阅',
        'admin_btn_default_lang' => '🌐 默认语言',
        'admin_btn_stats' => '📊 机器人统计',
        'admin_btn_maintenance' => '🚧 切换维护模式',
        'admin_btn_broadcast' => '📣 群发通知',
        'admin_btn_fs_add' => '➕ 添加频道',
        'admin_btn_fs_remove' => '🗑️ 移除频道',
        'admin_fs_menu' => "📢 强制订阅管理\n已启用频道 (:count)：\n:list",
        'admin_fs_empty' => '暂无配置频道。',
        'admin_fs_prompt_add' => '📢 请发送频道 @用户名或数字 ID (-100...)。机器人必须已是该频道成员/管理员：',
        'admin_fs_bot_not_in_channel' => '⚠️ 无法添加：机器人不是 :channel 的成员或管理员。请先将机器人加入频道。',
        'admin_fs_bot_not_admin_warn' => '⚠️ 警告：机器人在 :channel 中仅是普通成员（非管理员），建议设为管理员。',
        'admin_fs_added' => '✅ 已添加强制订阅频道：:channel',
        'admin_fs_already_added' => 'ℹ️ 该频道已在强制订阅列表中。',
        'admin_fs_choose_remove' => '🗑️ 选择要移除的频道：',
        'admin_fs_removed' => '✅ 已从强制订阅中移除该频道。',
        'admin_fs_check_error' => '⚠️ 无法验证频道 :channel：:error',
        'admin_default_lang_prompt' => '🌐 请选择新用户进入机器人时的默认语言：',
        'admin_default_lang_updated' => '✅ 新用户默认语言已设置为 :lang。',
        'admin_stats_text' => "📊 机器人统计\n👤 用户数：:users\n📱 已绑定账号：:accounts\n📢 强制订阅频道：:channels\n🌐 默认语言：:lang\n🚧 维护模式：:maintenance",
        'admin_maintenance_toggled' => '🚧 维护模式当前状态：:state。',
        'admin_broadcast_prompt' => '📣 请发送要群发给所有已注册用户的通知内容：',
        'admin_broadcast_confirm' => "📣 群发预览：\n\n:message\n\n确定发送给 :count 位用户？",
        'admin_broadcast_done' => "✅ 群发完成！\n📤 成功：:sent\n⚠️ 失败：:failed",
    ],
];
