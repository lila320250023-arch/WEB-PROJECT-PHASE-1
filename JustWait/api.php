<?php
// JustWait JSON API. URLs look like api.php/services or api.php/staff/queues.
require __DIR__ . '/db.php';
session_name('justwait_sid');
session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'use_strict_mode' => true]);

const ACTIVE = "('Waiting','Skipped','Now serving')";

function send(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}
function fail(string $message, int $code): void { send(['error' => $message], $code); }

function body(): array {
    $raw = file_get_contents('php://input');
    $data = $raw === '' ? [] : json_decode($raw, true);
    if (!is_array($data)) fail('The request is not valid JSON.', 400);
    return $data;
}
function text(array $data, string $key): string {
    return is_string($data[$key] ?? null) ? $data[$key] : '';
}
function need(string $type): array {
    $account = $_SESSION['account'] ?? null;
    if (($account['type'] ?? '') !== $type) fail("Please sign in as $type.", 401);
    return $account;
}
function signIn(array $account): void {
    session_regenerate_id(true);
    $_SESSION['account'] = $account;
}
function stats(int $queueId): array {
    $row = one("SELECT COALESCE(SUM(status IN ('Waiting','Skipped')),0) AS waiting,
                       COALESCE(SUM(status = 'Now serving'),0) AS serving
                FROM tickets WHERE queue_id = ? AND queue_date = ?", [$queueId, today()]);
    return ['waiting' => (int) $row['waiting'], 'serving' => (int) $row['serving']];
}
function ticket(int $id) {
    $t = one('SELECT t.*, s.name, s.service_key, st.full_name AS advisor, u.full_name AS student, u.university_id
              FROM tickets t JOIN queues q USING (queue_id) JOIN services s USING (service_id)
              JOIN students u USING (student_id)
              LEFT JOIN staff st ON st.staff_id = q.advisor_staff_id
              WHERE t.ticket_id = ?', [$id]);
    if (!$t) return null;
    $position = null;
    if ($t['status'] === 'Now serving') $position = 1;
    elseif (in_array($t['status'], ['Waiting', 'Skipped'], true)) {
        $position = 1 + (int) one("SELECT COUNT(*) AS n FROM tickets WHERE queue_id = ? AND queue_date = ?
            AND (status = 'Now serving' OR (status IN ('Waiting','Skipped') AND queue_order < ?))",
            [$t['queue_id'], $t['queue_date'], $t['queue_order']])['n'];
    }
    return [
        'id' => (int) $t['ticket_id'], 'number' => $t['ticket_number'], 'status' => $t['status'],
        'queueId' => (int) $t['queue_id'], 'queueDate' => $t['queue_date'], 'position' => $position,
        'service' => $t['name'], 'serviceKey' => $t['service_key'], 'advisor' => $t['advisor'],
        'studentName' => $t['student'], 'studentUniversityId' => $t['university_id'],
        'createdAt' => $t['created_at'], 'studentId' => (int) $t['student_id']
    ];
}
// The queues a staff member is allowed to manage.
function staffQueues(array $a): array {
    $advisor = $a['role'] === 'advisor';
    return all('SELECT q.queue_id, q.queue_key, s.service_key, s.name, s.ticket_prefix, st.full_name AS advisor_name
                FROM queues q JOIN services s USING (service_id)
                LEFT JOIN staff st ON st.staff_id = q.advisor_staff_id
                WHERE ' . ($advisor ? 'q.advisor_staff_id = ?' : 's.service_key = ?'),
               [$advisor ? $a['staff_id'] : $a['service_key']]);
}
function needQueue(int $queueId): void {
    $ids = array_column(staffQueues(need('staff')), 'queue_id');
    if (!in_array($queueId, $ids)) fail('You cannot access this queue.', 403);
}

function registerStudent(): void {
    $in = body();
    $id = trim(text($in, 'universityId'));
    $name = trim(text($in, 'fullName'));
    $password = text($in, 'password');
    if (!preg_match('/^\d{9}$/D', $id)) fail('Your student ID must be exactly 9 digits.', 400);
    if (!preg_match("/^\p{L}[\p{L}' .-]{2,99}$/uD", $name)) fail('Enter your name using letters only (at least 3).', 400);
    if (!preg_match('/^(?=.*[A-Za-z])(?=.*\d)\S{8,72}$/D', $password)) fail('Use 8 or more characters with a letter and a number, and no spaces.', 400);
    if (one('SELECT 1 FROM students WHERE university_id = ?', [$id])) fail('That student ID already has an account.', 409);
    global $db;
    run('INSERT INTO students (university_id,full_name,password_hash) VALUES (?,?,?)',
        [$id, $name, password_hash($password, PASSWORD_DEFAULT)]);
    signIn(['type' => 'student', 'studentId' => (int) $db->lastInsertId()]);
    send(['message' => 'Student account created.'], 201);
}
function login(string $type): void {
    $in = body();
    $user = trim(text($in, $type === 'staff' ? 'email' : 'universityId'));
    if ($type === 'staff' && !preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/D', $user)) fail('Enter a valid email address.', 400);
    $row = one($type === 'staff' ? 'SELECT * FROM staff WHERE email = ?' : 'SELECT * FROM students WHERE university_id = ?', [$user]);
    if (!$row || !password_verify(text($in, 'password'), $row['password_hash'])) {
        fail($type === 'staff' ? 'Email or password is incorrect.' : 'Student ID or password is incorrect.', 401);
    }
    signIn($type === 'staff'
        ? ['type' => 'staff', 'staff_id' => (int) $row['staff_id'], 'fullName' => $row['full_name'],
           'role' => $row['role'], 'service_key' => $row['service_key']]
        : ['type' => 'student', 'studentId' => (int) $row['student_id']]);
    send(['message' => 'Signed in.']);
}
function joinQueue(): void {
    global $db;
    $student = need('student')['studentId'];
    $queueId = (int) (body()['queueId'] ?? 0);
    $db->exec('BEGIN IMMEDIATE');
    $queue = one('SELECT s.ticket_prefix FROM queues q JOIN services s USING (service_id) WHERE q.queue_id = ?', [$queueId]);
    if (!$queue) fail('Queue not found.', 404);
    $old = one('SELECT ticket_id FROM tickets WHERE student_id = ? AND queue_id = ? AND status IN ' . ACTIVE, [$student, $queueId]);
    if ($old) {
        $db->exec('COMMIT');
        send(['existing' => true, 'ticket' => ticket((int) $old['ticket_id'])]);
    }
    $key = [$queueId, today()];
    run('INSERT INTO queue_counters (queue_id,queue_date,last_number) VALUES (?,?,1)
         ON CONFLICT(queue_id,queue_date) DO UPDATE SET last_number = last_number + 1', $key);
    $number = one('SELECT last_number FROM queue_counters WHERE queue_id = ? AND queue_date = ?', $key)['last_number'];
    $order = one('SELECT COALESCE(MAX(queue_order),0) + 1 AS n FROM tickets WHERE queue_id = ? AND queue_date = ?', $key)['n'];
    run('INSERT INTO tickets (queue_id,student_id,queue_date,ticket_number,queue_order) VALUES (?,?,?,?,?)',
        [$queueId, $student, today(), sprintf('%s-%03d', $queue['ticket_prefix'], $number), $order]);
    $id = (int) $db->lastInsertId();
    $db->exec('COMMIT');
    send(['existing' => false, 'ticket' => ticket($id)], 201);
}
function callNext(int $queueId): void {
    global $db;
    needQueue($queueId);
    $db->exec('BEGIN IMMEDIATE');
    if (stats($queueId)['serving']) fail('Complete or mark the current ticket absent first.', 409);
    $next = one("SELECT ticket_id FROM tickets WHERE queue_id = ? AND queue_date = ?
                 AND status IN ('Waiting','Skipped') ORDER BY queue_order LIMIT 1", [$queueId, today()]);
    if (!$next) fail('There are no waiting tickets.', 404);
    run("UPDATE tickets SET status = 'Now serving', updated_at = CURRENT_TIMESTAMP WHERE ticket_id = ?", [$next['ticket_id']]);
    $db->exec('COMMIT');
    $t = ticket((int) $next['ticket_id']);
    send(['message' => "Now serving {$t['number']}.", 'ticket' => $t]);
}
function setStatus(int $id): void {
    global $db;
    need('staff');
    $status = text(body(), 'status');
    $db->exec('BEGIN IMMEDIATE');
    $t = ticket($id);
    if (!$t) fail('Ticket not found.', 404);
    needQueue($t['queueId']);
    if (!in_array($status, ['Skipped', 'Completed', 'Absent'], true)) fail('Choose Skipped, Completed, or Absent.', 400);
    if (in_array($t['status'], ['Completed', 'Absent'], true)) fail('This ticket is no longer active.', 409);
    if ($status === 'Completed' && $t['status'] !== 'Now serving') fail('Only the current ticket can be completed.', 409);
    if ($status === 'Skipped' && $t['status'] === 'Now serving') fail('Only a waiting ticket can be skipped.', 409);
    run('UPDATE tickets SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE ticket_id = ?', [$status, $id]);
    if ($status === 'Skipped') {
        run('UPDATE tickets SET queue_order = 1 + (SELECT MAX(queue_order) FROM tickets WHERE queue_id = ? AND queue_date = ?)
             WHERE ticket_id = ?', [$t['queueId'], $t['queueDate'], $id]);
    }
    $db->exec('COMMIT');
    send(['message' => "Ticket {$t['number']} marked $status."]);
}

// ---------- Routing ----------
$route = $_SERVER['REQUEST_METHOD'] . ' ' . ($_SERVER['PATH_INFO'] ?? '/');
try {
    if ($route === 'GET /services') {
        $rows = all('SELECT q.queue_id AS id, q.queue_key AS "key", s.service_key AS serviceKey, s.name, s.description,
                     s.ticket_prefix AS prefix, st.full_name AS advisor
                     FROM queues q JOIN services s USING (service_id)
                     LEFT JOIN staff st ON st.staff_id = q.advisor_staff_id ORDER BY s.service_id, q.queue_id');
        send(['services' => array_map(fn($r) => $r + stats((int) $r['id']), $rows)]);
    }
    if ($route === 'GET /me') {
        $a = $_SESSION['account'] ?? null;
        if (($a['type'] ?? '') === 'student') {
            $a['student'] = one('SELECT university_id, full_name FROM students WHERE student_id = ?', [$a['studentId']]);
        }
        send(['account' => $a]);
    }
    if ($route === 'POST /logout') {
        $_SESSION = [];
        session_destroy();
        send(['message' => 'Signed out.']);
    }
    if ($route === 'POST /students/register') registerStudent();
    if ($route === 'POST /students/login') login('student');
    if ($route === 'POST /staff/login') login('staff');
    if ($route === 'POST /tickets') joinQueue();
    if ($route === 'GET /tickets/current') {
        $row = one('SELECT ticket_id FROM tickets WHERE student_id = ? AND status IN ' . ACTIVE . ' ORDER BY ticket_id DESC LIMIT 1',
                   [need('student')['studentId']]);
        send(['ticket' => $row ? ticket((int) $row['ticket_id']) : null]);
    }
    if (preg_match('#^GET /tickets/(\d+)$#', $route, $m)) {
        $student = need('student')['studentId'];
        $t = ticket((int) $m[1]);
        if (!$t || $t['studentId'] !== $student) fail('Ticket not found.', 404);
        send(['ticket' => $t]);
    }
    if ($route === 'GET /staff/queues') {
        send(['queues' => array_map(fn($q) => $q + stats((int) $q['queue_id']), staffQueues(need('staff')))]);
    }
    if (preg_match('#^GET /staff/queues/(\d+)/tickets$#', $route, $m)) {
        needQueue((int) $m[1]);
        $rows = all("SELECT ticket_id FROM tickets WHERE queue_id = ? AND queue_date = ? AND status IN " . ACTIVE . "
                     ORDER BY status != 'Now serving', queue_order", [(int) $m[1], today()]);
        send(['tickets' => array_map(fn($r) => ticket((int) $r['ticket_id']), $rows)]);
    }
    if (preg_match('#^POST /staff/queues/(\d+)/call-next$#', $route, $m)) callNext((int) $m[1]);
    if (preg_match('#^PATCH /staff/tickets/(\d+)/status$#', $route, $m)) setStatus((int) $m[1]);
    fail('Not found.', 404);
} catch (Throwable $e) {
    error_log((string) $e);
    fail('An unexpected server error occurred.', 500);
}
