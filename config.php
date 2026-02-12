<?php
// ============================================================
// config.php — ВСЕ НАСТРОЙКИ СИСТЕМЫ
// Заполни свои ключи и не выкладывай этот файл в git!
// ============================================================

// --- База данных ---
define('DB_HOST', 'localhost');
define('DB_NAME', 'meeting_bot');
define('DB_USER', 'root');           // твой MySQL пользователь
define('DB_PASS', 'your_password');  // твой MySQL пароль
define('DB_CHARSET', 'utf8mb4');

// --- Telegram ---
define('TG_BOT_TOKEN', 'YOUR_BOT_TOKEN');           // от @BotFather
define('TG_GROUP_CHAT_ID', '-100XXXXXXXXXX');        // ID рабочей группы (отрицательное число)
define('TG_WEBHOOK_SECRET', 'random_secret_string'); // придумай любую строку

// --- OpenAI ---
define('OPENAI_API_KEY', 'sk-...');
define('OPENAI_WHISPER_MODEL', 'whisper-1');
define('OPENAI_GPT_MODEL', 'gpt-4o');                // или gpt-4-turbo для экономии

// --- Todoist ---
define('TODOIST_API_TOKEN', 'your_todoist_token');   // Настройки → Интеграции → API
define('TODOIST_PROJECT_ID', '');                    // ID проекта (оставь пустым для Входящих)

// --- Битрикс24 ---
define('BITRIX_WEBHOOK_URL', 'https://yourcompany.bitrix24.ru/rest/1/xxxxx/');
define('BITRIX_RESPONSIBLE_ID', 1);                  // ID пользователя-ответственного по умолчанию

// --- Хранилище аудио ---
define('AUDIO_STORAGE_PATH', __DIR__ . '/audio/');   // папка для аудиофайлов
define('MAX_AUDIO_SIZE_MB', 50);                     // максимальный размер файла

// --- URL приложения ---
define('APP_URL', 'https://yourdomain.com/meeting-bot'); // без слэша в конце

// --- Часовой пояс ---
date_default_timezone_set('Europe/Moscow');

// ============================================================
// PDO — подключение к БД
// ============================================================
function getDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            logError('DB', $e->getMessage());
            die(json_encode(['ok' => false, 'error' => 'DB connection failed']));
        }
    }
    return $pdo;
}

// ============================================================
// Утилиты
// ============================================================
function logError(string $stage, string $msg, ?int $meetingId = null): void {
    $db = getDB();
    $db->prepare("INSERT INTO processing_log (meeting_id, stage, status, message) VALUES (?,?,?,?)")
       ->execute([$meetingId, $stage, 'error', $msg]);
    error_log("[MeetingBot][$stage] $msg");
}

function logInfo(string $stage, string $msg, ?int $meetingId = null): void {
    $db = getDB();
    $db->prepare("INSERT INTO processing_log (meeting_id, stage, status, message) VALUES (?,?,?,?)")
       ->execute([$meetingId, $stage, 'success', $msg]);
}

function sendTelegramMessage(string $chatId, string $text, string $parseMode = 'Markdown'): array {
    $url = "https://api.telegram.org/bot" . TG_BOT_TOKEN . "/sendMessage";
    $data = [
        'chat_id'    => $chatId,
        'text'       => $text,
        'parse_mode' => $parseMode,
    ];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($data),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 10,
    ]);
    $response = curl_exec($ch);
    curl_close($ch);
    return json_decode($response, true) ?? [];
}

function httpPost(string $url, array $data, array $headers = []): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($data),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json'], $headers),
        CURLOPT_TIMEOUT        => 60,
    ]);
    $result = curl_exec($ch);
    if (curl_errno($ch)) {
        throw new RuntimeException('cURL error: ' . curl_error($ch));
    }
    curl_close($ch);
    return $result;
}
