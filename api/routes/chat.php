<?php
declare(strict_types=1);

/*
 * Sayt chati: mehmon ism + telefon qoldiradi, keyin yozishadi.
 * Xabarlar admin panelda (/admin/chatlar/) va Telegram botda (TELEGRAM_ADMIN_CHAT_ID) ko‘rinadi.
 * Telegramda bot xabariga "Reply" qilib javob yozilsa — javob saytdagi chatga qaytadi (webhook).
 * Guruhda mavzular (Topics) sozlangan bo‘lsa — har suhbatga alohida mavzu, mavzudagi har xabar mijozga boradi (lib/tg_topics.php).
 */
const CHAT_COOKIE = 'sh_chat';

function chat_session(): ?array
{
    $t = $_COOKIE[CHAT_COOKIE] ?? '';
    return $t ? one('SELECT * FROM chat_sessions WHERE token_hash = ?', [hash('sha256', $t)]) : null;
}

function chat_msg_out(array $m): array
{
    return ['id' => (int)$m['id'], 'sender' => $m['sender'], 'text' => $m['text'], 'createdAt' => iso($m['created_at'])];
}

function chat_session_out(array $s): array
{
    return ['id' => $s['id'], 'name' => $s['name'], 'phone' => $s['phone'], 'telegram' => !empty($s['tg_chat_id']), 'tgUsername' => $s['tg_username'] ?? null, 'phoneSource' => $s['phone_source'] ?? null, 'phoneAsked' => !empty($s['phone_asked_at']), 'page' => $s['page'], 'status' => $s['status'], 'unread' => (int)$s['unread_admin'], 'createdAt' => iso($s['created_at']), 'lastAt' => iso($s['last_at'])];
}

function chat_add(string $sid, string $sender, string $text, ?int $tgId = null): array
{
    q('INSERT INTO chat_messages (session_id, sender, text, tg_message_id) VALUES (?, ?, ?, ?)', [$sid, $sender, $text, $tgId]);
    $id = (int)db()->lastInsertId();
    if ($sender === 'user') q('UPDATE chat_sessions SET last_at = UTC_TIMESTAMP(), unread_admin = unread_admin + 1, status = \'open\' WHERE id = ?', [$sid]);
    else q('UPDATE chat_sessions SET last_at = UTC_TIMESTAMP() WHERE id = ?', [$sid]);
    return one('SELECT * FROM chat_messages WHERE id = ?', [$id]);
}

/**
 * Telegramga: mavzular sozlangan bo‘lsa — mijozning «🌐 …» mavzusiga (+ kirish qutisiga bitta qator),
 * aks holda "#chat-id" sarlavha bilan; bot xabar id si saqlanadi — reply shu orqali topiladi.
 * $burst — mijozning oldingi xabari 30 daqiqadan oldin bo‘lgan (chat_burst_start).
 */
function chat_to_telegram(array $s, string $text, int $msgId, bool $burst = false): void
{
    $admin = env('TELEGRAM_ADMIN_CHAT_ID');
    if (!$admin || !env('TELEGRAM_BOT_TOKEN')) return;
    if (tg_topics_on()) {
        $wasClosed = !empty($s['tg_thread_closed']);
        $s = chat_thread_ensure($s, $created);
        if ($wasClosed) $s = chat_thread_reopen($s);
        $r = chat_thread_do($s, fn($th) => tg_api('sendMessage', ['chat_id' => $admin, 'text' => $text, 'disable_web_page_preview' => true] + $th));
        if (!empty($r['message_id'])) {
            q('UPDATE chat_messages SET tg_message_id = ? WHERE id = ?', [(int)$r['message_id'], $msgId]);
            if ($created || $burst || $wasClosed || !empty($s['_recreated'])) chat_inbox_post($s, force: $created || $wasClosed || !empty($s['_recreated']));
            return;
        }
        // mavzuga yuborilmadi — xabar yo‘qolmasin: eski tartibda
    }
    $head = "💬 {$s['name']} · {$s['phone']}";
    $tg = tg_send_id($admin, "$head\n\n$text");
    if ($tg) q('UPDATE chat_messages SET tg_message_id = ? WHERE id = ?', [$tg, $msgId]);
}

route('POST', '/chat/start', function () {
    $b = body();
    $name = str_in($b['name'] ?? '', 80);
    $phone = normalize_phone($b['phone'] ?? '');
    if (mb_strlen($name) < 2) fail('Ismingizni kiriting', 422);
    if (!$phone) fail('Telefon raqam to‘liq emas', 422);
    if (rate_limited('chat-start:' . client_ip(), 6, 3600)) fail('Juda ko‘p urinish. Keyinroq qayta urinib ko‘ring.', 429);
    $token = new_token();
    $id = new_id();
    q('INSERT INTO chat_sessions (id, token_hash, name, phone, page) VALUES (?, ?, ?, ?, ?)', [$id, hash('sha256', $token), $name, $phone, str_in($b['page'] ?? '', 255) ?: null]);
    cookie_set(CHAT_COOKIE, $token, time() + 90 * 86400);
    $s = one('SELECT * FROM chat_sessions WHERE id = ?', [$id]);
    $first = str_in($b['text'] ?? '', 2000);
    if ($first !== '') {
        $m = chat_add($id, 'user', $first);
        chat_to_telegram($s, $first, (int)$m['id'], true);
    } elseif (tg_topics_on()) {
        // Mavzu (kartochka bilan) darhol ochiladi + kirish qutisiga qator
        $s = chat_thread_ensure($s);
        chat_inbox_post($s, 'saytda yangi chat', '🆕', true);
    } else {
        $tg = tg_send_id((string)env('TELEGRAM_ADMIN_CHAT_ID'), "🆕 Saytda yangi chat: {$name} · {$phone}");
        if ($tg) q('INSERT INTO chat_messages (session_id, sender, text, tg_message_id) VALUES (?, \'system\', ?, ?)', [$id, 'Chat boshlandi', $tg]);
    }
    chat_add($id, 'bot', "Rahmat, {$name}! Savolingizni yozing — menejerimiz shu yerda javob beradi. Odatda bir necha daqiqada javob beramiz.");
    json_out(['ok' => true, 'session' => chat_session_out($s)]);
});

route('GET', '/chat', function () {
    $s = chat_session();
    if (!$s) json_out(['ok' => true, 'session' => null, 'messages' => []]);
    $after = max(0, (int)($_GET['after'] ?? 0));
    $rows = all('SELECT * FROM chat_messages WHERE session_id = ? AND id > ? AND sender <> \'system\' ORDER BY id LIMIT 200', [$s['id'], $after]);
    json_out(['ok' => true, 'session' => chat_session_out($s), 'messages' => array_map('chat_msg_out', $rows)]);
});

route('POST', '/chat/messages', function () {
    $s = chat_session() ?? fail('Chat topilmadi. Qayta boshlang.', 404);
    $text = str_in(body()['text'] ?? '', 2000);
    if ($text === '') fail('Xabar bo‘sh', 422);
    if (rate_limited('chat-msg:' . $s['id'], 30, 600)) fail('Juda tez yozyapsiz. Biroz kuting.', 429);
    $burst = chat_burst_start($s['id']);
    $m = chat_add($s['id'], 'user', $text);
    chat_to_telegram($s, $text, (int)$m['id'], $burst);
    json_out(['ok' => true, 'message' => chat_msg_out($m)]);
});

/** Saytdagi barcha «Telegram» havolalari → support bot (admin sozlamalaridagi) */
route('GET', '/support-tg', function () {
    $bot = env('TELEGRAM_BOT_TOKEN') ? tg_bot_username() : null;
    header('Cache-Control: no-store');
    header('Location: ' . ($bot ? "https://t.me/$bot?start=support" : site_url() . '/#aloqa'), true, 302);
    exit;
});

/* ── Admin ── */
route('GET', '/admin/chats', function () {
    require_admin();
    $rows = all('SELECT s.*, (SELECT text FROM chat_messages m WHERE m.session_id = s.id AND m.sender IN (\'user\',\'admin\') ORDER BY m.id DESC LIMIT 1) AS last_text FROM chat_sessions s ORDER BY s.last_at DESC LIMIT 200');
    json_out(['ok' => true, 'items' => array_map(fn($s) => chat_session_out($s) + ['lastText' => $s['last_text']], $rows)]);
});

route('GET', '/admin/chats/:id', function ($p) {
    require_admin();
    $s = one('SELECT * FROM chat_sessions WHERE id = ?', [$p['id']]) ?? fail('Chat topilmadi', 404);
    $after = max(0, (int)($_GET['after'] ?? 0));
    if ((int)$s['unread_admin'] > 0) q('UPDATE chat_sessions SET unread_admin = 0 WHERE id = ?', [$s['id']]);
    $rows = all('SELECT * FROM chat_messages WHERE session_id = ? AND id > ? AND sender <> \'system\' ORDER BY id', [$s['id'], $after]);
    json_out(['ok' => true, 'session' => chat_session_out($s), 'messages' => array_map('chat_msg_out', $rows)]);
});

route('POST', '/admin/chats/:id', function ($p) {
    require_admin();
    $s = one('SELECT * FROM chat_sessions WHERE id = ?', [$p['id']]) ?? fail('Chat topilmadi', 404);
    $b = body();
    if (isset($b['status'])) {
        // Telegram mavzusi ham yopiladi / qayta ochiladi (mavzular sozlangan bo‘lsa)
        try {
            if ($b['status'] === 'closed') chat_thread_close($s);
            else {
                q('UPDATE chat_sessions SET status = \'open\' WHERE id = ?', [$s['id']]);
                chat_thread_reopen($s);
            }
        } catch (Throwable $e) {
            error_log('[chat status topic] ' . $e->getMessage());
        }
        json_out(['ok' => true]);
    }
    $text = str_in($b['text'] ?? '', 2000);
    if ($text === '') fail('Xabar bo‘sh', 422);
    // Telegram mijozi: javob botdan uning chatiga yuboriladi
    $sent = null;
    if (!empty($s['tg_chat_id']) && ($sent = tg_api('sendMessage', ['chat_id' => $s['tg_chat_id'], 'text' => $text])) === null) fail('Telegram’ga yuborilmadi — mijoz botni to‘xtatgan bo‘lishi mumkin', 502);
    $m = chat_add($s['id'], 'admin', $text);
    if (!empty($sent['message_id'])) q('UPDATE chat_messages SET tg_user_msg_id = ? WHERE id = ?', [(int)$sent['message_id'], (int)$m['id']]);
    // Guruh to‘liq suhbatni ko‘rsin: paneldan yozilgan javob mijoz mavzusiga ham tushadi
    try {
        if (tg_topics_on()) {
            $s = chat_thread_ensure($s);
            $admin = (string)env('TELEGRAM_ADMIN_CHAT_ID');
            $r = chat_thread_do($s, fn($th) => tg_api('sendMessage', ['chat_id' => $admin, 'text' => "👤 Admin (panel): $text", 'disable_web_page_preview' => true, 'disable_notification' => true] + $th));
            if (!empty($r['message_id'])) q('UPDATE chat_messages SET tg_message_id = ? WHERE id = ?', [(int)$r['message_id'], (int)$m['id']]);
        }
    } catch (Throwable $e) {
        error_log('[chat panel mirror] ' . $e->getMessage());
    }
    json_out(['ok' => true, 'message' => chat_msg_out($m)]);
});

/* ── Telegram webhook: admin bot xabariga Reply qilsa → saytdagi chatga ── */
function tg_webhook_secret(): string { return substr(hash('sha256', 'tg-webhook:' . env('SESSION_SECRET', 'dev') . ':' . env('TELEGRAM_BOT_TOKEN', '')), 0, 48); }

route('POST', '/telegram/webhook', function () {
    if (!hash_equals(tg_webhook_secret(), (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) {
        // Kalit eskirgan bo‘lishi mumkin — webhookni yangi kalit bilan qayta ulaymiz (keyingi xabarlar o‘tadi)
        tg_webhook_sync(true);
        fail('Forbidden', 403);
    }
    // Har qanday xatoda ham Telegram'ga 200 qaytariladi: aks holda bitta "buzuq" xabar navbatni to‘sib qo‘yadi
    try {
        tg_webhook_handle(json_decode((string)file_get_contents('php://input'), true) ?: []);
    } catch (Throwable $e) {
        error_log('[shohnoma] telegram webhook: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        notify_system('Telegram webhook xatosi: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), 'tg-webhook:' . $e->getFile() . ':' . $e->getLine());
    }
    json_out(['ok' => true]);
});

function tg_webhook_handle(array $u): void
{
    $msg = $u['message'] ?? null;
    if ($msg && (tg_admin_link_handle($msg) || tg_login_handle($msg))) json_out(['ok' => true]);
    $admin = (string)env('TELEGRAM_ADMIN_CHAT_ID');
    if (!$msg) json_out(['ok' => true]);
    // Oddiy guruh supergroupga aylandi (masalan Topics yoqilganda) — chat id o‘zgaradi, xabarlar yangi id ga borsin
    if ($admin !== '' && !empty($msg['migrate_to_chat_id']) && (string)($msg['chat']['id'] ?? '') === $admin) {
        setting_set('TELEGRAM_ADMIN_CHAT_ID', (string)$msg['migrate_to_chat_id']);
        json_out(['ok' => true]);
    }
    if ($admin !== '' && !empty($msg['migrate_from_chat_id']) && (string)$msg['migrate_from_chat_id'] === $admin) {
        setting_set('TELEGRAM_ADMIN_CHAT_ID', (string)$msg['chat']['id']);
        json_out(['ok' => true]);
    }
    if ((string)($msg['chat']['id'] ?? '') !== $admin) {
        // Botga shaxsiy yozgan mijoz → support suhbati (admin guruhga yuboriladi)
        if (($msg['chat']['type'] ?? '') === 'private' && empty($msg['from']['is_bot'])) tg_support_incoming($msg, $admin);
        json_out(['ok' => true]);
    }
    // boshqa botlar e’tiborsiz (anonim admin — GroupAnonymousBot, sender_chat bilan — hisobga olinadi)
    if (!empty($msg['from']['is_bot']) && empty($msg['sender_chat'])) json_out(['ok' => true]);
    // Forum guruhda: mavzudagi xabar. Reply qilinmagan xabar ham mavzu boshlanishiga «reply» bo‘lib keladi — buni Reply deb hisoblamaymiz
    $thread = !empty($msg['is_topic_message']) ? (int)($msg['message_thread_id'] ?? 0) : 0;
    $replyTo = (int)($msg['reply_to_message']['message_id'] ?? 0);
    if ($thread && $replyTo === $thread) $replyTo = 0;
    $text = trim((string)($msg['text'] ?? $msg['caption'] ?? ''));
    $cmd = preg_match('/^\/([a-z_]+)(?:@\w+)?(?:\s|$)/i', (string)($msg['text'] ?? ''), $cm) ? mb_strtolower($cm[1]) : '';
    $isAudio = in_array($cmd, ['audio', 'fayl', 'media'], true);
    // Ogohlantirishlar shu mavzuning o‘ziga (yoki umumiy chatga) yoziladi
    $say = fn(string $t) => tg_api('sendMessage', ['chat_id' => $admin, 'text' => $t, 'disable_web_page_preview' => true] + ($thread ? ['message_thread_id' => $thread] : []));

    if ($thread && tg_topics_on()) {
        $s = one('SELECT * FROM chat_sessions WHERE tg_thread_chat = ? AND tg_thread_id = ?', [$admin, $thread]);
        // Doimiy mavzular (buyurtmalar, kirish qutilari, …) — hech narsa mijozga yuborilmaydi
        if (!$s) json_out(['ok' => true]);
        // Mavzu Telegramning o‘zida yopildi / ochildi — suhbat holati ham shunday
        if (isset($msg['forum_topic_closed'])) { if (empty($s['tg_thread_closed'])) chat_thread_close($s); json_out(['ok' => true]); }
        if (isset($msg['forum_topic_reopened'])) { if (!empty($s['tg_thread_closed'])) chat_thread_reopen($s); json_out(['ok' => true]); }
        if ($cmd === 'yopish') { chat_thread_close($s); json_out(['ok' => true]); }
        if ($isAudio) {
            $orig = $replyTo ? one('SELECT * FROM chat_messages WHERE tg_message_id = ? AND session_id = ?', [$replyTo, $s['id']]) : null;
            if (!$orig) $say('Mijozning ovoz/fayl xabariga Reply qilib /audio yozing.');
            else tg_admin_audio($s, $orig, $replyTo, $thread, $say);
            json_out(['ok' => true]);
        }
        if ($cmd !== '' || !tg_has_content($msg)) json_out(['ok' => true]); // boshqa buyruqlar va xizmat xabarlari (pin, nom o‘zgardi…) — mijozga emas
        $orig = $replyTo ? one('SELECT * FROM chat_messages WHERE tg_message_id = ? AND session_id = ?', [$replyTo, $s['id']]) : null;
        tg_admin_deliver($msg, $s, $orig, $text, $say);
        json_out(['ok' => true]);
    }

    // Eski tartib (mavzusiz yoki umumiy chat): mijoz xabariga Reply qilinadi
    if (!$replyTo) {
        if ($text !== '' && !str_starts_with($text, '/') && ($msg['chat']['type'] ?? '') === 'private') $say('Mijozga javob berish uchun uning xabariga Reply qiling.');
        json_out(['ok' => true]);
    }
    $orig = one('SELECT * FROM chat_messages WHERE tg_message_id = ?', [$replyTo]);
    if (!$orig) json_out(['ok' => true]); // boshqa xabarga reply (guruhdagi oddiy suhbat) — e’tiborsiz
    $s = one('SELECT * FROM chat_sessions WHERE id = ?', [$orig['session_id']]);
    if (!$s) json_out(['ok' => true]);
    // «/audio» (yoki /fayl, /media) — mijozning shu xabaridagi ovoz/rasm/faylni guruhga qayta yuborish (eski xabarlar uchun ham)
    if ($isAudio) {
        if (!empty($s['tg_chat_id'])) tg_admin_audio($s, $orig, $replyTo, $thread, $say);
        else $say('/audio faqat Telegram bot mijozlari uchun ishlaydi.');
        json_out(['ok' => true]);
    }
    tg_admin_deliver($msg, $s, $orig, $text, $say);
    json_out(['ok' => true]);
}

/** Matn yoki media bormi (xizmat xabarlari — yo‘q) */
function tg_has_content(array $m): bool
{
    if (isset($m['text']) && trim((string)$m['text']) !== '') return true;
    foreach (['photo', 'video', 'voice', 'video_note', 'audio', 'document', 'animation', 'sticker', 'location', 'contact'] as $k) if (isset($m[$k])) return true;
    return false;
}

/** Admin javobi → mijozga. Bot mijozi: matn (sendMessage) yoki media (copyMessage); sayt chati: faqat matn */
function tg_admin_deliver(array $msg, array $s, ?array $orig, string $text, callable $say): void
{
    $admin = (string)env('TELEGRAM_ADMIN_CHAT_ID');
    if (!empty($s['tg_chat_id'])) {
        // Telegram mijozi: javob botdan mijozga boradi (matn yoki rasm/ovoz/fayl — nusxa)
        // mijoz chatida ham o‘sha xabariga reply bo‘lib boradi (agar u xabar mijozniki yoki botniki bo‘lsa)
        $rp = !empty($orig['tg_user_msg_id']) ? ['reply_parameters' => ['message_id' => (int)$orig['tg_user_msg_id'], 'allow_sending_without_reply' => true]] : [];
        $sent = isset($msg['text'])
            ? tg_api('sendMessage', ['chat_id' => $s['tg_chat_id'], 'text' => mb_substr($text, 0, 4000)] + $rp)
            : tg_api('copyMessage', ['chat_id' => $s['tg_chat_id'], 'from_chat_id' => $admin, 'message_id' => (int)$msg['message_id']] + $rp);
        if ($sent === null) $say('⚠️ Javob yetkazilmadi — mijoz botni to‘xtatgan (bloklagan) bo‘lishi mumkin.');
        $row = chat_add($s['id'], 'admin', $text !== '' ? mb_substr($text, 0, 2000) : tg_media_label($msg), (int)$msg['message_id']);
        if (!empty($sent['message_id'])) q('UPDATE chat_messages SET tg_user_msg_id = ? WHERE id = ?', [(int)$sent['message_id'], (int)$row['id']]);
        return;
    }
    if ($text === '' || !isset($msg['text'])) { $say('Saytdagi chatga faqat matnli javob yuboriladi.'); return; }
    chat_add($s['id'], 'admin', mb_substr($text, 0, 2000));
}

/** «/audio»: mijozning asl xabarini (ovoz/fayl) guruhga qayta yuboradi — forward, bo‘lmasa nusxa */
function tg_admin_audio(array $s, array $orig, int $replyTo, int $thread, callable $say): void
{
    $admin = (string)env('TELEGRAM_ADMIN_CHAT_ID');
    $to = ['chat_id' => $admin] + ($thread ? ['message_thread_id' => $thread] : []);
    $uid = (int)($orig['tg_user_msg_id'] ?? 0);
    $r = null;
    $errs = [];
    if ($uid && $orig['sender'] !== 'admin') {
        // forwardMessage — mijoz yuborgan xabarning aynan o‘zi (turi ham ko‘rinadi); bo‘lmasa nusxa
        $r = tg_api('forwardMessage', $to + ['from_chat_id' => $s['tg_chat_id'], 'message_id' => $uid]);
        if (!$r) $errs[] = 'forward: ' . ($GLOBALS['TG_LAST_ERROR'] ?? '?');
        if (!$r) {
            $rp = ['reply_parameters' => ['message_id' => $replyTo, 'allow_sending_without_reply' => true]];
            $r = tg_api('copyMessage', $to + ['from_chat_id' => $s['tg_chat_id'], 'message_id' => $uid] + $rp);
            if (!$r) $errs[] = 'copy: ' . ($GLOBALS['TG_LAST_ERROR'] ?? '?');
        }
        if (!empty($r['message_id'])) q('INSERT INTO chat_messages (session_id, sender, text, tg_message_id, tg_user_msg_id) VALUES (?, \'system\', ?, ?, ?)', [$s['id'], 'media', (int)$r['message_id'], $uid]);
        if ($r && isset($r['text'])) $say("ℹ️ Mijozning bu xabari ovoz/fayl emas, oddiy matn ekan: «" . mb_substr((string)$r['text'], 0, 300) . "»");
    } else {
        $errs[] = 'bu xabar mijozning Telegram xabariga bog‘lanmagan';
    }
    if (!$r) $say("⚠️ Bu xabarni qayta yuborib bo‘lmadi (" . implode('; ', $errs) . "). Mijoz uni o‘chirgan yoki botni bloklagan bo‘lishi mumkin — qayta yuborishni so‘rang.");
}

/** Matnsiz xabar uchun qisqa belgi (admin panel tarixida) */
function tg_media_label(array $m): string
{
    foreach (['photo' => '🖼 Rasm', 'video' => '🎬 Video', 'voice' => '🎤 Ovozli xabar', 'video_note' => '🎥 Video xabar', 'audio' => '🎵 Audio', 'document' => '📎 Fayl', 'sticker' => '🙂 Stiker', 'location' => '📍 Joylashuv', 'contact' => '👤 Kontakt'] as $k => $label)
        if (isset($m[$k])) return $label . (!empty($m['caption']) ? ': ' . mb_substr((string)$m['caption'], 0, 1900) : '');
    return '✉️ Xabar';
}

/**
 * Mijozning media xabarini admin guruhga yetkazadi: 1) copyMessage + izoh, 2) file_id bilan send*, 3) sarlavha + nusxa.
 * $thread — ['message_thread_id' => …] (mijoz mavzusi) yoki []; mavzuda sarlavha kerak emas ($head — faqat mijoz izohi bo‘lishi mumkin).
 */
function tg_support_media(array $msg, string $chat, int $userMsgId, string $admin, string $head, array $rp, array $thread = []): ?array
{
    $to = ['chat_id' => $admin] + $thread;
    $cap = $head !== '' ? ['caption' => $head] : [];
    // izoh (caption) qo‘yish mumkin bo‘lgan turlar → bitta xabar
    $types = ['voice' => ['sendVoice', 'voice'], 'audio' => ['sendAudio', 'audio'], 'photo' => ['sendPhoto', 'photo'], 'video' => ['sendVideo', 'video'], 'animation' => ['sendAnimation', 'animation'], 'document' => ['sendDocument', 'document']];
    foreach ($types as $k => [$method, $field]) {
        if (!isset($msg[$k])) continue;
        $r = tg_api('copyMessage', $to + ['from_chat_id' => $chat, 'message_id' => $userMsgId] + $cap + $rp);
        if ($r) return $r;
        $f = $k === 'photo' ? end($msg['photo']) : $msg[$k];
        $fid = is_array($f) ? (string)($f['file_id'] ?? '') : '';
        if ($fid !== '') {
            $r = tg_api($method, $to + [$field => $fid] + $cap + $rp);
            if ($r) return $r;
        }
        error_log("[shohnoma] support media ($k) guruhga yuborilmadi");
        return tg_api('sendMessage', $to + ['text' => trim($head . "\n\n" . tg_media_label($msg)) . ' — ⚠️ faylni guruhga yuborib bo‘lmadi'] + $rp);
    }
    if ($thread) {
        // Mijoz mavzusida: dumaloq video, stiker, joylashuv, kontakt — xabarning o‘zi (nusxa)
        $r = tg_api('copyMessage', $to + ['from_chat_id' => $chat, 'message_id' => $userMsgId] + $rp);
        return $r ?: tg_api('sendMessage', $to + ['text' => tg_media_label($msg) . ' — ⚠️ guruhga yuborib bo‘lmadi'] + $rp);
    }
    // izohsiz turlar (dumaloq video, stiker, joylashuv, kontakt): sarlavha + nusxa (nusxaga ham Reply qilsa bo‘ladi)
    $r = tg_api('sendMessage', $to + ['text' => $head . "\n\n" . tg_media_label($msg)] + $rp);
    $copy = tg_api('copyMessage', $to + ['from_chat_id' => $chat, 'message_id' => $userMsgId] + (!empty($r['message_id']) ? ['reply_parameters' => ['message_id' => (int)$r['message_id'], 'allow_sending_without_reply' => true]] : []));
    if (!empty($copy['message_id'])) {
        $s = one('SELECT session_id FROM chat_messages WHERE tg_user_msg_id = ? ORDER BY id DESC LIMIT 1', [$userMsgId]);
        if ($s) q('INSERT INTO chat_messages (session_id, sender, text, tg_message_id, tg_user_msg_id) VALUES (?, \'system\', ?, ?, ?)', [$s['session_id'], 'media', (int)$copy['message_id'], $userMsgId]);
    } else {
        error_log('[shohnoma] support media nusxasi guruhga yuborilmadi');
    }
    return $r;
}

/* ── Bot foydalanuvchisi: profil va telefon raqam ── */
const TG_PHONE_BTN = '📱 Telefon raqamni yuborish';
const TG_PHONE_ASK = '📱 Tezroq bog‘lanishimiz uchun pastdagi «' . TG_PHONE_BTN . '» tugmasini bosing (ixtiyoriy).';

function tg_phone_keyboard(): array
{
    return ['keyboard' => [[['text' => TG_PHONE_BTN, 'request_contact' => true]]], 'resize_keyboard' => true, 'one_time_keyboard' => true];
}

/** Saytdagi hisob: avval telegram_id, keyin telefon bo‘yicha */
function tg_site_user(string $tgUserId, string $phone = ''): ?array
{
    $u = $tgUserId !== '' ? one('SELECT id, name, phone FROM users WHERE telegram_id = ?', [$tgUserId]) : null;
    if (!$u && $phone !== '') $u = one('SELECT id, name, phone FROM users WHERE phone = ?', [$phone]);
    return $u;
}

/** Telefon so‘rash vaqti keldimi — so‘nggi 24 soatda so‘ralmagan bo‘lsa (har xabarda bezor qilmaymiz) */
function tg_phone_ask_due(string $chat, ?array $s): bool
{
    if ($s && !empty($s['phone_asked_at']) && strtotime($s['phone_asked_at'] . ' UTC') > time() - 86400) return false;
    // Suhbat hali yo‘q paytda (/start) so‘ralgan bo‘lsa — rate_hits’da qayd bor
    return (int)scalar('SELECT COUNT(*) FROM rate_hits WHERE k = ? AND created_at >= ?', ['tg-askphone:' . $chat, gmdate('Y-m-d H:i:s', time() - 86400)]) === 0;
}

function tg_phone_asked(string $chat, ?array $s): void
{
    q('INSERT INTO rate_hits (k, created_at) VALUES (?, ?)', ['tg-askphone:' . $chat, now_utc()]);
    if ($s) q('UPDATE chat_sessions SET phone_asked_at = UTC_TIMESTAMP() WHERE id = ?', [$s['id']]);
}

/**
 * /start (support) javobi uchun: [reply_markup|null, qo‘shimcha matn].
 * Telefon noma’lum va so‘rash vaqti kelgan bo‘lsa — «📱 Telefon raqamni yuborish» tugmasi;
 * telefon ma’lum bo‘lsa — klaviatura olib tashlanadi; bugun so‘ralgan bo‘lsa — tegilmaydi.
 */
function tg_start_phone_markup(array $from, string $chat): array
{
    $s = one('SELECT * FROM chat_sessions WHERE tg_chat_id = ?', [$chat]);
    $known = ($s['phone'] ?? '') !== '' || (string)(tg_site_user((string)($from['id'] ?? ''))['phone'] ?? '') !== '';
    if ($known) return [['remove_keyboard' => true], ''];
    if (!tg_phone_ask_due($chat, $s)) return [null, ''];
    tg_phone_asked($chat, $s);
    return [tg_phone_keyboard(), "\n\n" . TG_PHONE_ASK];
}

/** Har bir xabarda: ism, username, til va h.k. yangilanadi; telefon bo‘sh bo‘lsa — saytdagi hisobdan olinadi */
function tg_profile_sync(array $s, array $from): array
{
    $tgUserId = (string)($from['id'] ?? '');
    $first = mb_substr(trim((string)($from['first_name'] ?? '')), 0, 64);
    $last = mb_substr(trim((string)($from['last_name'] ?? '')), 0, 64);
    $f = [
        'name' => mb_substr(trim("$first $last") ?: 'Telegram foydalanuvchi', 0, 80),
        'tg_username' => !empty($from['username']) ? mb_substr((string)$from['username'], 0, 64) : null,
        'tg_user_id' => $tgUserId !== '' ? $tgUserId : ($s['tg_user_id'] ?? null),
        'tg_first_name' => $first !== '' ? $first : null,
        'tg_last_name' => $last !== '' ? $last : null,
        'tg_lang' => !empty($from['language_code']) ? mb_substr((string)$from['language_code'], 0, 16) : ($s['tg_lang'] ?? null),
    ];
    if ($s['phone'] === '' || empty($s['user_id'])) {
        $u = tg_site_user($tgUserId, $s['phone']);
        if ($u && empty($s['user_id'])) $f['user_id'] = $u['id'];
        if ($u && $s['phone'] === '' && !empty($u['phone'])) $f += ['phone' => $u['phone'], 'phone_source' => 'site'];
    }
    $changed = array_filter($f, fn($v, $k) => ($s[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH);
    if ($changed) {
        q('UPDATE chat_sessions SET ' . implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($changed))) . ' WHERE id = ?', [...array_values($changed), $s['id']]);
        $s = array_merge($s, $changed);
    }
    return $s;
}

/** Mijoz o‘z kontaktini yubordi → telefon saqlanadi, guruhga qisqa xabar (kontaktning o‘zi qayta yuborilmaydi) */
function tg_support_contact(array $s, array $msg, string $phone, string $admin, bool $burst = false): void
{
    $chat = (string)$msg['chat']['id'];
    $u = tg_site_user((string)($s['tg_user_id'] ?? ''), $phone);
    q('UPDATE chat_sessions SET phone = ?, phone_source = \'telegram\', user_id = COALESCE(user_id, ?) WHERE id = ?', [$phone, $u['id'] ?? null, $s['id']]);
    // Guruhda shu mijozning oxirgi xabariga reply bo‘lib boradi
    $head = one("SELECT tg_message_id FROM chat_messages WHERE session_id = ? AND sender = 'user' AND tg_message_id IS NOT NULL ORDER BY id DESC LIMIT 1", [$s['id']]);
    $m = chat_add($s['id'], 'user', "📱 Telefon raqamini yubordi: $phone");
    q('UPDATE chat_messages SET tg_user_msg_id = ? WHERE id = ?', [(int)$msg['message_id'], (int)$m['id']]);
    tg_api('sendMessage', ['chat_id' => $chat, 'text' => 'Rahmat! Raqamingiz saqlandi ✅', 'reply_markup' => ['remove_keyboard' => true]]);
    $who = $s['name'] . (!empty($s['tg_username']) ? " (@{$s['tg_username']})" : '');
    if ($admin && env('TELEGRAM_BOT_TOKEN') && tg_topics_on()) {
        // Mijoz mavzusi: telefon bilan qayta nomlanadi, kartochka yangilanadi, qisqa qator
        $wasClosed = !empty($s['tg_thread_closed']);
        $s = array_merge($s, one('SELECT * FROM chat_sessions WHERE id = ?', [$s['id']]) ?? []);
        $s = chat_thread_ensure($s, $created);
        if ($wasClosed) $s = chat_thread_reopen($s);
        $r = chat_thread_do($s, fn($th) => tg_api('sendMessage', ['chat_id' => $admin, 'text' => "📱 {$who} telefon raqamini yubordi: " . format_phone($phone)] + $th));
        if (!empty($r['message_id'])) {
            q('UPDATE chat_messages SET tg_message_id = ? WHERE id = ?', [(int)$r['message_id'], (int)$m['id']]);
            if ($created || $burst || $wasClosed || !empty($s['_recreated'])) chat_inbox_post($s, force: $created || $wasClosed || !empty($s['_recreated']));
            return;
        }
    }
    if ($admin && env('TELEGRAM_BOT_TOKEN')) {
        $rp = $head ? ['reply_parameters' => ['message_id' => (int)$head['tg_message_id'], 'allow_sending_without_reply' => true]] : [];
        $r = tg_api('sendMessage', ['chat_id' => $admin, 'text' => "📱 {$who} telefon raqamini yubordi: {$phone}"] + $rp);
        if (!empty($r['message_id'])) q('UPDATE chat_messages SET tg_message_id = ? WHERE id = ?', [(int)$r['message_id'], (int)$m['id']]);
    }
}

/** Botga yozgan mijozning xabari → suhbat (chat_sessions) + admin guruhga (Reply bilan javob beriladi) */
function tg_support_incoming(array $msg, string $admin): void
{
    $chat = (string)$msg['chat']['id'];
    $from = $msg['from'] ?? [];
    $text = trim((string)($msg['text'] ?? ''));
    if (str_starts_with($text, '/')) {
        tg_api('sendMessage', ['chat_id' => $chat, 'text' => 'Savolingizni oddiy xabar qilib yozing — support jamoamiz shu yerda javob beradi.']);
        return;
    }
    if (rate_limited('tg-support:' . $chat, 40, 600)) return;
    $s = one('SELECT * FROM chat_sessions WHERE tg_chat_id = ?', [$chat]);
    $fresh = false;
    if (!$s) {
        $id = new_id();
        q('INSERT INTO chat_sessions (id, token_hash, name, page, tg_chat_id) VALUES (?, ?, ?, ?, ?)',
            [$id, hash('sha256', 'tg:' . $chat . ':' . new_token()), 'Telegram foydalanuvchi', 'Telegram bot', $chat]);
        // /start paytida (suhbat yo‘q edi) telefon so‘ralgan bo‘lsa — admin panelda «so‘ralgan» ko‘rinsin
        if (!tg_phone_ask_due($chat, null)) q('UPDATE chat_sessions SET phone_asked_at = UTC_TIMESTAMP() WHERE id = ?', [$id]);
        $s = one('SELECT * FROM chat_sessions WHERE id = ?', [$id]);
        $fresh = true;
    }
    // Profil (ism, username, til) har xabarda yangilanadi; saytda Telegram orqali kirgan bo‘lsa — telefon ham
    $s = tg_profile_sync($s, $from);
    $name = $s['name'];
    $username = $s['tg_username'];

    // O‘z kontakti («📱 Telefon raqamni yuborish» tugmasi) — telefon saqlanadi. Boshqa odamning kontakti — oddiy media.
    $c = $msg['contact'] ?? null;
    $burst = chat_burst_start($s['id']); // kirish qutisiga qator — faqat yangi «suhbat to‘lqini» boshida
    if ($c && (string)($c['user_id'] ?? '') !== '' && (string)$c['user_id'] === (string)($from['id'] ?? '') && ($phone = tg_phone($c['phone_number'] ?? ''))) {
        tg_support_contact($s, $msg, $phone, $admin, $burst);
        return;
    }

    $stored = $text !== '' ? mb_substr($text, 0, 2000) : tg_media_label($msg);
    $quiet = !$fresh && (int)(one("SELECT COUNT(*) AS n FROM chat_messages WHERE session_id = ? AND sender = 'user' AND created_at > ?", [$s['id'], gmdate('Y-m-d H:i:s', time() - 3600)])['n'] ?? 0) > 0;
    $wasClosed = !empty($s['tg_thread_closed']);
    $m = chat_add($s['id'], 'user', $stored);

    $who = "{$name}" . ($username ? " (@{$username})" : '') . ($s['phone'] ? " · {$s['phone']}" : '');
    $userMsgId = (int)$msg['message_id'];
    q('UPDATE chat_messages SET tg_user_msg_id = ? WHERE id = ?', [$userMsgId, (int)$m['id']]);
    // Mijoz qaysi xabarga reply qilgan bo‘lsa — guruhda ham o‘sha xabarga reply bo‘lib boradi
    $rp = [];
    $ref = (int)($msg['reply_to_message']['message_id'] ?? 0);
    if ($ref) {
        $t = one('SELECT tg_message_id FROM chat_messages WHERE session_id = ? AND tg_user_msg_id = ? AND tg_message_id IS NOT NULL ORDER BY id DESC LIMIT 1', [$s['id'], $ref]);
        if ($t) $rp = ['reply_parameters' => ['message_id' => (int)$t['tg_message_id'], 'allow_sending_without_reply' => true]];
    }
    $tgId = null;
    if ($admin && env('TELEGRAM_BOT_TOKEN') && tg_topics_on()) {
        // Mavzular: mijozning o‘z mavzusiga (sarlavhasiz), yopilgan bo‘lsa — qayta ochiladi; kirish qutisiga bitta qator
        $s = chat_thread_ensure($s, $created);
        if ($wasClosed) $s = chat_thread_reopen($s);
        $thread = chat_thread_id($s);
        // Mijoz shu mavzudagi xabarga reply qilgan bo‘lsa — guruhda ham (boshqa mavzudagi eski xabarga emas)
        $trp = $rp && $thread && (int)$rp['reply_parameters']['message_id'] > $thread ? $rp : [];
        $r = chat_thread_do($s, fn($th) => isset($msg['text'])
            ? tg_api('sendMessage', ['chat_id' => $admin, 'text' => $text, 'disable_web_page_preview' => true] + $th + $trp)
            : tg_support_media($msg, $chat, $userMsgId, $admin, mb_substr((string)($msg['caption'] ?? ''), 0, 900), $trp, $th));
        $tgId = $r['message_id'] ?? null;
        if ($tgId && ($created || $burst || $wasClosed || !empty($s['_recreated']))) chat_inbox_post($s, force: $created || $wasClosed || !empty($s['_recreated']));
    }
    if (!$tgId && $admin && env('TELEGRAM_BOT_TOKEN')) {
        if (isset($msg['text'])) {
            $r = tg_api('sendMessage', ['chat_id' => $admin, 'text' => "🤖 Botda · {$who}\n\n{$text}", 'disable_web_page_preview' => true] + $rp);
            $tgId = $r['message_id'] ?? null;
        } else {
            // Ovoz/rasm/video/fayl — guruhga xabarning O‘ZI (eshitsa/ko‘rsa bo‘ladi), kim yuborgani izohda; shu xabarga Reply qilinadi
            $head = "🤖 Botda · {$who}" . (!empty($msg['caption']) ? "\n\n" . mb_substr((string)$msg['caption'], 0, 900) : '');
            $r = tg_support_media($msg, $chat, $userMsgId, $admin, $head, $rp);
            $tgId = $r['message_id'] ?? null;
        }
    }
    if ($tgId) q('UPDATE chat_messages SET tg_message_id = ? WHERE id = ?', [(int)$tgId, (int)$m['id']]);
    // Birinchi xabarga (yoki 1 soat jim turgandan keyin) qisqa javob — mijoz xabari yetganini bilsin.
    // Telefon noma’lum bo‘lsa — javobda «📱 Telefon raqamni yuborish» tugmasi (kuniga ko‘pi bilan 1 marta)
    $ask = $s['phone'] === '' && tg_phone_ask_due($chat, $s);
    if (!$quiet || $ask) {
        $p = ['chat_id' => $chat, 'text' => trim((!$quiet ? 'Xabaringiz qabul qilindi ✅ Support jamoamiz shu chatda javob beradi (odatda bir necha daqiqada, ish vaqtida).' : '') . ($ask ? "\n\n" . TG_PHONE_ASK : ''))];
        if ($ask) {
            $p['reply_markup'] = tg_phone_keyboard();
            tg_phone_asked($chat, $s);
        }
        tg_api('sendMessage', $p);
    }
}


/** Admin: Telegram webhookni ulash (bot token sozlangan bo‘lsa) */
route('POST', '/admin/telegram/setup', function () {
    require_admin();
    $token = env('TELEGRAM_BOT_TOKEN');
    if (!$token || !env('TELEGRAM_ADMIN_CHAT_ID')) fail('.env faylida TELEGRAM_BOT_TOKEN va TELEGRAM_ADMIN_CHAT_ID sozlanmagan', 422);
    [$code, $res] = http_post("https://api.telegram.org/bot$token/setWebhook", [
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['url' => site_url() . '/api/telegram/webhook', 'secret_token' => tg_webhook_secret(), 'allowed_updates' => ['message']]),
    ]);
    $d = json_decode($res, true) ?: [];
    if ($code !== 200 || empty($d['ok'])) fail('Telegram: ' . ($d['description'] ?? "xato ($code)"), 502);
    json_out(['ok' => true]);
});

route('GET', '/admin/telegram/status', function () {
    require_admin();
    json_out(['ok' => true, 'configured' => (bool)(env('TELEGRAM_BOT_TOKEN') && env('TELEGRAM_ADMIN_CHAT_ID')), 'topics' => tg_topics_status()]);
});

/** Admin: support guruhida mavzularni (Topics) sozlash — yetishmaganlarini yaratadi, holatni qaytaradi */
route('POST', '/admin/telegram/topics', function () {
    require_admin();
    json_out(['ok' => true, 'topics' => tg_topics_setup()]);
});
