<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

auth_require_login();
session_release(); // leitura: não pode travar as outras telas do usuário

header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store, must-revalidate');

$chatId = trim($_GET['chat_id'] ?? '');
$since  = (int)($_GET['since'] ?? 0); // timestamp UNIX - retorna apenas msgs após este momento

if (empty($chatId)) {
    echo json_encode(['error' => 'chat_id obrigatório']);
    exit;
}

try {
    $tableExists = db()->query("SHOW TABLES LIKE 'chat_messages'")->fetch();
    if (!$tableExists) {
        echo json_encode(['messages' => [], 'count' => 0, 'last_timestamp' => 0]);
        exit;
    }

    // Só mensagens dos WhatsApps do usuário logado (não mistura com outro número).
    [$instSql, $instParams] = whatsapp_messages_instance_filter(
        (int)(auth_user_id() ?? 0), $chatId, trim((string)($_GET['instance'] ?? ''))
    );
    // Buscar mensagens novas desde o último timestamp
    $stmt = db()->prepare("
        SELECT id, remote_jid, message_text, from_me, message_timestamp,
               message_type, media_url, media_mime_type, media_filename,
               quoted_message_text, quoted_message_sender, mentioned_jids,
               sender_name, external_message_id
        FROM chat_messages
        WHERE remote_jid = ?
          AND message_timestamp > ?" . $instSql . chat_not_hidden_sql() . "
        ORDER BY message_timestamp ASC, id ASC
        LIMIT 50
    ");
    $stmt->execute(array_merge([$chatId, $since], $instParams));
    $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $lastTimestamp = $since;
    if (!empty($messages)) {
        $lastTimestamp = (int)end($messages)['message_timestamp'];
    }

    echo json_encode([
        'messages'       => $messages,
        'count'          => count($messages),
        'last_timestamp' => $lastTimestamp,
    ]);
} catch (Exception $e) {
    echo json_encode(['error' => $e->getMessage(), 'messages' => [], 'count' => 0]);
}
exit;
