<?php
// Opens the SQLite database, creates the tables and demo data, closes old tickets.
require __DIR__ . '/config.php';
date_default_timezone_set('Africa/Cairo');

function run(string $sql, array $args = []): PDOStatement {
    global $db;
    $st = $db->prepare($sql);
    $st->execute($args);
    return $st;
}
function one(string $sql, array $args = []) { return run($sql, $args)->fetch(); }
function all(string $sql, array $args = []): array { return run($sql, $args)->fetchAll(); }
function today(): string { return date('Y-m-d'); }

if (!is_dir(__DIR__ . '/data')) mkdir(__DIR__ . '/data');
$db = new PDO('sqlite:' . __DIR__ . '/data/justwait.sqlite');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000');
$db->exec(file_get_contents(__DIR__ . '/db/schema.sql'));

function seed(): void {
    global $db;
    $db->exec('BEGIN IMMEDIATE');
    if (!one('SELECT 1 FROM services')) {
        $services = [
            ['affairs', 'Student Affairs', 'Enrollment, student records, and general student services.', 'A'],
            ['it', 'IT Support', 'Accounts, campus Wi-Fi, software, and technical assistance.', 'IT'],
            ['advising', 'Academic Advising', 'Course planning, degree progress, and academic guidance.', 'ADV']
        ];
        foreach ($services as $s) run('INSERT INTO services (service_key,name,description,ticket_prefix) VALUES (?,?,?,?)', $s);
        $hash = password_hash(STAFF_DEMO_PASSWORD, PASSWORD_DEFAULT);
        $staff = [
            ['Student Affairs Staff', 'studentaffairs', 'student_affairs', 'affairs', 'affairs'],
            ['IT Support Staff', 'itsupport', 'it_support', 'it', 'it']
        ];
        foreach (['Ahmed Yehia', 'Ahmed Arafa', 'Ahmed Antar', 'Mostafa Soliman', 'Reda El-Basiony'] as $name) {
            $user = str_replace([' ', '-'], ['.', ''], strtolower($name));
            $staff[] = [$name, $user, 'advisor', 'advising', 'advising_' . str_replace('.', '_', $user)];
        }
        foreach ($staff as [$name, $user, $role, $service, $queue]) {
            run('INSERT INTO staff (full_name,email,password_hash,role,service_key) VALUES (?,?,?,?,?)',
                [$name, "$user@justwait.local", $hash, $role, $service]);
            $advisorId = $role === 'advisor' ? $db->lastInsertId() : null;
            run('INSERT INTO queues (queue_key,service_id,advisor_staff_id)
                 SELECT ?, service_id, ? FROM services WHERE service_key = ?', [$queue, $advisorId, $service]);
        }
    }
    $db->exec('COMMIT');
}
seed();
run("UPDATE tickets SET status='Absent', updated_at=CURRENT_TIMESTAMP
     WHERE queue_date < ? AND status IN ('Waiting','Skipped','Now serving')", [today()]);
