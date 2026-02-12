<?php
// ============================================================
// notify.php — Отправка саммари в Telegram группу
// ============================================================

require_once __DIR__ . '/config.php';

function sendGroupNotification(int $meetingId, array $analysis): void
{
    $text = buildSummaryMessage($meetingId, $analysis);

    $result = sendTelegramMessage(TG_GROUP_CHAT_ID, $text, 'Markdown');

    if ($result['ok'] ?? false) {
        $msgId = $result['result']['message_id'] ?? null;
        $db = getDB();
        $db->prepare("UPDATE meetings SET telegram_message_id = ? WHERE id = ?")
           ->execute([$msgId, $meetingId]);
        logInfo('notify', "Сообщение отправлено в группу, msg_id: $msgId", $meetingId);
    } else {
        logError('notify', "Ошибка Telegram: " . json_encode($result), $meetingId);
    }
}

// ============================================================
function buildSummaryMessage(int $meetingId, array $analysis): string
{
    $title    = $analysis['title'] ?? 'Планёрка';
    $date     = date('d.m.Y');
    $summary  = $analysis['summary'] ?? '';

    $msg  = "📋 *{$title}* — {$date}\n";
    $msg .= str_repeat('─', 30) . "\n\n";

    // Участники
    if (!empty($analysis['participants'])) {
        $names = array_map(fn($p) => $p['name'], $analysis['participants']);
        $msg  .= "👥 *Участники:* " . implode(', ', $names) . "\n\n";
    }

    // Саммари
    if ($summary) {
        $msg .= "📝 *Итоги:*\n" . $summary . "\n\n";
    }

    // Ключевые тезисы
    if (!empty($analysis['key_points'])) {
        $msg .= "💡 *Ключевые тезисы:*\n";
        foreach ($analysis['key_points'] as $point) {
            $msg .= "• " . $point . "\n";
        }
        $msg .= "\n";
    }

    // Решения
    if (!empty($analysis['decisions'])) {
        $msg .= "✅ *Принятые решения:*\n";
        foreach ($analysis['decisions'] as $i => $d) {
            $msg .= ($i + 1) . ". " . $d . "\n";
        }
        $msg .= "\n";
    }

    // Задачи
    if (!empty($analysis['tasks'])) {
        $msg .= "📌 *Задачи:*\n";
        foreach ($analysis['tasks'] as $task) {
            $priorityEmoji = match($task['priority'] ?? 'medium') {
                'high'   => '🔴',
                'medium' => '🟡',
                'low'    => '🟢',
                default  => '⚪',
            };
            $line = "{$priorityEmoji} " . ($task['title'] ?? '');
            if (!empty($task['assignee'])) {
                $line .= " — *{$task['assignee']}*";
            }
            if (!empty($task['due_date']) && $task['due_date'] !== 'null') {
                $ts   = strtotime($task['due_date']);
                $line .= $ts ? " (до " . date('d.m', $ts) . ")" : '';
            }
            $msg .= $line . "\n";
        }
        $msg .= "\n";
    }

    // Ссылка на полный отчёт
    $msg .= str_repeat('─', 30) . "\n";
    $msg .= "🌐 [Полный отчёт](" . APP_URL . "/web/meeting.php?id={$meetingId})";

    // Telegram ограничение — 4096 символов
    if (mb_strlen($msg) > 4096) {
        $msg = mb_substr($msg, 0, 4000) . "\n\n..._(текст обрезан)_";
    }

    return $msg;
}
