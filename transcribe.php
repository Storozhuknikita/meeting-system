<?php
// ============================================================
// transcribe.php — Транскрипция через OpenAI Whisper API
// ============================================================

require_once __DIR__ . '/config.php';

function transcribeAudio(string $filePath, int $meetingId): ?string
{
    logInfo('transcribe', "Начало транскрипции: $filePath", $meetingId);

    if (!file_exists($filePath)) {
        logError('transcribe', "Файл не найден: $filePath", $meetingId);
        return null;
    }

    $fileSizeMb = filesize($filePath) / 1024 / 1024;
    logInfo('transcribe', "Размер файла: {$fileSizeMb} MB", $meetingId);

    // Whisper ограничение — 25 MB
    if ($fileSizeMb > 25) {
        // Делим на части через ffmpeg (если доступен на хостинге)
        return transcribeLargeFile($filePath, $meetingId);
    }

    $transcript = callWhisperAPI($filePath);

    if (!$transcript) {
        logError('transcribe', "Whisper вернул пустой результат", $meetingId);
        return null;
    }

    // Сохраняем транскрипт
    $db = getDB();
    $db->prepare("UPDATE meetings SET raw_transcript = ? WHERE id = ?")
       ->execute([$transcript, $meetingId]);

    logInfo('transcribe', "Транскрипция успешна, символов: " . strlen($transcript), $meetingId);
    return $transcript;
}

// ============================================================
function callWhisperAPI(string $filePath): ?string
{
    $url  = 'https://api.openai.com/v1/audio/transcriptions';
    $file = new CURLFile($filePath, getMimeType($filePath), basename($filePath));

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => [
            'file'     => $file,
            'model'    => OPENAI_WHISPER_MODEL,
            'language' => 'ru',              // принудительно русский
            'response_format' => 'verbose_json', // получаем временные метки
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . OPENAI_API_KEY,
        ],
        CURLOPT_TIMEOUT        => 300,       // 5 минут для длинных записей
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200) {
        logError('transcribe', "Whisper API ошибка {$httpCode}: {$response}");
        return null;
    }

    $data = json_decode($response, true);

    // verbose_json содержит сегменты с временными метками
    if (isset($data['segments'])) {
        return buildFormattedTranscript($data['segments']);
    }

    return $data['text'] ?? null;
}

// ============================================================
// Форматируем транскрипт с временными метками
function buildFormattedTranscript(array $segments): string
{
    $lines = [];
    foreach ($segments as $seg) {
        $start = formatTime((int)($seg['start'] ?? 0));
        $text  = trim($seg['text'] ?? '');
        if ($text) {
            $lines[] = "[{$start}] {$text}";
        }
    }
    return implode("\n", $lines);
}

function formatTime(int $seconds): string
{
    $m = floor($seconds / 60);
    $s = $seconds % 60;
    return sprintf('%02d:%02d', $m, $s);
}

// ============================================================
// Большие файлы: разбиваем через ffmpeg (если есть на сервере)
function transcribeLargeFile(string $filePath, int $meetingId): ?string
{
    $dir  = AUDIO_STORAGE_PATH . 'chunks_' . $meetingId . '/';
    mkdir($dir, 0755, true);

    // Нарезаем по 20 минут
    $cmd = "ffmpeg -i " . escapeshellarg($filePath) .
           " -f segment -segment_time 1200 -c copy " .
           escapeshellarg($dir . "chunk_%03d.mp3") . " 2>&1";
    exec($cmd, $output, $code);

    if ($code !== 0) {
        logError('transcribe', "ffmpeg недоступен, файл > 25MB нельзя обработать", $meetingId);
        return null;
    }

    $chunks = glob($dir . '*.mp3');
    sort($chunks);
    $fullTranscript = '';

    foreach ($chunks as $chunk) {
        $part = callWhisperAPI($chunk);
        if ($part) $fullTranscript .= $part . "\n";
        unlink($chunk);
    }

    rmdir($dir);

    $db = getDB();
    $db->prepare("UPDATE meetings SET raw_transcript = ? WHERE id = ?")
       ->execute([$fullTranscript, $meetingId]);

    return $fullTranscript ?: null;
}

// ============================================================
function getMimeType(string $filePath): string
{
    $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    return match($ext) {
        'mp3'       => 'audio/mpeg',
        'mp4', 'm4a'=> 'audio/mp4',
        'wav'       => 'audio/wav',
        'ogg'       => 'audio/ogg',
        'flac'      => 'audio/flac',
        'webm'      => 'audio/webm',
        default     => 'audio/ogg',
    };
}
