<?php
// ============================================================
// web/upload.php — Загрузка аудиофайла через браузер
// Альтернатива Telegram боту
// ============================================================
require_once __DIR__ . '/../config.php';

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['audio'])) {
    $file    = $_FILES['audio'];
    $title   = trim($_POST['title'] ?? '') ?: 'Планёрка ' . date('d.m.Y H:i');
    $maxMb   = MAX_AUDIO_SIZE_MB;
    $allowed = ['audio/mpeg','audio/mp4','audio/ogg','audio/wav','audio/webm','audio/flac','audio/x-m4a'];

    if ($file['error'] !== UPLOAD_ERR_OK) {
        $error = 'Ошибка загрузки файла.';
    } elseif ($file['size'] > $maxMb * 1024 * 1024) {
        $error = "Файл слишком большой (макс. {$maxMb} MB).";
    } else {
        $mime = mime_content_type($file['tmp_name']);
        // OGG Telegram файлы могут определяться как audio/ogg или application/ogg
        if (!in_array($mime, $allowed) && !str_starts_with($mime, 'audio/')) {
            $error = "Неверный формат файла: {$mime}. Допустимы: MP3, M4A, OGG, WAV.";
        } else {
            // Сохраняем файл
            if (!is_dir(AUDIO_STORAGE_PATH)) mkdir(AUDIO_STORAGE_PATH, 0755, true);
            $ext      = pathinfo($file['name'], PATHINFO_EXTENSION) ?: 'audio';
            $filename = uniqid('upload_') . '.' . $ext;
            $savePath = AUDIO_STORAGE_PATH . $filename;

            if (move_uploaded_file($file['tmp_name'], $savePath)) {
                // Создаём запись встречи
                $db = getDB();
                $db->prepare("INSERT INTO meetings (title, meeting_date, audio_file_path, status) VALUES (?,?,?,?)")
                   ->execute([$title, date('Y-m-d'), $savePath, 'processing']);
                $meetingId = (int)$db->lastInsertId();

                // Запускаем обработку
                require_once __DIR__ . '/../transcribe.php';
                require_once __DIR__ . '/../analyze.php';
                require_once __DIR__ . '/../save_meeting.php';
                require_once __DIR__ . '/../notify.php';

                $transcript = transcribeAudio($savePath, $meetingId);
                if ($transcript) {
                    $analysis = analyzeMeeting($transcript, $meetingId);
                    if ($analysis) {
                        saveMeetingData($meetingId, $transcript, $analysis);
                        sendGroupNotification($meetingId, $analysis);
                        $success = $meetingId;
                    } else {
                        $error = 'Ошибка анализа. Транскрипт сохранён, проверь лог.';
                    }
                } else {
                    $error = 'Ошибка транскрипции. Проверь ключ OpenAI.';
                }
            } else {
                $error = 'Не удалось сохранить файл на сервер.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Загрузить запись — Meeting Bot</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<style>
body { background: #f8f9fa; }
.upload-zone {
  border: 2px dashed #d1d5db;
  border-radius: 16px;
  padding: 3rem;
  text-align: center;
  cursor: pointer;
  transition: border-color .2s, background .2s;
}
.upload-zone:hover, .upload-zone.drag-over {
  border-color: #3b82f6;
  background: #eff6ff;
}
.upload-zone .bi { font-size: 3rem; color: #9ca3af; }
</style>
</head>
<body>

<nav class="navbar navbar-dark bg-dark mb-4">
  <div class="container">
    <a class="navbar-brand fw-bold" href="index.php">
      <i class="bi bi-mic-fill text-danger me-2"></i>Meeting Bot
    </a>
  </div>
</nav>

<div class="container" style="max-width: 600px">
  <h5 class="fw-bold mb-4">Загрузить запись встречи</h5>

  <?php if ($success): ?>
  <div class="alert alert-success">
    <i class="bi bi-check-circle me-2"></i>
    <strong>Обработка завершена!</strong>
    <a href="meeting.php?id=<?= $success ?>" class="alert-link ms-2">Открыть результат →</a>
  </div>
  <?php endif; ?>

  <?php if ($error): ?>
  <div class="alert alert-danger">
    <i class="bi bi-exclamation-circle me-2"></i><?= htmlspecialchars($error) ?>
  </div>
  <?php endif; ?>

  <div class="card border-0 shadow-sm p-4">
    <form method="post" enctype="multipart/form-data" id="uploadForm">
      <div class="mb-4">
        <label class="form-label fw-medium">Название встречи</label>
        <input type="text" name="title" class="form-control" placeholder="Планёрка команды 14.02.2025">
        <div class="form-text">Если не заполнить — подставится дата и время</div>
      </div>

      <div class="mb-4">
        <label class="form-label fw-medium">Аудиофайл</label>
        <div class="upload-zone" id="dropZone" onclick="document.getElementById('audioInput').click()">
          <i class="bi bi-mic d-block mb-2"></i>
          <div class="fw-medium text-dark" id="dropLabel">Нажми или перетащи файл</div>
          <div class="text-muted small mt-1">MP3, M4A, OGG, WAV, FLAC · До <?= MAX_AUDIO_SIZE_MB ?> MB</div>
        </div>
        <input type="file" id="audioInput" name="audio" accept="audio/*" class="d-none" required>
      </div>

      <div class="d-grid">
        <button type="submit" class="btn btn-primary btn-lg" id="submitBtn">
          <i class="bi bi-upload me-2"></i>Загрузить и обработать
        </button>
      </div>
    </form>

    <div id="progress" class="mt-3 d-none">
      <div class="text-muted small text-center mb-2" id="progressText">Транскрибирование...</div>
      <div class="progress">
        <div class="progress-bar progress-bar-striped progress-bar-animated" style="width:100%"></div>
      </div>
      <div class="text-muted small text-center mt-1">Это может занять 1-3 минуты для длинных записей</div>
    </div>
  </div>

  <div class="card border-0 shadow-sm p-4 mt-3">
    <h6 class="fw-bold mb-3">📱 Или отправь боту в Telegram</h6>
    <p class="text-muted small mb-2">Запись можно отправить прямо из телефона:</p>
    <ol class="text-muted small mb-0">
      <li>Открой Telegram бот</li>
      <li>Запиши голосовое или прикрепи аудиофайл</li>
      <li>Результат придёт в рабочую группу автоматически</li>
    </ol>
  </div>
</div>

<script>
// Drag & Drop
const dropZone  = document.getElementById('dropZone');
const audioInput = document.getElementById('audioInput');
const dropLabel = document.getElementById('dropLabel');

['dragenter','dragover'].forEach(e => dropZone.addEventListener(e, ev => {
  ev.preventDefault(); dropZone.classList.add('drag-over');
}));
['dragleave','drop'].forEach(e => dropZone.addEventListener(e, ev => {
  ev.preventDefault(); dropZone.classList.remove('drag-over');
}));
dropZone.addEventListener('drop', ev => {
  const file = ev.dataTransfer.files[0];
  if (file) { audioInput.files = ev.dataTransfer.files; updateLabel(file.name); }
});
audioInput.addEventListener('change', () => {
  if (audioInput.files[0]) updateLabel(audioInput.files[0].name);
});
function updateLabel(name) {
  dropLabel.textContent = '📎 ' + name;
  dropZone.style.borderColor = '#3b82f6';
}

// Прогресс
document.getElementById('uploadForm').addEventListener('submit', () => {
  document.getElementById('progress').classList.remove('d-none');
  document.getElementById('submitBtn').disabled = true;
  document.getElementById('submitBtn').innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Обработка...';
});
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
