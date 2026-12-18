<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');

function send(array $data, int $status = 200): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function body(): array {
    static $data = null;
    if ($data !== null) return $data;
    $raw = file_get_contents('php://input');
    $decoded = json_decode($raw ?: '{}', true);
    $data = is_array($decoded) ? $decoded : [];
    return $data;
}

function userId(): int {
    return (int)($_SESSION['user_id'] ?? 0);
}

function requireUser(): int {
    $id = userId();
    if (!$id) send(['ok' => false, 'error' => 'Сначала войдите в аккаунт.'], 401);
    return $id;
}

function makeToken(): string {
    return bin2hex(random_bytes(10));
}

function cleanQuestions(mixed $value): array {
    if (!is_array($value)) return [];
    $out = [];
    foreach (array_slice($value, 0, 100) as $q) {
        if (!is_array($q)) continue;
        $type = in_array($q['type'] ?? '', ['single', 'text'], true) ? $q['type'] : 'single';
        $question = trim((string)($q['question'] ?? ''));
        if ($question === '') continue;

        if ($type === 'text') {
            $out[] = ['type' => 'text', 'question' => $question];
            continue;
        }

        $options = array_values(array_filter(
            array_map(
                fn($x) => trim((string)$x),
                is_array($q['options'] ?? null) ? $q['options'] : []
            ),
            fn($x) => $x !== ''
        ));
        if (count($options) < 2) continue;

        $correct = max(0, min(count($options) - 1, (int)($q['correct'] ?? 0)));
        $out[] = [
            'type' => 'single',
            'question' => $question,
            'options' => $options,
            'correct' => $correct
        ];
    }
    return $out;
}

function publicQuestions(array $questions): array {
    return array_map(static function ($q) {
        unset($q['correct']);
        return $q;
    }, $questions);
}

try {
    $pdo = db();
    $request = body();
    $action = (string)($_GET['action'] ?? $request['action'] ?? '');

    if ($action === 'register') {
        $name = trim((string)($request['name'] ?? ''));
        $email = strtolower(trim((string)($request['email'] ?? '')));
        $pass = (string)($request['password'] ?? '');

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pass) < 6) {
            send(['ok' => false, 'error' => 'Укажите имя, корректную почту и пароль от 6 символов.'], 422);
        }

        try {
            $st = $pdo->prepare('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)');
            $st->execute([$name, $email, password_hash($pass, PASSWORD_DEFAULT)]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                send(['ok' => false, 'error' => 'Эта почта уже зарегистрирована.'], 409);
            }
            error_log('[CASE5 REGISTER] ' . $e);
            throw $e;
        }

        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$pdo->lastInsertId();
        send(['ok' => true, 'user' => ['id' => userId(), 'name' => $name, 'email' => $email]]);
    }

    if ($action === 'login') {
        $st = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
        $st->execute([strtolower(trim((string)($request['email'] ?? '')))]);
        $u = $st->fetch();

        if (!$u || !password_verify((string)($request['password'] ?? ''), (string)$u['password_hash'])) {
            send(['ok' => false, 'error' => 'Неверная почта или пароль.'], 401);
        }

        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$u['id'];
        send(['ok' => true, 'user' => ['id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email']]]);
    }

    if ($action === 'logout') {
        $_SESSION = [];
        session_destroy();
        send(['ok' => true]);
    }

    if ($action === 'me') {
        if (!userId()) send(['ok' => true, 'user' => null]);
        $st = $pdo->prepare('SELECT id, name, email FROM users WHERE id = ?');
        $st->execute([userId()]);
        send(['ok' => true, 'user' => $st->fetch() ?: null]);
    }

    if ($action === 'list') {
        $uid = requireUser();
        $st = $pdo->prepare(
            'SELECT f.id, f.title, f.description, f.status, f.token, f.created_at,
             (SELECT COUNT(*) FROM attempts a WHERE a.form_id = f.id) AS attempts
             FROM forms f WHERE f.user_id = ? ORDER BY f.updated_at DESC'
        );
        $st->execute([$uid]);
        send(['ok' => true, 'forms' => $st->fetchAll()]);
    }

    if ($action === 'save') {
        $uid = requireUser();
        $title = trim((string)($request['title'] ?? 'Без названия'));
        $description = trim((string)($request['description'] ?? ''));
        $questions = cleanQuestions($request['questions'] ?? []);

        if ($title === '') send(['ok' => false, 'error' => 'Введите название.'], 422);
        if (!$questions) send(['ok' => false, 'error' => 'Добавьте хотя бы один корректный вопрос.'], 422);

        $json = json_encode($questions, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $id = (int)($request['id'] ?? 0);

        if ($id > 0) {
            $st = $pdo->prepare('UPDATE forms SET title = ?, description = ?, questions = ? WHERE id = ? AND user_id = ?');
            $st->execute([$title, $description, $json, $id, $uid]);
            if ($st->rowCount() === 0) {
                $ck = $pdo->prepare('SELECT id FROM forms WHERE id = ? AND user_id = ?');
                $ck->execute([$id, $uid]);
                if (!$ck->fetch()) send(['ok' => false, 'error' => 'Тест не найден.'], 404);
            }
        } else {
            $st = $pdo->prepare('INSERT INTO forms (user_id, title, description, token, questions) VALUES (?, ?, ?, ?, ?)');
            $st->execute([$uid, $title, $description, makeToken(), $json]);
            $id = (int)$pdo->lastInsertId();
        }
        send(['ok' => true, 'id' => $id]);
    }

    if ($action === 'get') {
        $uid = requireUser();
        $id = (int)($_GET['id'] ?? 0);
        $st = $pdo->prepare('SELECT * FROM forms WHERE id = ? AND user_id = ?');
        $st->execute([$id, $uid]);
        $f = $st->fetch();
        if (!$f) send(['ok' => false, 'error' => 'Тест не найден.'], 404);
        $f['questions'] = json_decode((string)$f['questions'], true) ?: [];
        send(['ok' => true, 'form' => $f]);
    }

    if ($action === 'publish') {
        $uid = requireUser();
        $st = $pdo->prepare("UPDATE forms SET status = 'published' WHERE id = ? AND user_id = ?");
        $st->execute([(int)($request['id'] ?? 0), $uid]);
        send(['ok' => true]);
    }

    if ($action === 'delete') {
        $uid = requireUser();
        $st = $pdo->prepare('DELETE FROM forms WHERE id = ? AND user_id = ?');
        $st->execute([(int)($request['id'] ?? 0), $uid]);
        send(['ok' => true]);
    }

    if ($action === 'public') {
        $token = (string)($_GET['token'] ?? '');
        $st = $pdo->prepare("SELECT id, title, description, questions FROM forms WHERE token = ? AND status = 'published'");
        $st->execute([$token]);
        $f = $st->fetch();
        if (!$f) send(['ok' => false, 'error' => 'Опрос не найден или ещё не опубликован.'], 404);
        $f['questions'] = publicQuestions(json_decode((string)$f['questions'], true) ?: []);
        send(['ok' => true, 'form' => $f]);
    }

    if ($action === 'submit') {
        $token = (string)($request['token'] ?? '');
        $st = $pdo->prepare("SELECT id, questions FROM forms WHERE token = ? AND status = 'published'");
        $st->execute([$token]);
        $f = $st->fetch();
        if (!$f) send(['ok' => false, 'error' => 'Опрос недоступен.'], 404);

        $qs = json_decode((string)$f['questions'], true) ?: [];
        $answers = is_array($request['answers'] ?? null) ? $request['answers'] : [];
        $score = 0;
        $max = 0;

        foreach ($qs as $i => $q) {
            if (($q['type'] ?? '') === 'single') {
                $max++;
                if (isset($answers[$i]) && (int)$answers[$i] === (int)$q['correct']) $score++;
            }
        }

        $st = $pdo->prepare('INSERT INTO attempts (form_id, participant, answers, score, max_score) VALUES (?, ?, ?, ?, ?)');
        $st->execute([
            (int)$f['id'],
            trim((string)($request['participant'] ?? '')),
            json_encode($answers, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $score,
            $max
        ]);
        send(['ok' => true, 'score' => $score, 'max_score' => $max]);
    }

    if ($action === 'results') {
        $uid = requireUser();
        $id = (int)($_GET['id'] ?? 0);
        $ck = $pdo->prepare('SELECT id, title FROM forms WHERE id = ? AND user_id = ?');
        $ck->execute([$id, $uid]);
        $form = $ck->fetch();
        if (!$form) send(['ok' => false, 'error' => 'Тест не найден.'], 404);

        $st = $pdo->prepare('SELECT id, participant, score, max_score, created_at FROM attempts WHERE form_id = ? ORDER BY created_at DESC');
        $st->execute([$id]);
        send(['ok' => true, 'form' => $form, 'attempts' => $st->fetchAll()]);
    }

    send(['ok' => false, 'error' => 'Неизвестное действие API.'], 400);

} catch (Throwable $e) {
    error_log('[CASE5 API] ' . $e);
    send(['ok' => false, 'error' => 'Ошибка сервера. Подробности записаны в журнал PHP.'], 500);
}
