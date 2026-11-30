<?php
declare(strict_types=1);

/*
 * Support guruhi — Telegram mavzulari (Topics).
 * Doimiy mavzular (kirish qutilari, buyurtmalar, to‘lovlar, …) + har bir mijozga alohida mavzu.
 * Mavzu IDlari settings jadvalida: TG_TOPICS_<admin chat id> — guruh almashsa, yangi guruh uchun qaytadan sozlanadi.
 * Mavzular sozlanmagan bo‘lsa (yoki guruh forum emas) — hamma narsa eskicha ishlaydi (umumiy chat + Reply).
 */

// icon_color: Telegram ruxsat bergan ranglar
const TG_TOPIC_BLUE = 7322096;
const TG_TOPIC_YELLOW = 16766590;
const TG_TOPIC_VIOLET = 13338331;
const TG_TOPIC_GREEN = 9367192;
const TG_TOPIC_ROSE = 16749490;
const TG_TOPIC_RED = 16478047;

/** kalit => [nom, rang, qadab qo‘yiladigan bir qatorli tavsif] — tartib shu (yaratilish tartibi) */
const TG_TOPICS = [
    'bot_inbox' => ['🤖 Bot orqali chatlar', TG_TOPIC_BLUE, 'Kirish qutisi: botga yozgan mijozlar. Har yangi suhbat uchun bitta qator — havolani bosib mijoz mavzusiga o‘ting va javobni o‘sha yerda yozing.'],
    'site_inbox' => ['🌐 Sayt orqali chatlar', TG_TOPIC_VIOLET, 'Kirish qutisi: saytdagi chat. Har yangi suhbat uchun bitta qator — havolani bosib mijoz mavzusiga o‘ting va javobni o‘sha yerda yozing.'],
    'orders' => ['🛒 Buyurtmalar', TG_TOPIC_YELLOW, 'Yangi buyurtmalar (to‘lovga o‘tganda) va admin o‘zgartirgan holatlar. Bu yerdagi xabarlar mijozlarga yuborilmaydi.'],
    'pay_requests' => ['💳 To‘lov so‘rovlari', TG_TOPIC_ROSE, 'Tasdiqlash kutayotgan P2P cheklar, rad etilgan va o‘tmagan to‘lovlar. Bu yerdagi xabarlar mijozlarga yuborilmaydi.'],
    'paid' => ['🧾 To‘langan cheklar', TG_TOPIC_GREEN, 'Muvaffaqiyatli to‘lovlar va pul qaytarishlar. Bu yerdagi xabarlar mijozlarga yuborilmaydi.'],
    'briefs' => ['📝 Briflar va murojaatlar', TG_TOPIC_VIOLET, 'Saytdagi «Aloqa» formasi va dizayn briflari. Bu yerdagi xabarlar mijozlarga yuborilmaydi.'],
    'vizitka' => ['🪪 Vizitka arizalari', TG_TOPIC_YELLOW, 'Vizitka buyurtmalari va vizitkalardan kelgan murojaatlar. Bu yerdagi xabarlar mijozlarga yuborilmaydi.'],
    'system' => ['⚙️ Tizim', TG_TOPIC_RED, 'Sayt xatolari va ogohlantirishlar (ovozsiz keladi).'],
];

function tg_admin_chat(): string { return (string)env('TELEGRAM_ADMIN_CHAT_ID'); }
function tg_topics_key(?string $chat = null): string { return 'TG_TOPICS_' . ($chat ?? tg_admin_chat()); }

/** Joriy admin guruhdagi doimiy mavzular: kalit => thread id. Sozlanmagan bo‘lsa — [] */
function tg_topics_get(): array
{
    $chat = tg_admin_chat();
    if ($chat === '' || !env('TELEGRAM_BOT_TOKEN')) return [];
    $d = json_decode(db_settings()[tg_topics_key($chat)] ?? '', true);
    return is_array($d) ? array_filter(array_map('intval', $d)) : [];
}
function tg_topics_save(array $ids): void { setting_set(tg_topics_key(), $ids ? json_encode($ids) : null); }
function tg_topics_on(): bool { return tg_topics_get() !== []; }

/** Guruhdagi mavzu havolasi: https://t.me/c/<id -100 siz>/<thread> */
function tg_thread_link(int $thread, ?string $chat = null): string
{
    return 'https://t.me/c/' . preg_replace('/^-100/', '', $chat ?? tg_admin_chat()) . '/' . $thread;
}

function tg_last_error(): string { return (string)($GLOBALS['TG_LAST_ERROR'] ?? ''); }
/** Mavzu o‘chirilgan / topilmadi */
function tg_thread_gone(): bool { return (bool)preg_match('/thread not found|TOPIC_DELETED|TOPIC_ID_INVALID/i', tg_last_error()); }
/** Guruhda Topics o‘chirilgan */
function tg_not_forum(): bool { return (bool)preg_match('/not a forum|CHAT_NOT_FORUM|FORUM_DISABLED|topics are disabled/i', tg_last_error()); }
function tg_not_modified(): bool { return str_contains(tg_last_error(), 'NOT_MODIFIED') || str_contains(tg_last_error(), 'not modified'); }

/** Doimiy mavzuni yaratadi, tavsifini yozib qadaydi → thread id */
function tg_topic_create(string $key): ?int
{
    if (!isset(TG_TOPICS[$key])) return null;
    [$name, $color, $desc] = TG_TOPICS[$key];
    $chat = tg_admin_chat();
    $GLOBALS['TG_LAST_ERROR'] = '';
    $t = tg_api('createForumTopic', ['chat_id' => $chat, 'name' => $name, 'icon_color' => $color]);
    $id = (int)($t['message_thread_id'] ?? 0);
    if (!$id) return null;
    $ids = tg_topics_get();
    $ids[$key] = $id;
    tg_topics_save($ids);
    $m = tg_api('sendMessage', ['chat_id' => $chat, 'message_thread_id' => $id, 'text' => "📌 $desc", 'disable_notification' => true]);
    if (!empty($m['message_id'])) tg_api('pinChatMessage', ['chat_id' => $chat, 'message_id' => (int)$m['message_id'], 'disable_notification' => true]);
    return $id;
}

/**
 * Doimiy mavzuga xabar. Mavzular sozlanmagan bo‘lsa — umumiy chatga (eski tartib).
 * Mavzu o‘chirib yuborilgan bo‘lsa — bir marta qayta yaratib, qayta yuboradi.
 */
function tg_topic_send(string $key, string $text, array $extra = []): ?array
{
    $chat = tg_admin_chat();
    if ($chat === '' || !env('TELEGRAM_BOT_TOKEN')) { error_log("[telegram→$key] $text"); return null; }
    $p = ['chat_id' => $chat, 'text' => mb_substr($text, 0, 4000), 'disable_web_page_preview' => true] + $extra;
    if ($key === 'system') $p['disable_notification'] = true;
    $ids = tg_topics_get();
    if (!$ids || !isset(TG_TOPICS[$key])) return tg_api('sendMessage', $p);
    $thread = $ids[$key] ?? tg_topic_create($key);
    for ($try = 0; $thread && $try < 2; $try++) {
        $GLOBALS['TG_LAST_ERROR'] = '';
        $r = tg_api('sendMessage', $p + ['message_thread_id' => $thread]);
        if ($r) return $r;
        if ($try || !tg_thread_gone()) break;
        $thread = tg_topic_create($key); // mavzu o‘chirilgan — qayta yaratamiz
    }
    // Topics o‘chirilgan bo‘lsa — eski tartibga qaytamiz; har holda xabar yo‘qolmasin (mavzusiz yuboriladi)
    if (tg_not_forum()) tg_topics_save([]);
    return tg_api('sendMessage', $p);
}

/** Faqat mavzular sozlangan bo‘lsa yuboriladigan yangi bildirishnomalar (eski tartibda umumiy chatga qo‘shimcha xabar yubormaymiz) */
function notify_topic(string $key, string $text): void
{
    try {
        if (tg_topics_on()) tg_topic_send($key, $text);
    } catch (Throwable $e) {
        error_log("[notify_topic $key] " . $e->getMessage());
    }
}

/** ⚙️ Tizim mavzusiga ogohlantirish — bir xil xato soatiga ko‘pi bilan 1 marta (faqat mavzular sozlangan bo‘lsa) */
function notify_system(string $text, string $key = ''): void
{
    try {
        if (!tg_topics_on()) return;
        $k = 'tg-sys:' . substr(sha1($key !== '' ? $key : $text), 0, 20);
        if ((int)scalar('SELECT COUNT(*) FROM rate_hits WHERE k = ? AND created_at >= ?', [$k, gmdate('Y-m-d H:i:s', time() - 3600)]) > 0) return;
        q('INSERT INTO rate_hits (k, created_at) VALUES (?, ?)', [$k, now_utc()]);
        tg_topic_send('system', '⚙️ ' . mb_substr($text, 0, 3500));
    } catch (Throwable) {
        // xabarnoma xatosi asosiy ishni to‘xtatmasin
    }
}

/** Admin panel uchun holat */
function tg_topics_status(): array
{
    $ids = tg_topics_get();
    $chat = tg_admin_chat();
    return [
        'configured' => $ids !== [],
        'group' => str_starts_with($chat, '-'),
        'items' => array_map(fn($k) => [
            'key' => $k,
            'name' => TG_TOPICS[$k][0],
            'threadId' => $ids[$k] ?? null,
            'link' => isset($ids[$k]) ? tg_thread_link($ids[$k]) : null,
        ], array_keys(TG_TOPICS)),
        'customers' => $ids && $chat !== '' ? (int)scalar('SELECT COUNT(*) FROM chat_sessions WHERE tg_thread_chat = ? AND tg_thread_id IS NOT NULL', [$chat]) : 0,
    ];
}

/** «Mavzularni sozlash»: guruh forum ekanini va bot huquqlarini tekshiradi, yetishmagan mavzularni yaratadi */
function tg_topics_setup(): array
{
    $token = (string)env('TELEGRAM_BOT_TOKEN');
    $chat = tg_admin_chat();
    if ($token === '') fail('Avval bot tokenini saqlang', 422);
    if ($chat === '') fail('Avval «Guruhga ulash» tugmasi bilan support guruhini ulang', 422);
    $GLOBALS['TG_LAST_ERROR'] = '';
    $GLOBALS['TG_LAST_PARAMS'] = [];
    $c = tg_api('getChat', ['chat_id' => $chat]);
    // Topics yoqilganda oddiy guruh supergroupga aylanadi va chat id o‘zgaradi
    if (!$c && !empty($GLOBALS['TG_LAST_PARAMS']['migrate_to_chat_id'])) {
        $chat = (string)$GLOBALS['TG_LAST_PARAMS']['migrate_to_chat_id'];
        setting_set('TELEGRAM_ADMIN_CHAT_ID', $chat);
        $c = tg_api('getChat', ['chat_id' => $chat]);
    }
    if (!$c && str_starts_with(tg_last_error(), 'HTTP')) fail('Telegram bilan bog‘lanib bo‘lmadi (' . tg_last_error() . '). Birozdan so‘ng qayta urinib ko‘ring.', 502);
    if (!$c) fail('Telegram guruhni topmadi (' . tg_last_error() . '). Bot guruhdan chiqarilgan bo‘lishi mumkin — «Guruhga ulash» tugmasini qayta bosing.', 502);
    if (($c['type'] ?? '') === 'private') fail('Xabarlar hozir shaxsiy chatga keladi. Mavzular faqat guruhda ishlaydi — avval «Guruhga ulash» tugmasi bilan guruhni ulang.', 422);
    if (empty($c['is_forum'])) fail('Guruhda «Mavzular» (Topics) yoqilmagan. Telegramda guruh → ✏️ Tahrirlash → «Mavzular» (Topics) ni yoqing, so‘ng shu tugmani qayta bosing.', 422);
    $botId = (int)explode(':', $token)[0];
    $me = tg_api('getChatMember', ['chat_id' => $chat, 'user_id' => $botId]);
    if (!in_array($me['status'] ?? '', ['administrator', 'creator'], true))
        fail('Botni guruhda admin qiling: guruh → Adminlar → Admin qo‘shish → bot → «Mavzularni boshqarish», «Xabarlarni qadash», «Xabarlarni o‘chirish» huquqlarini yoqing.', 422);
    if (($me['status'] ?? '') === 'administrator' && empty($me['can_manage_topics']))
        fail('Botda «Mavzularni boshqarish» (Manage topics) huquqi yo‘q: guruh → Adminlar → bot → shu huquqni yoqing va qayta bosing.', 422);
    $warnings = [];
    if (($me['status'] ?? '') === 'administrator' && empty($me['can_pin_messages'])) $warnings[] = 'Botda «Xabarlarni qadash» (Pin) huquqi yo‘q — tavsif va mijoz kartochkalari qadalmaydi.';
    $ids = tg_topics_get();
    $created = [];
    foreach (TG_TOPICS as $k => [$name]) {
        if (!empty($ids[$k])) {
            // mavzu hali bormi? (nomini ham asl holiga qaytaradi)
            $GLOBALS['TG_LAST_ERROR'] = '';
            if (tg_api('editForumTopic', ['chat_id' => $chat, 'message_thread_id' => $ids[$k], 'name' => $name]) !== null || tg_not_modified() || !tg_thread_gone()) continue;
        }
        if (!tg_topic_create($k)) {
            $e = tg_last_error();
            if (preg_match('/rights|not enough|administrator/i', $e)) fail('Bot mavzu yarata olmadi: unga «Mavzularni boshqarish» huquqini bering (' . $e . ').', 422);
            fail('«' . $name . '» mavzusi yaratilmadi: ' . ($e ?: 'Telegram javob bermadi') . '. Qayta urinib ko‘ring.', 502);
        }
        $created[] = $k;
    }
    return tg_topics_status() + ['created' => $created, 'warnings' => $warnings];
}

/* ── Har bir mijozga alohida mavzu ── */

/** Mavzu nomi: «🤖 Ism · +998 …» (bot) / «🌐 Ism · +998 …» (sayt), yopilgan bo‘lsa «✅ » bilan */
function chat_thread_name(array $s): string
{
    $who = trim((string)($s['name'] ?? '')) ?: 'Mijoz';
    $contact = ($s['phone'] ?? '') !== '' ? format_phone($s['phone']) : (!empty($s['tg_username']) ? '@' . $s['tg_username'] : '');
    $name = (!empty($s['tg_thread_closed']) ? '✅ ' : '') . (!empty($s['tg_chat_id']) ? '🤖 ' : '🌐 ') . mb_substr($who, 0, 60) . ($contact !== '' ? " · $contact" : '');
    return mb_substr($name, 0, 128);
}

/** Suhbatga bog‘langan saytdagi hisob */
function chat_linked_user(array $s): ?array
{
    if (!empty($s['user_id']) && ($u = one('SELECT id, name, phone FROM users WHERE id = ?', [$s['user_id']]))) return $u;
    $u = tg_site_user((string)($s['tg_user_id'] ?? ''), (string)($s['phone'] ?? ''));
    return $u ?: null;
}

/** Mavzu boshida qadaladigan mijoz kartochkasi */
function chat_card_text(array $s): string
{
    $bot = !empty($s['tg_chat_id']);
    $L = [($bot ? '🤖 Telegram bot' : '🌐 Saytdagi chat') . ' — mijoz kartochkasi'];
    $L[] = '👤 ' . $s['name'] . (!empty($s['tg_username']) ? ' (@' . $s['tg_username'] . ')' : '');
    $src = ['telegram' => 'botda o‘zi yubordi', 'site' => 'saytdagi hisobidan'][$s['phone_source'] ?? ''] ?? ($bot ? '' : 'sayt chatida kiritdi');
    $L[] = '📞 ' . (($s['phone'] ?? '') !== '' ? format_phone($s['phone']) . ($src !== '' ? " ($src)" : '') : 'telefon hali noma’lum');
    if ($bot) $L[] = '🆔 Telegram ID: ' . ($s['tg_user_id'] ?: $s['tg_chat_id']) . (!empty($s['tg_lang']) ? ' · til: ' . $s['tg_lang'] : '');
    elseif (!empty($s['page'])) $L[] = '📄 Sahifa: ' . $s['page'];
    $u = chat_linked_user($s);
    if ($u) {
        $n = (int)scalar('SELECT COUNT(*) FROM orders WHERE user_id = ?', [$u['id']]);
        $mark = fn($st) => in_array($st, ['paid', 'active'], true) ? '✅' : ($st === 'archived' ? '📦' : ($st === 'draft' ? '📝' : '⏳'));
        $codes = array_map(fn($o) => $o['code'] . ' ' . $mark($o['status']), all('SELECT code, status FROM orders WHERE user_id = ? ORDER BY created_at DESC LIMIT 5', [$u['id']]));
        $L[] = '🔗 Saytdagi hisob: ' . ($u['name'] ?: '—') . (!empty($u['phone']) ? ' · ' . format_phone($u['phone']) : '');
        $L[] = '🛒 Buyurtmalar: ' . $n . ($codes ? ' — ' . implode(', ', $codes) . ($n > 5 ? ', …' : '') : '');
    } else {
        $L[] = '🔗 Saytdagi hisob: topilmadi';
    }
    $L[] = '';
    $L[] = '💬 Admin panelda: ' . site_url() . '/admin/chatlar/?id=' . $s['id'];
    if ($u) $L[] = '👤 Hisob: ' . site_url() . '/admin/foydalanuvchilar/k/?id=' . $u['id'];
    $L[] = '';
    $L[] = 'ℹ️ Shu mavzuga yozgan har bir xabaringiz mijozga yetkaziladi' . ($bot ? ' (matn, rasm, ovoz, fayl)' : ' (saytdagi chatga — faqat matn)') . '. /yopish — suhbatni yopish.';
    return implode("\n", $L);
}

/** Suhbat mavzusi joriy guruhda bo‘lsa — thread id, aks holda 0 */
function chat_thread_id(array $s): int
{
    return !empty($s['tg_thread_id']) && (string)($s['tg_thread_chat'] ?? '') === tg_admin_chat() && tg_topics_on() ? (int)$s['tg_thread_id'] : 0;
}

/** Mijoz mavzusini ochadi (yo‘q bo‘lsa yaratib, kartochkani qadaydi). $created — yangi yaratildimi */
function chat_thread_ensure(array $s, ?bool &$created = null): array
{
    $created = false;
    if (!tg_topics_on()) return $s;
    if (chat_thread_id($s)) return chat_thread_sync($s);
    $chat = tg_admin_chat();
    $s['tg_thread_closed'] = 0;
    $name = chat_thread_name($s);
    $GLOBALS['TG_LAST_ERROR'] = '';
    $t = tg_api('createForumTopic', ['chat_id' => $chat, 'name' => $name, 'icon_color' => !empty($s['tg_chat_id']) ? TG_TOPIC_BLUE : TG_TOPIC_VIOLET]);
    $id = (int)($t['message_thread_id'] ?? 0);
    if (!$id) {
        if (tg_not_forum()) tg_topics_save([]); // Topics o‘chirilgan — eski tartib
        return $s;
    }
    $card = tg_api('sendMessage', ['chat_id' => $chat, 'message_thread_id' => $id, 'text' => chat_card_text($s), 'disable_web_page_preview' => true, 'disable_notification' => true]);
    $cardId = (int)($card['message_id'] ?? 0) ?: null;
    if ($cardId) tg_api('pinChatMessage', ['chat_id' => $chat, 'message_id' => $cardId, 'disable_notification' => true]);
    q('UPDATE chat_sessions SET tg_thread_id = ?, tg_thread_chat = ?, tg_thread_name = ?, tg_thread_closed = 0, tg_card_msg_id = ? WHERE id = ?', [$id, $chat, $name, $cardId, $s['id']]);
    $created = true;
    return array_merge($s, ['tg_thread_id' => $id, 'tg_thread_chat' => $chat, 'tg_thread_name' => $name, 'tg_thread_closed' => 0, 'tg_card_msg_id' => $cardId]);
}

/** Ism/telefon o‘zgargan bo‘lsa — mavzu nomi va kartochka yangilanadi. Mavzu o‘chirilgan bo‘lsa — $recreate: yangisi ochiladi, aks holda bog‘lanish uziladi */
function chat_thread_sync(array $s, bool $force = false, bool $recreate = true): array
{
    $id = chat_thread_id($s);
    if (!$id) return $s;
    $name = chat_thread_name($s);
    if (!$force && $name === (string)($s['tg_thread_name'] ?? '')) return $s;
    $chat = tg_admin_chat();
    $GLOBALS['TG_LAST_ERROR'] = '';
    if (tg_api('editForumTopic', ['chat_id' => $chat, 'message_thread_id' => $id, 'name' => $name]) === null && !tg_not_modified() && tg_thread_gone()) {
        if ($recreate) return chat_thread_recreate($s);
        q('UPDATE chat_sessions SET tg_thread_id = NULL, tg_thread_name = NULL, tg_thread_closed = 0, tg_card_msg_id = NULL WHERE id = ?', [$s['id']]);
        return array_merge($s, ['tg_thread_id' => null, 'tg_thread_name' => null, 'tg_thread_closed' => 0, 'tg_card_msg_id' => null]);
    }
    if (!empty($s['tg_card_msg_id'])) tg_api('editMessageText', ['chat_id' => $chat, 'message_id' => (int)$s['tg_card_msg_id'], 'text' => chat_card_text($s), 'disable_web_page_preview' => true]);
    q('UPDATE chat_sessions SET tg_thread_name = ? WHERE id = ?', [$name, $s['id']]);
    $s['tg_thread_name'] = $name;
    return $s;
}

/** Mavzu o‘chirib yuborilgan — yangisini ochamiz */
function chat_thread_recreate(array $s): array
{
    q('UPDATE chat_sessions SET tg_thread_id = NULL, tg_thread_name = NULL, tg_thread_closed = 0, tg_card_msg_id = NULL WHERE id = ?', [$s['id']]);
    return chat_thread_ensure(array_merge($s, ['tg_thread_id' => null, 'tg_thread_name' => null, 'tg_thread_closed' => 0, 'tg_card_msg_id' => null]));
}

/** /yopish (yoki admin panelda «yopish»): suhbat yopiladi, mavzu «✅» bilan yopiladi */
function chat_thread_close(array $s): array
{
    $id = chat_thread_id($s);
    q("UPDATE chat_sessions SET status = 'closed', tg_thread_closed = ? WHERE id = ?", [$id ? 1 : (int)($s['tg_thread_closed'] ?? 0), $s['id']]);
    $s['status'] = 'closed';
    if (!$id) return $s;
    $s['tg_thread_closed'] = 1;
    $s = chat_thread_sync($s, false, false); // o‘chirilgan mavzuni yopish uchun qayta yaratmaymiz — mijoz yozsa yangisi ochiladi
    if ($id = chat_thread_id($s)) tg_api('closeForumTopic', ['chat_id' => tg_admin_chat(), 'message_thread_id' => $id]);
    return $s;
}

/** Mijoz yana yozdi (yoki admin qayta ochdi): mavzu ochiladi, nomidagi «✅» olib tashlanadi */
function chat_thread_reopen(array $s): array
{
    $id = chat_thread_id($s);
    if (!$id || empty($s['tg_thread_closed'])) return $s;
    tg_api('reopenForumTopic', ['chat_id' => tg_admin_chat(), 'message_thread_id' => $id]);
    q("UPDATE chat_sessions SET tg_thread_closed = 0, status = 'open' WHERE id = ?", [$s['id']]);
    $s['tg_thread_closed'] = 0;
    $s['status'] = 'open';
    return chat_thread_sync($s);
}

/**
 * Mijoz mavzusiga yuborish: $fn(['message_thread_id' => …]) — Telegram chaqiruvi.
 * Mavzu yopiq bo‘lsa — ochib, o‘chirilgan bo‘lsa — qayta yaratib, bir marta qayta urinadi. $s yangilanadi.
 */
function chat_thread_do(array &$s, callable $fn): ?array
{
    for ($try = 0; $try < 2; $try++) {
        $id = chat_thread_id($s);
        if (!$id) return null;
        $GLOBALS['TG_LAST_ERROR'] = '';
        $r = $fn(['message_thread_id' => $id]);
        if ($r) return $r;
        if ($try) break;
        if (str_contains(tg_last_error(), 'TOPIC_CLOSED')) $s = chat_thread_reopen(array_merge($s, ['tg_thread_closed' => 1]));
        elseif (tg_thread_gone()) $s = chat_thread_recreate($s) + ['_recreated' => true]; // chaqiruvchi: kirish qutisiga ham qator
        else break;
    }
    return null;
}

/** Oldingi mijoz xabari 30 daqiqadan oldin bo‘lgan (yoki umuman yo‘q) — yangi «suhbat to‘lqini» (chat_add dan OLDIN chaqiriladi) */
function chat_burst_start(string $sid): bool
{
    return (int)scalar("SELECT COUNT(*) FROM chat_messages WHERE session_id = ? AND sender = 'user' AND created_at > ?", [$sid, gmdate('Y-m-d H:i:s', time() - 1800)]) === 0;
}

/**
 * Kirish qutisiga bitta qator: «💬 Ism · tel — yangi xabar → mavzuga o‘tish».
 * Bezovta qilmaslik uchun: shu suhbat bo‘yicha so‘nggi 30 daqiqada qator yozilgan bo‘lsa — yozilmaydi ($force — mavzu yangi ochildi / qayta ochildi).
 */
function chat_inbox_post(array $s, string $what = 'yangi xabar', string $icon = '💬', bool $force = false): void
{
    $id = chat_thread_id($s);
    if (!$id) return;
    $k = 'tg-inbox:' . $s['id'];
    if (!$force && (int)scalar('SELECT COUNT(*) FROM rate_hits WHERE k = ? AND created_at >= ?', [$k, gmdate('Y-m-d H:i:s', time() - 1800)]) > 0) return;
    q('INSERT INTO rate_hits (k, created_at) VALUES (?, ?)', [$k, now_utc()]);
    $contact = ($s['phone'] ?? '') !== '' ? format_phone($s['phone']) : (!empty($s['tg_username']) ? '@' . $s['tg_username'] : '');
    $who = htmlspecialchars((string)$s['name'] . ($contact !== '' ? " · $contact" : ''), ENT_NOQUOTES);
    tg_topic_send(!empty($s['tg_chat_id']) ? 'bot_inbox' : 'site_inbox', "$icon $who — $what → <a href=\"" . tg_thread_link($id) . '">mavzuga o‘tish</a>', ['parse_mode' => 'HTML']);
}
