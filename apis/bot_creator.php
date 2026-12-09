<?php
declare(strict_types=1);
if (!defined('LCHAT_INTERNAL')) { http_response_code(404); exit; }

function bot_creator_install(): void {
    bot_creator_tickets_install();
    if (one('SELECT user_id FROM system_bots WHERE code = ?', ['botcreator'])) return;
    $occupied = one('SELECT id FROM users WHERE username = ?', ['BotCreator']);
    if ($occupied) {
        error_log('LChat BotCreator: username BotCreator is occupied; reserve or rename it before provisioning.');
        return;
    }
    try {
        transaction(static function (): void {
            query('INSERT INTO users (username, email, name, password_hash, created_at, last_seen) VALUES (?, ?, ?, ?, ?, ?)', ['BotCreator', 'system-botcreator@lchat.invalid', 'BotCreator', password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), stamp(), stamp()]);
            query('INSERT INTO system_bots (user_id, code) VALUES (?, ?)', [(int)db()->lastInsertId(), 'botcreator']);
        });
    } catch (PDOException $e) {
        if (!str_starts_with((string)$e->getCode(), '23')) throw $e;
        if (!one('SELECT user_id FROM system_bots WHERE code = ?', ['botcreator'])) error_log('LChat BotCreator: account creation collided with another user.');
    }
}

function bot_creator_id(): int {
    return (int)(one('SELECT user_id FROM system_bots WHERE code = ?', ['botcreator'])['user_id'] ?? 0);
}

function bot_creator_state(int $uid, string $stage = '', string $draftName = ''): void {
    query('DELETE FROM bot_creator_sessions WHERE user_id = ?', [$uid]);
    if ($stage !== '') query('INSERT INTO bot_creator_sessions (user_id, stage, draft_name, updated_at) VALUES (?, ?, ?, ?)', [$uid, $stage, $draftName, stamp()]);
}

function bot_creator_help(): string {
    return "Hello! I @BotCreator. I’ll create a bot LChat and will give it to him API-token.\n\n/newbot — create a regular bot\n/newaibot — create a bot with Kilo AI\n/mybots — list of your bots\n/token @namebot - replace API-token\n/setname @bot name New name - change name\n/cancel — cancel creation\n/help — this hint\n\nAI-The bot is launched and hosted by its creator. Documentation: https://chat.lbs.su/docs.php";
}

function bot_creator_answer(int $uid, string $body): string {
    $body = trim($body);
    $command = mb_strtolower($body, 'UTF-8');
    if (preg_match('~^/(?:start|help)(?:@botcreator)?$~iD', $body)) return bot_creator_help();
    if (preg_match('~^/cancel(?:@botcreator)?$~iD', $body)) {
        bot_creator_state($uid);
        return 'Creation cancelled. Write /newbot, to start again.';
    }
    if (preg_match('~^/newbot(?:@botcreator)?$~iD', $body)) {
        bot_creator_state($uid, 'name');
        return 'What to name the new bot? Send his display name (2-60 characters).';
    }
    if (preg_match('~^/newaibot(?:@botcreator)?$~iD', $body)) {
        bot_creator_state($uid, 'ai_name');
        return "Create a bot with Kilo Auto Free. What to call it?\n\nAfter creation, I will issue a token and ready Python-template. You need to run the bot on your PC or server.";
    }
    if (preg_match('~^/mybots(?:@botcreator)?$~iD', $body)) {
        $bots = query('SELECT u.username, u.name FROM bot_accounts b JOIN users u ON u.id = b.bot_user_id WHERE b.owner_user_id = ? ORDER BY b.bot_user_id DESC', [$uid])->fetchAll();
        if (!$bots) return 'You don’t have bots yet. Write /newbot.';
        $lines = array_map(static fn(array $bot): string => $bot['name'] . ' · @' . $bot['username'], $bots);
        return "Your bots:\n" . implode("\n", $lines) . "\n\nNew token: /token @namebot";
    }
    if (preg_match('~^/(?:token|newtoken)(?:@botcreator)?\s+@?([a-z][a-z0-9_]{2,31})$~iD', $body, $match)) {
        $bot = one('SELECT b.bot_user_id, u.username FROM bot_accounts b JOIN users u ON u.id = b.bot_user_id WHERE b.owner_user_id = ? AND u.username = ?', [$uid, strtolower($match[1])]);
        if (!$bot) return 'Your bot was not found. Look /mybots.';
        $token = bot_account_rotate($uid, (int)$bot['bot_user_id']);
        return "New API-token @{$bot['username']}:\n{$token}\n\nThe old token has already been disabled. Keep the new one as a password and do not publish it.";
    }
    if (preg_match('~^/setname(?:@botcreator)?\s+@?([a-z][a-z0-9_]{2,31})\s+(.+)$~isD', $body, $match)) {
        $name = trim($match[2]);
        if (mb_strlen($name, 'UTF-8') < 2 || mb_strlen($name, 'UTF-8') > 60) return 'New name: from 2 to 60 characters.';
        $bot = one('SELECT b.bot_user_id FROM bot_accounts b JOIN users u ON u.id = b.bot_user_id WHERE b.owner_user_id = ? AND u.username = ?', [$uid, strtolower($match[1])]);
        if (!$bot) return 'Your bot was not found. Look /mybots.';
        query('UPDATE users SET name = ? WHERE id = ?', [$name, $bot['bot_user_id']]);
        return 'Bot name @' . strtolower($match[1]) . ' changed to «' . $name . '».';
    }
    if (preg_match('~^/grantTickets(?:@botcreator)?\s+@(\S+)\s+(-?\d+)~iD', $body, $m) || preg_match("~^/grantTickets(?:@botcreator)?\s+(\S+)\s+(-?\d+)~iD", $body, $m)) {
        $bot = bot_creator_bot_for_ticket_command($uid, $m[1]);
        if (!$bot || !service_is_admin(['id' => $uid])) return 'Выдавать тикеты может только администрация.';
        $amount = filter_var($m[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
        if ($amount === false) return 'Сумма: от 1 до 1000000 тикетов.';
        $botId = (int)$bot['bot_user_id'];
        $before = (int)(rewards_wallet($botId)['tickets'] ?? 0);
        transaction(static function () use ($uid, $botId, $amount, $before): void {
            $mysql = db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
            if ($mysql) query('INSERT INTO lchat_wallets (user_id,tickets,verified) VALUES (?,0,0) ON DUPLICATE KEY UPDATE user_id=user_id',[$botId]);
            else query('INSERT INTO lchat_wallets (user_id,tickets,verified) VALUES (?,0,0) ON CONFLICT(user_id) DO NOTHING',[$botId]);
            if (query('UPDATE lchat_wallets SET tickets = tickets + ? WHERE user_id = ? AND tickets <= ?', [$amount, $botId, 1000000000 - $amount])->rowCount() !== 1) throw new DomainException('Достигнут лимит баланса.');
            $after = (int)(rewards_wallet($botId)['tickets'] ?? 0);
            query('INSERT INTO bot_ticket_log (actor_id, bot_user_id, action, amount, balance_before, balance_after, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$uid, $botId, 'grant', $amount, $before, $after, stamp()]);
        });
        return 'Выдано ' . $amount . ' тикетов боту @' . $bot['username'] . '.';
    }
    if (preg_match('~^/setBalance(?:@botcreator)?\s+@(\S+)\s+(-?\d+)~iD', $body, $m) || preg_match("~^/setBalance(?:@botcreator)?\s+(\S+)\s+(-?\d+)~iD", $body, $m)) {
        $bot = bot_creator_bot_for_ticket_command($uid, $m[1]);
        if (!$bot || !service_is_admin(['id' => $uid])) return 'Выдавать тикеты может только администрация.';
        $amount = filter_var($m[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000000000]]);
        if ($amount === false) return 'Баланс: от 0 до 1000000000 тикетов.';
        $botId = (int)$bot['bot_user_id'];
        $before = (int)(rewards_wallet($botId)['tickets'] ?? 0);
        transaction(static function () use ($uid, $botId, $amount, $before): void {
            if (!one('SELECT user_id FROM lchat_wallets WHERE user_id = ?', [$botId])) query('INSERT INTO lchat_wallets (user_id,tickets,verified) VALUES (?,0,0)', [$botId]);
            query('UPDATE lchat_wallets SET tickets = ? WHERE user_id = ?', [$amount, $botId]);
            query('INSERT INTO bot_ticket_log (actor_id, bot_user_id, action, amount, balance_before, balance_after, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$uid, $botId, 'set', $amount, $before, $amount, stamp()]);
        });
        return 'Баланс бота @' . $bot['username'] . ' установлен: ' . $amount . ' тикетов.';
    }
    if (preg_match('~^/transferTickets(?:@botcreator)?\s+@?([a-z][a-z0-9_]{2,31})\s+([0-9]+)$~iD', $body, $m)) {
        $bot = bot_creator_bot_for_ticket_command($uid, $m[1]);
        if (!$bot) return 'Ваш бот не найден.';
        $amount = filter_var($m[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
        if ($amount === false) return 'Сумма: от 1 до 1000000 тикетов.';
        $botId = (int)$bot['bot_user_id'];
        $nonce = 'creator_' . bin2hex(random_bytes(20));
        try {
            transaction(static function () use ($uid,$botId,$amount,$nonce): void {
                query('UPDATE users SET name=name WHERE id=?', [$uid]);
                $mysql = db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
                if ($mysql) query('INSERT INTO lchat_wallets (user_id,tickets,verified) VALUES (?,0,0) ON DUPLICATE KEY UPDATE user_id=user_id',[$botId]);
                else query('INSERT INTO lchat_wallets (user_id,tickets,verified) VALUES (?,0,0) ON CONFLICT(user_id) DO NOTHING',[$botId]);
                if (query('UPDATE lchat_wallets SET tickets=tickets-? WHERE user_id=? AND tickets>=?',[$amount,$uid,$amount])->rowCount() !== 1) throw new DomainException('Недостаточно тикетов.');
                query('UPDATE lchat_wallets SET tickets=tickets+? WHERE user_id=?',[$amount,$botId]);
                query('INSERT INTO bot_ticket_transfers(nonce,sender_id,recipient_id,amount,created_at) VALUES (?,?,?,?,?)',[$nonce,$uid,$botId,$amount,stamp()]);
            });
        } catch (DomainException $e) { return $e->getMessage(); }
        return 'Переведено ' . $amount . ' тикетов боту @' . $bot['username'] . '.';
    }
    if (preg_match('~^/balance(?:@botcreator)?\s+@?(\S+)~iD', $body, $m)) {
        $bot = bot_creator_bot_for_ticket_command($uid, $m[1]);
        if (!$bot) return 'Бот не найден или нет прав.';
        $botId = (int)$bot['bot_user_id'];
        $bal = (int)(rewards_wallet($botId)['tickets'] ?? 0);
        return 'Баланс бота @' . $bot['username'] . ': ' . $bal . ' тикетов.';
    }
    $state = one('SELECT stage, draft_name FROM bot_creator_sessions WHERE user_id = ?', [$uid]);
    if ($state && str_starts_with($body, '/')) return 'A bot is currently being created. Submit the requested value or /cancel.';
    if (($state['stage'] ?? '') === 'name') {
        if (mb_strlen($body, 'UTF-8') < 2 || mb_strlen($body, 'UTF-8') > 60) return 'The name must contain from 2 to 60 characters. Try again.';
        bot_creator_state($uid, 'username', $body);
        return 'Now come up with a login ending with bot. For example, helperbot. Latin letters, numbers and _.';
    }
    if (($state['stage'] ?? '') === 'ai_name') {
        if (mb_strlen($body, 'UTF-8') < 2 || mb_strlen($body, 'UTF-8') > 60) return 'The name must contain from 2 to 60 characters. Try again.';
        bot_creator_state($uid, 'ai_username', $body);
        return 'Create a login AI-bot ending with bot. For example, smart_helper_bot.';
    }
    if (($state['stage'] ?? '') === 'username') {
        try { $bot = bot_account_create($uid, $state['draft_name'], $body); }
        catch (DomainException $e) { return $e->getMessage() . ' Try a different login or /cancel.'; }
        bot_creator_state($uid);
        return "Bot @{$bot['username']} created. API-token:\n{$bot['token']}\n\nCopy it now. Use only on your server; documentation: https://chat.lbs.su/docs.php";
    }
    if (($state['stage'] ?? '') === 'ai_username') {
        try { $bot = bot_account_create($uid, $state['draft_name'], $body); }
        catch (DomainException $e) { return $e->getMessage() . ' Try a different login or /cancel.'; }
        bot_creator_state($uid);
        return "✅ AI-bot @{$bot['username']} created.\n\nAPI-token:\n{$bot['token']}\n\nModel: kilo-auto/free\nTemplate: https://chat.lbs.su/examples/kilo-ai-bot.py\n\nInstall Python and requests, set variable LCHAT_BOT_TOKEN and run the template on your PC or server. LChat does not host user AI-bots. Don’t publish the token.";
    }
    if ($command === '') return bot_creator_help();
    return 'Unknown command. Write /help, /newbot or /newaibot.';
}

function bot_creator_tickets_install(): void {
    $mysql = db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $id = $mysql ? 'INTEGER PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    db()->exec("CREATE TABLE IF NOT EXISTS bot_ticket_transfers (nonce VARCHAR(64) PRIMARY KEY, sender_id INTEGER NOT NULL, recipient_id INTEGER NOT NULL, amount INTEGER NOT NULL, created_at DATETIME NOT NULL)$suffix");
    db()->exec("CREATE TABLE IF NOT EXISTS bot_ticket_log (id $id, actor_id INTEGER NOT NULL, bot_user_id INTEGER NOT NULL, action VARCHAR(20) NOT NULL, amount INTEGER NOT NULL, balance_before INTEGER NOT NULL DEFAULT 0, balance_after INTEGER NOT NULL DEFAULT 0, created_at DATETIME NOT NULL, FOREIGN KEY(actor_id) REFERENCES users(id), FOREIGN KEY(bot_user_id) REFERENCES users(id))$suffix");
}

function bot_creator_bot_for_ticket_command(int $actorId, string $username): ?array {
    $username = strtolower(ltrim(trim($username), '@'));
    if (!preg_match('/^[a-z][a-z0-9_]{2,31}$/D', $username)) return null;
    $bot = one('SELECT b.bot_user_id, b.owner_user_id, u.username, u.name FROM bot_accounts b JOIN users u ON u.id = b.bot_user_id WHERE u.username = ?', [$username]);
    if (!$bot) return null;
    $ownerId = (int)$bot['owner_user_id'];
    if ($ownerId !== $actorId && !service_is_admin(['id' => $actorId])) return null;
    return $bot;
}

function bot_creator_process(int $chatId, int $senderId, int $messageId, string $body): void {
    $creatorId = bot_creator_id();
    if (!$creatorId || $senderId === $creatorId) return;
    $chat = one('SELECT c.kind FROM chats c JOIN members m ON m.chat_id = c.id AND m.user_id = ? WHERE c.id = ?', [$creatorId, $chatId]);
    if (($chat['kind'] ?? '') !== 'direct') return;
    if (one('SELECT bot_user_id FROM bot_accounts WHERE bot_user_id = ?', [$senderId])) return;
    transaction(static function () use ($chatId, $senderId, $messageId, $body, $creatorId): void {
        query('UPDATE chats SET title = title WHERE id = ?', [$chatId]);
        if (one('SELECT message_id FROM bot_creator_handled WHERE message_id = ?', [$messageId])) return;
        $answer = bot_creator_answer($senderId, $body);
        query('INSERT INTO messages (chat_id, user_id, body, nonce, created_at) VALUES (?, ?, ?, ?, ?)', [$chatId, $creatorId, message_store($answer), 'botcreator_' . bin2hex(random_bytes(20)), stamp()]);
        query('INSERT INTO bot_creator_handled (message_id) VALUES (?)', [$messageId]);
    });
}
