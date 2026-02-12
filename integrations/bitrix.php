<?php
// ============================================================
// integrations/bitrix.php — Битрикс24 REST API
// ============================================================

require_once __DIR__ . '/../config.php';

/**
 * Отправляем задачи встречи в Битрикс24
 */
function pushTasksToBitrix(int $meetingId): array
{
    $db    = getDB();
    $stmt  = $db->prepare("SELECT * FROM meeting_tasks WHERE meeting_id = ? AND pushed_to_bitrix = 0");
    $stmt->execute([$meetingId]);
    $tasks = $stmt->fetchAll();

    if (empty($tasks)) {
        return ['success' => 0, 'failed' => 0, 'errors' => ['Нет задач для отправки']];
    }

    // Данные встречи
    $mStmt = $db->prepare("SELECT * FROM meetings WHERE id = ?");
    $mStmt->execute([$meetingId]);
    $meeting = $mStmt->fetch();

    // Если нужно создать проект (группу) в Битрикс — создаём
    $groupId = ensureBitrixGroup($meeting);

    $success = 0;
    $failed  = 0;
    $errors  = [];

    foreach ($tasks as $task) {
        $result = createBitrixTask($task, $meeting, $groupId);

        if ($result['ok']) {
            $bitrixId = $result['id'];
            $db->prepare("UPDATE meeting_tasks SET 
                pushed_to_bitrix = 1,
                bitrix_task_id = ?,
                pushed_at = NOW()
                WHERE id = ?")
               ->execute([$bitrixId, $task['id']]);
            $success++;
        } else {
            $errors[] = "Задача #{$task['id']}: " . $result['error'];
            $failed++;
        }
    }

    logInfo('bitrix', "Отправлено: $success, ошибок: $failed", $meetingId);
    return compact('success', 'failed', 'errors');
}

// ============================================================
function createBitrixTask(array $task, array $meeting, ?int $groupId): array
{
    $url = BITRIX_WEBHOOK_URL . 'tasks.task.add.json';

    // Описание задачи
    $description  = $task['description'] ? $task['description'] . "\n\n" : '';
    $description .= "📋 Встреча: " . $meeting['title'] . "\n";
    $description .= "📅 Дата встречи: " . $meeting['meeting_date'] . "\n";
    $description .= "🔗 " . APP_URL . "/web/meeting.php?id=" . $meeting['id'];

    // Приоритет: 0=низкий, 1=средний, 2=высокий
    $priority = match($task['priority']) {
        'high'   => 2,
        'medium' => 1,
        'low'    => 0,
        default  => 1,
    };

    $fields = [
        'TITLE'          => $task['title'],
        'DESCRIPTION'    => $description,
        'PRIORITY'       => $priority,
        'RESPONSIBLE_ID' => BITRIX_RESPONSIBLE_ID,
        'CREATED_BY'     => BITRIX_RESPONSIBLE_ID,
        'TASK_CONTROL'   => 'N',
    ];

    // Группа/проект
    if ($groupId) {
        $fields['GROUP_ID'] = $groupId;
    }

    // Дедлайн
    if ($task['due_date']) {
        $ts = strtotime($task['due_date']);
        if ($ts) {
            $fields['DEADLINE'] = date('d.m.Y H:i:s', $ts);
        }
    }

    $body = ['fields' => $fields];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($body),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 30,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode === 200) {
        $data = json_decode($response, true);
        $id   = $data['result']['task']['id'] ?? null;
        if ($id) {
            return ['ok' => true, 'id' => $id];
        }
        return ['ok' => false, 'error' => 'Нет ID в ответе: ' . substr($response, 0, 200)];
    }

    return ['ok' => false, 'error' => "HTTP {$httpCode}: " . substr($response, 0, 100)];
}

// ============================================================
// Создаём или находим группу/проект для встречи в Битрикс
function ensureBitrixGroup(array $meeting): ?int
{
    // Можно хранить ID группы в полях встречи или создавать один раз
    // Упрощённо — ищем группу по названию
    $name = 'Планёрки';
    $url  = BITRIX_WEBHOOK_URL . 'sonet_group.get.json';

    $ch = curl_init($url . '?NAME=' . urlencode($name));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $response = curl_exec($ch);
    curl_close($ch);

    $data   = json_decode($response, true);
    $groups = $data['result'] ?? [];

    foreach ($groups as $g) {
        if ($g['NAME'] === $name) {
            return (int)$g['ID'];
        }
    }

    // Группа не найдена — возвращаем null, задача будет без проекта
    return null;
}

// ============================================================
// Обновление статуса задачи в Битрикс (можно вызывать из веб-интерфейса)
function updateBitrixTaskStatus(string $bitrixId, string $status): bool
{
    // Статусы Битрикс: 1=новая, 2=в работе, 3=ждёт, 4=отложена, 5=завершена
    $statusMap = [
        'pending'     => 1,
        'in_progress' => 2,
        'done'        => 5,
        'cancelled'   => 6,
    ];

    $bitrixStatus = $statusMap[$status] ?? 1;
    $url = BITRIX_WEBHOOK_URL . 'tasks.task.update.json';

    $body = [
        'taskId' => $bitrixId,
        'fields' => ['STATUS' => $bitrixStatus],
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($body),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 10,
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return $httpCode === 200;
}
