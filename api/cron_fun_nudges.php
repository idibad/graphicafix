<?php
/**
 * api/cron_fun_nudges.php
 * Hourly Cron: Fun & Random "Nudge" Web Push Notifications for Internal Staff
 *
 * Mostly funny messages with a light, playful creepy flavor ("haunted office" vibe).
 * Four kinds of nudges:
 *   A. Generic random jokes (rotation pool)
 *   B. Time-of-day / day-of-week (Monday blues, Friday energy, lunch, still online at night)
 *   C. Context-aware, based on work data the user can already see (tasks due/overdue,
 *      early DPR, Connect Four results, chat inactivity, on-time check-in streak)
 *   D. Feature discovery ("Have you discovered the Entertainment Hub, DPR, Quick-Chat, etc.?")
 * Never references late arrivals, penalties, deductions, salary, absences or location.
 *
 * Setup in Hostinger hPanel or Server Crontab (run EVERY HOUR):
 *   Command: /usr/bin/php /path/to/public_html/api/cron_fun_nudges.php
 *   Or via wget: wget -qO- "https://graphicafix.com/api/cron_fun_nudges.php?token=graphicafixtasksecret"
 *   Schedule: 0 * * * *   (script itself enforces quiet hours, Sundays off & per-user caps)
 *
 * Rules:
 *   - Users opt out via the "Fun & Random Nudges" toggle (push_preferences.fun_nudges, default ON).
 *   - Max FUN_MAX_PER_DAY (2) nudges per user per day, at least FUN_MIN_GAP_HOURS (3h) apart.
 *   - Active window 10:00–21:59 (Asia/Karachi, set in core/config.php), Mon–Sat.
 *   - Each context trigger has its own cooldown so it never becomes nagging.
 *   - Generic rotation: a user never gets the same joke again until they've seen the whole pool.
 *   - Kill switch: set FUN_NUDGES_ENABLED=0 in .env.
 *
 * Testing:
 *   ?force=1 (--force)          ignore window/probability (daily caps & cooldowns still apply)
 *   ?user=123 (--user=123)      target one user only
 *   ?dry=1 (--dry)              pick messages but don't send/log; also lists all matching triggers
 *   ?hour=13&dow=1 (--hour=13 --dow=1)  simulate time-of-day triggers (dry-run testing)
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$expected_token = 'graphicafixtasksecret';
$is_cli = php_sapi_name() === 'cli';
$provided_token = $_GET['token'] ?? '';

if (!$is_cli && $provided_token !== $expected_token) {
    http_response_code(403);
    header('Content-Type: application/json');
    die(json_encode(['success' => false, 'message' => 'Forbidden: Invalid or missing token.']));
}

require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/push/PushService.php';

const FUN_MAX_PER_DAY   = 2;
const FUN_MIN_GAP_HOURS = 3;
const FUN_WINDOW_START  = 10;   // inclusive hour
const FUN_WINDOW_END    = 22;   // exclusive hour
const FUN_RUN_CHANCE    = 0.15; // base chance per eligible user per hourly run (~1.5/day before caps)

// ---------------------------------------------------------------------------
// CLI / query args
// ---------------------------------------------------------------------------
$cliArgs = $argv ?? [];
$cliOpt = static function (string $name) use ($cliArgs): ?string {
    foreach ($cliArgs as $a) {
        if (strpos($a, "--{$name}=") === 0) {
            return substr($a, strlen($name) + 3);
        }
    }
    return null;
};
$force    = !empty($_GET['force']) || ($is_cli && in_array('--force', $cliArgs, true));
$dryRun   = !empty($_GET['dry']) || ($is_cli && in_array('--dry', $cliArgs, true));
$onlyUser = (int)($_GET['user'] ?? $cliOpt('user') ?? 0);
$simHour  = $_GET['hour'] ?? $cliOpt('hour');
$simDow   = $_GET['dow'] ?? $cliOpt('dow');

$hour = $simHour !== null ? (int)$simHour : (int)date('G');
$dow  = $simDow !== null ? (int)$simDow : (int)date('w'); // 0=Sun … 6=Sat

function funRespond(array $summary, bool $isCli): void {
    if ($isCli) {
        echo "=== Fun Nudges Cron (" . date('Y-m-d H:i') . ") ===\n";
        foreach ($summary as $k => $v) {
            echo str_pad($k, 16) . ': ' . (is_scalar($v) ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) . "\n";
        }
    } else {
        header('Content-Type: application/json');
        echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }
    exit;
}

function funFirstName(string $full, string $fallback = 'friend'): string {
    $first = trim(explode(' ', trim($full))[0] ?? '');
    return $first !== '' ? $first : $fallback;
}

function funShort(string $text, int $max = 40): string {
    $text = trim(preg_replace('/\s+/', ' ', $text));
    if (mb_strlen($text, 'UTF-8') > $max) {
        return rtrim(mb_substr($text, 0, $max - 1, 'UTF-8')) . '…';
    }
    return $text;
}

// ---------------------------------------------------------------------------
// A. Generic message pool. Keys are stable IDs used for rotation; never reuse a key.
// ---------------------------------------------------------------------------
const FUN_MESSAGES = [
    // Approved set
    'checking_in'      => ['👀 Just checking in', 'No reason. Just… checking. Carry on, {name}.'],
    'server_misses'    => ['The server misses you', "It's been whispering your name in the logs again."],
    'hydration'        => ['Hydration audit 💧', 'Your last recorded sip of water: unknown. Concerning.'],
    'haunted_pixels'   => ['Not saying it\'s haunted…', '…but someone keeps moving pixels in the design folder at 3 AM.'],
    'cron_believes'    => ["You're doing great", 'This message was sent by a cron job that believes in you. Mostly.'],
    'posture'          => ['Posture check 🪑', "Sit up straight. Yes, you. We can't see you. Probably."],
    'todo_called'      => ['Your to-do list called', 'It says it feels ignored and is thinking about growing.'],
    'ctrl_s'           => ['Fun fact', 'Ctrl+S has saved more careers than any motivational speaker.'],
    'knock_knock'      => ['Knock knock 🚪', "Who's there? Your pending tasks. They brought friends."],
    'dont_look'        => ['Message from HQ', "Don't look behind you. …Okay, you can look. Nothing there. This time."],
    'coffee'           => ['Coffee level: critical ☕', 'Our sensors (we have none) detect dangerously low caffeine.'],
    'small_change'     => ['Daily wisdom', '"Just a small change" has never been a small change.'],
    'cursor_blinks'    => ['🕯️ The cursor blinks…', '…waiting. Always waiting. Type something, {name}.'],
    'achievement'      => ['Achievement unlocked 🏆', 'You looked at your phone. Bold. Now open the dashboard.'],
    'printer_legend'   => ['Legend says…', '…if you clear your tasks before Friday, the printer works on the first try.'],
    'pixels_talking'   => ['🦉 Psst, {name}', 'The pixels are talking about you. Good things. Mostly.'],
    'ctrl_z'           => ["Ctrl+Z can't fix everything", 'But it can fix that layer you just deleted. Go check.'],

    // Extra variety (same tone, added to avoid repeats at 2/day; remove any you dislike)
    'final_final'      => ['File naming update 📁', 'final_FINAL_v7_really_final.psd has requested a name change.'],
    'stretch'          => ['Stretch break 🙆', 'Your spine sent a formal complaint. We forwarded it to you.'],
    'font_whisper'     => ['Comic Sans says hi 👋', "It's been watching. It knows you secretly like it."],
    'plant'            => ['🌱 The office plant', 'It hasn\'t been watered in a while. It remembers who walks past.'],
    'tab_count'        => ['Browser tab census', 'Experts estimate you have 47 tabs open. Experts are worried.'],
    'blink'            => ['Blink reminder 👁️', 'You have eyes. Please blink them. Thank you.'],
    'keyboard_crumbs'  => ['Keyboard health alert ⌨️', 'Scientists found enough crumbs in there to feed a small village.'],
    'rgb_cmyk'         => ['Ancient prophecy 📜', 'One day a client will understand the difference between RGB and CMYK. Not today.'],
    'something_moved'  => ['Did you hear that? 👂', 'Probably just the server fans. Probably.'],
    'snack_council'    => ['The Snack Council has met 🍪', 'It has been decided: you deserve a snack. Motion passed.'],
    'make_logo_bigger' => ['Breaking news 📰', 'Local client asks to "make the logo bigger." Designers remain calm.'],
    'deadline_mirror'  => ['🪞 Say "deadline" three times', '…in front of a mirror and a project manager appears. Don\'t try it.'],
    'fresh_air'        => ['Outside status: still exists 🌤️', 'Reports confirm the sky is still up there. Worth a quick look.'],
    'loading'          => ['Motivation loading…', '▓▓▓▓▓▓░░░ 67%. Please do not turn off your human.'],
    'we_know'          => ['We know 🤫', "We know you opened this notification. That's all. Have a nice day, {name}."],
];

// ---------------------------------------------------------------------------
// B + C. Trigger definitions.
//   cooldown = days before this trigger may fire again for the same user
//   chance   = send probability for this run when the trigger applies (beats FUN_RUN_CHANCE)
//   priority = higher wins when several triggers apply
//   variants = [title, body] pairs; placeholders filled from trigger vars
// ---------------------------------------------------------------------------
const FUN_TRIGGERS = [
    // --- B. Time of day / day of week ---
    'tod_monday' => [
        'cooldown' => 6, 'chance' => 0.35, 'priority' => 20, 'url' => 'admin/index.php',
        'variants' => [
            ['It\'s Monday again 😐', 'We tried to stop it. We failed. Let\'s get through this together.'],
            ['Monday detected 🧟', 'Coffee first. Tasks second. Talking to people: optional until noon.'],
        ],
    ],
    'tod_friday' => [
        'cooldown' => 6, 'chance' => 0.35, 'priority' => 20, 'url' => 'admin/dpr.php',
        'variants' => [
            ['Friday energy detected 🎉', 'Submit that DPR and the weekend opens its doors.'],
            ['The weekend can smell you 🏃', 'It\'s getting closer, {name}. Wrap things up before it arrives.'],
        ],
    ],
    'tod_lunch' => [
        'cooldown' => 4, 'chance' => 0.30, 'priority' => 15, 'url' => 'admin/index.php',
        'variants' => [
            ['🍛 Lunch o\'clock', 'Your stomach just filed a High-priority ticket.'],
            ['Food status: required 🍔', 'Designing on an empty stomach is how Comic Sans happens.'],
        ],
    ],
    'tod_night_owl' => [
        'cooldown' => 7, 'chance' => 0.60, 'priority' => 40, 'url' => 'admin/index.php',
        'variants' => [
            ['👻 Still here?', 'The office lights went out hours ago. Who are you talking to?'],
            ['Go home, {name} 🌙', 'The pixels will still be here tomorrow. Probably.'],
        ],
    ],

    // --- C. Context-aware ---
    'ctx_due_today' => [
        'cooldown' => 2, 'chance' => 0.35, 'priority' => 60, 'url' => 'admin/tasks.php',
        'variants' => [
            ['⏳ Tick… tock…', '"{task}" is due today. It knows. It\'s waiting.'],
            ['Today\'s the day 📅', '"{task}" is due today and has started pacing around the board.'],
        ],
    ],
    'ctx_overdue' => [
        'cooldown' => 5, 'chance' => 0.25, 'priority' => 55, 'url' => 'admin/tasks.php',
        'variants' => [
            ['A task is haunting the board 👻', '"{task}" has been overdue for {days} and has started rattling chains.'],
            ['Psst… remember me? 🕸️', 'It\'s "{task}". Overdue for {days}. Gathering cobwebs. Still loves you.'],
        ],
    ],
    'ctx_zero_tasks' => [
        'cooldown' => 14, 'chance' => 0.20, 'priority' => 30, 'url' => 'admin/tasks.php',
        'variants' => [
            ['Suspiciously empty 🧐', 'Zero active tasks. Either you\'re a legend or something is very wrong.'],
        ],
    ],
    'ctx_dpr_early' => [
        'cooldown' => 7, 'chance' => 0.50, 'priority' => 50, 'url' => 'admin/dpr.php',
        'variants' => [
            ['Who ARE you? 🤯', 'DPR submitted before the reminder. Management is confused but impressed.'],
        ],
    ],
    'ctx_chat_quiet' => [
        'cooldown' => 7, 'chance' => 0.30, 'priority' => 35, 'url' => 'admin/team_chat.php',
        'variants' => [
            ['👀 Where\'d you go?', 'Your chat dot has been grey for {days}. We left the light on.'],
        ],
    ],
    'ctx_c4_lost' => [
        'cooldown' => 7, 'chance' => 0.35, 'priority' => 45, 'url' => 'admin/entertainment.php',
        'variants' => [
            ['🔴🟡 Rematch?', '{opponent} is still telling everyone about yesterday\'s game. Just saying.'],
        ],
    ],
    'ctx_c4_champ' => [
        'cooldown' => 7, 'chance' => 0.35, 'priority' => 45, 'url' => 'admin/entertainment.php',
        'variants' => [
            ['Undefeated? 😏', 'Word is you\'re unstoppable at Connect Four. Someone should humble you.'],
        ],
    ],
    'ctx_c4_lonely' => [
        'cooldown' => 21, 'chance' => 0.15, 'priority' => 25, 'url' => 'admin/entertainment.php',
        'variants' => [
            ['The Connect Four board is lonely', 'It stares at its empty slots. Waiting. One game. For the board.'],
        ],
    ],
    'ctx_ontime_streak' => [
        'cooldown' => 10, 'chance' => 0.40, 'priority' => 50, 'url' => 'admin/index.php',
        'variants' => [
            ['5 days on time ⏰', 'Our clock doesn\'t know how to handle this. Keep going.'],
        ],
    ],

    // --- D. Feature discovery ("Have you discovered...?") ---
    // Spaced out with a 3-day global feature-tip cooldown so users get a natural mix.
    'feat_entertainment' => [
        'cooldown' => 21, 'chance' => 0.22, 'priority' => 26, 'url' => 'admin/entertainment.php',
        'variants' => [
            ['🎮 Have you discovered the Entertainment Hub?', 'Take a quick breather, {name}! Bubble Shooter & live 1v1 Connect Four are waiting inside.'],
            ['🔴🟡 Secret break room unlocked', 'Did you know you can challenge teammates to live Connect Four (or spectate matches!) in the Entertainment Hub?'],
            ['🫧 Bubble Shooter break?', 'The Entertainment Hub is right in your sidebar. Your high score is currently… suspiciously invisible.'],
        ],
    ],
    'feat_dpr' => [
        'cooldown' => 21, 'chance' => 0.22, 'priority' => 25, 'url' => 'admin/dpr.php',
        'variants' => [
            ['📝 Have you tried Daily Reports (DPR)?', 'Log your daily wins & blockers in 60 seconds flat. Future you (and management) will thank you.'],
            ['Quick DPR spotlight ✨', 'Track completed tasks, challenges & tomorrow\'s plan in one place — check out Daily Reports (DPR).'],
        ],
    ],
    'feat_team_chat' => [
        'cooldown' => 24, 'chance' => 0.20, 'priority' => 24, 'url' => 'admin/team_chat.php',
        'variants' => [
            ['💬 Have you tried the Quick-Chat drawer?', 'Tap the chat icon in the top bar from any page to message teammates without losing your spot.'],
            ['Team Chat tip ⚡', 'Channels, DMs, @mentions & emoji reactions are all live in Team Chat. Drop in and say hi, {name}!'],
        ],
    ],
    'feat_mailbox' => [
        'cooldown' => 28, 'chance' => 0.18, 'priority' => 23, 'url' => 'admin/mailbox.php',
        'variants' => [
            ['📬 Did you know you have a built-in Mailbox?', 'Read and send work emails right inside the Graphicafix dashboard — no extra browser tabs needed.'],
        ],
    ],
    'feat_tasks' => [
        'cooldown' => 28, 'chance' => 0.18, 'priority' => 22, 'url' => 'admin/tasks.php',
        'variants' => [
            ['📋 Task Board pro tip', 'Track subtasks, priorities, deadlines & file deliveries all on one screen in your Task Board.'],
        ],
    ],
    'feat_attendance' => [
        'cooldown' => 28, 'chance' => 0.18, 'priority' => 22, 'url' => 'admin/attendance.php',
        'variants' => [
            ['⏱️ Have you checked your Attendance log?', 'View your check-in history and monthly summary anytime on the Attendance page.'],
        ],
    ],
    'feat_push_prefs' => [
        'cooldown' => 30, 'chance' => 0.18, 'priority' => 21, 'url' => 'admin/index.php',
        'variants' => [
            ['🔔 Tip: You control these alerts', 'Tap the notification bell in the dashboard to customize which push alerts you get — including these nudges!'],
        ],
    ],
];

// ---------------------------------------------------------------------------
// Gatekeeping
// ---------------------------------------------------------------------------
$killSwitch = strtolower(trim((string)($_ENV['FUN_NUDGES_ENABLED'] ?? getenv('FUN_NUDGES_ENABLED') ?: '1')));
if (in_array($killSwitch, ['0', 'false', 'off', 'no'], true)) {
    funRespond(['success' => true, 'skipped' => true, 'message' => 'Disabled via FUN_NUDGES_ENABLED.'], $is_cli);
}

if (!$force) {
    if ($dow === 0) {
        funRespond(['success' => true, 'skipped' => true, 'message' => 'Sunday off-day.'], $is_cli);
    }
    if ($hour < FUN_WINDOW_START || $hour >= FUN_WINDOW_END) {
        funRespond(['success' => true, 'skipped' => true, 'message' => 'Outside active window (10:00–21:59).'], $is_cli);
    }
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    funRespond(['success' => false, 'message' => 'Database connection unavailable.'], $is_cli);
}

ensure_push_schema($conn);

// ---------------------------------------------------------------------------
// Eligible users: active staff with an active device and fun_nudges enabled
// ---------------------------------------------------------------------------
$rolesSql   = "'" . implode("','", PushService::ELIGIBLE_ROLES) . "'";
$userFilter = $onlyUser > 0 ? ' AND u.user_id = ' . $onlyUser : '';
$res = $conn->query("
    SELECT DISTINCT u.user_id, u.name
    FROM users u
    INNER JOIN push_subscriptions s ON s.user_id = u.user_id AND s.is_active = 1
    LEFT JOIN push_preferences p ON p.user_id = u.user_id
    WHERE LOWER(u.role) IN ({$rolesSql})
      AND (u.status IS NULL OR LOWER(u.status) = 'active')
      AND COALESCE(p.enabled, 1) = 1
      AND COALESCE(p.fun_nudges, 1) = 1
      {$userFilter}
");

$users = [];
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $users[(int)$r['user_id']] = (string)$r['name'];
    }
}

$summary = [
    'success'   => true,
    'dry_run'   => $dryRun,
    'hour'      => $hour,
    'dow'       => $dow,
    'eligible'  => count($users),
    'capped'    => 0,
    'skipped'   => 0,
    'attempted' => 0,
    'delivered' => 0,
    'sends'     => [],
];

if (empty($users)) {
    funRespond($summary, $is_cli);
}

$idsSql = implode(',', array_keys($users));
$today  = date('Y-m-d');

/** Safe query helper: returns rows or [] (missing optional tables never break the cron). */
$fetchAll = static function (string $sql) use ($conn): array {
    try {
        $r = @$conn->query($sql);
    } catch (Throwable $e) {
        return [];
    }
    if (!$r) {
        return [];
    }
    $rows = [];
    while ($row = $r->fetch_assoc()) {
        $rows[] = $row;
    }
    return $rows;
};

// ---------------------------------------------------------------------------
// Log history: today's counts, generic rotation, trigger cooldowns
// ---------------------------------------------------------------------------
$todayStats = [];
foreach ($fetchAll("
    SELECT user_id, COUNT(*) AS cnt, MAX(sent_at) AS last_sent
    FROM push_fun_log
    WHERE user_id IN ({$idsSql}) AND sent_at >= '{$today} 00:00:00'
    GROUP BY user_id
") as $r) {
    $todayStats[(int)$r['user_id']] = ['cnt' => (int)$r['cnt'], 'last' => (string)$r['last_sent']];
}

$poolKeys = array_keys(FUN_MESSAGES);
$genericSeen = []; // uid => [key => last_sent]
$triggerLast = []; // uid => [trigger => last_sent]
$histSince = date('Y-m-d H:i:s', strtotime('-120 days'));
foreach ($fetchAll("
    SELECT user_id, message_key, MAX(sent_at) AS last_sent
    FROM push_fun_log
    WHERE user_id IN ({$idsSql}) AND sent_at >= '{$histSince}'
    GROUP BY user_id, message_key
") as $r) {
    $uid = (int)$r['user_id'];
    $key = (string)$r['message_key'];
    $base = explode(':', $key)[0];
    if (isset(FUN_MESSAGES[$key])) {
        $genericSeen[$uid][$key] = (string)$r['last_sent'];
    } elseif (isset(FUN_TRIGGERS[$base])) {
        if (!isset($triggerLast[$uid][$base]) || $r['last_sent'] > $triggerLast[$uid][$base]) {
            $triggerLast[$uid][$base] = (string)$r['last_sent'];
        }
    }
}

// ---------------------------------------------------------------------------
// Signals (one batch query per signal, all users at once)
// ---------------------------------------------------------------------------
$sig = []; // uid => trigger => vars

// B. Time-of-day triggers (pure clock)
foreach ($users as $uid => $_) {
    if ($dow === 1 && $hour >= 10 && $hour < 12) {
        $sig[$uid]['tod_monday'] = [];
    }
    if ($dow === 5 && $hour >= 14 && $hour < 17) {
        $sig[$uid]['tod_friday'] = [];
    }
    if ($hour === 13) {
        $sig[$uid]['tod_lunch'] = [];
    }
}

// B. Night owl: online in chat during the last hour of the window (21:00+)
if ($hour >= 21) {
    foreach ($fetchAll("
        SELECT user_id FROM chat_presence
        WHERE user_id IN ({$idsSql})
          AND status IN ('online', 'busy')
          AND last_seen_at >= NOW() - INTERVAL 10 MINUTE
    ") as $r) {
        $sig[(int)$r['user_id']]['tod_night_owl'] = [];
    }
}

// C. Tasks: active (Pending / In Progress) tasks per user, single or grouped assignment
$activeTasks = []; // uid => list of [id, title, due]
foreach ($fetchAll("
    SELECT DISTINCT u.user_id, t.id, t.title, t.due_date
    FROM users u
    JOIN tasks t ON (
        t.assigned_to = u.user_id
        OR EXISTS (SELECT 1 FROM task_user tu WHERE tu.task_id = t.id AND tu.user_id = u.user_id)
    )
    WHERE u.user_id IN ({$idsSql})
      AND t.status IN ('Pending', 'In Progress')
") as $r) {
    $activeTasks[(int)$r['user_id']][] = [
        'id'    => (int)$r['id'],
        'title' => (string)$r['title'],
        'due'   => $r['due_date'] ? substr((string)$r['due_date'], 0, 10) : null,
    ];
}

if ($hour < 18) {
    foreach ($activeTasks as $uid => $tasks) {
        $dueToday = array_values(array_filter($tasks, static fn($t) => $t['due'] === $today));
        if (!empty($dueToday)) {
            $t = $dueToday[array_rand($dueToday)];
            $sig[$uid]['ctx_due_today'] = ['task' => funShort($t['title']), '_id' => $t['id']];
        }
        $overdue = array_values(array_filter($tasks, static fn($t) => $t['due'] !== null && $t['due'] < $today));
        if (!empty($overdue)) {
            usort($overdue, static fn($a, $b) => strcmp($b['due'], $a['due'])); // most recently overdue first (gentlest)
            $t = $overdue[0];
            $days = (int)((strtotime($today) - strtotime($t['due'])) / 86400);
            $sig[$uid]['ctx_overdue'] = [
                'task' => funShort($t['title']),
                'days' => $days === 1 ? '1 day' : "{$days} days",
                '_id'  => $t['id'],
            ];
        }
    }
}

// C. Zero active tasks, but recently completed work (so it never pings people without tasks)
foreach ($fetchAll("
    SELECT DISTINCT u.user_id
    FROM users u
    JOIN tasks t ON (
        t.assigned_to = u.user_id
        OR EXISTS (SELECT 1 FROM task_user tu WHERE tu.task_id = t.id AND tu.user_id = u.user_id)
    )
    WHERE u.user_id IN ({$idsSql})
      AND t.status = 'Completed'
      AND t.updated_at >= NOW() - INTERVAL 14 DAY
") as $r) {
    $uid = (int)$r['user_id'];
    if (empty($activeTasks[$uid])) {
        $sig[$uid]['ctx_zero_tasks'] = [];
    }
}

// C. DPR submitted today before the 17:30 reminder (only fire 12:00–17:59)
if ($hour >= 12 && $hour < 18) {
    foreach ($fetchAll("
        SELECT user_id FROM daily_progress_reports
        WHERE user_id IN ({$idsSql})
          AND report_date = '{$today}'
          AND TIME(created_at) < '17:00:00'
    ") as $r) {
        $sig[(int)$r['user_id']]['ctx_dpr_early'] = [];
    }
}

// C. Chat quiet for 3+ days while the person checked in today (so they're actually working)
foreach ($fetchAll("
    SELECT cp.user_id, DATEDIFF(NOW(), cp.last_seen_at) AS days_quiet
    FROM chat_presence cp
    JOIN attendance_records a ON a.user_id = cp.user_id AND a.attendance_date = '{$today}' AND a.check_in_time IS NOT NULL
    WHERE cp.user_id IN ({$idsSql})
      AND cp.last_seen_at < NOW() - INTERVAL 3 DAY
") as $r) {
    $d = max(3, (int)$r['days_quiet']);
    $sig[(int)$r['user_id']]['ctx_chat_quiet'] = ['days' => "{$d} days"];
}

// C. Connect Four (multiplayer vs colleagues): lost yesterday / 3+ wins this week / lonely
$weekStart = date('Y-m-d', strtotime($dow === 1 ? 'today' : 'last monday'));
$c4LastPlayed = [];
foreach ($fetchAll("
    SELECT host_user_id, host_name, guest_user_id, guest_name, winner, status, updated_at
    FROM game_matches
    WHERE game = 'connect_four'
      AND guest_user_id IS NOT NULL
      AND (host_user_id IN ({$idsSql}) OR guest_user_id IN ({$idsSql}))
      AND updated_at >= '{$weekStart} 00:00:00' - INTERVAL 1 DAY
") as $m) {
    if ($m['status'] !== 'finished' || $m['winner'] === null || (int)$m['winner'] === 0) {
        continue;
    }
    $winSlot = (int)$m['winner'];
    $hostId = (int)$m['host_user_id'];
    $guestId = (int)$m['guest_user_id'];
    $winnerId = $winSlot === 1 ? $hostId : $guestId;
    $loserId  = $winSlot === 1 ? $guestId : $hostId;
    $winnerName = $winSlot === 1 ? (string)$m['host_name'] : (string)$m['guest_name'];
    $playedDate = substr((string)$m['updated_at'], 0, 10);

    if ($playedDate === date('Y-m-d', strtotime('-1 day')) && isset($users[$loserId])) {
        $sig[$loserId]['ctx_c4_lost'] = ['opponent' => funFirstName($winnerName, 'Your opponent')];
    }
    if ($playedDate >= $weekStart && isset($users[$winnerId])) {
        $sig[$winnerId]['_c4_wins'] = ($sig[$winnerId]['_c4_wins'] ?? 0) + 1;
    }
}
foreach ($users as $uid => $_) {
    if (($sig[$uid]['_c4_wins'] ?? 0) >= 3) {
        $sig[$uid]['ctx_c4_champ'] = [];
    }
    unset($sig[$uid]['_c4_wins']);
}

// Lonely board: has played Connect Four before (vs AI or people) but not in 14+ days
foreach ($fetchAll("
    SELECT uid, MAX(last_played) AS last_played FROM (
        SELECT user_id AS uid, MAX(played_at) AS last_played FROM game_scores
        WHERE game = 'connect_four' AND user_id IN ({$idsSql}) GROUP BY user_id
        UNION ALL
        SELECT host_user_id AS uid, MAX(updated_at) FROM game_matches
        WHERE game = 'connect_four' AND host_user_id IN ({$idsSql}) GROUP BY host_user_id
        UNION ALL
        SELECT guest_user_id AS uid, MAX(updated_at) FROM game_matches
        WHERE game = 'connect_four' AND guest_user_id IN ({$idsSql}) GROUP BY guest_user_id
    ) x GROUP BY uid
") as $r) {
    if ($r['last_played'] && strtotime((string)$r['last_played']) < strtotime('-14 days')) {
        $sig[(int)$r['uid']]['ctx_c4_lonely'] = [];
    }
}

// C. On-time streak: last 5 attendance days (incl. today) all present & not late; morning only
if ($hour < 14) {
    $recent = [];
    foreach ($fetchAll("
        SELECT user_id, attendance_date, status, is_late
        FROM attendance_records
        WHERE user_id IN ({$idsSql})
          AND attendance_date >= '{$today}' - INTERVAL 14 DAY
          AND attendance_date <= '{$today}'
          AND status NOT IN ('holiday', 'on_leave')
        ORDER BY user_id, attendance_date DESC
    ") as $r) {
        $recent[(int)$r['user_id']][] = $r;
    }
    foreach ($recent as $uid => $rows) {
        if (count($rows) < 5 || $rows[0]['attendance_date'] !== $today) {
            continue;
        }
        $ok = true;
        foreach (array_slice($rows, 0, 5) as $row) {
            if ($row['status'] !== 'present' || (int)$row['is_late'] !== 0) {
                $ok = false;
                break;
            }
        }
        if ($ok) {
            $sig[$uid]['ctx_ontime_streak'] = [];
        }
    }
}

// D. Feature discovery ("Have you discovered...?")
// Prioritize features the user hasn't tried yet, with a 3-day global cooldown
// between feature tips and a ~45% mix rate so funny/creepy jokes still shine.
$everPlayedGame = [];
foreach ($fetchAll("
    SELECT DISTINCT uid FROM (
        SELECT user_id AS uid FROM game_scores WHERE user_id IN ({$idsSql})
        UNION
        SELECT host_user_id AS uid FROM game_matches WHERE host_user_id IN ({$idsSql})
        UNION
        SELECT guest_user_id AS uid FROM game_matches WHERE guest_user_id IN ({$idsSql})
    ) x WHERE uid IS NOT NULL
") as $r) {
    $everPlayedGame[(int)$r['uid']] = true;
}

$recentDprUsers = [];
foreach ($fetchAll("
    SELECT DISTINCT user_id FROM daily_progress_reports
    WHERE user_id IN ({$idsSql})
      AND report_date >= '{$today}' - INTERVAL 14 DAY
") as $r) {
    $recentDprUsers[(int)$r['user_id']] = true;
}

$allFeatKeys = array_values(array_filter(
    array_keys(FUN_TRIGGERS),
    static fn($k) => strpos($k, 'feat_') === 0
));
$featGlobalCut = strtotime('-3 days');

foreach ($users as $uid => $_) {
    // Global 3-day cooldown across all feature-discovery tips
    $recentFeat = false;
    foreach ($allFeatKeys as $fk) {
        $last = $triggerLast[$uid][$fk] ?? '';
        if ($last !== '' && strtotime($last) > $featGlobalCut) {
            $recentFeat = true;
            break;
        }
    }
    if ($recentFeat) {
        continue;
    }

    // Mix feature tips (~45%) with generic jokes (~55%) when no higher-priority trigger applies
    if (!$force && mt_rand(1, 100) > 45) {
        continue;
    }

    // Filter to feature tips not on their own individual cooldown
    $eligibleFeats = [];
    foreach ($allFeatKeys as $fk) {
        $last = $triggerLast[$uid][$fk] ?? '';
        if ($last !== '' && strtotime($last) > strtotime('-' . FUN_TRIGGERS[$fk]['cooldown'] . ' days')) {
            continue;
        }
        $eligibleFeats[] = $fk;
    }
    if (empty($eligibleFeats)) {
        continue;
    }

    // Prefer genuinely undiscovered features first (Entertainment Hub, DPR)
    $undiscovered = [];
    if (empty($everPlayedGame[$uid]) && in_array('feat_entertainment', $eligibleFeats, true)) {
        $undiscovered[] = 'feat_entertainment';
    }
    if (empty($recentDprUsers[$uid]) && in_array('feat_dpr', $eligibleFeats, true)) {
        $undiscovered[] = 'feat_dpr';
    }

    $pool = !empty($undiscovered) ? $undiscovered : $eligibleFeats;
    $chosenFeat = $pool[array_rand($pool)];
    $sig[$uid][$chosenFeat] = [];
}

// ---------------------------------------------------------------------------
// Pick & send
// ---------------------------------------------------------------------------
$logStmt  = $conn->prepare("INSERT INTO push_fun_log (user_id, message_key, sent_at) VALUES (?, ?, ?)");
$minGapTs = time() - (FUN_MIN_GAP_HOURS * 3600);

foreach ($users as $uid => $fullName) {
    $stat = $todayStats[$uid] ?? ['cnt' => 0, 'last' => ''];
    if ($stat['cnt'] >= FUN_MAX_PER_DAY || ($stat['last'] !== '' && strtotime($stat['last']) > $minGapTs)) {
        $summary['capped']++;
        continue;
    }

    // Applicable triggers (respecting per-trigger cooldowns)
    $applicable = [];
    foreach ($sig[$uid] ?? [] as $trigger => $vars) {
        if (!isset(FUN_TRIGGERS[$trigger])) {
            continue;
        }
        $last = $triggerLast[$uid][$trigger] ?? '';
        if ($last !== '' && strtotime($last) > strtotime('-' . FUN_TRIGGERS[$trigger]['cooldown'] . ' days')) {
            continue;
        }
        $applicable[$trigger] = $vars;
    }

    $chance = FUN_RUN_CHANCE;
    foreach (array_keys($applicable) as $trigger) {
        $chance = max($chance, (float)FUN_TRIGGERS[$trigger]['chance']);
    }

    if (!$force && (mt_rand() / mt_getrandmax()) > $chance) {
        $summary['skipped']++;
        continue;
    }

    $firstName = funFirstName($fullName);
    $url = 'admin/index.php';

    if (!empty($applicable)) {
        // Highest priority trigger wins; ties broken randomly
        $triggers = array_keys($applicable);
        shuffle($triggers);
        usort($triggers, static fn($a, $b) => FUN_TRIGGERS[$b]['priority'] <=> FUN_TRIGGERS[$a]['priority']);
        $trigger = $triggers[0];
        $vars = $applicable[$trigger];
        $def = FUN_TRIGGERS[$trigger];
        [$title, $body] = $def['variants'][array_rand($def['variants'])];
        $logKey = $trigger . (isset($vars['_id']) ? ':' . $vars['_id'] : '');
        $url = $def['url'];
        $replace = ['{name}' => $firstName];
        foreach ($vars as $k => $v) {
            if ($k[0] !== '_') {
                $replace['{' . $k . '}'] = (string)$v;
            }
        }
        $title = strtr($title, $replace);
        $body  = strtr($body, $replace);
    } else {
        // Generic rotation: prefer jokes never seen; otherwise the oldest third
        $seen = $genericSeen[$uid] ?? [];
        $unseen = array_values(array_diff($poolKeys, array_keys($seen)));
        if (!empty($unseen)) {
            $logKey = $unseen[array_rand($unseen)];
        } else {
            asort($seen);
            $oldest = array_slice(array_keys($seen), 0, max(1, (int)floor(count($seen) / 3)));
            $logKey = $oldest[array_rand($oldest)];
        }
        [$title, $body] = FUN_MESSAGES[$logKey];
        $title = str_replace('{name}', $firstName, $title);
        $body  = str_replace('{name}', $firstName, $body);
    }

    $summary['attempted']++;
    if ($dryRun) {
        $summary['sends'][] = [
            'user_id'  => $uid,
            'key'      => $logKey,
            'title'    => $title,
            'body'     => $body,
            'url'      => $url,
            'matching' => array_keys($applicable),
        ];
        continue;
    }

    $delivery = PushService::sendToUsers(
        $conn,
        [$uid],
        'fun_nudges',
        $title,
        $body,
        $url,
        [
            'tag'     => 'fun-nudge-' . $uid . '-' . time(),
            'urgency' => 'low',
            'ttl'     => 3600, // stale jokes aren't funny: drop if undelivered within an hour
            'data'    => ['nudge_key' => $logKey],
        ]
    );

    if (($delivery['sent'] ?? 0) > 0) {
        $summary['delivered']++;
        $now = date('Y-m-d H:i:s');
        if ($logStmt) {
            $logStmt->bind_param('iss', $uid, $logKey, $now);
            $logStmt->execute();
        }
        $summary['sends'][] = ['user_id' => $uid, 'key' => $logKey, 'devices' => $delivery['sent']];
    }
}

if ($logStmt) {
    $logStmt->close();
}

// Housekeeping: keep the log small
if (!$dryRun && mt_rand(1, 24) === 1) {
    @$conn->query("DELETE FROM push_fun_log WHERE sent_at < '" . date('Y-m-d H:i:s', strtotime('-180 days')) . "'");
}

funRespond($summary, $is_cli);
