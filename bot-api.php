<?php
declare(strict_types=1);
define('LCHAT_INTERNAL', true);
require __DIR__ . '/app.php';
require_once __DIR__ . '/apis/bots/pages/lib.php';
require_once __DIR__ . '/apis/captcha/3hrdparty/lib.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

function bot_error(int $status, string $description): never {
    http_response_code($status);
    echo json_encode(['ok' => false, 'error_code' => $status, 'description' => $description], JSON_UNESCAPED_UNICODE);
    exit;
}
function bot_result(mixed $value): never {
    echo json_encode(['ok' => true, 'result' => $value], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function bot_number(mixed $value, string $name, int $minimum = 1): int {
    if ((!is_string($value) && !is_int($value)) || !preg_match('/^[0-9]+$/D', (string)$value)) bot_error(400, 'Invalid field: ' . $name);
    $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]);
    if ($number === false) bot_error(400, 'Invalid field: ' . $name);
    return (int)$number;
}
function bot_text(mixed $value): string {
    if (!is_string($value)) bot_error(400, 'Specify the text of the message.');
    $value = trim($value);
    if ($value === '' || !mb_check_encoding($value, 'UTF-8') || strlen($value) > MESSAGE_TEXT_MAX_BYTES || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) bot_error(400, 'The text must be in UTF-8 and not to exceed 10 MiB.');
    return $value;
}
function bot_boolean(mixed $value): bool {
    if (is_bool($value)) return $value;
    if (!is_scalar($value)) throw new DomainException('Boolean value expected.');
    return in_array(strtolower((string)$value), ['1', 'true', 'yes', 'on'], true);
}
function bot_chat(int $chatId, int $botId): array {
    $chat = one('SELECT c.id, c.kind, c.title, m.role, m.joined_at FROM chats c JOIN members m ON m.chat_id = c.id WHERE c.id = ? AND m.user_id = ?', [$chatId, $botId]);
    if (!$chat) bot_error(403, 'Bot is not in this chat.');
    return $chat;
}
function bot_chat_info(array $chat): array {
    return ['id' => (int)$chat['id'], 'type' => $chat['kind'] === 'direct' ? 'private' : $chat['kind'], 'title' => $chat['title']];
}

function bot_message(array $message): array {
    return [
        'message_id' => (int)$message['id'],
        'from' => ['id' => (int)$message['user_id'], 'is_bot' => (bool)($message['is_bot'] ?? false), 'first_name' => $message['name'], 'username' => $message['username']],
        'chat' => ['id' => (int)$message['chat_id'], 'type' => $message['kind'] === 'direct' ? 'private' : $message['kind'], 'title' => $message['title']],
        'date' => strtotime($message['created_at'] . ' UTC'),
        'text' => $message['body'],
    ];
}
function bot_message_by_id(int $messageId): array {
    return bot_platform_message($messageId) ?? bot_error(404, 'Message not found.');
}
function bot_limit(int $botId, int $maximum, int $seconds): void {
    $key = hash('sha256', 'bot-api:' . $botId . ':' . $maximum);
    $now = time(); $end = $now + $seconds;
    if (db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        query('INSERT INTO rate_limits (bucket, hits, reset_at) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE hits = IF(reset_at < ?, 1, hits + 1), reset_at = IF(reset_at < ?, ?, reset_at)', [$key, $end, $now, $now, $end]);
    } else {
        query('INSERT INTO rate_limits (bucket, hits, reset_at) VALUES (?, 1, ?) ON CONFLICT(bucket) DO UPDATE SET hits = CASE WHEN reset_at < ? THEN 1 ELSE hits + 1 END, reset_at = CASE WHEN reset_at < ? THEN ? ELSE reset_at END', [$key, $end, $now, $now, $end]);
    }
    $row = one('SELECT hits FROM rate_limits WHERE bucket = ?', [$key]);
    if ((int)$row['hits'] > $maximum) { header('Retry-After: ' . $seconds); bot_error(429, 'Too many requests.'); }
}
function bot_site_user(int $botId, int $userId): array {
    $user=one('SELECT id,username FROM users WHERE id=? AND id<>?',[$userId,$botId]);
    if(!$user||!one('SELECT m1.chat_id FROM members m1 JOIN members m2 ON m2.chat_id=m1.chat_id WHERE m1.user_id=? AND m2.user_id=? LIMIT 1',[$botId,$userId]))bot_error(403,'User has not interacted with this bot.');
    return $user;
}

try {
    ensure_features();
    $token = bot_request_token();
    if ($token === '') bot_error(401, 'The token was not received by the server. Pass it on Authorization: Bearer or X-LChat-Bot-Token.');
    if (!preg_match('/^([0-9]+):([a-f0-9]{48})$/D', $token, $parts)) bot_error(401, 'Invalid bot token.');
    $botId = (int)$parts[1];
    $bot = one('SELECT b.bot_user_id, b.owner_user_id, u.username, u.name FROM bot_accounts b JOIN users u ON u.id = b.bot_user_id WHERE b.bot_user_id = ? AND b.token_hash = ?', [$botId, hash('sha256', $token)]);
    if (!$bot || service_ban($botId) || service_ban((int)$bot['owner_user_id'])) bot_error(401, 'Invalid bot token.');
    bot_limit($botId, 180, 60);
    $method = (string)($_GET['method'] ?? '');
    $readMethods = ['getMe', 'getUpdates', 'getChat', 'getChats', 'getChatMemberCount', 'getChatMember', 'getMessage', 'getWebhookInfo', 'getFile', 'getTemporarySites', 'getSitePermission', 'getBotBalance', 'getTransactionLog', 'getPremiumStatus', 'getPremiumPrice', 'getAvailableGifts', 'getUserGifts'];
    if (in_array($method, $readMethods, true)) {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') bot_error(405, 'Use GET.');
        $data = $_GET;
    } else {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') bot_error(405, 'Use POST.');
        $multipart = str_contains(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data');
        $maxBytes = $multipart ? 10 * 1024 * 1024 : (in_array($method,['createTemporarySite','publishPermanentSite'],true) ? 1200000 : (in_array($method, ['sendMessage', 'editMessageText'], true) ? MESSAGE_REQUEST_MAX_BYTES : 65536));
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $maxBytes) bot_error(413, 'Request too large.');
        if ($multipart) $data = $_POST;
        else {
            $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
            if ($raw === false || strlen($raw) > $maxBytes) bot_error(413, 'Request too large.');
            $data = str_contains(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json') ? json_decode($raw, true) : $_POST;
        }
        if (!is_array($data)) bot_error(400, 'Expected JSON or form data.');
    }
    if (in_array($method, ['createCaptcha','checkCaptcha','sendCaptcha','recreateCaptcha'], true)) {
        captcha_api_schema();
        if ($method === 'checkCaptcha') bot_result(captcha_public_verify($data,'b'.$botId));
        if ($method === 'createCaptcha') bot_result(captcha_public_create($data,'b'.$botId));
        if ($method === 'recreateCaptcha') bot_result(captcha_public_recreate($data,'b'.$botId));
        $captchaChatId=bot_number($data['chat_id']??null,'chat_id');$captchaChat=bot_chat($captchaChatId,$botId);
        if($captchaChat['kind']==='channel'&&$captchaChat['role']!=='admin')bot_error(403,'Bot cannot post in this channel.');
        $created=captcha_public_create($data,'b'.$botId);$captchaId=explode('.',$created['CaptchaKey'],2)[0];
        $base=rtrim((string)(config()['public_url']??''),'/');
        if(!preg_match('~^https://[^/]+~',$base))throw new DomainException('Set public_url to your public HTTPS site URL.');
        $link=$base.'/apis/captcha/3hrdparty/view.php?id='.$captchaId;
        $markup=bot_platform_markup(['inline_keyboard'=>[[['text'=>'Open CAPTCHA / Открыть каптчу','url'=>$link]]]]);
        $text='CAPTCHA #'.$captchaId."
".'Open the image and reply with six letters. / Откройте картинку и отправьте шесть букв.';
        if(($created['type']??'text')==='grid')$text=$created['prompt']."\n".'Send cell numbers 1-9, separated by commas.';
        $messageId=transaction(static function()use($captchaChatId,$botId,$text,$markup){
            query('INSERT INTO messages(chat_id,user_id,body,nonce,created_at) VALUES(?,?,?,?,?)',[$captchaChatId,$botId,message_store($text),'bot_'.bin2hex(random_bytes(20)),stamp()]);
            $id=(int)db()->lastInsertId();bot_platform_save_markup($id,$markup);return $id;
        });
        bot_platform_publish_message($messageId);bot_result($created);
    }
    if ($method === 'getMe') bot_result(['id' => $botId, 'is_bot' => true, 'first_name' => $bot['name'], 'username' => $bot['username']]);
    if ($method === 'setWebhook') {
        $url = trim((string)($data['url'] ?? ''));
        if ($url === '') {
            query('DELETE FROM bot_webhooks WHERE bot_user_id = ?', [$botId]);
            bot_result(true);
        }
        if (!extension_loaded('curl')) bot_error(503, 'Webhooks require an extension curl.');
        bot_platform_webhook_target($url);
        $secret = (string)($data['secret_token'] ?? '');
        if ($secret !== '' && !preg_match('/^[A-Za-z0-9_-]{1,256}$/D', $secret)) bot_error(400, 'secret_token must contain Latin letters, numbers, _ or -.');
        transaction(static function () use ($botId, $url, $secret): void {
            query('UPDATE users SET name = name WHERE id = ?', [$botId]);
            if (one('SELECT bot_user_id FROM bot_webhooks WHERE bot_user_id = ?', [$botId])) query('UPDATE bot_webhooks SET url = ?, secret_token = ?, last_error_message = ? WHERE bot_user_id = ?', [$url, $secret, '', $botId]);
            else query('INSERT INTO bot_webhooks (bot_user_id, url, secret_token) VALUES (?, ?, ?)', [$botId, $url, $secret]);
        });
        if (bot_boolean($data['drop_pending_updates'] ?? false)) query('DELETE FROM bot_updates WHERE bot_user_id = ? AND delivered_at IS NULL', [$botId]);
        bot_platform_schedule_dispatch();
        bot_result(true);
    }
    if ($method === 'deleteWebhook') {
        query('DELETE FROM bot_webhooks WHERE bot_user_id = ?', [$botId]);
        if (bot_boolean($data['drop_pending_updates'] ?? false)) query('DELETE FROM bot_updates WHERE bot_user_id = ? AND delivered_at IS NULL', [$botId]);
        bot_result(true);
    }
    if ($method === 'getWebhookInfo') {
        $hook = one('SELECT url, last_error_message, last_error_at FROM bot_webhooks WHERE bot_user_id = ?', [$botId]);
        $pending = (int)(one('SELECT COUNT(*) AS n FROM bot_updates WHERE bot_user_id = ? AND delivered_at IS NULL', [$botId])['n'] ?? 0);
        $info = ['url' => $hook['url'] ?? '', 'has_custom_certificate' => false, 'pending_update_count' => $pending];
        if (!empty($hook['last_error_at'])) { $info['last_error_date'] = strtotime($hook['last_error_at'] . ' UTC'); $info['last_error_message'] = $hook['last_error_message']; }
        bot_result($info);
    }
    if ($method === 'getUpdates') {
        if (one('SELECT bot_user_id FROM bot_webhooks WHERE bot_user_id = ?', [$botId])) bot_error(409, 'First disable the webhook via deleteWebhook.');
        $offset = bot_number($data['offset'] ?? 0, 'offset', 0);
        $limit = min(100, bot_number($data['limit'] ?? 50, 'limit'));
        if ($offset > 0) query('DELETE FROM bot_updates WHERE bot_user_id = ? AND id < ?', [$botId, $offset]);
        $length = db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'OCTET_LENGTH(payload)' : 'LENGTH(CAST(payload AS BLOB))';
        $meta = query('SELECT id, ' . $length . ' AS bytes FROM bot_updates WHERE bot_user_id = ? AND delivered_at IS NULL AND id >= ? ORDER BY id LIMIT ' . $limit, [$botId, $offset])->fetchAll();
        $ids = []; $total = 0; foreach ($meta as $item) { $size = (int)$item['bytes']; if ($ids && $total + $size > MESSAGE_TEXT_MAX_BYTES) break; $ids[] = (int)$item['id']; $total += $size; }
        $rows = $ids ? query('SELECT payload FROM bot_updates WHERE bot_user_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id', array_merge([$botId], $ids))->fetchAll() : [];
        bot_result(array_map(static fn(array $row): array => json_decode(message_read($row['payload']), true) ?: [], $rows));
    }
    if ($method === 'getFile') {
        $fileId = bot_number($data['file_id'] ?? null, 'file_id');
        $file = one('SELECT f.message_id, f.size, f.original_name, m.created_at, mem.joined_at FROM message_files f JOIN messages m ON m.id = f.message_id JOIN members mem ON mem.chat_id = m.chat_id AND mem.user_id = ? WHERE f.message_id = ?', [$botId, $fileId]);
        if (!$file || $file['created_at'] < $file['joined_at']) bot_error(404, 'The bot cannot access this file.');
        bot_result(['file_id' => (string)$fileId, 'file_unique_id' => substr(hash('sha256', (string)$fileId), 0, 32), 'file_size' => (int)$file['size'], 'file_path' => 'bot-file.php?file_id=' . $fileId]);
    }
    if ($method === 'answerCallbackQuery') {
        $id = (string)($data['callback_query_id'] ?? '');
        $answer = trim((string)($data['text'] ?? ''));
        if (!preg_match('/^[a-f0-9]{32}$/D', $id) || mb_strlen($answer, 'UTF-8') > 200) bot_error(400, 'Incorrect response to button press.');
        $changed = query('UPDATE bot_callback_queries SET answer_text = ?, answered_at = ? WHERE id = ? AND bot_user_id = ? AND answered_at IS NULL', [$answer, stamp(), $id, $botId]);
        if ($changed->rowCount() !== 1) bot_error(404, 'Click not found or already processed.');
        bot_result(true);
    }
    if ($method === 'getTemporarySites') {
        $ownerRef = bot_number($data['owner_user_id'] ?? null, 'owner_user_id');
        bot_result(temp_site_list($botId, $ownerRef, (string)(config()['public_url'] ?? 'https://chat.lbs.su/')));
    }
    if ($method === 'createTemporarySite') {
        $ownerRef = bot_number($data['owner_user_id'] ?? null, 'owner_user_id');
        $name = is_string($data['name'] ?? null) ? $data['name'] : '';
        $files = $data['files'] ?? null;
        if (!is_array($files)) bot_error(400, 'Pass the object files: path → contents.');
        try { bot_result(temp_site_create($botId, $ownerRef, $name, $files, (string)(config()['public_url'] ?? 'https://chat.lbs.su/'))); }
        catch (DomainException $e) { bot_error(400, $e->getMessage()); }
    }
    if ($method === 'deleteTemporarySite') {
        $ownerRef = bot_number($data['owner_user_id'] ?? null, 'owner_user_id');
        $siteId = strtolower(trim((string)($data['site_id'] ?? '')));
        $meta = temp_site_get($siteId);
        if (!$meta || (int)($meta['bot_id'] ?? 0) !== $botId || (int)($meta['owner_ref'] ?? 0) !== $ownerRef) bot_error(404, 'Temporary site not found.');
        temp_site_remove($siteId);
        bot_result(true);
    }
    if ($method === 'getSitePermission') {
        $ownerRef=bot_number($data['owner_user_id']??null,'owner_user_id');bot_site_user($botId,$ownerRef);
        bot_result(['status'=>user_site_permission($ownerRef,$botId),'site'=>user_site_info($ownerRef)]);
    }
    if ($method === 'requestSitePermission') {
        $ownerRef=bot_number($data['owner_user_id']??null,'owner_user_id');bot_site_user($botId,$ownerRef);
        bot_result(service_site_permission_request($ownerRef,$botId));
    }
    if ($method === 'publishPermanentSite') {
        $ownerRef=bot_number($data['owner_user_id']??null,'owner_user_id');bot_site_user($botId,$ownerRef);
        if(user_site_permission($ownerRef,$botId)!=='approved')bot_error(403,'The user has not yet allowed this bot to create a permanent site.');
        if(!is_array($data['files']??null))bot_error(400,'Pass the object files: path → contents.');
        try{bot_result(user_site_publish($ownerRef,(string)($data['name']??''),$data['files']));}catch(DomainException $e){bot_error(400,$e->getMessage());}
    }

    if ($method === 'getChats') {
        $after = bot_number($data['after'] ?? 0, 'after', 0);
        $limit = min(100, bot_number($data['limit'] ?? 50, 'limit'));
        $rows = query('SELECT c.id, c.kind, c.title FROM members m JOIN chats c ON c.id = m.chat_id WHERE m.user_id = ? AND c.id > ? ORDER BY c.id LIMIT ' . $limit, [$botId, $after])->fetchAll();
        bot_result(array_map('bot_chat_info', $rows));
    }

    if ($method === 'getBotBalance') {
        $wallet = rewards_wallet($botId);
        bot_result(['user_id' => $botId, 'tickets' => (int)$wallet['tickets'], 'verified' => (bool)$wallet['verified']]);
    }
    if ($method === 'getTransactionLog') {
        $limit = min(100, bot_number($data['limit'] ?? 50, 'limit', 0));
        $rows = query('SELECT nonce, buyer_id, gift, price, created_at FROM lchat_gift_orders WHERE buyer_id = ? ORDER BY created_at DESC LIMIT ' . $limit, [$botId])->fetchAll();
        bot_result(['transactions' => $rows]);
    }
    if ($method === 'getPremiumStatus') {
        bot_error(501, 'Premium ещё не подключён: статус подписки недоступен.');
    }
    if ($method === 'getPremiumPrice') bot_result(['price' => 400, 'currency' => 'tickets', 'available' => false]);
    if (in_array($method, ['purchasePremium', 'giftPremium'], true)) {
        bot_error(501, 'Premium ещё не подключён. Тикеты не списаны.');
    }
    if ($method === 'transferTickets') {
        bot_limit($botId, 10, 60);
        $recipientId = bot_number($data['user_id'] ?? null, 'user_id');
        bot_site_user($botId, $recipientId);
        $amount = bot_number($data['amount'] ?? null, 'amount');
        if ($amount > 1000000) bot_error(400, 'Максимум 1000000 тикетов за перевод.');
        $nonce = (string)($data['nonce'] ?? '');
        if (!preg_match('/^[a-f0-9]{48}$/D', $nonce)) bot_error(400, 'Укажите nonce: 48 символов hex.');
        $result = transaction(static function () use ($botId, $recipientId, $amount, $nonce): array {
            query('UPDATE users SET name=name WHERE id=?', [$botId]);
            $old = one('SELECT sender_id, recipient_id, amount FROM bot_ticket_transfers WHERE nonce=?', [$nonce]);
            if ($old) {
                if ((int)$old['sender_id'] !== $botId || (int)$old['recipient_id'] !== $recipientId || (int)$old['amount'] !== $amount) throw new DomainException('Nonce уже использован для другого перевода.');
                return ['transferred' => false, 'recipient_id' => $recipientId, 'amount' => $amount];
            }
            $mysql = db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
            if ($mysql) query('INSERT INTO lchat_wallets (user_id,tickets,verified) VALUES (?,0,0) ON DUPLICATE KEY UPDATE user_id=user_id', [$recipientId]);
            else query('INSERT INTO lchat_wallets (user_id,tickets,verified) VALUES (?,0,0) ON CONFLICT(user_id) DO NOTHING', [$recipientId]);
            if (query('UPDATE lchat_wallets SET tickets=tickets-? WHERE user_id=? AND tickets>=?', [$amount,$botId,$amount])->rowCount() !== 1) throw new DomainException('Недостаточно тикетов.');
            query('UPDATE lchat_wallets SET tickets=tickets+? WHERE user_id=?', [$amount,$recipientId]);
            query('INSERT INTO bot_ticket_transfers(nonce,sender_id,recipient_id,amount,created_at) VALUES (?,?,?,?,?)', [$nonce,$botId,$recipientId,$amount,stamp()]);
            return ['transferred' => true, 'recipient_id' => $recipientId, 'amount' => $amount];
        });
        bot_result($result);
    }
    if ($method === 'sendGift') {
        bot_limit($botId, 10, 60);
        $gift = $data['gift'] ?? null;
        $recipientName = $data['recipient'] ?? '';
        $nonce = $data['nonce'] ?? null;
        if (!is_string($gift) || !is_string($recipientName) || !is_string($nonce) || !preg_match('/^[a-f0-9]{48}$/D', $nonce)) bot_error(400, 'Укажите подарок, получателя и nonce (48 символов hex).');
        $recipient = one('SELECT id FROM users WHERE username=?', [strtolower(ltrim(trim($recipientName),'@'))]);
        if (!$recipient || (int)$recipient['id'] === $botId) bot_error(403, 'Укажите доступного пользователю бота получателя.');
        bot_site_user($botId, (int)$recipient['id']);
        $user = one('SELECT id, username FROM users WHERE id = ?', [$botId]);
        $result = rewards_purchase($user, $gift, $recipientName, $nonce);
        bot_result(['nonce' => $nonce, 'recipient_id' => (int)$result['id']]);
    }
    if ($method === 'getAvailableGifts') {
        bot_result(rewards_catalog());
    }
    if ($method === 'getUserGifts') {
        $userId = bot_number($data['user_id'] ?? null, 'user_id');
        bot_site_user($botId, $userId);
        $rows = query('SELECT o.nonce, o.gift, o.price, o.created_at, COALESCE(r.recipient_id, o.buyer_id) AS recipient_id FROM lchat_gift_orders o LEFT JOIN lchat_gift_recipients r ON r.nonce = o.nonce WHERE COALESCE(r.recipient_id, o.buyer_id) = ? ORDER BY o.created_at DESC', [$userId])->fetchAll();
        bot_result(['gifts' => $rows]);
    }

    $chatId = bot_number($data['chat_id'] ?? null, 'chat_id');
    $chat = bot_chat($chatId, $botId);
    if($chat['kind']==='group' && in_array($method,['sendMessage','sendDocument','sendPhoto','sendAudio','sendVideo','sendVoice','sendAnimation','editMessageText','editMessageCaption'],true) && ($error=tools_write_error($chatId,$botId)))bot_error(403,$error);
    if ($method === 'getChat') bot_result(bot_chat_info($chat));
    if ($method === 'getChatMemberCount') {
        $count = one('SELECT COUNT(*) AS total FROM members WHERE chat_id = ?', [$chatId]);
        bot_result((int)$count['total']);
    }
    if ($method === 'getChatMember') {
        $userId = bot_number($data['user_id'] ?? null, 'user_id');
        $member = one('SELECT u.id, u.name, u.username, m.role, CASE WHEN b.bot_user_id IS NULL AND s.user_id IS NULL THEN 0 ELSE 1 END AS is_bot FROM members m JOIN users u ON u.id = m.user_id LEFT JOIN bot_accounts b ON b.bot_user_id = u.id LEFT JOIN system_bots s ON s.user_id = u.id WHERE m.chat_id = ? AND m.user_id = ?', [$chatId, $userId]);
        if (!$member) bot_error(404, 'Participant not found.');
        $status = match ($member['role']) {
            'owner' => 'creator',
            'admin' => 'administrator',
            default => 'member',
        };
        bot_result(['status' => $status, 'user' => [
            'id' => (int)$member['id'], 'first_name' => $member['name'],
            'username' => $member['username'], 'is_bot' => (bool)$member['is_bot'],
        ]]);
    }
    if (in_array($method, ['getMessage', 'setMessageReaction', 'editMessageCaption'], true)) {
        $messageId = bot_number($data['message_id'] ?? null, 'message_id');
        $message = one('SELECT id, user_id FROM messages WHERE id = ? AND chat_id = ? AND created_at >= ?', [$messageId, $chatId, $chat['joined_at']]);
        if (!$message) bot_error(404, 'Message not available to bot.');
        if ($method === 'getMessage') bot_result(bot_message_by_id($messageId));
        if ($method === 'setMessageReaction') {
            if (!array_key_exists('emoji', $data)) bot_error(400, 'Please indicate emoji. To delete, send null.');
            $emoji = $data['emoji'];
            if ($emoji === null || $emoji === '') {
                query('DELETE FROM message_reactions WHERE message_id = ? AND user_id = ?', [$messageId, $botId]);
                bot_result(true);
            }
            if (!in_array($emoji, ['👍', '❤️', '😂', '😮', '😢', '👏'], true)) bot_error(400, 'Select a reaction from the list.');
            $upsert = db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? ' ON DUPLICATE KEY UPDATE emoji = VALUES(emoji), created_at = VALUES(created_at)'
                : ' ON CONFLICT (message_id, user_id) DO UPDATE SET emoji = excluded.emoji, created_at = excluded.created_at';
            query('INSERT INTO message_reactions (message_id, user_id, emoji, created_at) VALUES (?, ?, ?, ?)' . $upsert, [$messageId, $botId, $emoji, stamp()]);
            bot_result(true);
        }
        if ((int)$message['user_id'] !== $botId || !one('SELECT message_id FROM message_files WHERE message_id = ?', [$messageId])) {
            bot_error(404, 'Bot media message not found.');
        }
        $caption = $data['caption'] ?? '';
        if (!is_string($caption) || !mb_check_encoding($caption, 'UTF-8') || mb_strlen($caption, 'UTF-8') > 1024 || preg_match('/[ --]/', $caption)) {
            bot_error(400, 'The signature must be in UTF-8 and no longer than 1024 characters.');
        }
        transaction(static function () use ($chatId, $messageId, $botId, $caption): void {
            $at = stamp();
            query('UPDATE messages SET body = ?, edited_at = ? WHERE id = ? AND chat_id = ? AND user_id = ?', [message_store(trim($caption)), $at, $messageId, $chatId, $botId]);
            query('INSERT INTO message_edits (chat_id, message_id, edited_at) SELECT chat_id, id, ? FROM messages WHERE id = ? AND chat_id = ? AND user_id = ?', [$at, $messageId, $chatId, $botId]);
        });
        bot_result(bot_message_by_id($messageId));
    }
    if ($method === 'sendMessage') {
        if ($chat['kind'] === 'channel' && $chat['role'] !== 'admin') bot_error(403, 'Bot cannot be published in this channel.');
        bot_limit($botId, 90, 60);
        $text = bot_text($data['text'] ?? null);
        $reply = isset($data['reply_to_message_id']) ? bot_number($data['reply_to_message_id'], 'reply_to_message_id') : null;
        if ($reply && !one('SELECT id FROM messages WHERE id = ? AND chat_id = ?', [$reply, $chatId])) bot_error(400, 'Reply message not found in this chat.');
        $markup = bot_platform_markup($data['reply_markup'] ?? null);
        $messageId = transaction(static function () use ($chatId, $botId, $text, $reply, $markup): int {
            query('INSERT INTO messages (chat_id, user_id, body, nonce, reply_to_id, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$chatId, $botId, message_store($text), 'bot_' . bin2hex(random_bytes(20)), $reply, stamp()]);
            $id = (int)db()->lastInsertId();
            if ($markup !== null) bot_platform_save_markup($id, $markup);
            return $id;
        });
        bot_platform_publish_message($messageId);
        bot_result(bot_message_by_id($messageId));
    }
    if (in_array($method, ['sendDocument', 'sendPhoto', 'sendAudio', 'sendVideo', 'sendVoice', 'sendAnimation'], true)) {
        if ($chat['kind'] === 'channel' && $chat['role'] !== 'admin') bot_error(403, 'Bot cannot be published in this channel.');
        bot_limit($botId, 30, 3600);
        $kind = match ($method) { 'sendPhoto' => 'photo', 'sendAudio' => 'audio', 'sendVideo' => 'video', 'sendVoice' => 'voice', 'sendAnimation' => 'animation', default => 'document' };
        bot_result(bot_file_send($botId, $chatId, $kind, $data, bot_platform_markup($data['reply_markup'] ?? null)));
    }
    if ($method === 'editMessageText') {
        $messageId = bot_number($data['message_id'] ?? null, 'message_id');
        $text = bot_text($data['text'] ?? null);
        $message = one('SELECT m.id, m.body, f.message_id AS file_id, i.message_id AS invite_id, e.message_id AS event_id FROM messages m LEFT JOIN message_files f ON f.message_id = m.id LEFT JOIN message_invites i ON i.message_id = m.id LEFT JOIN message_events e ON e.message_id = m.id WHERE m.id = ? AND m.chat_id = ? AND m.user_id = ?', [$messageId, $chatId, $botId]);
        if (!$message) bot_error(404, 'Bot message not found.');
        if ($message['file_id'] || $message['invite_id'] || $message['event_id']) bot_error(400, 'This message type cannot be edited.');
        $markupProvided = array_key_exists('reply_markup', $data);
        $markup = $markupProvided ? bot_platform_markup($data['reply_markup']) : null;
        if ($markup !== null && !isset(json_decode($markup, true)['inline_keyboard'])) bot_error(400, 'When editing, only inline-buttons.');
        if (message_read($message['body']) !== $text || $markupProvided) transaction(function () use ($chatId, $messageId, $text, $markup, $markupProvided): void {
            $at = stamp();
            query('UPDATE messages SET body = ?, edited_at = ? WHERE id = ? AND chat_id = ?', [message_store($text), $at, $messageId, $chatId]);
            if ($markupProvided) bot_platform_save_markup($messageId, $markup);
            query('INSERT INTO message_edits (chat_id, message_id, edited_at) VALUES (?, ?, ?)', [$chatId, $messageId, $at]);
        });
        bot_result(bot_message_by_id($messageId));
    }
    if ($method === 'editMessageReplyMarkup') {
        $messageId = bot_number($data['message_id'] ?? null, 'message_id');
        if (!one('SELECT id FROM messages WHERE id = ? AND chat_id = ? AND user_id = ?', [$messageId, $chatId, $botId])) bot_error(404, 'Bot message not found.');
        $markup = bot_platform_markup($data['reply_markup'] ?? null);
        if ($markup !== null && !isset(json_decode($markup, true)['inline_keyboard'])) bot_error(400, 'When editing, only inline-buttons.');
        transaction(static function () use ($chatId, $messageId, $markup): void {
            bot_platform_save_markup($messageId, $markup);
            $at = stamp();
            query('UPDATE messages SET edited_at = ? WHERE id = ?', [$at, $messageId]);
            query('INSERT INTO message_edits (chat_id, message_id, edited_at) VALUES (?, ?, ?)', [$chatId, $messageId, $at]);
        });
        bot_result(bot_message_by_id($messageId));
    }
    if ($method === 'deleteMessage') {
        $messageId = bot_number($data['message_id'] ?? null, 'message_id');
        $file = one('SELECT f.stored_name FROM message_files f JOIN messages m ON m.id = f.message_id WHERE m.id = ? AND m.chat_id = ? AND m.user_id = ?', [$messageId, $chatId, $botId]);
        $deleted = delete_message_row($messageId, $chatId, $botId);
        if ($deleted !== 1) bot_error(404, 'Bot message not found.');
        if ($file && preg_match('/^[a-f0-9]{48}\.bin$/D', $file['stored_name'])) { $path = lchat_file_path($file['stored_name']); if (is_file($path)) unlink($path); }
        bot_result(true);
    }
    bot_error(404, 'Method Bot API not found.');
} catch (DomainException $e) {
    bot_error(400, $e->getMessage());
} catch (Throwable $e) {
    error_log('LChat Bot API: ' . get_class($e) . ' ' . $e->getMessage());
    bot_error(500, 'Error Bot API. Check the log PHP.');
}
