<?php
/**
 * KALI CALENDAR API
 * CRUD for calendar events, reminders, and tasks
 * Also serves cron job data for unified calendar view
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

header('Content-Type: application/json');

// Ensure calendar table exists
$db = getDB(DB_MEMORY);
if ($db) {
    $db->exec("CREATE TABLE IF NOT EXISTS kali_calendar (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        title TEXT NOT NULL,
        description TEXT,
        location TEXT,
        event_type TEXT NOT NULL DEFAULT 'reminder',
        event_date DATE NOT NULL,
        event_time TIME,
        end_date DATE,
        end_time TIME,
        all_day INTEGER DEFAULT 0,
        recurrence TEXT DEFAULT 'none',
        recurrence_end DATE,
        priority TEXT DEFAULT 'normal',
        status TEXT DEFAULT 'pending',
        active INTEGER DEFAULT 1,
        color TEXT DEFAULT '#00ff88',
        notify_telegram INTEGER DEFAULT 1,
        notify_minutes_before INTEGER DEFAULT 15,
        notified INTEGER DEFAULT 0,
        completed_at DATETIME,
        created_by TEXT DEFAULT 'Master',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    // Add location column if missing (existing installs)
    try { $db->exec("ALTER TABLE kali_calendar ADD COLUMN location TEXT"); } catch (Exception $e) {}
    $db->exec("CREATE INDEX IF NOT EXISTS idx_cal_date ON kali_calendar(event_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_cal_status ON kali_calendar(status)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_cal_active ON kali_calendar(active)");
}

$action = $_REQUEST['action'] ?? '';

switch ($action) {

    // ── LIST EVENTS (with optional date range filter) ──
    case 'list':
        $start = $_GET['start'] ?? date('Y-m-01');
        $end = $_GET['end'] ?? date('Y-m-t');
        $filter = $_GET['filter'] ?? 'all'; // all, active, completed, overdue

        $where = "WHERE event_date BETWEEN ? AND ?";
        $params = [$start, $end];

        if ($filter === 'active') {
            $where .= " AND active = 1 AND status != 'completed'";
        } elseif ($filter === 'completed') {
            $where .= " AND status = 'completed'";
        } elseif ($filter === 'overdue') {
            $where .= " AND status = 'pending' AND event_date < date('now') AND active = 1";
        }

        $events = dbRows(DB_MEMORY,
            "SELECT * FROM kali_calendar $where ORDER BY event_date ASC, event_time ASC",
            $params);

        // Also get recurring events that fall in range
        $recurring = dbRows(DB_MEMORY,
            "SELECT * FROM kali_calendar WHERE recurrence != 'none' AND active = 1 AND event_date <= ? AND (recurrence_end IS NULL OR recurrence_end >= ?)",
            [$end, $start]);

        $expanded = expandRecurring($recurring, $start, $end);

        echo json_encode(['ok' => true, 'events' => $events, 'recurring' => $expanded]);
        break;

    // ── GET CRON JOBS (for calendar overlay) ──
    case 'cron':
        $cronFile = '/home/kali/.openclaw/cron/jobs.json';
        $cronJobs = [];
        if (file_exists($cronFile)) {
            $data = json_decode(file_get_contents($cronFile), true);
            if ($data && isset($data['jobs'])) {
                foreach ($data['jobs'] as $job) {
                    $cronJobs[] = [
                        'id' => 'cron_' . $job['id'],
                        'title' => $job['name'],
                        'description' => $job['description'] ?? '',
                        'event_type' => 'cron',
                        'enabled' => $job['enabled'],
                        'schedule' => $job['schedule'],
                        'last_run' => $job['state']['lastRunAtMs'] ?? null,
                        'next_run' => $job['state']['nextRunAtMs'] ?? null,
                        'color' => $job['enabled'] ? '#00d4ff' : '#6b7280',
                    ];
                }
            }
        }
        echo json_encode(['ok' => true, 'cron_jobs' => $cronJobs]);
        break;

    // ── CREATE EVENT ──
    case 'create':
        $title = trim($_POST['title'] ?? '');
        if (!$title) {
            echo json_encode(['ok' => false, 'error' => 'Title is required']);
            break;
        }

        $stmt = $db->prepare("INSERT INTO kali_calendar
            (title, description, location, event_type, event_date, event_time, end_date, end_time,
             all_day, recurrence, recurrence_end, priority, status, active, color,
             notify_telegram, notify_minutes_before, created_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");

        $stmt->execute([
            $title,
            $_POST['description'] ?? '',
            $_POST['location'] ?? '',
            $_POST['event_type'] ?? 'reminder',
            $_POST['event_date'] ?? date('Y-m-d'),
            $_POST['event_time'] ?? null,
            $_POST['end_date'] ?? null,
            $_POST['end_time'] ?? null,
            (int)($_POST['all_day'] ?? 0),
            $_POST['recurrence'] ?? 'none',
            $_POST['recurrence_end'] ?? null,
            $_POST['priority'] ?? 'normal',
            'pending',
            1,
            $_POST['color'] ?? '#00ff88',
            (int)($_POST['notify_telegram'] ?? 1),
            (int)($_POST['notify_minutes_before'] ?? 15),
            $_POST['created_by'] ?? 'Master',
        ]);

        $id = $db->lastInsertId();
        echo json_encode(['ok' => true, 'id' => $id, 'message' => 'Event created']);
        break;

    // ── UPDATE EVENT ──
    case 'update':
        $id = (int)($_POST['id'] ?? 0);
        if (!$id) {
            echo json_encode(['ok' => false, 'error' => 'ID required']);
            break;
        }

        $fields = [];
        $params = [];
        $allowed = ['title','description','location','event_type','event_date','event_time',
                     'end_date','end_time','all_day','recurrence','recurrence_end',
                     'priority','status','active','color','notify_telegram',
                     'notify_minutes_before'];

        foreach ($allowed as $f) {
            if (isset($_POST[$f])) {
                $fields[] = "$f = ?";
                $params[] = $_POST[$f];
            }
        }

        if (empty($fields)) {
            echo json_encode(['ok' => false, 'error' => 'No fields to update']);
            break;
        }

        $fields[] = "updated_at = datetime('now')";

        // If marking completed, set completed_at
        if (isset($_POST['status']) && $_POST['status'] === 'completed') {
            $fields[] = "completed_at = datetime('now')";
        }

        $params[] = $id;
        $db->prepare("UPDATE kali_calendar SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);

        echo json_encode(['ok' => true, 'message' => 'Event updated']);
        break;

    // ── TOGGLE ACTIVE ──
    case 'toggle':
        $id = (int)($_POST['id'] ?? 0);
        if ($id) {
            $db->prepare("UPDATE kali_calendar SET active = CASE WHEN active=1 THEN 0 ELSE 1 END, updated_at = datetime('now') WHERE id = ?")->execute([$id]);
            $newState = dbScalar(DB_MEMORY, "SELECT active FROM kali_calendar WHERE id = ?", [$id]);
            echo json_encode(['ok' => true, 'active' => (int)$newState]);
        } else {
            echo json_encode(['ok' => false, 'error' => 'ID required']);
        }
        break;

    // ── COMPLETE TASK ──
    case 'complete':
        $id = (int)($_POST['id'] ?? 0);
        if ($id) {
            $db->prepare("UPDATE kali_calendar SET status = 'completed', completed_at = datetime('now'), updated_at = datetime('now') WHERE id = ?")->execute([$id]);
            echo json_encode(['ok' => true]);
        }
        break;

    // ── DELETE EVENT ──
    case 'delete':
        $id = (int)($_POST['id'] ?? 0);
        if ($id) {
            $db->prepare("DELETE FROM kali_calendar WHERE id = ?")->execute([$id]);
            echo json_encode(['ok' => true]);
        }
        break;

    // ── GET DUE REMINDERS (for Kali's trigger system) ──
    case 'due':
        $now = date('Y-m-d H:i:s');
        $due = dbRows(DB_MEMORY,
            "SELECT * FROM kali_calendar
             WHERE active = 1
               AND status = 'pending'
               AND notified = 0
               AND event_date <= date('now')
               AND (event_time IS NULL OR datetime(event_date || ' ' || event_time, '-' || notify_minutes_before || ' minutes') <= ?)
             ORDER BY event_date ASC, event_time ASC",
            [$now]);
        echo json_encode(['ok' => true, 'due' => $due]);
        break;

    // ── MARK AS NOTIFIED ──
    case 'mark_notified':
        $id = (int)($_POST['id'] ?? 0);
        if ($id) {
            $db->prepare("UPDATE kali_calendar SET notified = 1, updated_at = datetime('now') WHERE id = ?")->execute([$id]);
            echo json_encode(['ok' => true]);
        }
        break;

    // ── TODAY'S EVENTS (for home widget) ──
    case 'today':
        $today = date('Y-m-d');
        $events = dbRows(DB_MEMORY,
            "SELECT * FROM kali_calendar WHERE event_date = ? AND active = 1 ORDER BY event_time ASC",
            [$today]);
        $upcoming = dbRows(DB_MEMORY,
            "SELECT * FROM kali_calendar WHERE event_date > ? AND active = 1 AND status = 'pending' ORDER BY event_date ASC, event_time ASC LIMIT 5",
            [$today]);
        echo json_encode(['ok' => true, 'today' => $events, 'upcoming' => $upcoming]);
        break;

    default:
        echo json_encode(['ok' => false, 'error' => 'Unknown action']);
}

/**
 * Expand recurring events into individual occurrences within a date range
 */
function expandRecurring(array $events, string $rangeStart, string $rangeEnd): array {
    $expanded = [];
    $start = new DateTime($rangeStart);
    $end = new DateTime($rangeEnd);

    foreach ($events as $ev) {
        $evDate = new DateTime($ev['event_date']);
        $recEnd = $ev['recurrence_end'] ? new DateTime($ev['recurrence_end']) : $end;
        if ($recEnd > $end) $recEnd = $end;

        $interval = null;
        switch ($ev['recurrence']) {
            case 'daily': $interval = new DateInterval('P1D'); break;
            case 'weekly': $interval = new DateInterval('P7D'); break;
            case 'monthly': $interval = new DateInterval('P1M'); break;
            case 'yearly': $interval = new DateInterval('P1Y'); break;
            default: continue 2;
        }

        $current = clone $evDate;
        while ($current <= $recEnd) {
            if ($current >= $start && $current <= $end) {
                $copy = $ev;
                $copy['event_date'] = $current->format('Y-m-d');
                $copy['is_recurring_instance'] = true;
                $expanded[] = $copy;
            }
            $current->add($interval);
        }
    }
    return $expanded;
}
