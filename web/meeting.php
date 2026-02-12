<?php
// ============================================================
// web/meeting.php — Детальная страница встречи
// ============================================================
require_once __DIR__ . '/../config.php';

$id = (int)($_GET['id'] ?? 0);
if (!$id) { header('Location: index.php'); exit; }

$db = getDB();

// Основные данные встречи
$meeting = $db->prepare("SELECT * FROM meetings WHERE id = ?");
$meeting->execute([$id]);
$meeting = $meeting->fetch();
if (!$meeting) { header('Location: index.php'); exit; }

// Участники
$participants = $db->prepare("SELECT * FROM meeting_participants WHERE meeting_id = ? ORDER BY id");
$participants->execute([$id]);
$participants = $participants->fetchAll();

// Задачи
$tasks = $db->prepare("SELECT * FROM meeting_tasks WHERE meeting_id = ? ORDER BY priority DESC, id");
$tasks->execute([$id]);
$tasks = $tasks->fetchAll();

// Решения
$decisions = $db->prepare("SELECT * FROM meeting_decisions WHERE meeting_id = ? ORDER BY decision_order");
$decisions->execute([$id]);
$decisions = $decisions->fetchAll();

// Реплики (первые 50)
$utterances = $db->prepare("SELECT * FROM meeting_utterances WHERE meeting_id = ? ORDER BY utterance_order LIMIT 50");
$utterances->execute([$id]);
$utterances = $utterances->fetchAll();

// Обработка POST-форм (CRUD)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // Обновить статус задачи
    if ($action === 'update_task_status') {
        $taskId = (int)$_POST['task_id'];
        $status = $_POST['status'];
        if (in_array($status, ['pending','in_progress','done','cancelled'])) {
            $db->prepare("UPDATE meeting_tasks SET status = ? WHERE id = ? AND meeting_id = ?")
               ->execute([$status, $taskId, $id]);
        }
        header("Location: meeting.php?id={$id}&tab=tasks#task-{$taskId}");
        exit;
    }

    // Удалить задачу
    if ($action === 'delete_task') {
        $taskId = (int)$_POST['task_id'];
        $db->prepare("DELETE FROM meeting_tasks WHERE id = ? AND meeting_id = ?")->execute([$taskId, $id]);
        header("Location: meeting.php?id={$id}&tab=tasks");
        exit;
    }

    // Добавить задачу
    if ($action === 'add_task') {
        $db->prepare("INSERT INTO meeting_tasks (meeting_id, title, assignee, due_date, priority) VALUES (?,?,?,?,?)")
           ->execute([
               $id,
               trim($_POST['title']),
               trim($_POST['assignee']) ?: null,
               $_POST['due_date'] ?: null,
               $_POST['priority'] ?: 'medium',
           ]);
        header("Location: meeting.php?id={$id}&tab=tasks");
        exit;
    }

    // Отправить задачи в Todoist + Битрикс
    if ($action === 'push_tasks') {
        require_once __DIR__ . '/../integrations/todoist.php';
        require_once __DIR__ . '/../integrations/bitrix.php';
        $rTodoist = pushTasksToTodoist($id);
        $rBitrix  = pushTasksToBitrix($id);
        $msg = "Todoist: {$rTodoist['success']} ✅ {$rTodoist['failed']} ❌ | Bitrix: {$rBitrix['success']} ✅ {$rBitrix['failed']} ❌";
        header("Location: meeting.php?id={$id}&tab=tasks&push_result=" . urlencode($msg));
        exit;
    }

    // Редактировать название встречи
    if ($action === 'edit_meeting') {
        $db->prepare("UPDATE meetings SET title = ?, summary = ? WHERE id = ?")
           ->execute([trim($_POST['title']), trim($_POST['summary']), $id]);
        header("Location: meeting.php?id={$id}");
        exit;
    }
}

$activeTab = $_GET['tab'] ?? 'summary';
$pushResult = $_GET['push_result'] ?? '';

// Счётчики непроброшенных задач
$unpushed = array_filter($tasks, fn($t) => !$t['pushed_to_todoist'] || !$t['pushed_to_bitrix']);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($meeting['title']) ?> — Meeting Bot</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<style>
body { background: #f8f9fa; }
.navbar-brand { font-weight: 700; }
.priority-high { border-left: 3px solid #ef4444; }
.priority-medium { border-left: 3px solid #f59e0b; }
.priority-low { border-left: 3px solid #22c55e; }
.task-done { opacity: .5; text-decoration: line-through; }
.speaker-label { background: #e0e7ff; color: #3730a3; border-radius: 6px; padding: 2px 8px; font-size: .75rem; font-weight: 600; }
.time-label { color: #9ca3af; font-size: .7rem; font-family: monospace; }
.utterance-row { border-bottom: 1px solid #f3f4f6; padding: 8px 0; }
.nav-tabs .nav-link { color: #6b7280; }
.nav-tabs .nav-link.active { font-weight: 600; }
</style>
</head>
<body>

<nav class="navbar navbar-expand-lg navbar-dark bg-dark mb-4">
  <div class="container-fluid">
    <a class="navbar-brand" href="index.php"><i class="bi bi-mic-fill text-danger me-2"></i>Meeting Bot</a>
    <span class="text-light small">
      <?= date('d.m.Y', strtotime($meeting['meeting_date'])) ?>
    </span>
  </div>
</nav>

<div class="container-fluid px-4">

  <!-- Заголовок встречи -->
  <div class="card border-0 rounded-3 shadow-sm mb-4 p-4">
    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
      <div>
        <h4 class="fw-bold mb-1"><?= htmlspecialchars($meeting['title']) ?></h4>
        <div class="text-muted small">
          <?= date('d.m.Y', strtotime($meeting['meeting_date'])) ?>
          <?php if ($meeting['duration_minutes']): ?>
          &nbsp;·&nbsp;<i class="bi bi-clock"></i> <?= $meeting['duration_minutes'] ?> мин
          <?php endif; ?>
          &nbsp;·&nbsp;<i class="bi bi-people"></i> <?= count($participants) ?> участников
        </div>
      </div>
      <div class="d-flex gap-2">
        <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#editModal">
          <i class="bi bi-pencil"></i> Редактировать
        </button>
        <?php if (!empty($unpushed)): ?>
        <form method="post">
          <input type="hidden" name="action" value="push_tasks">
          <button type="submit" class="btn btn-sm btn-success" onclick="return confirm('Отправить все задачи в Todoist и Битрикс24?')">
            <i class="bi bi-send me-1"></i>Отправить задачи (<?= count($unpushed) ?>)
          </button>
        </form>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($pushResult): ?>
    <div class="alert alert-info mt-3 mb-0 py-2">
      <i class="bi bi-info-circle me-1"></i><?= htmlspecialchars($pushResult) ?>
    </div>
    <?php endif; ?>
  </div>

  <!-- Вкладки -->
  <ul class="nav nav-tabs mb-3">
    <li class="nav-item"><a class="nav-link <?= $activeTab==='summary'?'active':'' ?>" href="?id=<?=$id?>&tab=summary">📝 Итоги</a></li>
    <li class="nav-item">
      <a class="nav-link <?= $activeTab==='tasks'?'active':'' ?>" href="?id=<?=$id?>&tab=tasks">
        ✅ Задачи <span class="badge bg-secondary ms-1"><?= count($tasks) ?></span>
      </a>
    </li>
    <li class="nav-item"><a class="nav-link <?= $activeTab==='transcript'?'active':'' ?>" href="?id=<?=$id?>&tab=transcript">🎤 Транскрипт</a></li>
    <li class="nav-item"><a class="nav-link <?= $activeTab==='raw'?'active':'' ?>" href="?id=<?=$id?>&tab=raw">📄 RAW</a></li>
  </ul>

  <!-- Итоги -->
  <?php if ($activeTab === 'summary'): ?>
  <div class="row g-4">
    <div class="col-md-8">
      <div class="card border-0 shadow-sm p-4 mb-4">
        <h6 class="fw-bold mb-3">📝 Саммари</h6>
        <p class="mb-0"><?= nl2br(htmlspecialchars($meeting['summary'])) ?></p>
      </div>

      <?php if (!empty($decisions)): ?>
      <div class="card border-0 shadow-sm p-4">
        <h6 class="fw-bold mb-3">✅ Принятые решения</h6>
        <ol class="mb-0">
          <?php foreach ($decisions as $d): ?>
          <li class="mb-1"><?= htmlspecialchars($d['decision_text']) ?></li>
          <?php endforeach; ?>
        </ol>
      </div>
      <?php endif; ?>
    </div>

    <div class="col-md-4">
      <div class="card border-0 shadow-sm p-4 mb-3">
        <h6 class="fw-bold mb-3">👥 Участники</h6>
        <?php foreach ($participants as $p): ?>
        <div class="d-flex align-items-center mb-2">
          <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center me-2" style="width:32px;height:32px;font-size:.8rem;flex-shrink:0">
            <?= mb_strtoupper(mb_substr($p['name'], 0, 1)) ?>
          </div>
          <div>
            <div class="fw-medium small"><?= htmlspecialchars($p['name']) ?></div>
            <?php if ($p['role']): ?>
            <div class="text-muted" style="font-size:.7rem"><?= htmlspecialchars($p['role']) ?></div>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>

      <!-- Статус задач -->
      <?php
      $taskStats = ['pending'=>0,'in_progress'=>0,'done'=>0,'cancelled'=>0];
      foreach ($tasks as $t) $taskStats[$t['status']]++;
      ?>
      <div class="card border-0 shadow-sm p-4">
        <h6 class="fw-bold mb-3">📊 Задачи</h6>
        <div class="d-flex gap-3 flex-wrap">
          <span class="text-muted small">⏳ Ждут: <b><?= $taskStats['pending'] ?></b></span>
          <span class="text-muted small">🔄 В работе: <b><?= $taskStats['in_progress'] ?></b></span>
          <span class="text-muted small">✅ Готово: <b><?= $taskStats['done'] ?></b></span>
        </div>
        <?php if (count($tasks)): ?>
        <div class="progress mt-2" style="height:8px">
          <div class="progress-bar bg-success" style="width:<?= round($taskStats['done']/count($tasks)*100) ?>%"></div>
        </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Задачи -->
  <?php elseif ($activeTab === 'tasks'): ?>
  <div class="card border-0 shadow-sm p-4 mb-3">
    <div class="d-flex justify-content-between align-items-center mb-3">
      <h6 class="fw-bold mb-0">Список задач</h6>
      <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#addTaskModal">
        <i class="bi bi-plus me-1"></i>Добавить задачу
      </button>
    </div>

    <?php foreach ($tasks as $t): ?>
    <div id="task-<?= $t['id'] ?>" class="card mb-2 border priority-<?= $t['priority'] ?> <?= $t['status']==='done'?'task-done':'' ?>">
      <div class="card-body py-2 px-3">
        <div class="d-flex justify-content-between align-items-start gap-2">
          <div class="flex-grow-1">
            <div class="fw-medium"><?= htmlspecialchars($t['title']) ?></div>
            <?php if ($t['description']): ?>
            <div class="text-muted small"><?= htmlspecialchars($t['description']) ?></div>
            <?php endif; ?>
            <div class="d-flex gap-2 mt-1 flex-wrap">
              <?php if ($t['assignee']): ?>
              <span class="badge bg-light text-dark border small">👤 <?= htmlspecialchars($t['assignee']) ?></span>
              <?php endif; ?>
              <?php if ($t['due_date']): ?>
              <span class="badge bg-light text-dark border small">📅 <?= date('d.m.Y', strtotime($t['due_date'])) ?></span>
              <?php endif; ?>
              <?php if ($t['pushed_to_todoist']): ?><span class="badge bg-success small">Todoist ✓</span><?php endif; ?>
              <?php if ($t['pushed_to_bitrix']): ?><span class="badge bg-info small">Bitrix ✓</span><?php endif; ?>
            </div>
          </div>
          <div class="d-flex gap-1 flex-shrink-0">
            <form method="post" class="d-inline">
              <input type="hidden" name="action" value="update_task_status">
              <input type="hidden" name="task_id" value="<?= $t['id'] ?>">
              <select name="status" class="form-select form-select-sm" onchange="this.form.submit()" style="font-size:.75rem">
                <?php foreach (['pending'=>'⏳ Ждёт','in_progress'=>'🔄 В работе','done'=>'✅ Готово','cancelled'=>'❌ Отменена'] as $s=>$l): ?>
                <option value="<?=$s?>" <?=$t['status']===$s?'selected':''?>><?=$l?></option>
                <?php endforeach; ?>
              </select>
            </form>
            <form method="post" class="d-inline" onsubmit="return confirm('Удалить задачу?')">
              <input type="hidden" name="action" value="delete_task">
              <input type="hidden" name="task_id" value="<?= $t['id'] ?>">
              <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
            </form>
          </div>
        </div>
      </div>
    </div>
    <?php endforeach; ?>

    <?php if (empty($tasks)): ?>
    <div class="text-muted text-center py-4">Задач пока нет</div>
    <?php endif; ?>
  </div>

  <!-- Транскрипт по репликам -->
  <?php elseif ($activeTab === 'transcript'): ?>
  <div class="card border-0 shadow-sm p-4">
    <h6 class="fw-bold mb-3">Реплики участников</h6>
    <?php foreach ($utterances as $u): ?>
    <div class="utterance-row">
      <div class="d-flex align-items-start gap-2">
        <?php if ($u['time_offset'] !== null): ?>
        <span class="time-label mt-1" style="min-width:40px"><?= floor($u['time_offset']/60) . ':' . sprintf('%02d',$u['time_offset']%60) ?></span>
        <?php endif; ?>
        <span class="speaker-label"><?= htmlspecialchars($u['participant_name']) ?></span>
        <span class="small"><?= htmlspecialchars($u['text']) ?></span>
      </div>
    </div>
    <?php endforeach; ?>
    <?php if (empty($utterances)): ?>
    <div class="text-muted text-center py-4">Реплики не доступны</div>
    <?php endif; ?>
  </div>

  <!-- RAW транскрипт -->
  <?php elseif ($activeTab === 'raw'): ?>
  <div class="card border-0 shadow-sm p-4">
    <h6 class="fw-bold mb-3">Полный транскрипт (Whisper)</h6>
    <pre class="bg-light p-3 rounded" style="white-space:pre-wrap;font-size:.85rem;max-height:600px;overflow-y:auto"><?= htmlspecialchars($meeting['raw_transcript'] ?? 'Транскрипт недоступен') ?></pre>
  </div>
  <?php endif; ?>

</div>

<!-- Модал: Редактировать встречу -->
<div class="modal fade" id="editModal" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="post">
        <input type="hidden" name="action" value="edit_meeting">
        <div class="modal-header"><h5 class="modal-title">Редактировать встречу</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
        <div class="modal-body">
          <div class="mb-3">
            <label class="form-label">Название</label>
            <input type="text" name="title" class="form-control" value="<?= htmlspecialchars($meeting['title']) ?>" required>
          </div>
          <div class="mb-3">
            <label class="form-label">Саммари</label>
            <textarea name="summary" class="form-control" rows="5"><?= htmlspecialchars($meeting['summary']) ?></textarea>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
          <button type="submit" class="btn btn-primary">Сохранить</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Модал: Добавить задачу -->
<div class="modal fade" id="addTaskModal" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="post">
        <input type="hidden" name="action" value="add_task">
        <div class="modal-header"><h5 class="modal-title">Новая задача</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
        <div class="modal-body">
          <div class="mb-3">
            <label class="form-label">Название задачи *</label>
            <input type="text" name="title" class="form-control" required>
          </div>
          <div class="mb-3">
            <label class="form-label">Ответственный</label>
            <input type="text" name="assignee" class="form-control" list="participants-list">
            <datalist id="participants-list">
              <?php foreach ($participants as $p): ?>
              <option value="<?= htmlspecialchars($p['name']) ?>">
              <?php endforeach; ?>
            </datalist>
          </div>
          <div class="row">
            <div class="col">
              <label class="form-label">Дедлайн</label>
              <input type="date" name="due_date" class="form-control">
            </div>
            <div class="col">
              <label class="form-label">Приоритет</label>
              <select name="priority" class="form-select">
                <option value="high">🔴 Высокий</option>
                <option value="medium" selected>🟡 Средний</option>
                <option value="low">🟢 Низкий</option>
              </select>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
          <button type="submit" class="btn btn-primary">Добавить</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
