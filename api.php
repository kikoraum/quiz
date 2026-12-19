<?php
// Конструктор тестов и опросов: вся серверная логика. База и таблицы создаются сами при первом запросе.
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']); session_start();
header('Content-Type: application/json; charset=utf-8');
function out($d, $c = 200) { http_response_code($c); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
function fail($m, $c = 400) { out(['error' => $m], $c); }
$pdo = null;
foreach (['MySQL-8.4', 'mysql-8.4.local', '127.0.0.1'] as $h) {   // имя модуля MySQL в Open Server 6
    try { $pdo = new PDO("mysql:host=$h;charset=utf8mb4", 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); break; } catch (Throwable $e) {}
}
if (!$pdo) fail('Нет связи с MySQL: включите модуль MySQL в Open Server', 500);
$pdo->exec('CREATE DATABASE IF NOT EXISTS quiz_builder CHARACTER SET utf8mb4'); $pdo->exec('USE quiz_builder');
$pdo->exec('CREATE TABLE IF NOT EXISTS users(id INT AUTO_INCREMENT PRIMARY KEY, login VARCHAR(50) UNIQUE, pass VARCHAR(255))');
$pdo->exec('CREATE TABLE IF NOT EXISTS forms(id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, title VARCHAR(200), type VARCHAR(10), status VARCHAR(10) DEFAULT \'draft\', duration INT DEFAULT 0, token VARCHAR(16) UNIQUE, questions MEDIUMTEXT)');
$pdo->exec('CREATE TABLE IF NOT EXISTS attempts(id INT AUTO_INCREMENT PRIMARY KEY, form_id INT, code VARCHAR(32) UNIQUE, ends_at INT NULL, done TINYINT DEFAULT 0, score INT DEFAULT 0, max_score INT DEFAULT 0, answers MEDIUMTEXT)');
try { $pdo->exec('ALTER TABLE forms ADD COLUMN partial TINYINT DEFAULT 0'); } catch (Throwable $e) {}   // частичный балл (колонка добавляется один раз)
try { $pdo->exec('ALTER TABLE attempts ADD COLUMN pname VARCHAR(60) NULL'); } catch (Throwable $e) {}
try { $pdo->exec('ALTER TABLE attempts ADD COLUMN fin_at DATETIME NULL'); } catch (Throwable $e) {}
try { $pdo->exec('ALTER TABLE forms ADD COLUMN one_try TINYINT DEFAULT 0'); } catch (Throwable $e) {}
try { $pdo->exec('ALTER TABLE forms ADD COLUMN closes_at INT NULL'); } catch (Throwable $e) {}
try { $pdo->exec('ALTER TABLE forms ADD COLUMN review TINYINT DEFAULT 0'); } catch (Throwable $e) {}
$in = json_decode(file_get_contents('php://input'), true) ?: []; $a = $_GET['a'] ?? '';

function q($sql, $p = []) { global $pdo; $s = $pdo->prepare($sql); $s->execute($p); return $s; }   // подготовленные запросы: защита от SQL-инъекций
function uid() { return $_SESSION['uid'] ?? fail('Войдите в кабинет', 401); }
function own($id) { $f = q('SELECT * FROM forms WHERE id=? AND user_id=?', [(int)$id, uid()])->fetch(); return $f ?: fail('Форма не найдена', 404); } // править и смотреть может только автор
function locked($id) { return q('SELECT COUNT(*) FROM attempts WHERE form_id=? AND done=1', [$id])->fetchColumn() > 0; }
function pubf($t) {
    $f = q('SELECT * FROM forms WHERE token=? AND status<>\'draft\'', [(string)$t])->fetch(); if (!$f) fail('Форма недоступна', 404);
    if ($f['status'] === 'published' && $f['closes_at'] && time() >= (int)$f['closes_at']) $f['status'] = 'closed';   // автозакрытие по дате
    return $f;
}
function mix($arr, $salt) { $l = []; foreach ($arr as $i => $t) $l[] = ['i' => $i, 't' => $t]; usort($l, fn($x, $y) => strcmp(md5($salt . $x['i']), md5($salt . $y['i']))); return $l; }
function pubq($qs, $code) {   // вопросы для участника: БЕЗ ключей, шаги и пары перемешаны (одинаково для одной попытки)
    $o = [];
    foreach ($qs as $k => $q) {
        $r = ['type' => $q['type'], 'text' => $q['text'], 'points' => $q['points']];
        if (in_array($q['type'], ['single', 'multi'], true)) $r['options'] = $q['options'];
        if ($q['type'] === 'order') { $m = mix($q['items'], $code . $k); if (array_column($m, 'i') === range(0, count($m) - 1)) $m = array_reverse($m); $r['items'] = $m; }
        if ($q['type'] === 'match') { $r['left'] = mix(array_column($q['pairs'], 'l'), $code . $k . 'l'); $r['right'] = mix(array_column($q['pairs'], 'r'), $code . $k . 'r'); }
        $o[] = $r;
    }
    return $o;
}
function cleanq($qs, $type) {   // проверка вопросов автора на сервере
    if (!is_array($qs) || !$qs || count($qs) > 30) fail('Добавьте от 1 до 30 вопросов');
    $t = fn($s) => mb_substr(trim((string)$s), 0, 300); $o = [];
    foreach ($qs as $q) {
        if (!is_array($q)) fail('Неверный вопрос');
        $ty = $type === 'survey' ? 'single' : ($q['type'] ?? '');
        $x = ['type' => $ty, 'text' => $t($q['text'] ?? ''), 'note' => $t($q['note'] ?? ''), 'points' => $type === 'survey' ? 1 : max(1, min(100, (int)($q['points'] ?? 1)))];
        if ($x['text'] === '') fail('У каждого вопроса должен быть текст');
        if ($ty === 'single') {
            $op = array_map($t, array_values($q['options'] ?? []));
            if (count($op) < 2 || count($op) > 8 || in_array('', $op, true)) fail('В вопросе нужно от 2 до 8 непустых вариантов');
            $x['options'] = $op; $c = $q['correct'] ?? null;
            if ($type === 'test') { if (!is_int($c) || $c < 0 || $c >= count($op)) fail('Отметьте правильный вариант'); $x['correct'] = $c; }
        } elseif ($ty === 'multi') {   // несколько правильных ответов
            $op = array_map($t, array_values($q['options'] ?? []));
            if (count($op) < 2 || count($op) > 8 || in_array('', $op, true)) fail('В вопросе нужно от 2 до 8 непустых вариантов');
            $c = $q['correct'] ?? null; if (!is_array($c) || !$c) fail('Отметьте хотя бы один правильный вариант');
            $c = array_values(array_unique($c)); foreach ($c as $v) if (!is_int($v) || $v < 0 || $v >= count($op)) fail('Неверный правильный вариант');
            $x['options'] = $op; $x['correct'] = $c;
        } elseif ($ty === 'order') {
            $it = array_map($t, array_values($q['items'] ?? []));
            if (count($it) < 2 || count($it) > 8 || in_array('', $it, true)) fail('Шагов должно быть от 2 до 8, без пустых');
            $x['items'] = $it;
        } elseif ($ty === 'match') {
            $pr = []; foreach (array_values($q['pairs'] ?? []) as $p) $pr[] = ['l' => $t($p['l'] ?? ''), 'r' => $t($p['r'] ?? '')];
            if (count($pr) < 2 || count($pr) > 8) fail('Пар должно быть от 2 до 8');
            foreach ($pr as $p) if ($p['l'] === '' || $p['r'] === '') fail('Заполните все пары');
            $x['pairs'] = $pr;
        } else fail('Неизвестный формат вопроса');
        $o[] = $x;
    }
    return $o;
}
function grade($qs, $an, $type, $part = 0) {   // сервер сам сверяет ответы с ключами; частичного балла нет
    $bad = fn() => fail('Ответы не соответствуют вопросам');
    if (!is_array($an) || count($an) !== count($qs)) $bad();
    $an = array_values($an); $s = 0; $m = 0;
    foreach ($qs as $k => $q) {
        $a = $an[$k]; $m += $q['points'];
        if ($q['type'] === 'single') {
            if ($a === null && $type === 'survey') fail('Ответьте на все вопросы');
            if ($a !== null && (!is_int($a) || $a < 0 || $a >= count($q['options']))) $bad();
            if (isset($q['correct']) && $a === $q['correct']) $s += $q['points'];
        } elseif ($q['type'] === 'multi') {   // верно, только если выбран ровно набор правильных; при частичном балле: (верные − лишние) / число правильных
            if ($type === 'survey' || !is_array($a)) $bad();
            foreach ($a as $v) if (!is_int($v) || $v < 0 || $v >= count($q['options'])) $bad();
            $sel = array_values(array_unique($a)); $key = $q['correct']; sort($sel); sort($key);
            if ($sel === $key) $s += $q['points'];
            elseif ($part) { $hit = count(array_intersect($sel, $key)); $s += intdiv($q['points'] * max(0, $hit - (count($sel) - $hit)), count($key)); }
        } else {
            $n = count($q['type'] === 'order' ? $q['items'] : $q['pairs']);
            if (!is_array($a) || count($a) !== $n) $bad();
            foreach ($a as $v) if (!is_int($v) || $v < -1 || $v >= $n) $bad();
            if (array_values($a) === range(0, $n - 1)) $s += $q['points'];
            elseif ($part) { $ok = 0; foreach (array_values($a) as $i => $v) if ($v === $i) $ok++; $s += intdiv($q['points'] * $ok, $n); }   // частичный балл: доля верных позиций
        }
    }
    return $type === 'test' ? [$s, $m] : [0, 0];
}

function isok($q, $a) {
    if ($q['type'] === 'single') return $a === $q['correct'];
    if ($q['type'] === 'multi') return is_array($a) && !array_diff($a, $q['correct']) && !array_diff($q['correct'], $a);
    $n = count($q['type'] === 'order' ? $q['items'] : $q['pairs']);
    return is_array($a) && array_values($a) === range(0, $n - 1);
}
function review($qs, $an) {   // разбор ответов: раскрывается ТОЛЬКО после принятия ответа и только если автор включил
    $an = is_array($an) ? array_values($an) : []; $o = [];
    foreach ($qs as $k => $q) {
        $r = $q['type'] === 'single' ? $q['options'][$q['correct']]
           : ($q['type'] === 'multi' ? implode('; ', array_map(fn($i) => $q['options'][$i], $q['correct']))
           : ($q['type'] === 'order' ? implode(' → ', $q['items']) : implode('; ', array_map(fn($p) => $p['l'] . ' — ' . $p['r'], $q['pairs']))));
        $o[] = ['t' => $q['text'], 'ok' => isok($q, $an[$k] ?? null), 'right' => $r, 'note' => $q['note'] ?? ''];
    }
    return $o;
}
switch ($a) {
    case 'register': case 'login':
        $l = trim($in['login'] ?? ''); $p = (string)($in['password'] ?? '');
        if ($a === 'register') {
            if (!preg_match('/^[\w.\-]{3,30}$/u', $l) || mb_strlen($p) < 6) fail('Логин 3–30 символов, пароль от 6');
            try { q('INSERT INTO users(login,pass) VALUES(?,?)', [$l, password_hash($p, PASSWORD_DEFAULT)]); } catch (PDOException $e) { fail('Такой логин уже занят'); }
            session_regenerate_id(true); $_SESSION['uid'] = (int)$pdo->lastInsertId();
        } else {
            $u = q('SELECT * FROM users WHERE login=?', [$l])->fetch();
            if (!$u || !password_verify($p, $u['pass'])) fail('Неверный логин или пароль', 401);
            session_regenerate_id(true); $_SESSION['uid'] = (int)$u['id'];
        }
        $_SESSION['login'] = $l; out(['login' => $l]);
    case 'logout': session_destroy(); out(['ok' => 1]);
    case 'me': out(['login' => $_SESSION['login'] ?? null]);
    case 'list':
        out(q('SELECT f.id,f.title,f.type,IF(f.status=\'published\' AND f.closes_at IS NOT NULL AND f.closes_at<=UNIX_TIMESTAMP(),\'closed\',f.status) status,f.closes_at,f.one_try,f.token,f.duration,(SELECT COUNT(*) FROM attempts a WHERE a.form_id=f.id AND a.done=1) cnt FROM forms f WHERE user_id=? ORDER BY id DESC', [uid()])->fetchAll());
    case 'get':
        $f = own($in['id'] ?? 0); $f['questions'] = json_decode($f['questions'], true); $f['locked'] = locked($f['id']); out($f);
    case 'save':
        uid(); $type = ($in['type'] ?? '') === 'survey' ? 'survey' : 'test';
        $title = mb_substr(trim((string)($in['title'] ?? '')), 0, 200); if ($title === '') fail('Введите название');
        $dur = $type === 'test' ? max(0, min(86400, (int)($in['duration'] ?? 0))) : 0;
        $qs = json_encode(cleanq($in['questions'] ?? [], $type), JSON_UNESCAPED_UNICODE); $part = $type === 'test' && !empty($in['partial']) ? 1 : 0;
        $ot = $type === 'test' && !empty($in['one_try']) ? 1 : 0; $rv = $type === 'test' && !empty($in['review']) ? 1 : 0; $cl = !empty($in['closes']) && (int)$in['closes'] > 0 ? (int)$in['closes'] : null;
        if (!empty($in['id'])) {
            $f = own($in['id']);
            if (locked($f['id'])) fail('После первого ответа форму менять нельзя. Создайте копию.', 403);   // защита истории результатов
            q('UPDATE forms SET title=?,type=?,duration=?,questions=?,partial=?,one_try=?,closes_at=?,review=? WHERE id=?', [$title, $type, $dur, $qs, $part, $ot, $cl, $rv, $f['id']]); out(['id' => $f['id']]);
        }
        q('INSERT INTO forms(user_id,title,type,duration,token,questions,partial,one_try,closes_at,review) VALUES(?,?,?,?,?,?,?,?,?,?)', [uid(), $title, $type, $dur, bin2hex(random_bytes(6)), $qs, $part, $ot, $cl, $rv]);
        out(['id' => (int)$pdo->lastInsertId()]);
    case 'status':
        $f = own($in['id'] ?? 0); $s = $in['status'] ?? '';
        if (!in_array($s, ['published', 'closed'], true)) fail('Неверный статус');
        q('UPDATE forms SET status=? WHERE id=?', [$s, $f['id']]); out(['ok' => 1]);
    case 'copy':   // копия без ответов, у исходной формы результаты остаются
        $f = own($in['id'] ?? 0);
        q('INSERT INTO forms(user_id,title,type,duration,token,questions,partial,one_try,review) VALUES(?,?,?,?,?,?,?,?,?)', [uid(), mb_substr($f['title'], 0, 185) . ' (копия)', $f['type'], $f['duration'], bin2hex(random_bytes(6)), $f['questions'], (int)$f['partial'], (int)$f['one_try'], (int)$f['review']]);
        out(['id' => (int)$pdo->lastInsertId()]);
    case 'results':
        $f = own($in['id'] ?? 0); $qs = json_decode($f['questions'], true);
        $rows = q('SELECT score,max_score,answers,pname,fin_at FROM attempts WHERE form_id=? AND done=1 ORDER BY id', [$f['id']])->fetchAll();
        if ($f['type'] === 'survey') {
            $v = []; foreach ($qs as $k => $q) $v[$k] = array_fill(0, count($q['options']), 0);
            foreach ($rows as $r) foreach (array_values(json_decode($r['answers'], true) ?: []) as $k => $x) if (isset($v[$k][$x])) $v[$k][$x]++;
            out(['type' => 'survey', 'count' => count($rows), 'questions' => $qs, 'votes' => $v]);
        }
        $ok = array_fill(0, count($qs), 0);   // сколько участников ответили на каждый вопрос верно
        foreach ($rows as $r) { $an = array_values(json_decode($r['answers'], true) ?: []);
            foreach ($qs as $k => $x) { $v = $an[$k] ?? null;
                $good = $x['type'] === 'single' ? ($v === ($x['correct'] ?? -9)) : ($x['type'] === 'multi' ? (is_array($v) && !array_diff($v, $x['correct']) && !array_diff($x['correct'], $v)) : (is_array($v) && array_values($v) === range(0, count($x['type'] === 'order' ? $x['items'] : $x['pairs']) - 1)));
                if ($good) $ok[$k]++; } }
        out(['type' => 'test', 'count' => count($rows), 'rows' => array_map(fn($r) => ['score' => (int)$r['score'], 'max' => (int)$r['max_score'], 'name' => (string)$r['pname'], 'at' => $r['fin_at'] ? date('d.m H:i', strtotime($r['fin_at'])) : ''], $rows),
             'qs' => array_map(fn($x, $k) => ['text' => $x['text'], 'ok' => $ok[$k]], $qs, array_keys($qs))]);
    case 'pub_get':
        $f = pubf($in['token'] ?? '');
        out(['title' => $f['title'], 'type' => $f['type'], 'status' => $f['status'], 'duration' => (int)$f['duration'], 'once' => (int)$f['one_try'], 'count' => count(json_decode($f['questions'], true))]);
    case 'pub_start':
        $f = pubf($in['token'] ?? ''); if ($f['status'] !== 'published') fail('Приём ответов закрыт', 403);
        $at = !empty($in['code']) ? q('SELECT * FROM attempts WHERE code=? AND form_id=?', [(string)$in['code'], $f['id']])->fetch() : null;
        if ($at && $at['done']) out($f['type'] === 'test' ? ['done' => 1, 'score' => (int)$at['score'], 'max' => (int)$at['max_score'], 'review' => $f['review'] ? review(json_decode($f['questions'], true), json_decode((string)$at['answers'], true)) : null] : ['done' => 1]);
        if (!$at) {   // время окончания сохраняет СЕРВЕР, обновление страницы отсчёт не сбрасывает
            $code = bin2hex(random_bytes(8)); $end = $f['duration'] > 0 ? time() + (int)$f['duration'] : null;
            $nm = mb_substr(trim(str_replace(['<', '>'], '', (string)($in['name'] ?? ''))), 0, 60);
            if ($f['one_try']) {   // ограничение повторного прохождения: одна попытка на имя
                if ($nm === '') fail('Укажите имя: на этом тесте одна попытка на участника');
                if (q('SELECT COUNT(*) FROM attempts WHERE form_id=? AND LOWER(pname)=LOWER(?)', [$f['id'], $nm])->fetchColumn() > 0) fail('Вы уже проходили этот тест', 409);
            }
            q('INSERT INTO attempts(form_id,code,ends_at,pname) VALUES(?,?,?,?)', [$f['id'], $code, $end, $nm]); $at = ['code' => $code, 'ends_at' => $end];
        }
        out(['code' => $at['code'], 'left' => $at['ends_at'] !== null ? max(0, (int)$at['ends_at'] - time()) : null, 'questions' => pubq(json_decode($f['questions'], true), $at['code'])]);
    case 'pub_submit':
        $f = pubf($in['token'] ?? ''); if ($f['status'] !== 'published') fail('Приём ответов закрыт', 403);   // закрытая форма не принимает ответы даже из старой вкладки
        $at = q('SELECT * FROM attempts WHERE code=? AND form_id=?', [(string)($in['code'] ?? ''), $f['id']])->fetch(); if (!$at) fail('Попытка не найдена', 404);
        if ($at['done']) fail('Ответ уже отправлен', 409);
        if ($at['ends_at'] !== null && time() > (int)$at['ends_at']) fail('Время вышло', 403);
        [$s, $m] = grade(json_decode($f['questions'], true), $in['answers'] ?? null, $f['type'], (int)$f['partial']);
        $pn = $f['type'] === 'test' ? mb_substr(trim(str_replace(['<', '>'], '', (string)($in['name'] ?? ''))), 0, 60) : '';   // имя для рейтинга (необязательно)
        if ($pn === '') $pn = (string)($at['pname'] ?? '');
        q('UPDATE attempts SET done=1,score=?,max_score=?,answers=?,pname=?,fin_at=NOW() WHERE id=? AND done=0', [$s, $m, json_encode($in['answers']), $pn, $at['id']]);
        out($f['type'] === 'test' ? ['score' => $s, 'max' => $m, 'review' => $f['review'] ? review(json_decode($f['questions'], true), $in['answers']) : null] : ['ok' => 1]);
    case 'delete':   // удаление формы вместе с ответами (только автор)
        $f = own($in['id'] ?? 0); q('DELETE FROM attempts WHERE form_id=?', [$f['id']]); q('DELETE FROM forms WHERE id=?', [$f['id']]); out(['ok' => 1]);
    case 'export':   // выгрузка результатов в CSV: открывается в Excel
        $f = own($in['id'] ?? $_GET['id'] ?? 0); $qs = json_decode($f['questions'], true);
        $rows = q('SELECT score,max_score,answers FROM attempts WHERE form_id=? AND done=1 ORDER BY id', [$f['id']])->fetchAll();
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="results-' . $f['id'] . '.csv"');
        $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF"); $w = fn($r) => fputcsv($o, $r, ';', '"', '');
        if ($f['type'] === 'test') {
            $w(['Попытка', 'Баллы', 'Максимум', 'Процент']);
            foreach ($rows as $i => $r) $w([$i + 1, $r['score'], $r['max_score'], $r['max_score'] ? round($r['score'] / $r['max_score'] * 100) . '%' : '']);
        } else {
            $v = []; foreach ($qs as $k => $x) $v[$k] = array_fill(0, count($x['options']), 0);
            foreach ($rows as $r) foreach (array_values(json_decode($r['answers'], true) ?: []) as $k => $x) if (isset($v[$k][$x])) $v[$k][$x]++;
            $w(['Вопрос', 'Вариант', 'Голосов']);
            foreach ($qs as $k => $x) foreach ($x['options'] as $i => $op) $w([$x['text'], $op, $v[$k][$i]]);
        }
        exit;
    case 'passwd':   // смена пароля в профиле
        $u = q('SELECT * FROM users WHERE id=?', [uid()])->fetch(); $np = (string)($in['new'] ?? '');
        if (!$u || !password_verify((string)($in['old'] ?? ''), $u['pass'])) fail('Текущий пароль неверный', 403);
        if (mb_strlen($np) < 6) fail('Новый пароль: от 6 символов');
        q('UPDATE users SET pass=? WHERE id=?', [password_hash($np, PASSWORD_DEFAULT), $u['id']]); out(['ok' => 1]);
    default: fail('Неизвестное действие', 404);
}
