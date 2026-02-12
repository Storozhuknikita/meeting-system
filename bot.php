<?php
// ============================================================
// bot.php — Telegram Webhook
// URL для регистрации: https://yourdomain.com/meeting-bot/bot.php
// ============================================================

require_once __DIR__ . '/config.php';

// Верификация секрета webhook
$secretHeader = $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '';
if ($secretHeader !== TG_WEBHOOK_SECRET) {
    http_response_code(403);
    exit('Forbidden');
}

// Получаем тело запроса
$input  = file_get_contents('php://input');
$update = json_decode($input, true);

if (!$update) {
    http_response_code(200);
    exit;
}

// Отвечаем Telegram немедленно (200), обрабатываем в фоне
http_response_code(200);
echo 'OK';
fastcgi_finish_request(); // только для php-fpm; если не работает — закомментируй

processUpdate($update);

// ============================================================
function processUpdate(array $update): void
{
    $message = $update['message'] ?? $update['channel_post'] ?? null;
    if (!$message) return;

    $chatId = $message['chat']['id'];
    $from   = $message['from']['first_name'] ?? 'Unknown';

    // --- Команда /start ---
    if (isset($message['text']) && str_starts_with($message['text'], '/start')) {
        sendTelegramMessage((string)$chatId,
            "👋 *Meeting Bot запущен!*\n\n" .
            "Отправь мне:\n" .
            "• 🎤 Голосовое сообщение\n" .
            "• 🎵 Аудиофайл (mp3, ogg, m4a, wav)\n\n" .
            "Я транскрибирую встречу, выделю задачи и отправлю саммари в рабочую группу."
        );
        return;
    }

    // --- Команда /status ---
    if (isset($message['text']) && str_starts_with($message['text'], '/status')) {
        $db = getDB();
        $last = $db->query("SELECT id, title, status, meeting_date FROM meetings ORDER BY id DESC LIMIT 5")
                   ->fetchAll();
        $text = "*Последние 5 встреч:*\n\n";
        foreach ($last as $m) {
            $emoji = $m['status'] === 'done' ? '✅' : ($m['status'] === 'error' ? '❌' : '⏳');
            $text .= "$emoji {$m['title']} ({$m['meeting_date']}) [ID:{$m['id']}]\n";
        }
        sendTelegramMessage((string)$chatId, $text);
        return;
    }

    // --- Аудиофайл или голосовое ---
    $fileData = null;
    $fileType = null;

    if (isset($message['voice'])) {
        $fileData = $message['voice'];
        $fileType = 'voice';
    } elseif (isset($message['audio'])) {
        $fileData = $message['audio'];
        $fileType = 'audio';
    } elseif (isset($message['document'])) {
        $mime = $message['document']['mime_type'] ?? '';
        if (str_starts_with($mime, 'audio/')) {
            $fileData = $message['document'];
            $fileType = 'document_audio';
        }
    }

    if (!$fileData) {
        sendTelegramMessage((string)$chatId,
            "⚠️ Отправь аудиофайл или голосовое сообщение.\n" .
            "Команды: /start /status"
        );
        return;
    }

    // Проверяем размер
    $fileSizeMb = ($fileData['file_size'] ?? 0) / 1024 / 1024;
    if ($fileSizeMb > MAX_AUDIO_SIZE_MB) {
        sendTelegramMessage((string)$chatId,
            "❌ Файл слишком большой ({$fileSizeMb} MB). Максимум " . MAX_AUDIO_SIZE_MB . " MB."
        );
        return;
    }

    sendTelegramMessage((string)$chatId, "⏳ Получил аудио! Начинаю транскрипцию...");

    // Скачиваем файл
    $fileId   = $fileData['file_id'];
    $filePath = downloadTelegramFile($fileId);

    if (!$filePath) {
        sendTelegramMessage((string)$chatId, "❌ Не удалось скачать файл. Попробуй ещё раз.");
        return;
    }

    // Получаем подпись к встрече (текст в том же сообщении)
    $caption = $message['caption'] ?? null;
    $meetingTitle = $caption ?: ('Планёрка ' . date('d.m.Y H:i'));

    // Создаём запись встречи
    $db = getDB();
    $db->prepare("INSERT INTO meetings (title, meeting_date, audio_file_path, status) VALUES (?,?,?,?)")
       ->execute([$meetingTitle, date('Y-m-d'), $filePath, 'processing']);
    $meetingId = (int)$db->lastInsertId();

    sendTelegramMessage((string)$chatId, "✍️ Транскрибирую... (может занять 1-2 минуты)");

    logInfo('receive', "Получен файл: $filePath, встреча #$meetingId", $meetingId);

    // Запускаем обработку
    processAudio($meetingId, $filePath, $chatId);
}

// ============================================================
function downloadTelegramFile(string $fileId): ?string
{
    // Получаем путь к файлу
    $url      = "https://api.telegram.org/bot" . TG_BOT_TOKEN . "/getFile?file_id={$fileId}";
    $response = file_get_contents($url);
    $data     = json_decode($response, true);

    if (!$data['ok'] ?? false) return null;

    $remotePath = $data['result']['file_path'];
    $ext        = pathinfo($remotePath, PATHINFO_EXTENSION) ?: 'ogg';
    $localFile  = AUDIO_STORAGE_PATH . uniqid('audio_') . '.' . $ext;

    // Создаём папку если нет
    if (!is_dir(AUDIO_STORAGE_PATH)) {
        mkdir(AUDIO_STORAGE_PATH, 0755, true);
    }

    $fileUrl = "https://api.telegram.org/file/bot" . TG_BOT_TOKEN . "/{$remotePath}";
    $content = file_get_contents($fileUrl);

    if (!$content) return null;

    file_put_contents($localFile, $content);
    return $localFile;
}

// ============================================================
function processAudio(int $meetingId, string $filePath, string $userChatId): void
{
    try {
        // 1. Транскрипция через Whisper
        require_once __DIR__ . '/transcribe.php';
        $transcript = transcribeAudio($filePath, $meetingId);

        if (!$transcript) {
            sendTelegramMessage($userChatId, "❌ Ошибка транскрипции. Проверь лог.");
            return;
        }

        sendTelegramMessage($userChatId, "🧠 Транскрипция готова! Анализирую встречу...");

        // 2. Анализ через GPT-4
        require_once __DIR__ . '/analyze.php';
        $analysis = analyzeMeeting($transcript, $meetingId);

        if (!$analysis) {
            sendTelegramMessage($userChatId, "❌ Ошибка анализа. Транскрипт сохранён.");
            return;
        }

        // 3. Сохранение в БД
        require_once __DIR__ . '/save_meeting.php';
        saveMeetingData($meetingId, $transcript, $analysis);

        // 4. Отправка в группу
        require_once __DIR__ . '/notify.php';
        sendGroupNotification($meetingId, $analysis);

        sendTelegramMessage($userChatId,
            "✅ *Встреча обработана!*\n\n" .
            "📋 Саммари отправлено в рабочую группу.\n" .
            "🌐 Веб-интерфейс: " . APP_URL . "/web/meeting.php?id={$meetingId}"
        );

    } catch (Exception $e) {
        logError('processAudio', $e->getMessage(), $meetingId);
        sendTelegramMessage($userChatId, "❌ Ошибка обработки: " . $e->getMessage());
    }
}
