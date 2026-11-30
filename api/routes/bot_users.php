<?php
declare(strict_types=1);

/*
 * Admin → «Bot foydalanuvchilari»: Telegram support botga yozgan barcha mijozlar (chat_sessions, tg_chat_id bor).
 *   GET /admin/bot-users?q=&page=   — ro‘yxat (40 tadan)
 *   GET /admin/bot-users.csv?q=     — Excel uchun CSV (UTF-8 BOM, «;» ajratgich)
 */

/** Qidiruv sharti: ism, @username, telefon */
function bot_users_where(): array
{
    $where = 's.tg_chat_id IS NOT NULL';
    $args = [];
    $qtext = trim((string)($_GET['q'] ?? ''));
    if ($qtext !== '') {
        $like = like_q(ltrim($qtext, '@'));
        $digits = preg_replace('/\D/', '', $qtext);
        $where .= ' AND (s.name LIKE ? OR s.tg_username LIKE ? OR s.tg_first_name LIKE ? OR s.tg_last_name LIKE ? OR s.phone LIKE ?)';
        array_push($args, $like, $like, $like, $like, strlen($digits) >= 3 ? "%$digits%" : $like);
    }
    return [$where, $args];
}

function bot_users_rows(string $where, array $args, int $limit, int $offset): array
{
    $rows = all("SELECT s.*,
            (SELECT COUNT(*) FROM chat_messages m WHERE m.session_id = s.id AND m.sender = 'user') AS msg_count,
            (SELECT text FROM chat_messages m WHERE m.session_id = s.id AND m.sender IN ('user','admin') ORDER BY m.id DESC LIMIT 1) AS last_text
        FROM chat_sessions s WHERE $where ORDER BY s.last_at DESC LIMIT $limit OFFSET $offset", $args);
    // Saytdagi hisob: saqlangan user_id yoki telegram_id bo‘yicha (jadvallar orasida JOIN qilmaymiz — kollatsiya farq qilishi mumkin)
    $ids = array_values(array_unique(array_filter(array_column($rows, 'user_id'))));
    $tgs = array_values(array_unique(array_filter(array_column($rows, 'tg_user_id'))));
    $byId = $byTg = [];
    if ($ids || $tgs) {
        $cond = [];
        if ($ids) $cond[] = 'id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        if ($tgs) $cond[] = 'telegram_id IN (' . implode(',', array_fill(0, count($tgs), '?')) . ')';
        foreach (all('SELECT id, name, phone, telegram_id FROM users WHERE ' . implode(' OR ', $cond), [...$ids, ...$tgs]) as $u) {
            $byId[$u['id']] = $u;
            if ($u['telegram_id']) $byTg[$u['telegram_id']] = $u;
        }
    }
    foreach ($rows as &$r) $r['_user'] = $byId[$r['user_id'] ?? ''] ?? $byTg[$r['tg_user_id'] ?? ''] ?? null;
    return $rows;
}

function bot_user_out(array $s): array
{
    $u = $s['_user'];
    return [
        'id' => $s['id'],
        'name' => $s['name'],
        'firstName' => $s['tg_first_name'],
        'lastName' => $s['tg_last_name'],
        'username' => $s['tg_username'],
        'tgUserId' => $s['tg_user_id'] ?: $s['tg_chat_id'],
        'lang' => $s['tg_lang'],
        'phone' => $s['phone'] !== '' ? $s['phone'] : null,
        'phoneSource' => $s['phone'] !== '' ? ($s['phone_source'] ?: 'site') : null,
        'phoneAskedAt' => iso($s['phone_asked_at']),
        'messages' => (int)$s['msg_count'],
        'unread' => (int)$s['unread_admin'],
        'status' => $s['status'],
        'lastText' => $s['last_text'],
        'user' => $u ? ['id' => $u['id'], 'name' => $u['name'], 'phone' => $u['phone']] : null,
        'createdAt' => iso($s['created_at']),
        'lastAt' => iso($s['last_at']),
    ];
}

route('GET', '/admin/bot-users', function () {
    require_admin();
    [$where, $args] = bot_users_where();
    $total = (int)scalar("SELECT COUNT(*) FROM chat_sessions s WHERE $where", $args);
    $withPhone = (int)scalar("SELECT COUNT(*) FROM chat_sessions s WHERE $where AND s.phone <> ''", $args);
    $page = max(1, (int)($_GET['page'] ?? 1));
    $rows = bot_users_rows($where, $args, 40, ($page - 1) * 40);
    json_out(['ok' => true, 'total' => $total, 'withPhone' => $withPhone, 'perPage' => 40, 'items' => array_map('bot_user_out', $rows)]);
});

route('GET', '/admin/bot-users.csv', function () {
    require_admin();
    [$where, $args] = bot_users_where();
    $rows = array_map('bot_user_out', bot_users_rows($where, $args, 20000, 0));
    $esc = function ($v) {
        $s = str_replace(["\r\n", "\r", "\n"], ' ', (string)($v ?? ''));
        return preg_match('/[";,]/', $s) ? '"' . str_replace('"', '""', $s) . '"' : $s;
    };
    $t = fn(?string $iso) => $iso ? gmdate('d.m.Y H:i', strtotime($iso) + 5 * 3600) : '';
    $src = ['telegram' => 'Telegram (o‘zi yuborgan)', 'site' => 'Saytdagi hisob'];
    $lines = [implode(';', ['Ism', 'Username', 'Telefon', 'Telefon manbasi', 'Telegram ID', 'Til', 'Xabarlar', 'O‘qilmagan', 'Holat', 'Birinchi yozgan', 'Oxirgi yozgan', 'Saytdagi profil', 'Oxirgi xabar'])];
    foreach ($rows as $r) {
        $lines[] = implode(';', array_map($esc, [
            $r['name'],
            $r['username'] ? '@' . $r['username'] : '',
            // Excel telefonni son deb o‘qib «9,98E+11» qilmasin — matn sifatida
            $r['phone'] ? '="' . $r['phone'] . '"' : '',
            $r['phoneSource'] ? $src[$r['phoneSource']] ?? $r['phoneSource'] : '',
            $r['tgUserId'] ? '="' . $r['tgUserId'] . '"' : '',
            $r['lang'] ?? '',
            $r['messages'],
            $r['unread'],
            $r['status'] === 'closed' ? 'Yopilgan' : 'Ochiq',
            $t($r['createdAt']),
            $t($r['lastAt']),
            $r['user'] ? ($r['user']['name'] ?: $r['user']['phone'] ?: $r['user']['id']) : '',
            mb_substr((string)$r['lastText'], 0, 300),
        ]));
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Cache-Control: no-store');
    header('Content-Disposition: attachment; filename="bot-foydalanuvchilar-' . gmdate('Y-m-d', time() + 5 * 3600) . '.csv"');
    echo "\xEF\xBB\xBF" . implode("\r\n", $lines);
    exit;
});
