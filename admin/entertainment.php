<?php
include 'dashboard_header.php';
require_once __DIR__ . '/../core/entertainment_schema.php';
ensure_entertainment_schema($conn);

// ── Initial Leaderboard & Personal Stats ──────────────────────────────────────
$uid             = (int)($_SESSION['user_id'] ?? 0);
$currentUsername = (string)($_SESSION['username'] ?? 'Player');
$currentName     = (string)($_SESSION['name'] ?? $currentUsername);

$topBubble = [];
$bRes = $conn->query("SELECT username, score, played_at FROM game_scores WHERE game='bubble_shooter' ORDER BY score DESC, played_at DESC LIMIT 10");
if ($bRes) {
    $topBubble = $bRes->fetch_all(MYSQLI_ASSOC);
}
$bubblePlays = (int)($conn->query("SELECT COUNT(*) AS c FROM game_scores WHERE game='bubble_shooter'")->fetch_assoc()['c'] ?? 0);

$myBubbleBest = 0;
if ($uid > 0) {
    $bs = $conn->prepare("SELECT MAX(score) AS s FROM game_scores WHERE game='bubble_shooter' AND user_id = ?");
    if ($bs) {
        $bs->bind_param('i', $uid);
        $bs->execute();
        $myBubbleBest = (int)($bs->get_result()->fetch_assoc()['s'] ?? 0);
        $bs->close();
    }
}

$topC4 = [];
$cRes = $conn->query("SELECT username, display_name, wins, losses, draws, win_streak, best_streak, rating FROM game_mp_stats WHERE game='connect_four' ORDER BY rating DESC, wins DESC, best_streak DESC LIMIT 10");
if ($cRes) {
    $topC4 = $cRes->fetch_all(MYSQLI_ASSOC);
}
$c4Matches = (int)($conn->query("SELECT COUNT(*) AS c FROM game_matches WHERE game='connect_four' AND status='finished'")->fetch_assoc()['c'] ?? 0);

$myC4 = ['wins' => 0, 'losses' => 0, 'draws' => 0, 'rating' => 1000, 'best_streak' => 0];
if ($uid > 0) {
    $cs = $conn->prepare("SELECT wins, losses, draws, rating, best_streak FROM game_mp_stats WHERE game='connect_four' AND user_id = ? LIMIT 1");
    if ($cs) {
        $cs->bind_param('i', $uid);
        $cs->execute();
        if ($row = $cs->get_result()->fetch_assoc()) {
            $myC4 = [
                'wins'        => (int)$row['wins'],
                'losses'      => (int)$row['losses'],
                'draws'       => (int)$row['draws'],
                'rating'      => (int)$row['rating'],
                'best_streak' => (int)$row['best_streak'],
            ];
        }
        $cs->close();
    }
}

$assetV  = time();
$baseUrl = defined('BASE_URL') ? BASE_URL : '../';
?>
<link rel="stylesheet" href="<?= htmlspecialchars($baseUrl, ENT_QUOTES) ?>assets/css/entertainment.css?v=<?= $assetV ?>">

<div class="ent-wrap">

    <!-- ── Clean Native Workspace Header ───────────────────────────────────── -->
    <div class="ent-topbar">
        <div class="ent-title-group">
            <div class="ent-title-icon"><i class="fas fa-gamepad"></i></div>
            <div>
                <h1 class="ent-title" id="entPageTitle">Entertainment Hub</h1>
                <p class="ent-subtitle" id="entPageSubtitle">Choose a game to jump in</p>
            </div>
        </div>

        <div class="ent-topbar-controls">
            <button type="button" class="ent-back-btn hidden" id="entBackBtn">
                <i class="fas fa-arrow-left"></i>
                <span>All Games</span>
            </button>

            <button type="button" class="ent-icon-btn active" id="entSfxToggle" title="Toggle Sound Effects" aria-label="Toggle Sound Effects">
                <i class="fas fa-volume-up" id="entSfxIcon"></i>
            </button>
        </div>
    </div>

    <!-- ════════════════════════════════════════════════════════════════════════
         HUB HOME: 2 CUSTOM COVER GAME CARDS
    ════════════════════════════════════════════════════════════════════════ -->
    <section class="ent-hub-view" id="entHubView">
        <div class="ent-cards-grid">

            <!-- Card 1: Bubble Shooter -->
            <article class="ent-game-card" role="button" tabindex="0" data-open-game="bubble" aria-label="Open Bubble Shooter">
                <div class="ent-cover-wrap">
                    <svg class="ent-cover-svg" viewBox="0 0 640 360" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                        <defs>
                            <linearGradient id="bsBg" x1="0" y1="0" x2="1" y2="1">
                                <stop offset="0%" stop-color="#022a28"/>
                                <stop offset="55%" stop-color="#03423f"/>
                                <stop offset="100%" stop-color="#012423"/>
                            </linearGradient>
                            <radialGradient id="bsGlow" cx="62%" cy="38%" r="48%">
                                <stop offset="0%" stop-color="#b8f35a" stop-opacity="0.22"/>
                                <stop offset="100%" stop-color="#b8f35a" stop-opacity="0"/>
                            </radialGradient>
                            <radialGradient id="bCoral" cx="35%" cy="30%" r="68%">
                                <stop offset="0%" stop-color="#ffa6b8"/>
                                <stop offset="45%" stop-color="#e84865"/>
                                <stop offset="100%" stop-color="#941630"/>
                            </radialGradient>
                            <radialGradient id="bCyan" cx="35%" cy="30%" r="68%">
                                <stop offset="0%" stop-color="#a8f0fc"/>
                                <stop offset="45%" stop-color="#16b8d4"/>
                                <stop offset="100%" stop-color="#0b6273"/>
                            </radialGradient>
                            <radialGradient id="bLime" cx="35%" cy="30%" r="68%">
                                <stop offset="0%" stop-color="#e5ffb8"/>
                                <stop offset="45%" stop-color="#9be545"/>
                                <stop offset="100%" stop-color="#41780e"/>
                            </radialGradient>
                            <radialGradient id="bAmber" cx="35%" cy="30%" r="68%">
                                <stop offset="0%" stop-color="#ffeda8"/>
                                <stop offset="45%" stop-color="#f5b82e"/>
                                <stop offset="100%" stop-color="#996406"/>
                            </radialGradient>
                            <radialGradient id="bIris" cx="35%" cy="30%" r="68%">
                                <stop offset="0%" stop-color="#ddd0ff"/>
                                <stop offset="45%" stop-color="#8b6cf6"/>
                                <stop offset="100%" stop-color="#48299e"/>
                            </radialGradient>
                            <radialGradient id="bTerra" cx="35%" cy="30%" r="68%">
                                <stop offset="0%" stop-color="#ffccb0"/>
                                <stop offset="45%" stop-color="#f07c41"/>
                                <stop offset="100%" stop-color="#96390c"/>
                            </radialGradient>
                        </defs>

                        <rect width="640" height="360" fill="url(#bsBg)"/>
                        <rect width="640" height="360" fill="url(#bsGlow)"/>

                        <!-- Subtle vertical rails -->
                        <g stroke="#ffffff" stroke-opacity="0.05" stroke-width="1">
                            <line x1="80" y1="0" x2="80" y2="360"/>
                            <line x1="160" y1="0" x2="160" y2="360"/>
                            <line x1="240" y1="0" x2="240" y2="360"/>
                            <line x1="320" y1="0" x2="320" y2="360"/>
                            <line x1="400" y1="0" x2="400" y2="360"/>
                            <line x1="480" y1="0" x2="480" y2="360"/>
                            <line x1="560" y1="0" x2="560" y2="360"/>
                        </g>

                        <!-- Hexagonal Bubble Canopy (Top 3 Rows) -->
                        <g>
                            <!-- Row 0 -->
                            <circle cx="92"  cy="56" r="29" fill="url(#bCyan)"/>
                            <circle cx="152" cy="56" r="29" fill="url(#bCoral)"/>
                            <circle cx="212" cy="56" r="29" fill="url(#bCoral)"/>
                            <circle cx="272" cy="56" r="29" fill="url(#bLime)"/>
                            <circle cx="332" cy="56" r="29" fill="url(#bLime)"/>
                            <circle cx="392" cy="56" r="29" fill="url(#bAmber)"/>
                            <circle cx="452" cy="56" r="29" fill="url(#bIris)"/>
                            <circle cx="512" cy="56" r="29" fill="url(#bCyan)"/>
                            <circle cx="572" cy="56" r="29" fill="url(#bTerra)"/>
                            <!-- Row 1 (hex offset) -->
                            <circle cx="122" cy="108" r="29" fill="url(#bAmber)"/>
                            <circle cx="182" cy="108" r="29" fill="url(#bCoral)"/>
                            <circle cx="242" cy="108" r="29" fill="url(#bCyan)"/>
                            <circle cx="302" cy="108" r="29" fill="url(#bLime)"/>
                            <circle cx="362" cy="108" r="29" fill="url(#bLime)"/>
                            <circle cx="422" cy="108" r="29" fill="url(#bIris)"/>
                            <circle cx="482" cy="108" r="29" fill="url(#bCoral)"/>
                            <circle cx="542" cy="108" r="29" fill="url(#bAmber)"/>
                            <!-- Row 2 -->
                            <circle cx="152" cy="160" r="29" fill="url(#bIris)"/>
                            <circle cx="212" cy="160" r="29" fill="url(#bCyan)"/>
                            <circle cx="332" cy="160" r="29" fill="url(#bLime)" stroke="#b8f35a" stroke-width="2.5"/>
                            <circle cx="392" cy="160" r="29" fill="url(#bTerra)"/>
                            <circle cx="452" cy="160" r="29" fill="url(#bCoral)"/>
                        </g>

                        <!-- Glossy specular highlights on key bubbles -->
                        <g fill="#ffffff" fill-opacity="0.38">
                            <ellipse cx="143" cy="46" rx="9" ry="5" transform="rotate(-32 143 46)"/>
                            <ellipse cx="203" cy="46" rx="9" ry="5" transform="rotate(-32 203 46)"/>
                            <ellipse cx="263" cy="46" rx="9" ry="5" transform="rotate(-32 263 46)"/>
                            <ellipse cx="323" cy="46" rx="9" ry="5" transform="rotate(-32 323 46)"/>
                            <ellipse cx="293" cy="98" rx="9" ry="5" transform="rotate(-32 293 98)"/>
                            <ellipse cx="353" cy="98" rx="9" ry="5" transform="rotate(-32 353 98)"/>
                            <ellipse cx="323" cy="150" rx="9" ry="5" transform="rotate(-32 323 150)"/>
                            <ellipse cx="443" cy="150" rx="9" ry="5" transform="rotate(-32 443 150)"/>
                        </g>

                        <!-- Pop sparkles around matched lime cluster -->
                        <g fill="#b8f35a">
                            <circle cx="292" cy="166" r="4" opacity="0.9"/>
                            <circle cx="372" cy="144" r="3" opacity="0.8"/>
                            <circle cx="356" cy="192" r="2.5" opacity="0.7"/>
                            <path d="M278 136 l3 7 7 3 -7 3 -3 7 -3-7 -7-3 7-3z" opacity="0.9"/>
                        </g>

                        <!-- Aim laser bank trajectory -->
                        <polyline points="320,322 508,232 365,196" fill="none" stroke="#b8f35a" stroke-width="3" stroke-dasharray="7 9" stroke-linecap="round" opacity="0.75"/>
                        <!-- Ghost landing target ring -->
                        <circle cx="356" cy="194" r="26" fill="none" stroke="#b8f35a" stroke-width="2.5" stroke-dasharray="5 5" opacity="0.65"/>

                        <!-- Launcher turret at bottom center -->
                        <rect x="0" y="298" width="640" height="62" fill="#011f1e" fill-opacity="0.72"/>
                        <g transform="translate(320,326) rotate(42)">
                            <rect x="-13" y="-52" width="26" height="44" rx="8" fill="#0c524f" stroke="#b8f35a" stroke-opacity="0.55" stroke-width="2"/>
                        </g>
                        <circle cx="320" cy="326" r="34" fill="#023836" stroke="#b8f35a" stroke-opacity="0.45" stroke-width="2.5"/>
                        <circle cx="320" cy="326" r="24" fill="url(#bLime)"/>
                        <ellipse cx="312" cy="318" rx="8" ry="4.5" fill="#ffffff" fill-opacity="0.42" transform="rotate(-32 312 318)"/>

                        <!-- Next bubble dock -->
                        <circle cx="222" cy="330" r="22" fill="#023836" stroke="#ffffff" stroke-opacity="0.2" stroke-width="1.8"/>
                        <circle cx="222" cy="330" r="15" fill="url(#bCoral)"/>
                    </svg>

                    <div class="ent-cover-badges">
                        <span class="ent-cover-pill"><i class="fas fa-user"></i> Solo Arcade</span>
                    </div>
                </div>

                <div class="ent-card-body">
                    <div class="ent-card-copy">
                        <h2>Bubble Shooter</h2>
                        <p>Aim bank shots, pop matching color clusters, trigger avalanches, and unlock Bomb &amp; Rainbow orbs on 3× combos.</p>
                    </div>
                    <div class="ent-card-meta-row">
                        <div class="ent-card-stat">
                            <span class="ent-card-stat-lbl">Your Best</span>
                            <span class="ent-card-stat-val" id="hubBubbleBest"><?= $myBubbleBest ? number_format($myBubbleBest) : 'No score yet' ?></span>
                        </div>
                        <span class="ent-play-cta">Play Now <i class="fas fa-arrow-right"></i></span>
                    </div>
                </div>
            </article>

            <!-- Card 2: Connect Four -->
            <article class="ent-game-card" role="button" tabindex="0" data-open-game="connect4" aria-label="Open Connect Four">
                <div class="ent-cover-wrap">
                    <svg class="ent-cover-svg" viewBox="0 0 640 360" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                        <defs>
                            <linearGradient id="c4Bg" x1="0" y1="0" x2="1" y2="1">
                                <stop offset="0%" stop-color="#eef5f4"/>
                                <stop offset="100%" stop-color="#dceae8"/>
                            </linearGradient>
                            <linearGradient id="c4Board" x1="0" y1="0" x2="0" y2="1">
                                <stop offset="0%" stop-color="#035e5b"/>
                                <stop offset="55%" stop-color="#024442"/>
                                <stop offset="100%" stop-color="#013130"/>
                            </linearGradient>
                            <radialGradient id="dRed" cx="35%" cy="30%" r="68%">
                                <stop offset="0%" stop-color="#ff99b0"/>
                                <stop offset="45%" stop-color="#e11d48"/>
                                <stop offset="100%" stop-color="#881337"/>
                            </radialGradient>
                            <radialGradient id="dGold" cx="35%" cy="30%" r="68%">
                                <stop offset="0%" stop-color="#fef08a"/>
                                <stop offset="45%" stop-color="#eab308"/>
                                <stop offset="100%" stop-color="#9a5c04"/>
                            </radialGradient>
                            <filter id="c4Shadow" x="-10%" y="-10%" width="120%" height="125%">
                                <feDropShadow dx="0" dy="14" stdDeviation="12" flood-color="#024442" flood-opacity="0.22"/>
                            </filter>
                        </defs>

                        <rect width="640" height="360" fill="url(#c4Bg)"/>
                        <!-- Subtle soft decorative circles -->
                        <circle cx="96" cy="290" r="110" fill="#024442" fill-opacity="0.05"/>
                        <circle cx="560" cy="70" r="95" fill="#b8f35a" fill-opacity="0.2"/>

                        <!-- Floating disc poised above column 4 -->
                        <circle cx="384" cy="40" r="21" fill="url(#dGold)"/>
                        <circle cx="384" cy="40" r="14" fill="none" stroke="#fef9c3" stroke-opacity="0.55" stroke-width="2"/>
                        <path d="M378 68 l6 7 6-7" fill="none" stroke="#024442" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" opacity="0.45"/>

                        <!-- Physical Brand-Teal Connect Four Board -->
                        <g filter="url(#c4Shadow)">
                            <rect x="116" y="82" width="408" height="248" rx="18" fill="url(#c4Board)" stroke="#b8f35a" stroke-opacity="0.35" stroke-width="2"/>
                            <!-- Base feet -->
                            <rect x="106" y="322" width="428" height="14" rx="7" fill="#012a29"/>
                        </g>

                        <!-- 7x4 visible tabletop rows of slots & discs -->
                        <g>
                            <!-- Row 0 (top) -->
                            <circle cx="160" cy="120" r="21" fill="#e2eceb"/>
                            <circle cx="216" cy="120" r="21" fill="#e2eceb"/>
                            <circle cx="272" cy="120" r="21" fill="#e2eceb"/>
                            <circle cx="328" cy="120" r="21" fill="#e2eceb"/>
                            <circle cx="384" cy="120" r="21" fill="#e2eceb"/>
                            <circle cx="440" cy="120" r="21" fill="url(#dRed)"/>
                            <circle cx="496" cy="120" r="21" fill="#e2eceb"/>

                            <!-- Row 1 -->
                            <circle cx="160" cy="176" r="21" fill="#e2eceb"/>
                            <circle cx="216" cy="176" r="21" fill="#e2eceb"/>
                            <circle cx="272" cy="176" r="21" fill="url(#dGold)"/>
                            <circle cx="328" cy="176" r="21" fill="#e2eceb"/>
                            <circle cx="384" cy="176" r="21" fill="url(#dRed)"/>
                            <circle cx="440" cy="176" r="21" fill="url(#dGold)"/>
                            <circle cx="496" cy="176" r="21" fill="#e2eceb"/>

                            <!-- Row 2 -->
                            <circle cx="160" cy="232" r="21" fill="#e2eceb"/>
                            <circle cx="216" cy="232" r="21" fill="url(#dGold)"/>
                            <circle cx="272" cy="232" r="21" fill="url(#dRed)"/>
                            <circle cx="328" cy="232" r="21" fill="url(#dRed)"/>
                            <circle cx="384" cy="232" r="21" fill="url(#dGold)"/>
                            <circle cx="440" cy="232" r="21" fill="url(#dRed)"/>
                            <circle cx="496" cy="232" r="21" fill="#e2eceb"/>

                            <!-- Row 3 (bottom) -->
                            <circle cx="160" cy="288" r="21" fill="url(#dGold)"/>
                            <circle cx="216" cy="288" r="21" fill="url(#dRed)"/>
                            <circle cx="272" cy="288" r="21" fill="url(#dRed)"/>
                            <circle cx="328" cy="288" r="21" fill="url(#dGold)"/>
                            <circle cx="384" cy="288" r="21" fill="url(#dRed)"/>
                            <circle cx="440" cy="288" r="21" fill="url(#dGold)"/>
                            <circle cx="496" cy="288" r="21" fill="url(#dGold)"/>
                        </g>

                        <!-- Winning 4-in-a-row diagonal glow rings (Red: (272,288)->(328,232)->(384,176)->(440,120)) -->
                        <g fill="none" stroke="#b8f35a" stroke-width="4">
                            <circle cx="272" cy="288" r="22.5"/>
                            <circle cx="328" cy="232" r="22.5"/>
                            <circle cx="384" cy="176" r="22.5"/>
                            <circle cx="440" cy="120" r="22.5"/>
                        </g>
                        <line x1="272" y1="288" x2="440" y2="120" stroke="#b8f35a" stroke-width="3" stroke-dasharray="6 6" opacity="0.7"/>
                    </svg>

                    <div class="ent-cover-badges">
                        <span class="ent-cover-pill"><i class="fas fa-users"></i> 1v1 Multiplayer · vs AI</span>
                        <span class="ent-cover-pill live hidden" id="c4HubLiveBadge">
                            <span class="ent-live-dot"></span>
                            <span id="c4HubLiveText">1 open room</span>
                        </span>
                    </div>
                </div>

                <div class="ent-card-body">
                    <div class="ent-card-copy">
                        <h2>Connect Four</h2>
                        <p>Challenge teammates live in private 1v1 rooms with instant rematches and rankings, or practice solo against AI.</p>
                    </div>
                    <div class="ent-card-meta-row">
                        <div class="ent-card-stat">
                            <span class="ent-card-stat-lbl">Your Rating</span>
                            <span class="ent-card-stat-val" id="hubC4Stat"><?= (int)$myC4['rating'] ?> pts · <?= (int)$myC4['wins'] ?>W-<?= (int)$myC4['losses'] ?>L</span>
                        </div>
                        <span class="ent-play-cta">Play Now <i class="fas fa-arrow-right"></i></span>
                    </div>
                </div>
            </article>

        </div>
    </section>

    <!-- ════════════════════════════════════════════════════════════════════════
         PANEL 1: BUBBLE SHOOTER (Focused Single-Game View)
    ════════════════════════════════════════════════════════════════════════ -->
    <section class="ent-game-panel" id="panel-bubble">

        <!-- Main Game Card -->
        <div class="ent-card">
            <div class="ent-card-head">
                <div class="ent-card-title">
                    <i class="fas fa-dot-circle"></i> Bubble Shooter
                </div>
                <div class="ent-head-meta">
                    <span class="ent-metric">Level <strong id="bsLevelBadge">1</strong></span>
                    <span class="ent-metric combo" id="bsComboBadge">2× Combo</span>
                    <span class="ent-metric accent">Score <strong id="bsScoreBadge">0</strong></span>
                </div>
            </div>

            <div class="ent-stage stage-bubble">
                <canvas id="bubbleCanvas"></canvas>

                <!-- Start / Pause / Game Over Overlay -->
                <div class="ent-overlay dark" id="bsOverlay">
                    <div class="ent-ov-card">
                        <div class="ent-ov-icon"><i class="fas fa-dot-circle" id="bsOvIcon"></i></div>
                        <h2 class="ent-ov-title" id="bsOvTitle">Bubble Shooter</h2>
                        <p class="ent-ov-msg" id="bsOvMsg">Match 3 or more bubbles to pop them. Drag to aim on mobile, release to fire.</p>
                        <div class="ent-ov-rank" id="bsOvRank" style="display:none;"></div>
                        <div class="ent-ov-saving" id="bsOvSaving" style="display:none;">Saving score…</div>
                        <div style="margin-top:16px;display:flex;gap:8px;justify-content:center;flex-wrap:wrap;">
                            <button type="button" class="ent-btn ent-btn-primary" id="bsStartBtn">
                                <i class="fas fa-play"></i> Start Game
                            </button>
                            <button type="button" class="ent-btn ent-btn-ghost" id="bsRestartOvBtn" style="display:none;">
                                <i class="fas fa-redo"></i> Restart
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="ent-card-foot">
                <div class="ent-hint desktop-only">
                    <kbd>Mouse</kbd> / <kbd>←</kbd><kbd>→</kbd> Aim · <kbd>Click</kbd> / <kbd>Space</kbd> Shoot · <kbd>S</kbd> Swap · <kbd>P</kbd> Pause
                </div>
                <div class="ent-foot-actions">
                    <button type="button" class="ent-btn ent-btn-ghost ent-btn-sm" id="bsSwapBtn">
                        <i class="fas fa-exchange-alt"></i> Swap Orb
                    </button>
                    <button type="button" class="ent-btn ent-btn-ghost ent-btn-sm" id="bsPauseBtn">
                        <i class="fas fa-pause"></i> Pause
                    </button>
                    <button type="button" class="ent-btn ent-btn-ghost ent-btn-sm" id="bsResetBtn">
                        <i class="fas fa-redo"></i> Reset
                    </button>
                </div>
            </div>
        </div>

        <!-- Contextual Bubble Shooter Sidebar -->
        <aside class="ent-side-stack">
            <div class="ent-card">
                <div class="ent-card-head">
                    <div class="ent-card-title"><i class="fas fa-trophy"></i> Leaderboard</div>
                    <span class="ent-lb-muted" id="bubblePlaysCount"><?= $bubblePlays ?> plays</span>
                </div>
                <div class="ent-my-strip">
                    <span>Your Personal Best</span>
                    <strong id="myBubbleBest"><?= $myBubbleBest ? number_format($myBubbleBest) : '—' ?></strong>
                </div>
                <div id="bubbleLbWrap">
                    <?php if (empty($topBubble)): ?>
                        <div class="ent-lb-empty">No scores yet — play a round to set the first record.</div>
                    <?php else: ?>
                        <table class="ent-lb-tbl">
                            <thead>
                                <tr>
                                    <th style="width:42px">#</th>
                                    <th>Player</th>
                                    <th class="r">Score</th>
                                    <th class="r">Date</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($topBubble as $i => $row): $n = $i + 1; $isMe = ($row['username'] === $currentUsername); ?>
                                <tr class="<?= $isMe ? 'is-me' : '' ?>">
                                    <td><span class="ent-rank-pill <?= $n <= 3 ? 'r' . $n : '' ?>"><?= $n ?></span></td>
                                    <td><?= htmlspecialchars($row['username']) ?></td>
                                    <td class="r ent-lb-num"><?= number_format((int)$row['score']) ?></td>
                                    <td class="r ent-lb-muted"><?= date('M d', strtotime($row['played_at'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>

            <div class="ent-card">
                <div class="ent-card-head">
                    <div class="ent-card-title"><i class="fas fa-lightbulb"></i> Quick Tips</div>
                </div>
                <div class="ent-tips-body">
                    <div class="ent-tip-row">
                        <span class="ent-tip-dot"><i class="fas fa-bolt"></i></span>
                        <span>Chain <strong>3× combos</strong> to unlock a <strong>Bomb</strong> or <strong>Rainbow</strong> orb.</span>
                    </div>
                    <div class="ent-tip-row">
                        <span class="ent-tip-dot"><i class="fas fa-exchange-alt"></i></span>
                        <span>Tap <strong>Swap Orb</strong> (or press <strong>S</strong>) anytime to switch your active and next color.</span>
                    </div>
                    <div class="ent-tip-row">
                        <span class="ent-tip-dot"><i class="fas fa-mobile-alt"></i></span>
                        <span>On touch screens, drag downward below the launcher to cancel a shot.</span>
                    </div>
                </div>
            </div>
        </aside>

    </section>

    <!-- ════════════════════════════════════════════════════════════════════════
         PANEL 2: CONNECT FOUR (Live 1v1 Multiplayer + AI)
    ════════════════════════════════════════════════════════════════════════ -->
    <section class="ent-game-panel" id="panel-connect4">

        <!-- Main Game Card -->
        <div class="ent-card">
            <div class="ent-card-head">
                <div class="ent-card-title">
                    <i class="fas fa-chess-board"></i> Connect Four
                </div>
                <div class="c4-mode-pills">
                    <button type="button" class="c4-mode-pill active" data-c4-mode="online">
                        <i class="fas fa-globe"></i> Online 1v1
                    </button>
                    <button type="button" class="c4-mode-pill" data-c4-mode="ai">
                        <i class="fas fa-robot"></i> vs AI
                    </button>
                </div>
            </div>

            <!-- Matchup & Turn Bar -->
            <div class="c4-matchbar" id="c4Subbar">
                <div class="c4-players" id="c4PlayersStrip">
                    <span class="c4-player-tag"><span class="c4-disc p1"></span> Red (Host)</span>
                    <span class="c4-vs">vs</span>
                    <span class="c4-player-tag"><span class="c4-disc p2"></span> Gold (Guest)</span>
                </div>
                <div class="ent-head-meta" id="c4SubRight">
                    <span class="c4-status-pill">Lobby</span>
                </div>
            </div>

            <div class="ent-stage">
                <canvas id="c4Canvas"></canvas>

                <!-- Floating Live Emoji Reactions Layer -->
                <div class="c4-reaction-layer" id="c4ReactionLayer" aria-live="polite"></div>

                <!-- Online Lobby Overlay -->
                <div class="ent-overlay light" id="c4LobbyOverlay">
                    <div class="c4-lobby-card">
                        <div>
                            <h3 class="c4-lobby-title">Multiplayer Lobby</h3>
                            <p class="c4-lobby-sub">Start a room or join an open teammate match</p>
                        </div>

                        <div class="c4-rejoin-bar" id="c4RejoinAlert" style="display:none;">
                            <span id="c4RejoinText">Active match found</span>
                            <button type="button" class="ent-btn ent-btn-primary ent-btn-sm" id="c4RejoinBtn">Rejoin</button>
                        </div>

                        <div class="c4-privacy-row">
                            <div class="c4-privacy-pills" role="radiogroup" aria-label="Room privacy">
                                <button type="button" class="c4-privacy-btn active" data-c4-privacy="public" aria-checked="true">
                                    <i class="fas fa-globe"></i> Public
                                </button>
                                <button type="button" class="c4-privacy-btn" data-c4-privacy="private" aria-checked="false">
                                    <i class="fas fa-lock"></i> Private
                                </button>
                            </div>
                            <span class="c4-privacy-hint" id="c4PrivacyHint">Listed in lobby &amp; spectatable</span>
                        </div>

                        <div class="c4-lobby-row">
                            <button type="button" class="ent-btn ent-btn-primary" id="c4CreateRoomBtn">
                                <i class="fas fa-plus"></i> Create Room
                            </button>
                            <div class="c4-code-form">
                                <input type="text" id="c4CodeInput" class="c4-code-input" maxlength="6" placeholder="Code" autocomplete="off">
                                <button type="button" class="ent-btn ent-btn-lime ent-btn-sm" id="c4JoinCodeBtn">Join</button>
                            </div>
                        </div>

                        <div class="c4-lobby-err" id="c4LobbyErr"></div>

                        <div class="c4-rooms-box">
                            <div class="c4-rooms-head">
                                <span>Open Rooms</span>
                                <span id="c4RoomsCount">0 live</span>
                            </div>
                            <div class="c4-rooms-list" id="c4RoomsList">
                                <div class="c4-rooms-empty">Checking for open rooms…</div>
                            </div>
                        </div>

                        <div class="c4-rooms-box" id="c4LiveMatchesBox" style="display:none;">
                            <div class="c4-rooms-head">
                                <span><i class="fas fa-eye" style="margin-right:4px;color:var(--ent-primary);"></i> Live Matches · Spectate</span>
                                <span id="c4LiveMatchesCount">0 playing</span>
                            </div>
                            <div class="c4-rooms-list" id="c4LiveMatchesList"></div>
                        </div>
                    </div>
                </div>

                <!-- Waiting for Teammate Overlay -->
                <div class="ent-overlay light hidden" id="c4WaitingOverlay">
                    <div class="ent-ov-card">
                        <div class="ent-ov-icon"><i class="fas fa-hourglass-half fa-spin"></i></div>
                        <h3 class="ent-ov-title">Waiting for Opponent</h3>
                        <div style="margin-bottom:8px;">
                            <span class="c4-private-badge" id="c4WaitingPrivacyBadge"><i class="fas fa-globe"></i> Public Room</span>
                        </div>
                        <p class="ent-ov-msg" id="c4WaitingMsg">Share this room code with a teammate, or they can join directly from Open Rooms.</p>
                        <div class="c4-waiting-code" id="c4WaitingCode" title="Click to copy code">----</div>
                        <div style="display:flex;gap:8px;justify-content:center;flex-wrap:wrap;">
                            <button type="button" class="ent-btn ent-btn-primary ent-btn-sm" id="c4CopyCodeBtn">
                                <i class="fas fa-copy"></i> Copy Code
                            </button>
                            <button type="button" class="ent-btn ent-btn-danger ent-btn-sm" id="c4CancelRoomBtn">
                                <i class="fas fa-times"></i> Cancel Room
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Floating Finished Match Banner -->
                <div class="c4-result-bar hidden" id="c4ResultBanner">
                    <div>
                        <div class="c4-result-title" id="c4ResultTitle">You Win!</div>
                        <div class="c4-result-sub" id="c4ResultSub">4 in a row</div>
                    </div>
                    <div class="c4-result-actions" id="c4ResultActions"></div>
                </div>
            </div>

            <!-- Live Emoji Reaction Bar (shown during active / finished matches) -->
            <div class="c4-react-bar hidden" id="c4ReactBar" aria-label="Send reaction to opponent">
                <span class="c4-react-label"><i class="far fa-smile"></i> React</span>
                <div class="c4-react-btns">
                    <button type="button" class="c4-react-btn" data-c4-react="👏" title="Nice move">👏</button>
                    <button type="button" class="c4-react-btn" data-c4-react="😂" title="Haha">😂</button>
                    <button type="button" class="c4-react-btn" data-c4-react="🔥" title="On fire">🔥</button>
                    <button type="button" class="c4-react-btn" data-c4-react="😱" title="Whoa!">😱</button>
                    <button type="button" class="c4-react-btn" data-c4-react="🤔" title="Thinking">🤔</button>
                    <button type="button" class="c4-react-btn" data-c4-react="😎" title="Smooth">😎</button>
                    <button type="button" class="c4-react-btn" data-c4-react="😤" title="Intense">😤</button>
                    <button type="button" class="c4-react-btn" data-c4-react="🤝" title="Good game">🤝</button>
                </div>
            </div>

            <div class="ent-card-foot">
                <div class="ent-hint desktop-only" id="c4FootHint">Tap or click any column to drop your disc.</div>
                <div class="ent-foot-actions" id="c4FootActions">
                    <button type="button" class="ent-btn ent-btn-ghost ent-btn-sm" id="c4RefreshLobbyBtn">
                        <i class="fas fa-sync-alt"></i> Refresh Lobby
                    </button>
                </div>
            </div>
        </div>

        <!-- Contextual Connect Four Sidebar -->
        <aside class="ent-side-stack">
            <div class="ent-card">
                <div class="ent-card-head">
                    <div class="ent-card-title"><i class="fas fa-trophy"></i> Rankings</div>
                    <span class="ent-lb-muted" id="c4MatchesCount"><?= $c4Matches ?> matches</span>
                </div>
                <div class="ent-my-strip">
                    <span>Your Record</span>
                    <strong id="myC4Stats"><?= (int)$myC4['wins'] ?>W · <?= (int)$myC4['losses'] ?>L · <?= (int)$myC4['rating'] ?> pts</strong>
                </div>
                <div id="c4LbWrap">
                    <?php if (empty($topC4)): ?>
                        <div class="ent-lb-empty">No online matches finished yet — challenge a teammate to claim #1.</div>
                    <?php else: ?>
                        <table class="ent-lb-tbl">
                            <thead>
                                <tr>
                                    <th style="width:42px">#</th>
                                    <th>Player</th>
                                    <th class="r">W-L-D</th>
                                    <th class="r">Rating</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($topC4 as $i => $row): $n = $i + 1; $isMe = ($row['username'] === $currentUsername); ?>
                                <tr class="<?= $isMe ? 'is-me' : '' ?>">
                                    <td><span class="ent-rank-pill <?= $n <= 3 ? 'r' . $n : '' ?>"><?= $n ?></span></td>
                                    <td><?= htmlspecialchars($row['display_name'] ?: $row['username']) ?></td>
                                    <td class="r">
                                        <span class="ent-record">
                                            <span class="w"><?= (int)$row['wins'] ?></span>-<span class="l"><?= (int)$row['losses'] ?></span>-<span class="d"><?= (int)$row['draws'] ?></span>
                                        </span>
                                    </td>
                                    <td class="r ent-lb-num"><?= number_format((int)$row['rating']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>

            <div class="ent-card">
                <div class="ent-card-head">
                    <div class="ent-card-title"><i class="fas fa-info-circle"></i> Scoring &amp; Modes</div>
                </div>
                <div class="ent-tips-body">
                    <div class="ent-tip-row">
                        <span class="ent-tip-dot"><i class="fas fa-globe"></i></span>
                        <span><strong>Online 1v1</strong> updates your team rating (+25 win, +5 draw, -15 loss).</span>
                    </div>
                    <div class="ent-tip-row">
                        <span class="ent-tip-dot"><i class="fas fa-clock"></i></span>
                        <span><strong>30s Turn Timer</strong> — inactive turns drop a random disc automatically so matches never stall.</span>
                    </div>
                    <div class="ent-tip-row">
                        <span class="ent-tip-dot"><i class="fas fa-eye"></i></span>
                        <span><strong>Live Spectate</strong> — watch teammates play live from the Online Lobby in real time.</span>
                    </div>
                    <div class="ent-tip-row">
                        <span class="ent-tip-dot"><i class="fas fa-robot"></i></span>
                        <span>Switch to <strong>vs AI</strong> for Easy, Medium, Hard, or Grandmaster <strong>Master</strong> difficulty.</span>
                    </div>
                </div>
            </div>
        </aside>

    </section>

</div><!-- /.ent-wrap -->

<script src="<?= htmlspecialchars($baseUrl, ENT_QUOTES) ?>assets/js/arcade_sfx.js?v=<?= $assetV ?>"></script>
<script src="<?= htmlspecialchars($baseUrl, ENT_QUOTES) ?>assets/js/bubble_shooter.js?v=<?= $assetV ?>"></script>
<script src="<?= htmlspecialchars($baseUrl, ENT_QUOTES) ?>assets/js/connect_four.js?v=<?= $assetV ?>"></script>
<script>
(function () {
    'use strict';

    const API_URL    = 'entertainment_api.php';
    const CSRF_TOKEN = <?= json_encode($gfx_csrf_token ?? ($_SESSION['csrf_token'] ?? '')) ?>;
    const ME = {
        userId:   <?= (int)$uid ?>,
        username: <?= json_encode($currentUsername) ?>,
        name:     <?= json_encode($currentName) ?>
    };

    function esc(str) {
        const d = document.createElement('div');
        d.textContent = str == null ? '' : String(str);
        return d.innerHTML;
    }

    function rankBadge(n) {
        return `<span class="ent-rank-pill ${n <= 3 ? 'r' + n : ''}">${n}</span>`;
    }

    // ── Sound Toggle ──────────────────────────────────────────────────────────
    const sfxBtn  = document.getElementById('entSfxToggle');
    const sfxIcon = document.getElementById('entSfxIcon');

    function syncSfxUI() {
        const m = window.ArcadeSFX && window.ArcadeSFX.isMuted();
        sfxBtn.classList.toggle('active', !m);
        sfxIcon.className = m ? 'fas fa-volume-mute' : 'fas fa-volume-up';
        sfxBtn.title = m ? 'Sound Muted — Click to Unmute' : 'Sound On — Click to Mute';
    }
    syncSfxUI();
    sfxBtn.addEventListener('click', () => {
        if (window.ArcadeSFX) {
            const m = window.ArcadeSFX.toggleMute();
            syncSfxUI();
            if (!m) window.ArcadeSFX.swap();
        }
    });

    // ── Live Leaderboard Updater ──────────────────────────────────────────────
    function renderLeaderboards(lb) {
        if (!lb) return;

        const myB = document.getElementById('myBubbleBest');
        if (myB) myB.textContent = lb.my_bubble_best ? Number(lb.my_bubble_best).toLocaleString() : '—';
        const hubB = document.getElementById('hubBubbleBest');
        if (hubB) hubB.textContent = lb.my_bubble_best ? Number(lb.my_bubble_best).toLocaleString() : 'No score yet';

        const myC4 = document.getElementById('myC4Stats');
        if (myC4 && lb.my_c4) {
            myC4.textContent = `${lb.my_c4.wins}W · ${lb.my_c4.losses}L · ${lb.my_c4.rating} pts`;
        }
        const hubC4 = document.getElementById('hubC4Stat');
        if (hubC4 && lb.my_c4) {
            hubC4.textContent = `${lb.my_c4.rating} pts · ${lb.my_c4.wins}W-${lb.my_c4.losses}L`;
        }

        const bCount = document.getElementById('bubblePlaysCount');
        if (bCount) bCount.textContent = `${lb.bubble_plays || 0} plays`;

        const bWrap = document.getElementById('bubbleLbWrap');
        if (bWrap) {
            const rows = lb.bubble_top || [];
            if (rows.length === 0) {
                bWrap.innerHTML = `<div class="ent-lb-empty">No scores yet — play a round to set the first record.</div>`;
            } else {
                bWrap.innerHTML = `
                    <table class="ent-lb-tbl">
                        <thead><tr><th style="width:42px">#</th><th>Player</th><th class="r">Score</th><th class="r">Date</th></tr></thead>
                        <tbody>
                            ${rows.map((r, i) => {
                                const n = i + 1;
                                const isMe = r.username === ME.username ? 'is-me' : '';
                                return `<tr class="${isMe}">
                                    <td>${rankBadge(n)}</td>
                                    <td>${esc(r.username)}</td>
                                    <td class="r ent-lb-num">${Number(r.score).toLocaleString()}</td>
                                    <td class="r ent-lb-muted">${esc(r.date)}</td>
                                </tr>`;
                            }).join('')}
                        </tbody>
                    </table>`;
            }
        }

        const cCount = document.getElementById('c4MatchesCount');
        if (cCount) cCount.textContent = `${lb.c4_matches || 0} matches`;

        const cWrap = document.getElementById('c4LbWrap');
        if (cWrap) {
            const rows = lb.c4_top || [];
            if (rows.length === 0) {
                cWrap.innerHTML = `<div class="ent-lb-empty">No online matches finished yet — challenge a teammate to claim #1.</div>`;
            } else {
                cWrap.innerHTML = `
                    <table class="ent-lb-tbl">
                        <thead><tr><th style="width:42px">#</th><th>Player</th><th class="r">W-L-D</th><th class="r">Rating</th></tr></thead>
                        <tbody>
                            ${rows.map((r, i) => {
                                const n = i + 1;
                                const isMe = r.username === ME.username ? 'is-me' : '';
                                return `<tr class="${isMe}">
                                    <td>${rankBadge(n)}</td>
                                    <td>${esc(r.name || r.username)}</td>
                                    <td class="r"><span class="ent-record"><span class="w">${r.wins}</span>-<span class="l">${r.losses}</span>-<span class="d">${r.draws}</span></span></td>
                                    <td class="r ent-lb-num">${Number(r.rating).toLocaleString()}</td>
                                </tr>`;
                            }).join('')}
                        </tbody>
                    </table>`;
            }
        }
    }

    // ══════════════════════════════════════════════════════════════════════════
    // 1. BUBBLE SHOOTER
    // ══════════════════════════════════════════════════════════════════════════
    const bsOverlay      = document.getElementById('bsOverlay');
    const bsOvIcon       = document.getElementById('bsOvIcon');
    const bsOvTitle      = document.getElementById('bsOvTitle');
    const bsOvMsg        = document.getElementById('bsOvMsg');
    const bsOvRank       = document.getElementById('bsOvRank');
    const bsOvSaving     = document.getElementById('bsOvSaving');
    const bsStartBtn     = document.getElementById('bsStartBtn');
    const bsRestartOvBtn = document.getElementById('bsRestartOvBtn');
    const bsPauseBtn     = document.getElementById('bsPauseBtn');
    const bsScoreEl      = document.getElementById('bsScoreBadge');
    const bsLevelEl      = document.getElementById('bsLevelBadge');
    const bsComboEl      = document.getElementById('bsComboBadge');

    const bubbleGame = new window.BubbleShooter({
        canvas: document.getElementById('bubbleCanvas'),
        onHudUpdate(hud) {
            bsScoreEl.textContent = Number(hud.score).toLocaleString();
            bsLevelEl.textContent = String(hud.level);
            if (hud.combo >= 2) {
                bsComboEl.textContent = `${hud.combo}× Combo`;
                bsComboEl.classList.add('show');
            } else {
                bsComboEl.classList.remove('show');
            }
        },
        onStateChange(st) {
            if (st === 'paused') {
                bsOvIcon.className = 'fas fa-pause';
                bsOvTitle.textContent = 'Game Paused';
                bsOvMsg.textContent   = 'Your progress is saved. Resume whenever you\'re ready.';
                bsOvRank.style.display = 'none';
                bsOvSaving.style.display = 'none';
                bsStartBtn.innerHTML = '<i class="fas fa-play"></i> Resume';
                bsRestartOvBtn.style.display = 'inline-flex';
                bsOverlay.classList.remove('hidden');
                bsPauseBtn.innerHTML = '<i class="fas fa-play"></i> Resume';
            } else if (st === 'playing') {
                bsOverlay.classList.add('hidden');
                bsPauseBtn.innerHTML = '<i class="fas fa-pause"></i> Pause';
            } else if (st === 'idle') {
                bsOvIcon.className = 'fas fa-dot-circle';
                bsOvTitle.textContent = 'Bubble Shooter';
                bsOvMsg.textContent   = 'Match 3 or more bubbles to pop them. Drag to aim on mobile, release to fire.';
                bsOvRank.style.display = 'none';
                bsOvSaving.style.display = 'none';
                bsStartBtn.innerHTML = '<i class="fas fa-play"></i> Start Game';
                bsRestartOvBtn.style.display = 'none';
                bsOverlay.classList.remove('hidden');
                bsPauseBtn.innerHTML = '<i class="fas fa-pause"></i> Pause';
            }
        },
        async onGameOver(score, level) {
            bsOvIcon.className = 'fas fa-flag-checkered';
            bsOvTitle.textContent = 'Game Over';
            bsOvMsg.textContent   = `Level ${level} reached · Final score ${Number(score).toLocaleString()}`;
            bsStartBtn.innerHTML  = '<i class="fas fa-play"></i> Play Again';
            bsRestartOvBtn.style.display = 'none';
            bsOvRank.style.display   = 'none';
            bsOvSaving.style.display = score > 0 ? 'block' : 'none';
            bsOverlay.classList.remove('hidden');

            if (score > 0) {
                try {
                    const res = await fetch(API_URL, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': CSRF_TOKEN,
                        },
                        body: JSON.stringify({ action: 'save_bubble_score', score }),
                    });
                    const data = await res.json();
                    bsOvSaving.style.display = 'none';
                    if (data.ok) {
                        bsOvRank.textContent = `Rank #${data.rank} overall · Personal Best: ${Number(data.best).toLocaleString()}`;
                        bsOvRank.style.display = 'block';
                        if (data.leaderboards) renderLeaderboards(data.leaderboards);
                    }
                } catch (_) {
                    bsOvSaving.style.display = 'none';
                }
            }
        },
    });

    bsStartBtn.addEventListener('click', () => {
        if (bubbleGame.state === 'paused') bubbleGame.resume();
        else bubbleGame.start();
    });
    bsRestartOvBtn.addEventListener('click', () => bubbleGame.start());
    bsPauseBtn.addEventListener('click', () => bubbleGame.togglePause());
    document.getElementById('bsSwapBtn').addEventListener('click', () => bubbleGame.swapBubbles());
    document.getElementById('bsResetBtn').addEventListener('click', () => bubbleGame.reset());

    // ══════════════════════════════════════════════════════════════════════════
    // 2. CONNECT FOUR
    // ══════════════════════════════════════════════════════════════════════════
    const c4LobbyOverlay   = document.getElementById('c4LobbyOverlay');
    const c4WaitingOverlay = document.getElementById('c4WaitingOverlay');
    const c4ResultBanner   = document.getElementById('c4ResultBanner');
    const c4PlayersStrip   = document.getElementById('c4PlayersStrip');
    const c4SubRight       = document.getElementById('c4SubRight');
    const c4RoomsList        = document.getElementById('c4RoomsList');
    const c4RoomsCount       = document.getElementById('c4RoomsCount');
    const c4LiveMatchesBox   = document.getElementById('c4LiveMatchesBox');
    const c4LiveMatchesList  = document.getElementById('c4LiveMatchesList');
    const c4LiveMatchesCount = document.getElementById('c4LiveMatchesCount');
    const c4HubLiveBadge     = document.getElementById('c4HubLiveBadge');
    const c4HubLiveText      = document.getElementById('c4HubLiveText');
    const c4LobbyErr         = document.getElementById('c4LobbyErr');
    const c4RejoinAlert    = document.getElementById('c4RejoinAlert');
    const c4RejoinText     = document.getElementById('c4RejoinText');
    const c4RejoinBtn        = document.getElementById('c4RejoinBtn');
    const c4WaitingCode      = document.getElementById('c4WaitingCode');
    const c4WaitingPrivBadge = document.getElementById('c4WaitingPrivacyBadge');
    const c4WaitingMsg       = document.getElementById('c4WaitingMsg');
    const c4PrivacyHint      = document.getElementById('c4PrivacyHint');
    let selectedRoomPrivate  = false;
    const c4ResultTitle    = document.getElementById('c4ResultTitle');
    const c4ResultSub      = document.getElementById('c4ResultSub');
    const c4ResultActions  = document.getElementById('c4ResultActions');
    const c4FootHint       = document.getElementById('c4FootHint');
    const c4FootActions    = document.getElementById('c4FootActions');
    const c4ReactBar       = document.getElementById('c4ReactBar');
    const c4ReactionLayer  = document.getElementById('c4ReactionLayer');

    function showReactionToast({ emoji, slot, senderName, isMine }) {
        if (!c4ReactionLayer) return;
        const toast = document.createElement('div');
        toast.className = 'c4-reaction-toast' + (isMine ? ' is-mine' : '');
        const discClass = slot === 1 ? 'p1' : 'p2';
        toast.innerHTML = `
            <span class="c4-reaction-emoji">${esc(emoji)}</span>
            <span class="c4-reaction-meta">
                <span class="c4-disc ${discClass}"></span>
                <span>${esc(isMine ? 'You' : senderName)}</span>
            </span>
        `;
        c4ReactionLayer.appendChild(toast);
        while (c4ReactionLayer.children.length > 3) {
            c4ReactionLayer.removeChild(c4ReactionLayer.firstChild);
        }
        setTimeout(() => {
            if (toast.parentNode) toast.parentNode.removeChild(toast);
        }, 2550);
    }

    function showAutoDropToast({ col, playerName, isMine }) {
        if (!c4ReactionLayer) return;
        const toast = document.createElement('div');
        toast.className = 'c4-reaction-toast is-system';
        toast.innerHTML = `<i class="fas fa-clock"></i><span>${esc(isMine ? 'Time\'s up' : playerName + ' timed out')} — random drop in col ${col + 1}</span>`;
        c4ReactionLayer.appendChild(toast);
        while (c4ReactionLayer.children.length > 3) {
            c4ReactionLayer.removeChild(c4ReactionLayer.firstChild);
        }
        setTimeout(() => {
            if (toast.parentNode) toast.parentNode.removeChild(toast);
        }, 2600);
    }

    let lastTimerSec = null;
    function updateTimerPill(sec) {
        lastTimerSec = sec;
        const pill = document.getElementById('c4TimerPill');
        if (!pill) return;
        if (sec === null || sec === undefined) {
            pill.classList.add('hidden');
            return;
        }
        pill.classList.remove('hidden', 'warn', 'urgent');
        if (sec <= 6) pill.classList.add('urgent');
        else if (sec <= 10) pill.classList.add('warn');
        pill.innerHTML = `<i class="fas fa-clock"></i> ${sec}s`;
    }

    function copyRoomCode(code, feedbackBtn) {
        if (!code) return;
        const done = () => {
            if (feedbackBtn) {
                const orig = feedbackBtn.innerHTML;
                feedbackBtn.innerHTML = '<i class="fas fa-check"></i> Copied';
                setTimeout(() => { feedbackBtn.innerHTML = orig; }, 1300);
            }
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(code).then(done).catch(done);
        } else {
            done();
        }
    }

    function formatAge(sec) {
        if (sec < 60) return 'just now';
        return Math.floor(sec / 60) + 'm ago';
    }

    const c4Game = new window.ConnectFour({
        canvas: document.getElementById('c4Canvas'),
        apiUrl: API_URL,
        csrfToken: CSRF_TOKEN,
        me: ME,
        onLeaderboards: renderLeaderboards,
        onReaction: showReactionToast,
        onAutoDrop: showAutoDropToast,
        onTimerTick(sec) {
            updateTimerPill(sec);
        },
        onStateChange(st) {
            // Show reaction bar during active or finished matches for players (hidden for spectators)
            if (c4ReactBar) {
                const canReact = !st.isSpectator && (st.status === 'playing' || st.status === 'finished');
                c4ReactBar.classList.toggle('hidden', !canReact);
            }
            // Update live pill on Connect Four hub cover card (open rooms + live matches)
            const openCount = (st.openRooms || []).length;
            const liveCount = (st.liveMatches || []).length;
            if (c4HubLiveBadge && c4HubLiveText) {
                if (openCount > 0 || liveCount > 0) {
                    const parts = [];
                    if (openCount > 0) parts.push(openCount === 1 ? '1 open' : `${openCount} open`);
                    if (liveCount > 0) parts.push(liveCount === 1 ? '1 live' : `${liveCount} live`);
                    c4HubLiveText.textContent = parts.join(' · ');
                    c4HubLiveBadge.classList.remove('hidden');
                } else {
                    c4HubLiveBadge.classList.add('hidden');
                }
            }

            document.querySelectorAll('.c4-mode-pill').forEach((btn) => {
                btn.classList.toggle('active', btn.dataset.c4Mode === st.mode);
            });

            // ── AI Mode ───────────────────────────────────────────────────────
            if (st.mode === 'ai') {
                c4LobbyOverlay.classList.add('hidden');
                c4WaitingOverlay.classList.add('hidden');

                const aiSlot   = st.mySlot === 1 ? 2 : 1;
                const meActive = st.status === 'playing' && st.currentTurn === st.mySlot ? 'active-turn' : '';
                const aiActive = st.status === 'playing' && st.currentTurn === aiSlot ? 'active-turn' : '';
                const diffName = st.aiDifficulty.charAt(0).toUpperCase() + st.aiDifficulty.slice(1);
                const myDisc   = st.mySlot === 1 ? 'p1' : 'p2';
                const aiDisc   = aiSlot === 1 ? 'p1' : 'p2';

                c4PlayersStrip.innerHTML = `
                    <span class="c4-player-tag ${meActive}"><span class="c4-disc ${myDisc}"></span> ${esc(ME.name)}</span>
                    <span class="c4-vs">vs</span>
                    <span class="c4-player-tag ${aiActive}"><span class="c4-disc ${aiDisc}"></span> AI (${esc(diffName)})</span>
                `;

                c4SubRight.innerHTML = `
                    <span class="c4-timer-pill ${lastTimerSec === null ? 'hidden' : ''}" id="c4TimerPill"></span>
                    <div class="c4-diff-pills">
                        ${['easy', 'medium', 'hard', 'master'].map((d) =>
                            `<button type="button" class="c4-diff-btn ${st.aiDifficulty === d ? 'active' : ''}" data-diff="${d}">${d.charAt(0).toUpperCase() + d.slice(1)}</button>`
                        ).join('')}
                    </div>
                `;
                updateTimerPill(st.status === 'playing' && !st.aiThinking && st.currentTurn === st.mySlot ? lastTimerSec : null);
                c4SubRight.querySelectorAll('.c4-diff-btn').forEach((b) => {
                    b.addEventListener('click', () => c4Game.setAiDifficulty(b.dataset.diff));
                });

                c4FootHint.textContent = st.aiThinking
                    ? `AI (${diffName}) is analyzing the board…`
                    : `Your turn (${st.mySlot === 1 ? 'Red' : 'Gold'}) — tap or click any column.`;
                c4FootActions.innerHTML = `
                    <button type="button" class="ent-btn ent-btn-ghost ent-btn-sm" id="c4ToggleFirstBtn" title="Toggle who plays first">
                        <i class="fas fa-exchange-alt"></i> 1st: ${st.aiGoesFirst ? 'AI' : 'You'}
                    </button>
                    <button type="button" class="ent-btn ent-btn-ghost ent-btn-sm" id="c4AiRestartBtn">
                        <i class="fas fa-redo"></i> New Game
                    </button>
                `;
                document.getElementById('c4ToggleFirstBtn').addEventListener('click', () => c4Game.toggleAiFirst());
                document.getElementById('c4AiRestartBtn').addEventListener('click', () => c4Game.startAiGame());

                if (st.status === 'finished') {
                    c4ResultBanner.classList.remove('hidden');
                    if (st.winner === st.mySlot) {
                        c4ResultTitle.textContent = 'You beat the AI!';
                        c4ResultSub.textContent   = `Impressive win on ${diffName} difficulty`;
                    } else if (st.winner === aiSlot) {
                        c4ResultTitle.textContent = `AI (${diffName}) wins`;
                        c4ResultSub.textContent   = 'Switch turns or try a new line!';
                    } else {
                        c4ResultTitle.textContent = 'Draw game';
                        c4ResultSub.textContent   = 'Board full — evenly matched';
                    }
                    c4ResultActions.innerHTML = `<button type="button" class="ent-btn ent-btn-primary ent-btn-sm" id="c4AiAgainBtn"><i class="fas fa-play"></i> Play Again</button>`;
                    document.getElementById('c4AiAgainBtn').addEventListener('click', () => c4Game.startAiGame());
                } else {
                    c4ResultBanner.classList.add('hidden');
                }
                return;
            }

            // ── Online Lobby ──────────────────────────────────────────────────
            if (st.status === 'lobby') {
                c4LobbyOverlay.classList.remove('hidden');
                c4WaitingOverlay.classList.add('hidden');
                c4ResultBanner.classList.add('hidden');

                c4PlayersStrip.innerHTML = `
                    <span class="c4-player-tag"><span class="c4-disc p1"></span> Red (Host)</span>
                    <span class="c4-vs">vs</span>
                    <span class="c4-player-tag"><span class="c4-disc p2"></span> Gold (Guest)</span>
                `;
                c4SubRight.innerHTML = `<span class="c4-status-pill">Lobby</span>`;

                if (st.activeLobbyMatch) {
                    c4RejoinAlert.style.display = 'flex';
                    c4RejoinText.textContent = `Active room ${st.activeLobbyMatch.room_code} (${st.activeLobbyMatch.status})`;
                    c4RejoinBtn.onclick = async () => {
                        const res = await c4Game.joinRoom({ matchId: st.activeLobbyMatch.id });
                        if (!res.ok) c4LobbyErr.textContent = res.message || 'Could not rejoin.';
                    };
                } else {
                    c4RejoinAlert.style.display = 'none';
                }

                const rooms = st.openRooms || [];
                c4RoomsCount.textContent = `${rooms.length} live`;
                if (rooms.length === 0) {
                    c4RoomsList.innerHTML = `<div class="c4-rooms-empty">No open rooms yet — create a room and share the code.</div>`;
                } else {
                    c4RoomsList.innerHTML = rooms.map((rm) => `
                        <div class="c4-room-item">
                            <div>
                                <div class="c4-room-name">
                                    ${esc(rm.host_name)}
                                    ${rm.is_mine ? '<span style="color:var(--ent-primary);font-size:11px;">(You)</span>' : ''}
                                    ${rm.is_private ? '<span style="color:var(--ent-text-muted);font-size:11px;margin-left:4px;"><i class="fas fa-lock"></i> Private</span>' : ''}
                                </div>
                                <div class="c4-room-meta">Code ${esc(rm.room_code)} · ${formatAge(rm.age_seconds)}</div>
                            </div>
                            <button type="button" class="ent-btn ent-btn-primary ent-btn-sm" data-join-id="${rm.id}">
                                ${rm.is_mine ? 'Open' : 'Join'}
                            </button>
                        </div>
                    `).join('');
                    c4RoomsList.querySelectorAll('[data-join-id]').forEach((btn) => {
                        btn.addEventListener('click', async () => {
                            c4LobbyErr.textContent = '';
                            const res = await c4Game.joinRoom({ matchId: Number(btn.dataset.joinId) });
                            if (!res.ok) c4LobbyErr.textContent = res.message || 'Could not join room.';
                        });
                    });
                }

                // Render Live Matches for Spectating
                const liveMatches = st.liveMatches || [];
                if (c4LiveMatchesBox && c4LiveMatchesList && c4LiveMatchesCount) {
                    if (liveMatches.length === 0) {
                        c4LiveMatchesBox.style.display = 'none';
                    } else {
                        c4LiveMatchesBox.style.display = 'block';
                        c4LiveMatchesCount.textContent = `${liveMatches.length} playing`;
                        c4LiveMatchesList.innerHTML = liveMatches.map((lm) => `
                            <div class="c4-room-item">
                                <div>
                                    <div class="c4-room-name">${esc(lm.host_name)} vs ${esc(lm.guest_name)}</div>
                                    <div class="c4-room-meta">Move ${lm.move_count} · ${lm.spectators_count > 0 ? `👁 ${lm.spectators_count} watching` : 'Live now'}</div>
                                </div>
                                <button type="button" class="ent-btn ${lm.is_participant ? 'ent-btn-primary' : 'ent-btn-ghost'} ent-btn-sm" data-spectate-id="${lm.id}">
                                    <i class="fas ${lm.is_participant ? 'fa-play' : 'fa-eye'}"></i> ${lm.is_participant ? 'Rejoin' : 'Watch'}
                                </button>
                            </div>
                        `).join('');
                        c4LiveMatchesList.querySelectorAll('[data-spectate-id]').forEach((btn) => {
                            btn.addEventListener('click', async () => {
                                c4LobbyErr.textContent = '';
                                const res = await c4Game.spectateRoom({ matchId: Number(btn.dataset.spectateId) });
                                if (!res.ok) c4LobbyErr.textContent = res.message || 'Could not spectate match.';
                            });
                        });
                    }
                }

                c4FootHint.textContent = 'Online 1v1 matches count toward Connect Four Rankings.';
                c4FootActions.innerHTML = `<button type="button" class="ent-btn ent-btn-ghost ent-btn-sm" id="c4RefreshLobbyBtn2"><i class="fas fa-sync-alt"></i> Refresh Lobby</button>`;
                document.getElementById('c4RefreshLobbyBtn2').addEventListener('click', () => c4Game.fetchLobby(true));
                return;
            }

            // ── Waiting Room ──────────────────────────────────────────────────
            if (st.status === 'waiting' && st.match) {
                c4LobbyOverlay.classList.add('hidden');
                c4WaitingOverlay.classList.remove('hidden');
                c4ResultBanner.classList.add('hidden');
                c4WaitingCode.textContent = st.match.room_code;

                if (c4WaitingPrivBadge && c4WaitingMsg) {
                    if (st.match.is_private) {
                        c4WaitingPrivBadge.innerHTML = '<i class="fas fa-lock"></i> Private Room · Invite Only';
                        c4WaitingMsg.textContent = 'Hidden from the public lobby & spectators. Share this code with your teammate to join.';
                    } else {
                        c4WaitingPrivBadge.innerHTML = '<i class="fas fa-globe"></i> Public Room';
                        c4WaitingMsg.textContent = 'Share this room code with a teammate, or they can join directly from Open Rooms.';
                    }
                }

                c4PlayersStrip.innerHTML = `
                    <span class="c4-player-tag active-turn"><span class="c4-disc p1"></span> ${esc(st.match.host.name)}</span>
                    <span class="c4-vs">vs</span>
                    <span class="c4-player-tag"><span class="c4-disc p2"></span> Waiting…</span>
                `;
                c4SubRight.innerHTML = `
                    ${st.match.is_private ? '<span class="c4-private-badge"><i class="fas fa-lock"></i> Private</span>' : ''}
                    <span class="c4-code-chip">#${esc(st.match.room_code)}</span>
                `;
                c4FootHint.textContent = 'Waiting for a teammate to join your room…';
                c4FootActions.innerHTML = `<button type="button" class="ent-btn ent-btn-danger ent-btn-sm" id="c4WaitCancelFoot"><i class="fas fa-times"></i> Cancel Room</button>`;
                document.getElementById('c4WaitCancelFoot').addEventListener('click', () => c4Game.leaveRoom());
                return;
            }

            // ── Active / Finished Match ───────────────────────────────────────
            if (st.match) {
                c4LobbyOverlay.classList.add('hidden');
                c4WaitingOverlay.classList.add('hidden');

                const m = st.match;
                const isSpec    = !!st.isSpectator;
                const hostName  = m.host ? m.host.name : 'Host';
                const guestName = m.guest ? m.guest.name : 'Guest';
                const p1Turn = m.status === 'playing' && m.current_turn === 1 ? 'active-turn' : '';
                const p2Turn = m.status === 'playing' && m.current_turn === 2 ? 'active-turn' : '';
                const myTurn = !isSpec && m.status === 'playing' && m.current_turn === m.my_slot;

                c4PlayersStrip.innerHTML = `
                    <span class="c4-player-tag ${p1Turn}">
                        <span class="c4-disc p1"></span>
                        ${esc(hostName)}
                        <span class="c4-presence ${m.host?.online ? '' : 'off'}"></span>
                    </span>
                    <span class="c4-vs">vs</span>
                    <span class="c4-player-tag ${p2Turn}">
                        <span class="c4-disc p2"></span>
                        ${esc(guestName)}
                        <span class="c4-presence ${m.guest?.online ? '' : 'off'}"></span>
                    </span>
                `;

                const turnLabel = m.status === 'finished'
                    ? 'Match Over'
                    : (myTurn ? 'Your Turn' : `${esc(m.current_turn === 1 ? hostName : guestName)}'s Turn`);
                const specCount = m.spectators_count || 0;
                const specTitle = (m.spectators || []).length ? `Watching: ${m.spectators.join(', ')}` : 'Live spectators';

                c4SubRight.innerHTML = `
                    ${isSpec ? `<span class="c4-status-pill spectating"><i class="fas fa-eye"></i> Spectating</span>` : ''}
                    ${m.is_private ? `<span class="c4-private-badge" title="Private match — hidden from lobby & spectators"><i class="fas fa-lock"></i> Private</span>` : ''}
                    <span class="c4-status-pill ${myTurn ? 'my-turn' : ''}">${turnLabel}</span>
                    <span class="c4-timer-pill ${m.status !== 'playing' || lastTimerSec === null ? 'hidden' : ''}" id="c4TimerPill"></span>
                    ${(!m.is_private && specCount > 0) ? `<span class="c4-spec-chip" title="${esc(specTitle)}"><i class="fas fa-eye"></i> ${specCount}</span>` : ''}
                    <button type="button" class="c4-code-chip" id="c4CopyInlineCode" title="Copy Room Code">#${esc(m.room_code)}</button>
                `;
                updateTimerPill(m.status === 'playing' ? lastTimerSec : null);
                document.getElementById('c4CopyInlineCode').addEventListener('click', (e) => copyRoomCode(m.room_code, e.currentTarget));

                if (isSpec) {
                    c4FootHint.textContent = m.status === 'playing'
                        ? 'Spectating live · Moves, timer & reactions update automatically.'
                        : 'Match finished — stay here to watch if they rematch!';
                    c4FootActions.innerHTML = `
                        <button type="button" class="ent-btn ent-btn-ghost ent-btn-sm" id="c4LeaveBtn">
                            <i class="fas fa-arrow-left"></i> Exit Spectate
                        </button>
                    `;
                    document.getElementById('c4LeaveBtn').addEventListener('click', () => c4Game.leaveRoom());
                } else {
                    c4FootHint.textContent = myTurn
                        ? 'Your turn — drop within 30s or a random disc drops automatically.'
                        : (m.status === 'playing' ? 'Waiting for opponent\'s move…' : 'Match finished.');
                    c4FootActions.innerHTML = `
                        <button type="button" class="ent-btn ent-btn-danger ent-btn-sm" id="c4LeaveBtn">
                            <i class="fas fa-sign-out-alt"></i> ${m.status === 'playing' ? 'Forfeit' : 'Back to Lobby'}
                        </button>
                    `;
                    document.getElementById('c4LeaveBtn').addEventListener('click', () => {
                        if (m.status === 'playing' && !confirm('Forfeit this match and award the win to your opponent?')) return;
                        c4Game.leaveRoom();
                    });
                }

                if (m.status === 'finished') {
                    c4ResultBanner.classList.remove('hidden');
                    if (isSpec) {
                        if (m.winner === 0) {
                            c4ResultTitle.textContent = 'Draw Match';
                            c4ResultSub.textContent   = 'Board full — waiting to see if they rematch';
                        } else {
                            const winName = m.winner === 1 ? hostName : guestName;
                            c4ResultTitle.textContent = `${winName} wins!`;
                            c4ResultSub.textContent   = 'Stay tuned if players start a rematch';
                        }
                        c4ResultActions.innerHTML = `
                            <button type="button" class="ent-btn ent-btn-ghost ent-btn-sm" id="c4BackLobbyBtn">Back to Lobby</button>
                        `;
                        document.getElementById('c4BackLobbyBtn').addEventListener('click', () => c4Game.leaveRoom());
                    } else {
                        if (m.winner === m.my_slot) {
                            c4ResultTitle.textContent = 'Victory (+25 pts)';
                            c4ResultSub.textContent   = 'You won the match';
                        } else if (m.winner === 0) {
                            c4ResultTitle.textContent = 'Draw (+5 pts)';
                            c4ResultSub.textContent   = 'Board full — well played';
                        } else {
                            const winName = m.winner === 1 ? hostName : guestName;
                            c4ResultTitle.textContent = `${winName} wins`;
                            c4ResultSub.textContent   = 'Ready for a rematch?';
                        }

                        const iWant    = m.my_slot === 1 ? m.rematch_host : m.rematch_guest;
                        const oppWants = m.my_slot === 1 ? m.rematch_guest : m.rematch_host;
                        const rematchLabel = iWant
                            ? 'Waiting…'
                            : (oppWants ? 'Accept Rematch' : 'Rematch');

                        c4ResultActions.innerHTML = `
                            <button type="button" class="ent-btn ent-btn-primary ent-btn-sm" id="c4RematchBtn" ${iWant ? 'disabled' : ''}>
                                <i class="fas fa-redo"></i> ${rematchLabel}
                            </button>
                            <button type="button" class="ent-btn ent-btn-ghost ent-btn-sm" id="c4BackLobbyBtn">Lobby</button>
                        `;
                        document.getElementById('c4RematchBtn').addEventListener('click', () => c4Game.requestRematch());
                        document.getElementById('c4BackLobbyBtn').addEventListener('click', () => c4Game.leaveRoom());
                    }
                } else {
                    c4ResultBanner.classList.add('hidden');
                }
            }
        },
    });

    document.querySelectorAll('.c4-mode-pill').forEach((btn) => {
        btn.addEventListener('click', () => c4Game.setMode(btn.dataset.c4Mode));
    });

    document.querySelectorAll('[data-c4-privacy]').forEach((btn) => {
        btn.addEventListener('click', () => {
            selectedRoomPrivate = btn.dataset.c4Privacy === 'private';
            document.querySelectorAll('[data-c4-privacy]').forEach((b) => {
                const active = b === btn;
                b.classList.toggle('active', active);
                b.setAttribute('aria-checked', active ? 'true' : 'false');
            });
            if (c4PrivacyHint) {
                c4PrivacyHint.textContent = selectedRoomPrivate
                    ? 'Hidden — invite-only via room code'
                    : 'Listed in lobby & spectatable';
            }
        });
    });

    document.getElementById('c4CreateRoomBtn').addEventListener('click', async () => {
        c4LobbyErr.textContent = '';
        const res = await c4Game.createRoom(selectedRoomPrivate);
        if (!res.ok) c4LobbyErr.textContent = res.message || 'Could not create room.';
    });

    const codeInput = document.getElementById('c4CodeInput');
    async function joinByCode() {
        const code = codeInput.value.trim().toUpperCase();
        if (!code) {
            c4LobbyErr.textContent = 'Enter a room code first.';
            return;
        }
        c4LobbyErr.textContent = '';
        const res = await c4Game.joinRoom({ roomCode: code });
        if (!res.ok) c4LobbyErr.textContent = res.message || 'Room not found.';
        else codeInput.value = '';
    }
    document.getElementById('c4JoinCodeBtn').addEventListener('click', joinByCode);
    codeInput.addEventListener('keydown', (e) => { if (e.key === 'Enter') joinByCode(); });

    c4WaitingCode.addEventListener('click', () => copyRoomCode(c4WaitingCode.textContent, document.getElementById('c4CopyCodeBtn')));
    document.getElementById('c4CopyCodeBtn').addEventListener('click', (e) => copyRoomCode(c4WaitingCode.textContent, e.currentTarget));
    document.getElementById('c4CancelRoomBtn').addEventListener('click', () => c4Game.leaveRoom());

    // Live Emoji Reaction buttons
    document.querySelectorAll('[data-c4-react]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            if (!c4ReactBar || c4ReactBar.classList.contains('cooling')) return;
            const emoji = btn.dataset.c4React;
            c4ReactBar.classList.add('cooling');
            await c4Game.sendReaction(emoji);
            setTimeout(() => c4ReactBar.classList.remove('cooling'), 1250);
        });
    });

    // ══════════════════════════════════════════════════════════════════════════
    // 3. HUB CARD LAUNCHER & SINGLE-GAME NAVIGATION
    // ══════════════════════════════════════════════════════════════════════════
    const hubView       = document.getElementById('entHubView');
    const backBtn       = document.getElementById('entBackBtn');
    const pageTitle     = document.getElementById('entPageTitle');
    const pageSubtitle  = document.getElementById('entPageSubtitle');
    const panels = {
        bubble:   document.getElementById('panel-bubble'),
        connect4: document.getElementById('panel-connect4'),
    };
    const meta = {
        bubble:   { title: 'Bubble Shooter', sub: 'Pop matching clusters & chain 3× combos' },
        connect4: { title: 'Connect Four',   sub: 'Live 1v1 teammate rooms or solo vs AI' },
    };

    function openHub(pushHash = true) {
        if (bubbleGame.state === 'playing') {
            bubbleGame.pause();
        }
        c4Game.setActiveTab(false);
        Object.keys(panels).forEach((k) => panels[k].classList.remove('active'));
        hubView.classList.remove('hidden');
        backBtn.classList.add('hidden');
        pageTitle.textContent    = 'Entertainment Hub';
        pageSubtitle.textContent = 'Choose a game to jump in';
        c4Game.fetchLobby(true);

        if (pushHash && window.location.hash) {
            history.replaceState(null, '', window.location.pathname + window.location.search);
        }
    }

    function openGame(gameKey, pushHash = true) {
        if (!panels[gameKey]) {
            openHub(pushHash);
            return;
        }
        hubView.classList.add('hidden');
        Object.keys(panels).forEach((k) => panels[k].classList.toggle('active', k === gameKey));
        backBtn.classList.remove('hidden');
        pageTitle.textContent    = meta[gameKey].title;
        pageSubtitle.textContent = meta[gameKey].sub;

        if (gameKey !== 'bubble' && bubbleGame.state === 'playing') {
            bubbleGame.pause();
        }
        c4Game.setActiveTab(gameKey === 'connect4');

        if (pushHash && window.location.hash !== '#' + gameKey) {
            history.pushState({ game: gameKey }, '', '#' + gameKey);
        }
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    document.querySelectorAll('[data-open-game]').forEach((card) => {
        const key = card.dataset.openGame;
        card.addEventListener('click', () => openGame(key, true));
        card.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                openGame(key, true);
            }
        });
    });

    backBtn.addEventListener('click', () => openHub(true));

    window.addEventListener('popstate', () => {
        const h = window.location.hash.replace('#', '');
        if (panels[h]) openGame(h, false);
        else openHub(false);
    });

    // Open directly only if linked with #bubble or #connect4; otherwise show the 2-card hub!
    const initHash = window.location.hash.replace('#', '');
    if (panels[initHash]) {
        openGame(initHash, false);
    } else {
        openHub(false);
    }
})();
</script>

<?php include('dashboard_footer.php'); ?>
