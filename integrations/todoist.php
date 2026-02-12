<?php
// ============================================================
// integrations/todoist.php — Todoist REST API v2
// ============================================================

require_once __DIR__ . '/../config.php';

/**
 * Отправляем задачи встречи в Todoist
 * Возвращает ['success' => int, 'failed' => int, 'errors' => []]
 */
function pushTasksToTodoist(int $meetingId): array
{
    $db    = getDB();
    $tasks = $db->prepare("SELECT * FROM meeting_tasks WHERE meeting_id = ? AND pushed_to_todoist = 0")
                ->execute([$meetingId]);
    $tasks = $db->prepare("SELECT * FROM meeting_tasks WHERE meeting_id = ? AND pushed_to_todoist = 0");
    $tasks->execute([$meetingId]);
    $tasks = $tasks->fetchAll();

    if (empty($tasks)) {
        return ['success' => 0, 'failed' => 0, 'errors' => ['Нет задач для отправки']];
    }

    // Получаем данные встречи для контекста
    $meeting = $db->prepare("SELECT * FROM meetings WHERE id = ?");
    $meeting->execute([$meetingId]);
    $meeting = $meeting->fetch();

    $success = 0;
    $failed  = 0;
    $errors  = [];

    foreach ($tasks as $task) {
        $result = createTodoistTask($task, $meeting);

        if ($result['ok']) {
            $todoistId = $result['id'];
            $db->prepare("UPDATE meeting_tasks SET 
                pushed_to_todoist = 1, 
                todoist_task_id = ?,
                pushed_at = NOW() 
                WHERE id = ?")
               ->execute([$todoistId, $task['id']]);
            $success++;
        } else {
            $errors[] = "Задача #{$task['id']}: " . $result['error'];
            $failed++;
        }
    }

    logInfo('todoist', "Отправлено: $success, ошибок: $failed", $meetingId);
    return compact('success', 'failed', 'errors');
}

// ============================================================
function createTodoistTask(array $task, array $meeting): array
{
    $url   = 'https://api.todoist.com/rest/v2/tasks';
    $token = TODOIST_API_TOKEN;

    // Формируем контент задачи
    $content = $task['title'];

    // Описание с контекстом встречи
    $description = "";
    if ($task['description']) {
        $description .= $task['description'] . "\n\n";
    }
    $description .= "📋 Встреча: " . $meeting['title'] . " (" . $meeting['meeting_date'] . ")\n";
    $description .= "🔗 " . APP_URL . "/web/meeting.php?id=" . $meeting['id'];

    // Приоритет Todoist: 4=срочно, 3=высокий, 2=средний, 1=низкий
    $priority = match($task['priority']) {
        'high'   => 4,
        'medium' => 3,
        'low'    => 1,
        default  => 2,
    };

    $body = [
        'content'     => $content,
        'description' => $description,
        'priority'    => $priority,
    ];

    // Проект
    if (TODOIST_PROJECT_ID) {
        $body['project_id'] = TODOIST_PROJECT_ID;
    }

    // Ответственный (метка)
    if ($task['assignee']) {
        $body['labels'] = [$task['assignee']];
    }

    // Дедлайн
    if ($task['due_date']) {
        $body['due_date'] = $task['due_date'];
    }

    // Генерируем уникальный ID для идемпотентности
    $requestId = md5("meeting_{$meeting['id']}_task_{$task['id']}");

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($body),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            "Authorization: Bearer {$token}",
            "Content-Type: application/json",
            "X-Request-Id: {$requestId}",
        ],
        CURLOPT_TIMEOUT => 30,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode === 200) {
        $data = json_decode($response, true);
        return ['ok' => true, 'id' => $data['id']];
    }

    return ['ok' => false, 'error' => "HTTP {$httpCode}: " . substr($response, 0, 100)];
}

// ============================================================
// Получить статус задачи из Todoist
function getTodoistTaskStatus(string $todoistId): ?array
{
    $url = "https://api.todoist.com/rest/v2/tasks/{$todoistId}";
    $ch  = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ["Authorization: Bearer " . TODOIST_API_TOKEN],
        CURLOPT_TIMEOUT        => 10,
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode === 200) {
        return json_decode($response, true);
    }
    return null;
}
