<?php
// ============================================================
// analyze.php — Анализ транскрипта через GPT-4
// Возвращает структурированный JSON
// ============================================================

require_once __DIR__ . '/config.php';

function analyzeMeeting(string $transcript, int $meetingId): ?array
{
    logInfo('analyze', "Начало анализа, длина транскрипта: " . strlen($transcript), $meetingId);

    $prompt = buildAnalysisPrompt($transcript);
    $result = callGPT4($prompt);

    if (!$result) {
        logError('analyze', "GPT-4 вернул пустой результат", $meetingId);
        return null;
    }

    // Сохраняем JSON анализа
    $db = getDB();
    $db->prepare("UPDATE meetings SET full_analysis = ?, summary = ?, title = ? WHERE id = ?")
       ->execute([
           json_encode($result, JSON_UNESCAPED_UNICODE),
           $result['summary'] ?? '',
           $result['title'] ?? 'Планёрка ' . date('d.m.Y'),
           $meetingId,
       ]);

    logInfo('analyze', "Анализ успешен, задач: " . count($result['tasks'] ?? []), $meetingId);
    return $result;
}

// ============================================================
function buildAnalysisPrompt(string $transcript): string
{
    return <<<PROMPT
Ты — ассистент, который анализирует транскрипты деловых встреч и планёрок на русском языке.

Вот транскрипт встречи:
---
{$transcript}
---

Проанализируй транскрипт и верни ТОЛЬКО валидный JSON следующей структуры (без markdown, без пояснений):

{
  "title": "Краткое название встречи (2-5 слов)",
  "summary": "Краткое саммари встречи в 3-5 предложениях. Что обсуждали, что решили, что нужно сделать.",
  "meeting_date": "дата если упоминается, иначе null",
  "duration_estimate": "оценка продолжительности в минутах если можно определить, иначе null",
  "participants": [
    {
      "name": "Имя участника",
      "role": "роль если упоминается или можно определить из контекста"
    }
  ],
  "key_points": [
    "Ключевой тезис 1",
    "Ключевой тезис 2"
  ],
  "decisions": [
    "Решение 1, принятое на встрече",
    "Решение 2"
  ],
  "tasks": [
    {
      "title": "Чёткое название задачи",
      "description": "Подробности если есть",
      "assignee": "Имя ответственного или null если не назначен",
      "due_date": "YYYY-MM-DD если упоминается дедлайн, иначе null",
      "priority": "high|medium|low"
    }
  ],
  "utterances": [
    {
      "speaker": "Имя говорящего или 'Неизвестно'",
      "text": "Что сказал",
      "time_offset": число_секунд_или_null
    }
  ]
}

Важные правила:
- Выдели ВСЕ упомянутые задачи, даже если они сформулированы косвенно ("надо бы", "стоит сделать")
- Для задач без явного ответственного — ставь null в assignee
- Участники — только реально говорившие или явно упомянутые люди
- utterances — список реплик, разбитый по говорящим (объединяй подряд идущие реплики одного человека)
- Если что-то неизвестно — ставь null, не придумывай
PROMPT;
}

// ============================================================
function callGPT4(string $prompt): ?array
{
    $url  = 'https://api.openai.com/v1/chat/completions';
    $body = [
        'model'       => OPENAI_GPT_MODEL,
        'messages'    => [
            [
                'role'    => 'system',
                'content' => 'Ты анализируешь транскрипты деловых встреч. Отвечай ТОЛЬКО валидным JSON без markdown-обёрток.',
            ],
            [
                'role'    => 'user',
                'content' => $prompt,
            ],
        ],
        'temperature' => 0.2,   // меньше творчества, больше точности
        'max_tokens'  => 4000,
        'response_format' => ['type' => 'json_object'], // принудительный JSON
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($body),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . OPENAI_API_KEY,
            'Content-Type: application/json',
        ],
        CURLOPT_TIMEOUT => 120,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200) {
        logError('analyze', "GPT-4 API ошибка {$httpCode}: {$response}");
        return null;
    }

    $data    = json_decode($response, true);
    $content = $data['choices'][0]['message']['content'] ?? null;

    if (!$content) return null;

    // Очищаем от возможных markdown-блоков
    $content = preg_replace('/^```json\s*/i', '', trim($content));
    $content = preg_replace('/\s*```$/', '', $content);

    $parsed = json_decode($content, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        logError('analyze', "Невалидный JSON от GPT-4: " . substr($content, 0, 200));
        return null;
    }

    return $parsed;
}
