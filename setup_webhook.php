<?php
// ============================================================
// setup_webhook.php — Регистрация Telegram Webhook
// Запусти ОДИН РАЗ: https://yourdomain.com/meeting-bot/setup_webhook.php
// После успеха — УДАЛИ этот файл!
// ============================================================
require_once __DIR__ . '/config.php';

$webhookUrl = APP_URL . '/bot.php';
$apiUrl = "https://api.telegram.org/bot" . TG_BOT_TOKEN . "/setWebhook";

$data = [
    'url'          => $webhookUrl,
    'secret_token' => TG_WEBHOOK_SECRET,
    'allowed_updates' => ['message', 'channel_post'],
    'max_connections' => 40,
];

$ch = curl_init($apiUrl);
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => json_encode($data),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
]);
$response = curl_exec($ch);
curl_close($ch);

$result = json_decode($response, true);

echo "<h3>Webhook Setup</h3>";
if ($result['ok'] ?? false) {
    echo "<p style='color:green'>✅ Webhook зарегистрирован на: <b>{$webhookUrl}</b></p>";
    echo "<p><strong>ВАЖНО: Удали этот файл с сервера!</strong></p>";
    echo "<pre>rm setup_webhook.php</pre>";
} else {
    echo "<p style='color:red'>❌ Ошибка: " . ($result['description'] ?? 'Unknown') . "</p>";
}
echo "<hr><pre>" . print_r($result, true) . "</pre>";
