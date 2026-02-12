<?php
// ============================================================
// web/index.php — Список встреч
// ============================================================
require_once __DIR__ . '/../config.php';

$db = getDB();

// Фильтры
$filterStatus = $_GET['status'] ?? '';
$filterSearch = $_GET['q'] ?? '';
$page         = max(1, (int)($_GET['page'] ?? 1));
$perPage      = 15;
$offset       = ($page - 1) * $perPage;

$where  = ['1=1'];
$params = [];

if ($filterStatus) {
    $where[]  = 'status = ?';
    $params[] = $filterStatus;
}
if ($filterSearch) {
    $where[]  = '(title LIKE ? OR summary LIKE ?)';
    $params[] = "%{$filterSearch}%";
    $params[] = "%{$filterSearch}%";
}

$whereStr = implode(' AND ', $where);

$totalStmt = $db->prepare("SELECT COUNT(*) FROM meetings WHERE {$whereStr}");
$totalStmt->execute($params);
$total = $totalStmt->fetchColumn();
$pages = ceil($total / $perPage);

$stmt = $db->prepare("
    SELECT m.*,
        (SELECT COUNT(*) FROM meeting_tasks WHERE meeting_id = m.id) AS task_count,
        (SELECT COUNT(*) FROM meeting_tasks WHERE meeting_id = m.id AND status = 'done') AS tasks_done,
        (SELECT COUNT(*) FROM meeting_participants WHERE meeting_id = m.id) AS participant_count
    FROM meetings m
    WHERE {$whereStr}
    ORDER BY m.meeting_date DESC, m.id DESC
    LIMIT {$perPage} OFFSET {$offset}
");
$stmt->execute($params);
$meetings = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Meeting Bot — Встречи</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<style>
body { background: #f8f9fa; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; }
.navbar-brand { font-weight: 700; font-size: 1.2rem; }
.meeting-card { border: none; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,.08); transition: box-shadow .2s; cursor: pointer; }
.meeting-card:hover { box-shadow: 0 4px 12px rgba(0,0,0,.15); text-decoration: none; }
.badge-status-done { background: #d1fae5; color: #065f46; }
.badge-status-processing { background: #fef3c7; color: #92400e; }
.badge-status-error { background: #fee2e2; color: #991b1b; }
.progress { height: 6px; }
.stat-card { border: none; border-radius: 10px; }
</style>
</head>
<body>

<nav class="navbar navbar-expand-lg navbar-dark bg-dark mb-4">
  <div class="container-fluid">
    <a class="navbar-brand" href="index.php">
      <i class="bi bi-mic-fill text-danger me-2"></i>Meeting Bot
    </a>
    <div class="d-flex gap-2">
      <a href="upload.php" class="btn btn-sm btn-danger">
        <i class="bi bi-upload me-1"></i>Загрузить аудио
      </a>
    </div>
  </div>
</nav>

<div class="container-fluid px-4">

  <?php
  // Статистика
  $statsRow = $db->query("
    SELECT 
        COUNT(*) AS total,
        SUM(status='done') AS done_count,
        SUM(status='processing') AS processing_count,
        (SELECT COUNT(*) FROM meeting_tasks) AS total_tasks,
        (SELECT COUNT(*) FROM meeting_tasks WHERE status='done') AS done_tasks
    FROM meetings
  ")->fetch();
  ?>
  <div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
      <div class="card stat-card p-3 text-center">
        <div class="fs-2 fw-bold text-primary"><?= $statsRow['total'] ?></div>
        <div class="text-muted small">Всего встреч</div>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="card stat-card p-3 text-center">
        <div class="fs-2 fw-bold text-success"><?= $statsRow['done_count'] ?></div>
        <div class="text-muted small">Обработано</div>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="card stat-card p-3 text-center">
        <div class="fs-2 fw-bold text-warning"><?= $statsRow['total_tasks'] ?></div>
        <div class="text-muted small">Всего задач</div>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="card stat-card p-3 text-center">
        <div class="fs-2 fw-bold text-info"><?= $statsRow['done_tasks'] ?></div>
        <div class="text-muted small">Задач выполнено</div>
      </div>
    </div>
  </div>

  <!-- Фильтры -->
  <form method="get" class="row g-2 mb-4">
    <div class="col-md-5">
      <input type="text" name="q" class="form-control" placeholder="🔍 Поиск по названию..." value="<?= htmlspecialchars($filterSearch) ?>">
    </div>
    <div class="col-md-3">
      <select name="status" class="form-select">
        <option value="">Все статусы</option>
        <option value="done" <?= $filterStatus === 'done' ? 'selected' : '' ?>>✅ Обработаны</option>
        <option value="processing" <?= $filterStatus === 'processing' ? 'selected' : '' ?>>⏳ В обработке</option>
        <option value="error" <?= $filterStatus === 'error' ? 'selected' : '' ?>>❌ Ошибки</option>
      </select>
    </div>
    <div class="col-md-2">
      <button type="submit" class="btn btn-primary w-100">Найти</button>
    </div>
    <?php if ($filterSearch || $filterStatus): ?>
    <div class="col-md-2">
      <a href="index.php" class="btn btn-outline-secondary w-100">Сбросить</a>
    </div>
    <?php endif; ?>
  </form>

  <!-- Список встреч -->
  <div class="row g-3">
    <?php if (empty($meetings)): ?>
    <div class="col-12 text-center text-muted py-5">
      <i class="bi bi-inbox fs-1 d-block mb-2"></i>
      Встреч пока нет. <a href="upload.php">Загрузить первую запись →</a>
    </div>
    <?php endif; ?>

    <?php foreach ($meetings as $m): ?>
    <div class="col-12 col-md-6 col-xl-4">
      <a href="meeting.php?id=<?= $m['id'] ?>" class="text-decoration-none">
        <div class="card meeting-card p-3 h-100">
          <div class="d-flex justify-content-between align-items-start mb-2">
            <span class="badge <?= "badge-status-{$m['status']}" ?> small">
              <?= match($m['status']) {
                'done'       => '✅ Готово',
                'processing' => '⏳ Обработка',
                'error'      => '❌ Ошибка',
                default      => $m['status']
              } ?>
            </span>
            <span class="text-muted small">
              <?= date('d.m.Y', strtotime($m['meeting_date'])) ?>
            </span>
          </div>

          <h6 class="fw-semibold text-dark mb-1"><?= htmlspecialchars($m['title']) ?></h6>

          <?php if ($m['summary']): ?>
          <p class="text-muted small mb-2" style="overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;">
            <?= htmlspecialchars(mb_substr($m['summary'], 0, 120)) ?>...
          </p>
          <?php endif; ?>

          <div class="d-flex gap-3 text-muted small mt-auto">
            <span><i class="bi bi-people me-1"></i><?= $m['participant_count'] ?></span>
            <span><i class="bi bi-check2-square me-1"></i><?= $m['tasks_done'] ?>/<?= $m['task_count'] ?> задач</span>
            <?php if ($m['duration_minutes']): ?>
            <span><i class="bi bi-clock me-1"></i><?= $m['duration_minutes'] ?> мин</span>
            <?php endif; ?>
          </div>

          <?php if ($m['task_count'] > 0): ?>
          <div class="mt-2">
            <div class="progress">
              <div class="progress-bar bg-success" style="width:<?= round($m['tasks_done']/$m['task_count']*100) ?>%"></div>
            </div>
          </div>
          <?php endif; ?>
        </div>
      </a>
    </div>
    <?php endforeach; ?>
  </div>

  <!-- Пагинация -->
  <?php if ($pages > 1): ?>
  <nav class="mt-4">
    <ul class="pagination justify-content-center">
      <?php for ($i = 1; $i <= $pages; $i++): ?>
      <li class="page-item <?= $i === $page ? 'active' : '' ?>">
        <a class="page-link" href="?page=<?= $i ?>&status=<?= $filterStatus ?>&q=<?= urlencode($filterSearch) ?>"><?= $i ?></a>
      </li>
      <?php endfor; ?>
    </ul>
  </nav>
  <?php endif; ?>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
