<?php
/**
 * admin/entertainment_api.php
 * Unified JSON API for Graphicafix Entertainment Hub:
 * - Bubble Shooter score submission & leaderboard
 * - Connect Four real-time 1v1 multiplayer rooms, moves, rematch & rankings
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/entertainment_schema.php';

function entJson(array $payload, int $statusCode = 200): void {
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ── 1. Authentication & RBAC ──────────────────────────────────────────────────
if (empty($_SESSION['username'])) {
    entJson(['ok' => false, 'message' => 'Authentication required.'], 401);
}

if (!$conn || !($conn instanceof mysqli)) {
    entJson(['ok' => false, 'message' => 'Database connection unavailable.'], 500);
}

$sessionUsername = (string)$_SESSION['username'];
$userId          = (int)($_SESSION['user_id'] ?? 0);
$role            = strtolower(trim((string)($_SESSION['role'] ?? '')));
$displayName     = trim((string)($_SESSION['name'] ?? $sessionUsername));

$uStmt = $conn->prepare("SELECT * FROM users WHERE username = ? LIMIT 1");
if ($uStmt) {
    $uStmt->bind_param('s', $sessionUsername);
    $uStmt->execute();
    $uRow = $uStmt->get_result()->fetch_assoc();
    $uStmt->close();

    if (!$uRow || strtolower(trim((string)($uRow['status'] ?? 'active'))) !== 'active') {
        entJson(['ok' => false, 'message' => 'Account inactive or unavailable.'], 403);
    }
    $userId      = (int)$uRow['user_id'];
    $role        = strtolower(trim((string)$uRow['role']));
    $displayName = trim((string)(($uRow['name'] ?? '') ?: $uRow['username']));
    $_SESSION['user_id'] = $userId;
    $_SESSION['role']    = $role;
    $_SESSION['name']    = $displayName;

    if (function_exists('gfx_set_current_user_permissions')) {
        gfx_set_current_user_permissions($userId, $role, $uRow['module_overrides'] ?? null);
    }
}

$isBlockedRole = in_array($role, ['student', 'client', 'client_sub', 'vendor', ''], true);
if ($isBlockedRole || (function_exists('gfx_has_module_access') && !gfx_has_module_access($role, 'entertainment'))) {
    entJson(['ok' => false, 'message' => 'Access denied for Entertainment Hub.'], 403);
}

$csrfToken = function_exists('gfx_csrf_token') ? gfx_csrf_token() : (string)($_SESSION['csrf_token'] ?? '');
if ($csrfToken === '') {
    $csrfToken = bin2hex(random_bytes(32));
    $_SESSION['csrf_token'] = $csrfToken;
}

// Release PHP file session lock immediately so polling never blocks navigation
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

ensure_entertainment_schema($conn);

// Parse JSON or form input
$jsonBody = [];
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && stripos($contentType, 'application/json') !== false) {
    $decoded = json_decode(file_get_contents('php://input') ?: '{}', true);
    if (is_array($decoded)) {
        $jsonBody = $decoded;
    }
}
$input  = array_merge($_GET, $_POST, $jsonBody);
$action = trim((string)($input['action'] ?? ''));

// CSRF enforcement on POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($input['csrf_token'] ?? '');
    if (!is_string($provided) || !hash_equals($csrfToken, $provided)) {
        entJson(['ok' => false, 'message' => 'Invalid or expired security token. Please refresh the page.'], 403);
    }
}

// ── Helpers ───────────────────────────────────────────────────────────────────

function c4EmptyBoard(): array {
    return array_fill(0, 6, array_fill(0, 7, 0));
}

function c4GenerateRoomCode(mysqli $conn): string {
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($attempt = 0; $attempt < 15; $attempt++) {
        $code = '';
        for ($i = 0; $i < 4; $i++) {
            $code .= $chars[random_int(0, strlen($chars) - 1)];
        }
        $chk = $conn->prepare("SELECT id FROM game_matches WHERE room_code = ? LIMIT 1");
        $chk->bind_param('s', $code);
        $chk->execute();
        $exists = $chk->get_result()->num_rows > 0;
        $chk->close();
        if (!$exists) {
            return $code;
        }
    }
    return strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
}

function c4CheckWin(array $board, int $row, int $col, int $player): ?array {
    $dirs = [[0, 1], [1, 0], [1, 1], [1, -1]];
    foreach ($dirs as [$dr, $dc]) {
        $cells = [[$row, $col]];
        for ($step = 1; $step < 4; $step++) {
            $r = $row + $dr * $step;
            $c = $col + $dc * $step;
            if ($r >= 0 && $r < 6 && $c >= 0 && $c < 7 && (int)$board[$r][$c] === $player) {
                $cells[] = [$r, $c];
            } else {
                break;
            }
        }
        for ($step = 1; $step < 4; $step++) {
            $r = $row - $dr * $step;
            $c = $col - $dc * $step;
            if ($r >= 0 && $r < 6 && $c >= 0 && $c < 7 && (int)$board[$r][$c] === $player) {
                $cells[] = [$r, $c];
            } else {
                break;
            }
        }
        if (count($cells) >= 4) {
            return $cells;
        }
    }
    return null;
}

function c4RecordMatchStats(mysqli $conn, array $match, int $winnerSlot): void {
    $hostId   = (int)$match['host_user_id'];
    $guestId  = (int)($match['guest_user_id'] ?? 0);
    if ($hostId <= 0 || $guestId <= 0) {
        return;
    }

    $players = [
        1 => ['id' => $hostId,  'username' => (string)$match['host_username'],  'name' => (string)$match['host_name']],
        2 => ['id' => $guestId, 'username' => (string)$match['guest_username'], 'name' => (string)$match['guest_name']],
    ];

    foreach ($players as $slot => $p) {
        $isWin  = ($winnerSlot === $slot);
        $isDraw = ($winnerSlot === 0);
        $isLoss = ($winnerSlot !== 0 && $winnerSlot !== $slot);

        $sel = $conn->prepare("SELECT wins, losses, draws, win_streak, best_streak, rating FROM game_mp_stats WHERE user_id = ? AND game = 'connect_four' LIMIT 1");
        $sel->bind_param('i', $p['id']);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();

        $wins       = (int)($row['wins'] ?? 0) + ($isWin ? 1 : 0);
        $losses     = (int)($row['losses'] ?? 0) + ($isLoss ? 1 : 0);
        $draws      = (int)($row['draws'] ?? 0) + ($isDraw ? 1 : 0);
        $streak     = $isWin ? ((int)($row['win_streak'] ?? 0) + 1) : 0;
        $bestStreak = max((int)($row['best_streak'] ?? 0), $streak);
        $rating     = (int)($row['rating'] ?? 1000);
        if ($isWin) {
            $rating += 25;
        } elseif ($isLoss) {
            $rating = max(100, $rating - 15);
        } elseif ($isDraw) {
            $rating += 5;
        }

        if ($row) {
            $upd = $conn->prepare("UPDATE game_mp_stats SET username = ?, display_name = ?, wins = ?, losses = ?, draws = ?, win_streak = ?, best_streak = ?, rating = ? WHERE user_id = ? AND game = 'connect_four'");
            $upd->bind_param('ssiiiiiii', $p['username'], $p['name'], $wins, $losses, $draws, $streak, $bestStreak, $rating, $p['id']);
            $upd->execute();
            $upd->close();
        } else {
            $ins = $conn->prepare("INSERT INTO game_mp_stats (user_id, username, display_name, game, wins, losses, draws, win_streak, best_streak, rating) VALUES (?, ?, ?, 'connect_four', ?, ?, ?, ?, ?, ?)");
            $ins->bind_param('issiiiiii', $p['id'], $p['username'], $p['name'], $wins, $losses, $draws, $streak, $bestStreak, $rating);
            $ins->execute();
            $ins->close();
        }
    }
}

const C4_TURN_SECONDS = 30;

function c4TouchSpectator(mysqli $conn, int $matchId, int $userId, string $username, string $displayName): void {
    $st = $conn->prepare("INSERT INTO game_match_spectators (match_id, user_id, username, display_name, seen_at)
                          VALUES (?, ?, ?, ?, NOW())
                          ON DUPLICATE KEY UPDATE username = VALUES(username), display_name = VALUES(display_name), seen_at = NOW()");
    if ($st) {
        $st->bind_param('iiss', $matchId, $userId, $username, $displayName);
        $st->execute();
        $st->close();
    }
}

function c4RemoveSpectator(mysqli $conn, int $matchId, int $userId): void {
    $st = $conn->prepare("DELETE FROM game_match_spectators WHERE match_id = ? AND user_id = ?");
    if ($st) {
        $st->bind_param('ii', $matchId, $userId);
        $st->execute();
        $st->close();
    }
}

function c4GetSpectators(mysqli $conn, int $matchId): array {
    $names = [];
    $st = $conn->prepare("SELECT display_name, username FROM game_match_spectators
                          WHERE match_id = ? AND seen_at >= (NOW() - INTERVAL 18 SECOND)
                          ORDER BY seen_at DESC LIMIT 20");
    if ($st) {
        $st->bind_param('i', $matchId);
        $st->execute();
        $res = $st->get_result();
        while ($r = $res->fetch_assoc()) {
            $names[] = (string)($r['display_name'] ?: $r['username']);
        }
        $st->close();
    }
    return $names;
}

function c4ExecuteMove(mysqli $conn, array $row, int $playerSlot, int $col, bool $isAuto = false): ?array {
    $board = json_decode((string)$row['board_json'], true);
    if (!is_array($board) || count($board) !== 6) {
        $board = c4EmptyBoard();
    }

    $dropRow = -1;
    for ($r = 5; $r >= 0; $r--) {
        if ((int)$board[$r][$col] === 0) {
            $dropRow = $r;
            break;
        }
    }
    if ($dropRow === -1) {
        return null;
    }

    $board[$dropRow][$col] = $playerSlot;
    $prevMoveCount = (int)$row['move_count'];
    $newMoveCount  = $prevMoveCount + 1;

    $winCells  = c4CheckWin($board, $dropRow, $col, $playerSlot);
    $newStatus = 'playing';
    $winner    = null;
    $winJson   = null;
    $nextTurn  = ($playerSlot === 1) ? 2 : 1;

    if ($winCells !== null) {
        $newStatus = 'finished';
        $winner    = $playerSlot;
        $winJson   = json_encode($winCells);
    } elseif ($newMoveCount >= 42) {
        $newStatus = 'finished';
        $winner    = 0;
    }

    $boardJson = json_encode($board);
    $autoFlag  = $isAuto ? 1 : 0;
    $matchId   = (int)$row['id'];
    $seenSql   = $isAuto ? '' : (($playerSlot === 1) ? ', host_seen_at = NOW()' : ', guest_seen_at = NOW()');

    $upd = $conn->prepare("UPDATE game_matches
                           SET board_json = ?, current_turn = ?, move_count = ?, last_move_row = ?, last_move_col = ?,
                               last_move_auto = ?, winning_cells_json = ?, status = ?, winner = ?, turn_started_at = NOW(){$seenSql}
                           WHERE id = ? AND status = 'playing' AND current_turn = ? AND move_count = ?");
    $upd->bind_param('siiiiissiiii', $boardJson, $nextTurn, $newMoveCount, $dropRow, $col, $autoFlag, $winJson, $newStatus, $winner, $matchId, $playerSlot, $prevMoveCount);
    $upd->execute();
    $affected = $upd->affected_rows;
    $upd->close();

    if ($affected <= 0) {
        return null;
    }

    if ($newStatus === 'finished') {
        c4RecordMatchStats($conn, $row, (int)$winner);
    }

    $re = $conn->prepare("SELECT * FROM game_matches WHERE id = ? LIMIT 1");
    $re->bind_param('i', $matchId);
    $re->execute();
    $updated = $re->get_result()->fetch_assoc();
    $re->close();
    return $updated ?: null;
}

function c4MaybeAutoDrop(mysqli $conn, array $row): array {
    if (($row['status'] ?? '') !== 'playing') {
        return $row;
    }
    $turnStartStr = $row['turn_started_at'] ?? $row['updated_at'] ?? null;
    if (!$turnStartStr) {
        return $row;
    }
    $elapsed = time() - strtotime((string)$turnStartStr);
    if ($elapsed < C4_TURN_SECONDS) {
        return $row;
    }

    $board = json_decode((string)$row['board_json'], true);
    if (!is_array($board) || count($board) !== 6) {
        $board = c4EmptyBoard();
    }
    $validCols = [];
    for ($c = 0; $c < 7; $c++) {
        if ((int)$board[0][$c] === 0) {
            $validCols[] = $c;
        }
    }
    if (empty($validCols)) {
        return $row;
    }

    $randCol = $validCols[random_int(0, count($validCols) - 1)];
    $updated = c4ExecuteMove($conn, $row, (int)$row['current_turn'], $randCol, true);
    if ($updated) {
        return $updated;
    }

    // Another concurrent poller may have already performed the auto-drop — re-read latest row
    $matchId = (int)$row['id'];
    $re = $conn->prepare("SELECT * FROM game_matches WHERE id = ? LIMIT 1");
    $re->bind_param('i', $matchId);
    $re->execute();
    $fresh = $re->get_result()->fetch_assoc();
    $re->close();
    return $fresh ?: $row;
}

function c4FormatMatch(array $row, int $viewerId, ?mysqli $conn = null): array {
    $board = json_decode((string)$row['board_json'], true);
    if (!is_array($board) || count($board) !== 6) {
        $board = c4EmptyBoard();
    }
    $winningCells = $row['winning_cells_json'] ? json_decode((string)$row['winning_cells_json'], true) : [];
    $mySlot = 0;
    if ((int)$row['host_user_id'] === $viewerId) {
        $mySlot = 1;
    } elseif (!empty($row['guest_user_id']) && (int)$row['guest_user_id'] === $viewerId) {
        $mySlot = 2;
    }

    $now = time();
    $hostSeen  = !empty($row['host_seen_at'])  ? strtotime((string)$row['host_seen_at'])  : 0;
    $guestSeen = !empty($row['guest_seen_at']) ? strtotime((string)$row['guest_seen_at']) : 0;

    $turnRemaining = null;
    if ($row['status'] === 'playing') {
        $turnStartTs = !empty($row['turn_started_at'])
            ? strtotime((string)$row['turn_started_at'])
            : (!empty($row['updated_at']) ? strtotime((string)$row['updated_at']) : $now);
        $turnRemaining = max(0, C4_TURN_SECONDS - max(0, $now - $turnStartTs));
    }

    $spectators = ($conn && empty($row['is_private'])) ? c4GetSpectators($conn, (int)$row['id']) : [];

    $reaction = null;
    if (!empty($row['last_reaction_id']) && !empty($row['last_reaction_emoji'])) {
        $reactTs = !empty($row['last_reaction_at']) ? strtotime((string)$row['last_reaction_at']) : 0;
        $reaction = [
            'id'          => (int)$row['last_reaction_id'],
            'slot'        => (int)$row['last_reaction_slot'],
            'emoji'       => (string)$row['last_reaction_emoji'],
            'age_seconds' => $reactTs > 0 ? max(0, $now - $reactTs) : 0,
        ];
    }

    return [
        'id'               => (int)$row['id'],
        'room_code'        => (string)$row['room_code'],
        'is_private'       => !empty($row['is_private']),
        'status'           => (string)$row['status'],
        'my_slot'          => $mySlot,
        'is_spectator'     => ($mySlot === 0),
        'host'             => [
            'user_id'  => (int)$row['host_user_id'],
            'username' => (string)$row['host_username'],
            'name'     => (string)$row['host_name'],
            'online'   => ($now - $hostSeen) <= 15,
        ],
        'guest'            => !empty($row['guest_user_id']) ? [
            'user_id'  => (int)$row['guest_user_id'],
            'username' => (string)$row['guest_username'],
            'name'     => (string)$row['guest_name'],
            'online'   => ($now - $guestSeen) <= 15,
        ] : null,
        'board'            => $board,
        'current_turn'     => (int)$row['current_turn'],
        'move_count'       => (int)$row['move_count'],
        'last_move'        => ($row['last_move_row'] !== null && $row['last_move_col'] !== null)
            ? ['row' => (int)$row['last_move_row'], 'col' => (int)$row['last_move_col']]
            : null,
        'last_move_auto'   => !empty($row['last_move_auto']),
        'turn_limit'       => C4_TURN_SECONDS,
        'turn_remaining'   => $turnRemaining,
        'spectators_count' => count($spectators),
        'spectators'       => array_slice($spectators, 0, 6),
        'winner'           => $row['winner'] !== null ? (int)$row['winner'] : null,
        'winning_cells'    => is_array($winningCells) ? $winningCells : [],
        'rematch_host'     => (bool)$row['rematch_host'],
        'rematch_guest'    => (bool)$row['rematch_guest'],
        'last_reaction'    => $reaction,
        'updated_at'       => (string)$row['updated_at'],
    ];
}

function fetchLeaderboards(mysqli $conn, int $userId): array {
    // Bubble Shooter top 10
    $bubbleTop = [];
    $res = $conn->query("SELECT username, score, played_at FROM game_scores WHERE game = 'bubble_shooter' ORDER BY score DESC, played_at DESC LIMIT 10");
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $bubbleTop[] = [
                'username' => (string)$r['username'],
                'score'    => (int)$r['score'],
                'date'     => date('M d', strtotime((string)$r['played_at'])),
            ];
        }
    }

    $bubblePlays = 0;
    $pRes = $conn->query("SELECT COUNT(*) AS c FROM game_scores WHERE game = 'bubble_shooter'");
    if ($pRes && ($pr = $pRes->fetch_assoc())) {
        $bubblePlays = (int)$pr['c'];
    }

    $myBubbleBest = 0;
    $bStmt = $conn->prepare("SELECT MAX(score) AS s FROM game_scores WHERE game = 'bubble_shooter' AND user_id = ?");
    if ($bStmt) {
        $bStmt->bind_param('i', $userId);
        $bStmt->execute();
        $myBubbleBest = (int)($bStmt->get_result()->fetch_assoc()['s'] ?? 0);
        $bStmt->close();
    }

    // Connect Four top 10
    $c4Top = [];
    $cRes = $conn->query("SELECT username, display_name, wins, losses, draws, win_streak, best_streak, rating FROM game_mp_stats WHERE game = 'connect_four' ORDER BY rating DESC, wins DESC, best_streak DESC LIMIT 10");
    if ($cRes) {
        while ($r = $cRes->fetch_assoc()) {
            $c4Top[] = [
                'username'    => (string)$r['username'],
                'name'        => (string)$r['display_name'],
                'wins'        => (int)$r['wins'],
                'losses'      => (int)$r['losses'],
                'draws'       => (int)$r['draws'],
                'win_streak'  => (int)$r['win_streak'],
                'best_streak' => (int)$r['best_streak'],
                'rating'      => (int)$r['rating'],
            ];
        }
    }

    $c4Matches = 0;
    $mRes = $conn->query("SELECT COUNT(*) AS c FROM game_matches WHERE game = 'connect_four' AND status = 'finished'");
    if ($mRes && ($mr = $mRes->fetch_assoc())) {
        $c4Matches = (int)$mr['c'];
    }

    $myC4 = ['wins' => 0, 'losses' => 0, 'draws' => 0, 'rating' => 1000, 'best_streak' => 0];
    $cStmt = $conn->prepare("SELECT wins, losses, draws, rating, best_streak FROM game_mp_stats WHERE game = 'connect_four' AND user_id = ? LIMIT 1");
    if ($cStmt) {
        $cStmt->bind_param('i', $userId);
        $cStmt->execute();
        if ($cr = $cStmt->get_result()->fetch_assoc()) {
            $myC4 = [
                'wins'        => (int)$cr['wins'],
                'losses'      => (int)$cr['losses'],
                'draws'       => (int)$cr['draws'],
                'rating'      => (int)$cr['rating'],
                'best_streak' => (int)$cr['best_streak'],
            ];
        }
        $cStmt->close();
    }

    return [
        'bubble_top'     => $bubbleTop,
        'bubble_plays'   => $bubblePlays,
        'my_bubble_best' => $myBubbleBest,
        'c4_top'         => $c4Top,
        'c4_matches'     => $c4Matches,
        'my_c4'          => $myC4,
    ];
}

function cleanupStaleMatches(mysqli $conn): void {
    // Expire unattended waiting rooms after 20 minutes
    @$conn->query("UPDATE game_matches SET status = 'abandoned' WHERE status = 'waiting' AND updated_at < (NOW() - INTERVAL 20 MINUTE)");
    // Expire frozen playing rooms after 45 minutes of inactivity
    @$conn->query("UPDATE game_matches SET status = 'abandoned' WHERE status = 'playing' AND updated_at < (NOW() - INTERVAL 45 MINUTE)");
}

// ── Route Actions ─────────────────────────────────────────────────────────────

switch ($action) {
    case 'save_bubble_score': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            entJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $score = (int)($input['score'] ?? 0);
        if ($score <= 0 || $score > 5000000) {
            entJson(['ok' => false, 'message' => 'Invalid score value.'], 400);
        }

        $ins = $conn->prepare("INSERT INTO game_scores (user_id, username, game, score) VALUES (?, ?, 'bubble_shooter', ?)");
        $ins->bind_param('isi', $userId, $sessionUsername, $score);
        $ins->execute();
        $ins->close();

        $rStmt = $conn->prepare("SELECT COUNT(*) + 1 AS r FROM game_scores WHERE game = 'bubble_shooter' AND score > ?");
        $rStmt->bind_param('i', $score);
        $rStmt->execute();
        $rank = (int)($rStmt->get_result()->fetch_assoc()['r'] ?? 1);
        $rStmt->close();

        $lb = fetchLeaderboards($conn, $userId);
        entJson([
            'ok'           => true,
            'rank'         => $rank,
            'best'         => $lb['my_bubble_best'],
            'leaderboards' => $lb,
        ]);
        break;
    }

    case 'get_leaderboards': {
        entJson([
            'ok'           => true,
            'leaderboards' => fetchLeaderboards($conn, $userId),
        ]);
        break;
    }

    case 'lobby_list': {
        cleanupStaleMatches($conn);

        // Open waiting rooms (public rooms + current user's own private waiting room)
        $rooms = [];
        $rStmt = $conn->prepare("SELECT id, room_code, is_private, host_user_id, host_username, host_name, created_at, host_seen_at
                                 FROM game_matches
                                 WHERE game = 'connect_four' AND status = 'waiting'
                                   AND (is_private = 0 OR host_user_id = ?)
                                 ORDER BY created_at DESC LIMIT 15");
        if ($rStmt) {
            $rStmt->bind_param('i', $userId);
            $rStmt->execute();
            $rRes = $rStmt->get_result();
            while ($r = $rRes->fetch_assoc()) {
                $rooms[] = [
                    'id'            => (int)$r['id'],
                    'room_code'     => (string)$r['room_code'],
                    'is_private'    => !empty($r['is_private']),
                    'host_user_id'  => (int)$r['host_user_id'],
                    'host_username' => (string)$r['host_username'],
                    'host_name'     => (string)$r['host_name'],
                    'is_mine'       => ((int)$r['host_user_id'] === $userId),
                    'age_seconds'   => max(0, time() - strtotime((string)$r['created_at'])),
                ];
            }
            $rStmt->close();
        }

        // Public live matches in progress (private matches are hidden from spectating)
        $liveMatches = [];
        $lRes = $conn->query("SELECT m.id, m.room_code, m.host_user_id, m.host_name, m.guest_user_id, m.guest_name, m.move_count, m.updated_at,
                                     (SELECT COUNT(*) FROM game_match_spectators s WHERE s.match_id = m.id AND s.seen_at >= (NOW() - INTERVAL 18 SECOND)) AS spec_count
                              FROM game_matches m
                              WHERE m.game = 'connect_four' AND m.status = 'playing' AND m.is_private = 0
                              ORDER BY m.updated_at DESC LIMIT 12");
        if ($lRes) {
            while ($lm = $lRes->fetch_assoc()) {
                $liveMatches[] = [
                    'id'               => (int)$lm['id'],
                    'room_code'        => (string)$lm['room_code'],
                    'host_name'        => (string)$lm['host_name'],
                    'guest_name'       => (string)($lm['guest_name'] ?: 'Guest'),
                    'move_count'       => (int)$lm['move_count'],
                    'spectators_count' => (int)$lm['spec_count'],
                    'is_participant'   => ((int)$lm['host_user_id'] === $userId || (int)$lm['guest_user_id'] === $userId),
                ];
            }
        }

        // Check if current user already has an active waiting/playing match
        $activeMatch = null;
        $aStmt = $conn->prepare("SELECT * FROM game_matches
                                 WHERE game = 'connect_four'
                                   AND status IN ('waiting', 'playing')
                                   AND (host_user_id = ? OR guest_user_id = ?)
                                 ORDER BY updated_at DESC LIMIT 1");
        if ($aStmt) {
            $aStmt->bind_param('ii', $userId, $userId);
            $aStmt->execute();
            if ($row = $aStmt->get_result()->fetch_assoc()) {
                $activeMatch = c4FormatMatch($row, $userId, $conn);
            }
            $aStmt->close();
        }

        entJson([
            'ok'           => true,
            'rooms'        => $rooms,
            'live_matches' => $liveMatches,
            'active_match' => $activeMatch,
        ]);
        break;
    }

    case 'create_room': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            entJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        cleanupStaleMatches($conn);

        // Close any previous waiting room created by this user so lobby stays tidy
        $clr = $conn->prepare("UPDATE game_matches SET status = 'abandoned' WHERE host_user_id = ? AND status = 'waiting'");
        $clr->bind_param('i', $userId);
        $clr->execute();
        $clr->close();

        $code      = c4GenerateRoomCode($conn);
        $board     = json_encode(c4EmptyBoard());
        $isPrivate = !empty($input['is_private']) ? 1 : 0;

        $ins = $conn->prepare("INSERT INTO game_matches (room_code, game, is_private, host_user_id, host_username, host_name, board_json, starter_slot, current_turn, status, host_seen_at)
                               VALUES (?, 'connect_four', ?, ?, ?, ?, ?, 1, 1, 'waiting', NOW())");
        $ins->bind_param('siisss', $code, $isPrivate, $userId, $sessionUsername, $displayName, $board);
        if (!$ins->execute()) {
            $ins->close();
            entJson(['ok' => false, 'message' => 'Could not create room.'], 500);
        }
        $matchId = (int)$ins->insert_id;
        $ins->close();

        $sel = $conn->prepare("SELECT * FROM game_matches WHERE id = ? LIMIT 1");
        $sel->bind_param('i', $matchId);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();

        entJson(['ok' => true, 'match' => c4FormatMatch($row, $userId)]);
        break;
    }

    case 'join_room': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            entJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        cleanupStaleMatches($conn);

        $matchId  = (int)($input['match_id'] ?? 0);
        $roomCode = strtoupper(trim((string)($input['room_code'] ?? '')));

        if ($matchId > 0) {
            $sel = $conn->prepare("SELECT * FROM game_matches WHERE id = ? AND game = 'connect_four' LIMIT 1");
            $sel->bind_param('i', $matchId);
        } elseif ($roomCode !== '') {
            $sel = $conn->prepare("SELECT * FROM game_matches WHERE room_code = ? AND game = 'connect_four' LIMIT 1");
            $sel->bind_param('s', $roomCode);
        } else {
            entJson(['ok' => false, 'message' => 'Provide a room code or choose an open room.'], 400);
        }

        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();

        if (!$row) {
            entJson(['ok' => false, 'message' => 'Room not found. Double-check the code.'], 404);
        }

        // Already a participant? Just return current state!
        if ((int)$row['host_user_id'] === $userId || (int)($row['guest_user_id'] ?? 0) === $userId) {
            if ($row['status'] === 'abandoned') {
                entJson(['ok' => false, 'message' => 'This room has expired.'], 410);
            }
            entJson(['ok' => true, 'match' => c4FormatMatch($row, $userId)]);
        }

        if ($row['status'] === 'playing') {
            if (!empty($row['is_private'])) {
                entJson(['ok' => false, 'message' => 'This private match is already in progress.'], 403);
            }
            entJson(['ok' => false, 'can_spectate' => true, 'match_id' => (int)$row['id'], 'message' => 'Match is already in progress.'], 409);
        }
        if ($row['status'] !== 'waiting') {
            entJson(['ok' => false, 'message' => 'Room is closed or expired.'], 409);
        }
        if (!empty($row['is_private']) && !hash_equals(strtoupper((string)$row['room_code']), $roomCode)) {
            entJson(['ok' => false, 'message' => 'Enter the valid room code to join this private room.'], 403);
        }

        // Close any waiting room this joining user was hosting
        $clr = $conn->prepare("UPDATE game_matches SET status = 'abandoned' WHERE host_user_id = ? AND status = 'waiting'");
        $clr->bind_param('i', $userId);
        $clr->execute();
        $clr->close();

        $id = (int)$row['id'];
        $upd = $conn->prepare("UPDATE game_matches
                               SET guest_user_id = ?, guest_username = ?, guest_name = ?, status = 'playing',
                                   turn_started_at = NOW(), last_move_auto = 0, guest_seen_at = NOW()
                               WHERE id = ? AND status = 'waiting' AND host_user_id != ?");
        $upd->bind_param('issii', $userId, $sessionUsername, $displayName, $id, $userId);
        $upd->execute();
        $affected = $upd->affected_rows;
        $upd->close();

        if ($affected <= 0) {
            entJson(['ok' => false, 'message' => 'Someone else just joined this room!'], 409);
        }

        $re = $conn->prepare("SELECT * FROM game_matches WHERE id = ? LIMIT 1");
        $re->bind_param('i', $id);
        $re->execute();
        $updated = $re->get_result()->fetch_assoc();
        $re->close();

        entJson(['ok' => true, 'match' => c4FormatMatch($updated, $userId, $conn)]);
        break;
    }

    case 'spectate_room': {
        $matchId  = (int)($input['match_id'] ?? 0);
        $roomCode = strtoupper(trim((string)($input['room_code'] ?? '')));

        if ($matchId > 0) {
            $sel = $conn->prepare("SELECT * FROM game_matches WHERE id = ? AND game = 'connect_four' LIMIT 1");
            $sel->bind_param('i', $matchId);
        } elseif ($roomCode !== '') {
            $sel = $conn->prepare("SELECT * FROM game_matches WHERE room_code = ? AND game = 'connect_four' LIMIT 1");
            $sel->bind_param('s', $roomCode);
        } else {
            entJson(['ok' => false, 'message' => 'Select a live match to spectate.'], 400);
        }
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();

        if (!$row) {
            entJson(['ok' => false, 'message' => 'Match not found.'], 404);
        }
        if ($row['status'] === 'abandoned') {
            entJson(['ok' => false, 'message' => 'This match has ended.'], 410);
        }

        $isParticipant = ((int)$row['host_user_id'] === $userId || (int)($row['guest_user_id'] ?? 0) === $userId);
        if (!$isParticipant) {
            if (!empty($row['is_private'])) {
                entJson(['ok' => false, 'message' => 'Private match — spectating is disabled.'], 403);
            }
            if ($row['status'] === 'waiting') {
                entJson(['ok' => false, 'message' => 'Match has not started yet.'], 409);
            }
            c4TouchSpectator($conn, (int)$row['id'], $userId, $sessionUsername, $displayName);
        }

        $row = c4MaybeAutoDrop($conn, $row);
        entJson(['ok' => true, 'match' => c4FormatMatch($row, $userId, $conn)]);
        break;
    }

    case 'match_state': {
        $matchId = (int)($input['match_id'] ?? 0);
        if ($matchId <= 0) {
            entJson(['ok' => false, 'message' => 'Missing match_id.'], 400);
        }

        $sel = $conn->prepare("SELECT * FROM game_matches WHERE id = ? LIMIT 1");
        $sel->bind_param('i', $matchId);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();

        if (!$row) {
            entJson(['ok' => false, 'message' => 'Match not found.'], 404);
        }

        // Update player or spectator heartbeat
        if ((int)$row['host_user_id'] === $userId) {
            $hb = $conn->prepare("UPDATE game_matches SET host_seen_at = NOW() WHERE id = ?");
            $hb->bind_param('i', $matchId);
            $hb->execute();
            $hb->close();
            $row['host_seen_at'] = date('Y-m-d H:i:s');
        } elseif ((int)($row['guest_user_id'] ?? 0) === $userId) {
            $hb = $conn->prepare("UPDATE game_matches SET guest_seen_at = NOW() WHERE id = ?");
            $hb->bind_param('i', $matchId);
            $hb->execute();
            $hb->close();
            $row['guest_seen_at'] = date('Y-m-d H:i:s');
        } else {
            if (!empty($row['is_private'])) {
                entJson(['ok' => false, 'message' => 'Private match — access restricted to players.'], 403);
            }
            c4TouchSpectator($conn, $matchId, $userId, $sessionUsername, $displayName);
        }

        // Authoritative inactivity timeout check -> auto-drop random disc if turn expired!
        $row = c4MaybeAutoDrop($conn, $row);

        $resp = ['ok' => true, 'match' => c4FormatMatch($row, $userId, $conn)];
        if ($row['status'] === 'finished') {
            $resp['leaderboards'] = fetchLeaderboards($conn, $userId);
        }
        entJson($resp);
        break;
    }

    case 'make_move': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            entJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $matchId = (int)($input['match_id'] ?? 0);
        $col     = isset($input['col']) ? (int)$input['col'] : -1;

        if ($matchId <= 0 || $col < 0 || $col > 6) {
            entJson(['ok' => false, 'message' => 'Invalid move parameters.'], 400);
        }

        $sel = $conn->prepare("SELECT * FROM game_matches WHERE id = ? LIMIT 1");
        $sel->bind_param('i', $matchId);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();

        if (!$row) {
            entJson(['ok' => false, 'message' => 'Match not found.'], 404);
        }
        if ($row['status'] !== 'playing') {
            entJson(['ok' => false, 'message' => 'Match is not currently active.', 'match' => c4FormatMatch($row, $userId, $conn)], 409);
        }

        $mySlot = 0;
        if ((int)$row['host_user_id'] === $userId) {
            $mySlot = 1;
        } elseif ((int)($row['guest_user_id'] ?? 0) === $userId) {
            $mySlot = 2;
        }
        if ($mySlot === 0) {
            entJson(['ok' => false, 'message' => 'Not a participant.'], 403);
        }
        if ((int)$row['current_turn'] !== $mySlot) {
            entJson(['ok' => false, 'message' => 'Not your turn yet.', 'match' => c4FormatMatch($row, $userId, $conn)], 409);
        }

        $updated = c4ExecuteMove($conn, $row, $mySlot, $col, false);
        if (!$updated) {
            entJson(['ok' => false, 'message' => 'Column is full or move already processed.'], 409);
        }

        $resp = ['ok' => true, 'match' => c4FormatMatch($updated, $userId, $conn)];
        if ($updated['status'] === 'finished') {
            $resp['leaderboards'] = fetchLeaderboards($conn, $userId);
        }
        entJson($resp);
        break;
    }

    case 'rematch': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            entJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $matchId = (int)($input['match_id'] ?? 0);
        if ($matchId <= 0) {
            entJson(['ok' => false, 'message' => 'Missing match_id.'], 400);
        }

        $sel = $conn->prepare("SELECT * FROM game_matches WHERE id = ? LIMIT 1");
        $sel->bind_param('i', $matchId);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();

        if (!$row || $row['status'] !== 'finished') {
            entJson(['ok' => false, 'message' => 'Rematch is only available after a finished game.'], 409);
        }

        $isHost  = ((int)$row['host_user_id'] === $userId);
        $isGuest = ((int)($row['guest_user_id'] ?? 0) === $userId);
        if (!$isHost && !$isGuest) {
            entJson(['ok' => false, 'message' => 'Not a participant.'], 403);
        }

        $rHost  = $isHost  ? 1 : (int)$row['rematch_host'];
        $rGuest = $isGuest ? 1 : (int)$row['rematch_guest'];

        if ($rHost === 1 && $rGuest === 1) {
            // Both ready — reset board and alternate starting player!
            $nextStarter = ((int)$row['starter_slot'] === 1) ? 2 : 1;
            $emptyBoard  = json_encode(c4EmptyBoard());
            $upd = $conn->prepare("UPDATE game_matches
                                   SET board_json = ?, starter_slot = ?, current_turn = ?, move_count = 0,
                                       last_move_row = NULL, last_move_col = NULL, last_move_auto = 0, winning_cells_json = NULL,
                                       status = 'playing', winner = NULL, rematch_host = 0, rematch_guest = 0,
                                       turn_started_at = NOW(), host_seen_at = NOW(), guest_seen_at = NOW()
                                   WHERE id = ? AND status = 'finished'");
            $upd->bind_param('siii', $emptyBoard, $nextStarter, $nextStarter, $matchId);
            $upd->execute();
            $upd->close();
        } else {
            $colName = $isHost ? 'rematch_host' : 'rematch_guest';
            $seenCol = $isHost ? 'host_seen_at' : 'guest_seen_at';
            $upd = $conn->prepare("UPDATE game_matches SET {$colName} = 1, {$seenCol} = NOW() WHERE id = ? AND status = 'finished'");
            $upd->bind_param('i', $matchId);
            $upd->execute();
            $upd->close();
        }

        $re = $conn->prepare("SELECT * FROM game_matches WHERE id = ? LIMIT 1");
        $re->bind_param('i', $matchId);
        $re->execute();
        $updated = $re->get_result()->fetch_assoc();
        $re->close();

        entJson(['ok' => true, 'match' => c4FormatMatch($updated, $userId, $conn)]);
        break;
    }

    case 'send_reaction': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            entJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $matchId = (int)($input['match_id'] ?? 0);
        $emoji   = trim((string)($input['emoji'] ?? ''));
        $allowedEmojis = ['👏', '😂', '🔥', '😱', '🤔', '😎', '😤', '🤝'];

        if ($matchId <= 0 || !in_array($emoji, $allowedEmojis, true)) {
            entJson(['ok' => false, 'message' => 'Invalid reaction.'], 400);
        }

        $sel = $conn->prepare("SELECT id, host_user_id, guest_user_id, status, last_reaction_id, last_reaction_slot, last_reaction_at FROM game_matches WHERE id = ? LIMIT 1");
        $sel->bind_param('i', $matchId);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();

        if (!$row || !in_array($row['status'], ['playing', 'finished'], true)) {
            entJson(['ok' => false, 'message' => 'Match is not active.'], 409);
        }

        $mySlot = 0;
        if ((int)$row['host_user_id'] === $userId) {
            $mySlot = 1;
        } elseif ((int)($row['guest_user_id'] ?? 0) === $userId) {
            $mySlot = 2;
        }
        if ($mySlot === 0) {
            entJson(['ok' => false, 'message' => 'Not a participant.'], 403);
        }

        // Light anti-spam check if same player just reacted within 1 second
        $lastTs = !empty($row['last_reaction_at']) ? strtotime((string)$row['last_reaction_at']) : 0;
        if ((int)$row['last_reaction_slot'] === $mySlot && $lastTs > 0 && (time() - $lastTs) < 1) {
            entJson(['ok' => false, 'message' => 'Easy there — wait a moment before reacting again!'], 429);
        }

        $seenCol = ($mySlot === 1) ? 'host_seen_at' : 'guest_seen_at';
        $upd = $conn->prepare("UPDATE game_matches
                               SET last_reaction_id = last_reaction_id + 1,
                                   last_reaction_slot = ?,
                                   last_reaction_emoji = ?,
                                   last_reaction_at = NOW(),
                                   {$seenCol} = NOW()
                               WHERE id = ?");
        $upd->bind_param('isi', $mySlot, $emoji, $matchId);
        $upd->execute();
        $upd->close();

        $re = $conn->prepare("SELECT last_reaction_id, last_reaction_slot, last_reaction_emoji FROM game_matches WHERE id = ? LIMIT 1");
        $re->bind_param('i', $matchId);
        $re->execute();
        $rRow = $re->get_result()->fetch_assoc();
        $re->close();

        entJson([
            'ok'       => true,
            'reaction' => [
                'id'          => (int)($rRow['last_reaction_id'] ?? 0),
                'slot'        => (int)($rRow['last_reaction_slot'] ?? $mySlot),
                'emoji'       => (string)($rRow['last_reaction_emoji'] ?? $emoji),
                'age_seconds' => 0,
            ],
        ]);
        break;
    }

    case 'leave_room': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            entJson(['ok' => false, 'message' => 'POST required.'], 405);
        }
        $matchId = (int)($input['match_id'] ?? 0);
        if ($matchId <= 0) {
            entJson(['ok' => true]);
        }

        $sel = $conn->prepare("SELECT * FROM game_matches WHERE id = ? LIMIT 1");
        $sel->bind_param('i', $matchId);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();

        if (!$row) {
            entJson(['ok' => true]);
        }

        $isHost  = ((int)$row['host_user_id'] === $userId);
        $isGuest = ((int)($row['guest_user_id'] ?? 0) === $userId);
        if (!$isHost && !$isGuest) {
            // Spectator leaving cleanly — never forfeits the players' match!
            c4RemoveSpectator($conn, $matchId, $userId);
            entJson(['ok' => true]);
        }

        if ($row['status'] === 'waiting') {
            $upd = $conn->prepare("UPDATE game_matches SET status = 'abandoned' WHERE id = ?");
            $upd->bind_param('i', $matchId);
            $upd->execute();
            $upd->close();
        } elseif ($row['status'] === 'playing') {
            // Forfeit — award win to opponent
            $winnerSlot = $isHost ? 2 : 1;
            $upd = $conn->prepare("UPDATE game_matches SET status = 'finished', winner = ? WHERE id = ? AND status = 'playing'");
            $upd->bind_param('ii', $winnerSlot, $matchId);
            $upd->execute();
            $affected = $upd->affected_rows;
            $upd->close();
            if ($affected > 0) {
                c4RecordMatchStats($conn, $row, $winnerSlot);
            }
        }

        entJson([
            'ok'           => true,
            'leaderboards' => fetchLeaderboards($conn, $userId),
        ]);
        break;
    }

    default:
        entJson(['ok' => false, 'message' => 'Unknown action.'], 400);
}
