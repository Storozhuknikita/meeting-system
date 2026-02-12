<?php
// ============================================================
// save_meeting.php — Сохранение данных встречи в MySQL
// ============================================================

require_once __DIR__ . '/config.php';

function saveMeetingData(int $meetingId, string $transcript, array $analysis): void
{
    $db = getDB();
    logInfo('save', "Сохранение данных встречи #{$meetingId}", $meetingId);

    $db->beginTransaction();
    try {
        // 1. Обновляем основную запись встречи
        $title    = $analysis['title'] ?? 'Планёрка';
        $summary  = $analysis['summary'] ?? '';
        $duration = $analysis['duration_estimate'] ?? null;
        $meetDate = $analysis['meeting_date'] ?? date('Y-m-d');

        // Пробуем распарсить дату
        if ($meetDate && $meetDate !== 'null') {
            $ts = strtotime($meetDate);
            $meetDate = $ts ? date('Y-m-d', $ts) : date('Y-m-d');
        } else {
            $meetDate = date('Y-m-d');
        }

        $db->prepare("UPDATE meetings SET 
            title = ?, summary = ?, meeting_date = ?, 
            duration_minutes = ?, status = 'done'
            WHERE id = ?")
           ->execute([$title, $summary, $meetDate, $duration, $meetingId]);

        // 2. Участники
        if (!empty($analysis['participants'])) {
            $db->prepare("DELETE FROM meeting_participants WHERE meeting_id = ?")
               ->execute([$meetingId]);

            $stmt = $db->prepare("INSERT INTO meeting_participants (meeting_id, name, role) VALUES (?,?,?)");
            foreach ($analysis['participants'] as $p) {
                $name = trim($p['name'] ?? 'Неизвестно');
                $role = $p['role'] ?? null;
                if ($name) {
                    $stmt->execute([$meetingId, $name, $role]);
                }
            }
        }

        // 3. Реплики (utterances)
        if (!empty($analysis['utterances'])) {
            $db->prepare("DELETE FROM meeting_utterances WHERE meeting_id = ?")
               ->execute([$meetingId]);

            $stmt = $db->prepare("INSERT INTO meeting_utterances 
                (meeting_id, participant_name, text, time_offset, utterance_order) 
                VALUES (?,?,?,?,?)");
            foreach ($analysis['utterances'] as $i => $u) {
                $stmt->execute([
                    $meetingId,
                    $u['speaker'] ?? 'Неизвестно',
                    $u['text'] ?? '',
                    $u['time_offset'] ?? null,
                    $i,
                ]);
            }
        }

        // 4. Решения
        if (!empty($analysis['decisions'])) {
            $db->prepare("DELETE FROM meeting_decisions WHERE meeting_id = ?")
               ->execute([$meetingId]);

            $stmt = $db->prepare("INSERT INTO meeting_decisions (meeting_id, decision_text, decision_order) VALUES (?,?,?)");
            foreach ($analysis['decisions'] as $i => $d) {
                if (trim($d)) {
                    $stmt->execute([$meetingId, trim($d), $i]);
                }
            }
        }

        // 5. Задачи
        if (!empty($analysis['tasks'])) {
            $db->prepare("DELETE FROM meeting_tasks WHERE meeting_id = ?")
               ->execute([$meetingId]);

            $stmt = $db->prepare("INSERT INTO meeting_tasks 
                (meeting_id, title, description, assignee, due_date, priority) 
                VALUES (?,?,?,?,?,?)");

            foreach ($analysis['tasks'] as $t) {
                $title    = trim($t['title'] ?? '');
                $due      = $t['due_date'] ?? null;
                $priority = in_array($t['priority'] ?? '', ['high','medium','low']) 
                            ? $t['priority'] : 'medium';

                // Парсим дату
                if ($due && $due !== 'null') {
                    $ts  = strtotime($due);
                    $due = $ts ? date('Y-m-d', $ts) : null;
                } else {
                    $due = null;
                }

                if ($title) {
                    $stmt->execute([
                        $meetingId,
                        $title,
                        $t['description'] ?? null,
                        $t['assignee'] ?? null,
                        $due,
                        $priority,
                    ]);
                }
            }
        }

        $db->commit();
        logInfo('save', "Данные сохранены успешно", $meetingId);

    } catch (Exception $e) {
        $db->rollBack();
        logError('save', "Ошибка сохранения: " . $e->getMessage(), $meetingId);
        throw $e;
    }
}
