<?php
declare(strict_types=1);

/* ── Admin: sayt sozlamalari (Telegram bot, to‘lovlar) ── */
const SETTING_SECRET = ['TELEGRAM_BOT_TOKEN', 'PAYME_KEY', 'CLICK_SECRET_KEY', 'RAHMAT_KASSA_KEY', 'RAHMAT_TEST_KEY'];

function settings_out(): array
{
    $out = [];
    foreach (SETTING_KEYS as $k) {
        $v = env($k);
        $fromDb = (db_settings()[$k] ?? '') !== '';
        $out[$k] = in_array($k, SETTING_SECRET, true)
            ? ['set' => (bool)$v, 'hint' => $v ? '••••' . substr($v, -4) : null, 'source' => $v ? ($fromDb ? 'admin' : 'env') : null]
            : ['set' => (bool)$v, 'value' => $v, 'source' => $v ? ($fromDb ? 'admin' : 'env') : null];
    }
    $bot = env('TELEGRAM_BOT_TOKEN') ? tg_bot_username() : null;
    $hook = site_url() . '/api/telegram/webhook';
    // Admin sozlamalari ochilganda — webhook holati darhol tekshiriladi va kerak bo‘lsa qayta ulanadi
    $info = $bot ? tg_webhook_sync(true) : null;
    $recentError = $info && (int)($info['last_error_date'] ?? 0) > time() - 900;
    return ['settings' => $out, 'telegram' => [
        'bot' => $bot,
        'adminLinked' => (bool)env('TELEGRAM_ADMIN_CHAT_ID'),
        'adminChatIsGroup' => str_starts_with((string)env('TELEGRAM_ADMIN_CHAT_ID'), '-'),
        'webhook' => $hook,
        'webhookOk' => $info !== null && ($info['url'] ?? '') === $hook,
        'webhookError' => $recentError ? ($info['last_error_message'] ?? null) : null,
        'pending' => (int)($info['pending_update_count'] ?? 0),
        'topics' => tg_topics_status(),
    ]];
}

route('GET', '/admin/settings', function () {
    require_admin();
    json_out(['ok' => true] + settings_out());
});

route('PUT', '/admin/settings', function () {
    require_admin();
    $b = body();
    foreach (SETTING_KEYS as $k) {
        if (!array_key_exists($k, $b)) continue;
        $v = trim((string)($b[$k] ?? ''));
        if ($k === 'TELEGRAM_BOT_TOKEN' && $v !== '') {
            if (!preg_match('/^\d{5,15}:[A-Za-z0-9_-]{30,50}$/', $v)) fail('Bot token noto‘g‘ri ko‘rinishda. BotFather bergan tokenni to‘liq nusxalang.', 422);
            $ch = curl_init("https://api.telegram.org/bot$v/getMe");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
            $d = json_decode((string)curl_exec($ch), true);
            curl_close($ch);
            if (empty($d['ok'])) fail('Telegram bu tokenni qabul qilmadi. Tokenni tekshiring.', 422);
        }
        if ($k === 'GA_MEASUREMENT_ID' && $v !== '') {
            $v = strtoupper($v);
            if (!preg_match('/^(G|GTM)-[A-Z0-9]{4,16}$/', $v)) fail('ID «G-XXXXXXXXXX» (Google Analytics) yoki «GTM-XXXXXXX» (Tag Manager) ko‘rinishida bo‘lsin.', 422);
        }
        if (str_ends_with($k, '_DISABLED') || str_ends_with($k, '_SOON')) $v = $v === '1' ? '1' : '';
        if ($k === 'P2P_MODE') $v = $v === 'support' ? 'support' : '';
        if ($k === 'RAHMAT_SANDBOX') $v = $v === '1' ? '1' : '';
        if ($k === 'RAHMAT_KASSA_ID' && $v !== '' && !preg_match('/^[A-Za-z0-9_-]{4,64}$/', $v)) fail('Kassa ID noto‘g‘ri (masalan: tp_xxxxxxxxxxxx)', 422);
        if (($k === 'RAHMAT_KASSA_KEY' || $k === 'RAHMAT_TEST_KEY') && $v !== '' && !preg_match('/^sk_[A-Za-z0-9_]{16,200}$/', $v)) fail('Kalit «sk_…» bilan boshlanadi — Rahmat kabinetidan to‘liq nusxalang', 422);
        if ($k === 'RAHMAT_API_URL' && $v !== '' && !preg_match('#^https://[a-z0-9.-]+(/[A-Za-z0-9/_.-]*)?$#i', $v)) fail('API manzili https:// bilan boshlansin', 422);
        if ($k === 'RAHMAT_MXIK' && $v !== '' && !preg_match('/^\d{17}$/', $v)) fail('MXIK (IKPU) 17 ta raqamdan iborat', 422);
        if ($k === 'P2P_SUPPORT_TG' && $v !== '') {
            $v = preg_replace('#^(https?://)?(t\.me/|telegram\.me/)?@?#i', '', $v);
            if (!preg_match('/^[A-Za-z0-9_]{4,32}$/', $v)) fail('Telegram username noto‘g‘ri (masalan: shohnoma_support)', 422);
        }
        if ($k === 'P2P_SUPPORT_PHONE' && $v !== '') {
            $d = preg_replace('/\D/', '', $v);
            if (strlen($d) === 9) $d = '998' . $d;
            if (!preg_match('/^998\d{9}$/', $d)) fail('Telefon raqami +998 XX XXX XX XX ko‘rinishida bo‘lsin', 422);
            $v = '+' . $d;
        }
        if ($k === 'P2P_CARD' && $v !== '' && !preg_match('/^\d{4} ?\d{4} ?\d{4} ?\d{4}$/', $v)) fail('Karta raqami 16 ta raqam bo‘lsin', 422);
        setting_set($k, $v === '' ? null : mb_substr($v, 0, 500));
    }
    // Token o‘zgargan bo‘lsa — webhookni darhol ulaymiz
    if (!empty($b['TELEGRAM_BOT_TOKEN']) && env('TELEGRAM_BOT_TOKEN')) {
        if (tg_api('setWebhook', ['url' => site_url() . '/api/telegram/webhook', 'secret_token' => tg_webhook_secret(), 'allowed_updates' => ['message']]) === null) fail('Token saqlandi, lekin webhook ulanmadi. Birozdan so‘ng qayta saqlab ko‘ring.', 502);
    }
    json_out(['ok' => true] + settings_out());
});

/** Admin Telegramini ulash: bir martalik havola → botda /start admin_<kod> → shu chat admin bo‘ladi */
route('POST', '/admin/telegram/link', function () {
    require_admin();
    $bot = tg_bot_username() ?? fail('Avval bot tokenini saqlang', 422);
    $code = strtolower(substr(preg_replace('/[^a-zA-Z0-9]/', '', new_token(24)), 0, 20));
    setting_set('TG_ADMIN_LINK', hash('sha256', $code) . '|' . (time() + 600));
    json_out(['ok' => true, 'url' => "https://t.me/$bot?start=admin_$code", 'groupUrl' => "https://t.me/$bot?startgroup=admin_$code", 'command' => "/start@$bot admin_$code"]);
});

/** Webhook'dan: /start admin_<kod> */
function tg_admin_link_handle(array $msg): bool
{
    $text = trim((string)($msg['text'] ?? ''));
    // Shaxsiy chat: "/start admin_<kod>"; guruh: "/start@bot_nomi admin_<kod>"
    if (!preg_match('/^\/start(?:@\w+)?\s+admin_([a-z0-9]{8,40})\s*$/i', $text, $m)) return false;
    $m[1] = strtolower($m[1]);
    $chat = (string)($msg['chat']['id'] ?? '');
    [$hash, $exp] = array_pad(explode('|', db_settings()['TG_ADMIN_LINK'] ?? ''), 2, '0');
    if (!$hash || (int)$exp < time() || !hash_equals($hash, hash('sha256', $m[1]))) {
        tg_api('sendMessage', ['chat_id' => $chat, 'text' => 'Bu havola eskirgan. Admin panel → Sozlamalar → «Telegramni ulash» tugmasini qayta bosing.']);
        return true;
    }
    setting_set('TELEGRAM_ADMIN_CHAT_ID', $chat);
    setting_set('TG_ADMIN_LINK', null);
    $where = ($msg['chat']['type'] ?? '') === 'private' ? 'shu chatga' : 'shu guruhga';
    $topics = ($msg['chat']['type'] ?? '') === 'private' ? '' : "\n\n💡 Guruhda «Mavzular» (Topics) yoqilsa va bot admin qilinsa (Manage topics, Pin, Delete), Admin → Sozlamalar → Telegram → «Mavzularni sozlash» tugmasini bosing: har mijozga alohida mavzu, buyurtmalar va to‘lovlar — o‘z mavzularida.";
    tg_api('sendMessage', ['chat_id' => $chat, 'text' => "✅ Ulandi! Endi $where keladi:\n• saytdagi chat xabarlari (javob uchun — xabarga Reply qiling)\n• yangi buyurtmalar va to‘lovlar\n• briflar va murojaatlar" . $topics]);
    return true;
}
