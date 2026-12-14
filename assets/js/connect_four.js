/**
 * assets/js/connect_four.js
 * Graphicafix Entertainment Hub — Connect Four (Online 1v1 + Grandmaster AI)
 * - Harmonized Graphicafix Brand Teal (#024442) cutout board on crisp airy canvas
 * - Bitboard-accelerated Negamax + Alpha-Beta + Transposition Table + Iterative Deepening
 * - Parity/Fork/Double-Threat evaluation, suicidal-move pruning, anti-repeat varied play
 * - 4 Difficulty levels (Easy / Medium / Hard / Master) + Optional AI-goes-first toggle
 */
(function (global) {
    'use strict';

    const ROWS = 6;
    const COLS = 7;

    function emptyBoard() {
        return Array.from({ length: ROWS }, () => Array(COLS).fill(0));
    }

    function cloneBoard(b) {
        return b.map((row) => row.slice());
    }

    function getDropRow(board, col) {
        if (col < 0 || col >= COLS) return -1;
        for (let r = ROWS - 1; r >= 0; r--) {
            if (board[r][col] === 0) return r;
        }
        return -1;
    }

    function findWinningCells(board, row, col, player) {
        const dirs = [[0, 1], [1, 0], [1, 1], [1, -1]];
        for (const [dr, dc] of dirs) {
            const cells = [[row, col]];
            for (let s = 1; s < 4; s++) {
                const r = row + dr * s, c = col + dc * s;
                if (r >= 0 && r < ROWS && c >= 0 && c < COLS && board[r][c] === player) cells.push([r, c]);
                else break;
            }
            for (let s = 1; s < 4; s++) {
                const r = row - dr * s, c = col - dc * s;
                if (r >= 0 && r < ROWS && c >= 0 && c < COLS && board[r][c] === player) cells.push([r, c]);
                else break;
            }
            if (cells.length >= 4) return cells;
        }
        return null;
    }

    function isBoardFull(board) {
        for (let c = 0; c < COLS; c++) {
            if (board[0][c] === 0) return false;
        }
        return true;
    }

    // ══════════════════════════════════════════════════════════════════════════
    // BITBOARD NEGAMAX + TRANSPOSITION TABLE + PARITY/FORK GRANDMASTER AI
    // ══════════════════════════════════════════════════════════════════════════
    const COL_ORDER   = [3, 2, 4, 1, 5, 0, 6];
    const BOTTOM_MASK = Array.from({ length: COLS }, (_, c) => 1n << BigInt(c * 7));
    const COL_MASK    = Array.from({ length: COLS }, (_, c) => 0x3fn << BigInt(c * 7));
    const ALL_BOTTOM  = BOTTOM_MASK.reduce((a, b) => a | b, 0n);
    const BOARD_MASK  = COL_MASK.reduce((a, b) => a | b, 0n);

    let ODD_ROWS_MASK  = 0n; // Bottom row (r=5 -> bit 0), r=3 (bit 2), r=1 (bit 4) — favors 1st player
    let EVEN_ROWS_MASK = 0n; // r=4 (bit 1), r=2 (bit 3), r=0 (bit 5) — favors 2nd player
    for (let c = 0; c < COLS; c++) {
        const base = BigInt(c * 7);
        ODD_ROWS_MASK  |= (1n << base) | (1n << (base + 2n)) | (1n << (base + 4n));
        EVEN_ROWS_MASK |= (1n << (base + 1n)) | (1n << (base + 3n)) | (1n << (base + 5n));
    }

    function popcount(x) {
        let n = 0;
        while (x) { x &= x - 1n; n++; }
        return n;
    }

    function bbIsWin(pos) {
        let m = pos & (pos >> 7n);
        if (m & (m >> 14n)) return true;
        m = pos & (pos >> 6n);
        if (m & (m >> 12n)) return true;
        m = pos & (pos >> 8n);
        if (m & (m >> 16n)) return true;
        m = pos & (pos >> 1n);
        if (m & (m >> 2n)) return true;
        return false;
    }

    // Bitmask of ALL empty squares where `pos` completes 4-in-a-row
    function bbWinningPosition(pos, mask) {
        // Vertical
        let r = (pos << 1n) & (pos << 2n) & (pos << 3n);

        // Horizontal (shift 7)
        let p = (pos << 7n) & (pos << 14n);
        r |= p & (pos << 21n);
        r |= p & (pos >> 7n);
        p = (pos >> 7n) & (pos >> 14n);
        r |= p & (pos << 7n);
        r |= p & (pos >> 21n);

        // Diagonal / (shift 6)
        p = (pos << 6n) & (pos << 12n);
        r |= p & (pos << 18n);
        r |= p & (pos >> 6n);
        p = (pos >> 6n) & (pos >> 12n);
        r |= p & (pos << 6n);
        r |= p & (pos >> 18n);

        // Diagonal \ (shift 8)
        p = (pos << 8n) & (pos << 16n);
        r |= p & (pos << 24n);
        r |= p & (pos >> 8n);
        p = (pos >> 8n) & (pos >> 16n);
        r |= p & (pos << 8n);
        r |= p & (pos >> 24n);

        return r & (BOARD_MASK ^ mask);
    }

    function bbPossibleMoves(mask) {
        return (mask + ALL_BOTTOM) & BOARD_MASK;
    }

    // Convert 2D board array into bitboards `(aiPos, mask, movesPlayed)`
    function boardToBitboard(board, activePlayer) {
        let pos = 0n;
        let mask = 0n;
        let moves = 0;
        for (let c = 0; c < COLS; c++) {
            for (let r = ROWS - 1; r >= 0; r--) {
                const v = board[r][c];
                if (v !== 0) {
                    const bit = 1n << BigInt(c * 7 + (ROWS - 1 - r));
                    mask |= bit;
                    if (v === activePlayer) pos |= bit;
                    moves++;
                }
            }
        }
        return { pos, mask, moves };
    }

    const WIN_SCORE = 100000;

    const AI = {
        tt: new Map(),
        nodes: 0,
        deadline: 0,
        aborted: false,
        // Track recent opening choices per board signature so rematches never repeat identically
        recentResponses: new Map(),

        evaluate(pos, mask, movesPlayed) {
            const opp = mask ^ pos;
            const myWins = bbWinningPosition(pos, mask);
            const oppWins = bbWinningPosition(opp, mask);

            // Odd/Even Zugzwang parity: 1st mover (movesPlayed even) wants odd-row threats; 2nd mover wants even-row
            const amFirstPlayer = (movesPlayed & 1) === 0;
            const myParityMask  = amFirstPlayer ? ODD_ROWS_MASK : EVEN_ROWS_MASK;
            const oppParityMask = amFirstPlayer ? EVEN_ROWS_MASK : ODD_ROWS_MASK;

            let score = 0;

            // Threat counts & parity-aligned winning threats
            score += popcount(myWins) * 34;
            score += popcount(myWins & myParityMask) * 30;
            score -= popcount(oppWins) * 36;
            score -= popcount(oppWins & oppParityMask) * 30;

            // Stacked vertical double threats (unstoppable 7-trap / vertical fork!)
            score += popcount(myWins & (myWins >> 1n)) * 115;
            score -= popcount(oppWins & (oppWins >> 1n)) * 120;

            // Immediate playable threats vs threats sitting just 1 move away
            const poss = bbPossibleMoves(mask);
            score += popcount(myWins & (poss << 1n)) * 14;
            score -= popcount(oppWins & (poss << 1n)) * 14;

            // Positional center & connectivity control
            score += popcount(pos & COL_MASK[3]) * 14;
            score += popcount(pos & (COL_MASK[2] | COL_MASK[4])) * 8;
            score += popcount(pos & (COL_MASK[1] | COL_MASK[5])) * 3;
            score -= popcount(opp & COL_MASK[3]) * 14;
            score -= popcount(opp & (COL_MASK[2] | COL_MASK[4])) * 8;
            score -= popcount(opp & (COL_MASK[1] | COL_MASK[5])) * 3;

            // 2-in-a-row open connectivity bonus (horizontal & diagonals)
            score += popcount(pos & (pos >> 7n)) * 4;
            score += popcount(pos & (pos >> 6n)) * 4;
            score += popcount(pos & (pos >> 8n)) * 4;
            score -= popcount(opp & (opp >> 7n)) * 4;
            score -= popcount(opp & (opp >> 6n)) * 4;
            score -= popcount(opp & (opp >> 8n)) * 4;

            return score;
        },

        negamax(pos, mask, depth, alpha, beta, movesPlayed) {
            this.nodes++;
            if ((this.nodes & 2047) === 0 && Date.now() > this.deadline) {
                this.aborted = true;
                return 0;
            }

            const poss = bbPossibleMoves(mask);
            if (poss === 0n) return 0; // Draw

            // 1-ply immediate win
            const myWins = bbWinningPosition(pos, mask);
            if (poss & myWins) {
                return WIN_SCORE - movesPlayed;
            }

            // Opponent immediate threat detection + suicidal move pruning
            const opp = mask ^ pos;
            const oppWins = bbWinningPosition(opp, mask);
            const forced = poss & oppWins;
            let legal = poss;

            if (forced !== 0n) {
                // 2+ simultaneous opponent immediate wins -> unavoidable loss
                if ((forced & (forced - 1n)) !== 0n) {
                    return -(WIN_SCORE - (movesPlayed + 1));
                }
                legal = forced;
            } else {
                // Never play directly beneath an opponent winning cell unless every move does
                const safe = poss & ~(oppWins >> 1n);
                if (safe === 0n) {
                    return -(WIN_SCORE - (movesPlayed + 2));
                }
                legal = safe;
            }

            if (depth <= 0) {
                return this.evaluate(pos, mask, movesPlayed);
            }

            // Transposition Table lookup (pos + mask is an exact collision-free 49-bit key)
            const key = pos + mask;
            const origAlpha = alpha;
            const entry = this.tt.get(key);
            let ttBestCol = -1;
            if (entry) {
                ttBestCol = entry.bestCol;
                if (entry.depth >= depth) {
                    if (entry.flag === 0) return entry.val;
                    if (entry.flag === 1 && entry.val > alpha) alpha = entry.val;
                    else if (entry.flag === 2 && entry.val < beta) beta = entry.val;
                    if (alpha >= beta) return entry.val;
                }
            }

            // Fast move ordering: TT move first, then threat creation + center bias
            const cand = [];
            for (let i = 0; i < 7; i++) {
                const c = COL_ORDER[i];
                const bit = legal & COL_MASK[c];
                if (!bit) continue;
                let ord = 7 - i;
                if (c === ttBestCol) {
                    ord += 2000;
                } else {
                    ord += popcount(bbWinningPosition(pos | bit, mask | bit)) * 14;
                }
                cand.push({ c, bit, ord });
            }
            cand.sort((a, b) => b.ord - a.ord);

            let bestVal = -Infinity;
            let bestCol = cand[0].c;

            for (let i = 0; i < cand.length; i++) {
                const { c, bit } = cand[i];
                const val = -this.negamax(opp, mask | bit, depth - 1, -beta, -alpha, movesPlayed + 1);
                if (this.aborted) return 0;
                if (val > bestVal) {
                    bestVal = val;
                    bestCol = c;
                }
                if (val > alpha) alpha = val;
                if (alpha >= beta) break;
            }

            if (this.tt.size > 180000) this.tt.clear();
            let flag = 0;
            if (bestVal <= origAlpha) flag = 2;
            else if (bestVal >= beta) flag = 1;
            this.tt.set(key, { depth, val: bestVal, flag, bestCol });
            return bestVal;
        },

        // Dynamic, anti-repeat move selection among near-optimal candidates
        chooseDynamic(scoredMoves, difficulty, posKey) {
            if (scoredMoves.length === 1) return scoredMoves[0].col;
            scoredMoves.sort((a, b) => b.score - a.score);
            const top = scoredMoves[0].score;

            // If we found a forced win, always pick the fastest forced win (or vary among ties)
            if (top >= WIN_SCORE - 50) {
                const wins = scoredMoves.filter((m) => m.score >= top - 1);
                return wins[Math.floor(Math.random() * wins.length)].col;
            }

            // Filter out moves that throw away a winning/drawn position into a forced loss
            const nonLosing = scoredMoves.filter((m) => m.score > -(WIN_SCORE - 100));
            const poolBase = nonLosing.length > 0 ? nonLosing : scoredMoves;

            // Allowed margin from best score for natural variety (never sacrifices real tactical edge!)
            const margin = difficulty === 'master' ? 10
                : difficulty === 'hard'   ? 24
                : difficulty === 'medium' ? 52
                : 140;

            let candidates = poolBase.filter((m) => top - m.score <= margin);
            if (candidates.length === 0) candidates = [poolBase[0]];

            // Anti-repeat: if user replays the exact same opening position, avoid repeating our last response!
            const lastUsed = this.recentResponses.get(posKey);
            if (candidates.length > 1 && lastUsed !== undefined) {
                const fresh = candidates.filter((m) => m.col !== lastUsed);
                if (fresh.length > 0) candidates = fresh;
            }

            // Softmax-weighted selection favoring higher-scored moves while remaining genuinely varied
            const temp = difficulty === 'master' ? 6
                : difficulty === 'hard'   ? 14
                : difficulty === 'medium' ? 28
                : 75;

            const weights = candidates.map((m) => Math.exp((m.score - top) / temp));
            const totalW = weights.reduce((a, b) => a + b, 0);
            let roll = Math.random() * totalW;
            let chosen = candidates[0].col;
            for (let i = 0; i < candidates.length; i++) {
                roll -= weights[i];
                if (roll <= 0) {
                    chosen = candidates[i].col;
                    break;
                }
            }

            if (this.recentResponses.size > 400) this.recentResponses.clear();
            this.recentResponses.set(posKey, chosen);
            return chosen;
        },

        pickMove(board, difficulty = 'hard', aiP = 2) {
            const { pos, mask, moves } = boardToBitboard(board, aiP);
            const poss = bbPossibleMoves(mask);
            if (poss === 0n) return { col: -1, tactical: 'none' };

            const allValid = [];
            for (const c of COL_ORDER) {
                const bit = poss & COL_MASK[c];
                if (bit) allValid.push({ col: c, bit });
            }

            // 1. Always take an immediate winning move!
            for (const m of allValid) {
                if (bbIsWin(pos | m.bit)) {
                    return { col: m.col, tactical: 'win' };
                }
            }

            // 2. Check immediate opponent winning threats
            const opp = mask ^ pos;
            const oppWins = bbWinningPosition(opp, mask);
            const forced = poss & oppWins;
            if (forced !== 0n) {
                // On Easy, tiny 15% chance to overlook a non-obvious block so beginners can win
                if (difficulty !== 'easy' || Math.random() > 0.15) {
                    for (const m of allValid) {
                        if (forced & m.bit) {
                            return { col: m.col, tactical: 'block' };
                        }
                    }
                }
            }

            // 3. Varied Opening Book (Moves 0–1) so games feel alive & uncrackable from Turn 1
            const posKey = (pos + mask).toString();
            if (moves === 0) {
                if (difficulty === 'master') return { col: 3, tactical: 'book' };
                if (difficulty === 'hard') {
                    const book = [3, 3, 3, 2, 4];
                    const last = this.recentResponses.get(posKey);
                    const filtered = book.filter((c) => c !== last);
                    const c = (filtered.length ? filtered : book)[Math.floor(Math.random() * (filtered.length ? filtered.length : book.length))];
                    this.recentResponses.set(posKey, c);
                    return { col: c, tactical: 'book' };
                }
                const c = [3, 2, 4, 1, 5][Math.floor(Math.random() * 5)];
                return { col: c, tactical: 'book' };
            }
            if (moves === 1 && difficulty !== 'easy') {
                // Human played move 0 — vary strong responses instead of robotic mirroring!
                let hCol = 3;
                for (let c = 0; c < COLS; c++) {
                    if (mask & COL_MASK[c]) { hCol = c; break; }
                }
                let replies;
                if (hCol === 3) {
                    // Against center opening: stack center (3) OR flank (2, 4) — all strong!
                    replies = difficulty === 'master' ? [3, 3, 2, 4] : [3, 2, 4];
                } else if (hCol === 2 || hCol === 4) {
                    // Claim center (3) or counter-flank
                    replies = difficulty === 'master' ? [3, 3, 3, 6 - hCol] : [3, 3, 6 - hCol, hCol];
                } else {
                    // Against edge opening: always punish by claiming center (3) or inner flank!
                    replies = [3, 3, 2, 4];
                }
                const last = this.recentResponses.get(posKey);
                const fresh = replies.filter((c) => c !== last);
                const pool = fresh.length ? fresh : replies;
                const chosen = pool[Math.floor(Math.random() * pool.length)];
                this.recentResponses.set(posKey, chosen);
                return { col: chosen, tactical: 'book' };
            }

            // 4. Filter out suicidal moves (unless every move is suicidal)
            const safeMoves = allValid.filter((m) => (m.bit & (oppWins >> 1n)) === 0n);
            const rootCandidates = (difficulty !== 'easy' && safeMoves.length > 0) ? safeMoves : allValid;
            if (rootCandidates.length === 1) {
                return { col: rootCandidates[0].col, tactical: 'forced' };
            }

            // 5. Easy mode: playful shallow lookahead + casual variety
            if (difficulty === 'easy') {
                const scored = rootCandidates.map((m) => {
                    const v = -this.negamax(opp, mask | m.bit, 1, -1e9, 1e9, moves + 1);
                    return { col: m.col, score: v + (Math.random() - 0.5) * 90 };
                });
                return { col: this.chooseDynamic(scored, 'easy', posKey), tactical: 'search' };
            }

            // 6. Iterative Deepening Negamax with Transposition Table
            const cfg = difficulty === 'master'
                ? { maxDepth: 14, budgetMs: 420 }
                : difficulty === 'hard'
                    ? { maxDepth: 10, budgetMs: 220 }
                    : { maxDepth: 5,  budgetMs: 90 };

            this.tt.clear();
            this.nodes = 0;
            this.deadline = Date.now() + cfg.budgetMs;

            let bestScores = rootCandidates.map((m) => ({ col: m.col, bit: m.bit, score: 0 }));

            for (let depth = 2; depth <= cfg.maxDepth; depth++) {
                this.aborted = false;
                const iterScores = [];

                // Order root moves by previous iteration's scores for massive alpha-beta speedup!
                bestScores.sort((a, b) => b.score - a.score);

                for (let i = 0; i < bestScores.length; i++) {
                    const m = bestScores[i];
                    // Score every root candidate accurately (full window) so chooseDynamic sees true alternatives
                    const val = -this.negamax(opp, mask | m.bit, depth - 1, -WIN_SCORE * 2, WIN_SCORE * 2, moves + 1);
                    if (this.aborted) break;
                    iterScores.push({ col: m.col, bit: m.bit, score: val });
                }

                if (!this.aborted && iterScores.length === bestScores.length) {
                    bestScores = iterScores;
                    // Stop early if we found a guaranteed forced win or solved the remaining board
                    const maxS = Math.max(...bestScores.map((x) => x.score));
                    if (maxS >= WIN_SCORE - 50 || depth >= 42 - moves) {
                        break;
                    }
                } else {
                    break;
                }
            }

            const chosen = this.chooseDynamic(bestScores, difficulty, posKey);
            return { col: chosen, tactical: 'search' };
        },
    };

    // Expose engine for testing/diagnostics if needed
    global.ConnectFourAI = AI;

    // ══════════════════════════════════════════════════════════════════════════
    // CONNECT FOUR CONTROLLER
    // ══════════════════════════════════════════════════════════════════════════
    class ConnectFour {
        constructor(opts) {
            this.canvas = opts.canvas;
            this.ctx = this.canvas.getContext('2d');
            this.apiUrl = opts.apiUrl;
            this.csrfToken = opts.csrfToken;
            this.me = opts.me || { userId: 0, username: 'Player', name: 'Player' };
            this.onLeaderboards = opts.onLeaderboards || function () {};
            this.onStateChange = opts.onStateChange || function () {};
            this.onReaction = opts.onReaction || function () {};
            this.onTimerTick = opts.onTimerTick || function () {};
            this.onAutoDrop = opts.onAutoDrop || function () {};

            this.W = 460;
            this.H = 432;
            this.BOARD_X = 20;
            this.BOARD_Y = 58;
            this.BOARD_W = this.W - 40;
            this.BOARD_H = 356;
            this.CELL_W = this.BOARD_W / COLS;
            this.CELL_H = this.BOARD_H / ROWS;
            this.DISC_R = Math.min(this.CELL_W, this.CELL_H) * 0.405;

            this.setupHiDPI();
            this.boardMaskCanvas = this.buildBoardFrameLayer();

            this.mode = 'online'; // online | ai
            this.aiDifficulty = 'hard';
            this.aiGoesFirst = false;
            this.isActiveTab = false;

            this.board = emptyBoard();
            this.currentTurn = 1;
            this.mySlot = 1;
            this.status = 'lobby';
            this.winner = null;
            this.winningCells = [];
            this.lastMove = null;
            this.match = null;
            this.openRooms = [];
            this.liveMatches = [];
            this.activeLobbyMatch = null;
            this.isSpectator = false;
            this.submittingMove = false;
            this.aiThinking = false;
            this.aiRunId = 0;
            this.lastSeenReactionId = 0;
            this.lastReactionMatchId = 0;
            this.lastReactionSentAt = 0;

            // Turn inactivity timer (30s)
            this.TURN_SECONDS = 30;
            this.turnDeadlineMs = 0;
            this.lastRenderedSec = null;
            this.timeoutPollFired = false;
            this.clockTimer = null;

            this.hoverCol = -1;
            this.fallingDisc = null;
            this.confetti = [];
            this.time = 0;

            this.lobbyTimer = null;
            this.matchTimer = null;

            this.bindCanvasEvents();
            this.renderLoop();
            this.fetchLobby(true);
        }

        setupHiDPI() {
            const dpr = Math.min(global.devicePixelRatio || 1, 2);
            this.canvas.width = this.W * dpr;
            this.canvas.height = this.H * dpr;
            this.ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        }

        buildBoardFrameLayer() {
            const dpr = Math.min(global.devicePixelRatio || 1, 2);
            const off = document.createElement('canvas');
            off.width = this.W * dpr;
            off.height = this.H * dpr;
            const c = off.getContext('2d');
            c.setTransform(dpr, 0, 0, dpr, 0, 0);

            const grad = c.createLinearGradient(this.BOARD_X, this.BOARD_Y, this.BOARD_X, this.BOARD_Y + this.BOARD_H);
            grad.addColorStop(0, '#035956');
            grad.addColorStop(0.5, '#024442');
            grad.addColorStop(1, '#013331');
            c.fillStyle = grad;
            c.beginPath();
            c.roundRect(this.BOARD_X, this.BOARD_Y, this.BOARD_W, this.BOARD_H, 16);
            c.fill();

            c.strokeStyle = 'rgba(184, 243, 90, 0.28)';
            c.lineWidth = 1.8;
            c.stroke();

            c.globalCompositeOperation = 'destination-out';
            for (let r = 0; r < ROWS; r++) {
                for (let col = 0; col < COLS; col++) {
                    const { x, y } = this.cellCenter(r, col);
                    c.beginPath();
                    c.arc(x, y, this.DISC_R + 1.2, 0, Math.PI * 2);
                    c.fill();
                }
            }

            c.globalCompositeOperation = 'source-over';
            for (let r = 0; r < ROWS; r++) {
                for (let col = 0; col < COLS; col++) {
                    const { x, y } = this.cellCenter(r, col);
                    c.strokeStyle = 'rgba(1, 24, 23, 0.55)';
                    c.lineWidth = 2;
                    c.beginPath();
                    c.arc(x, y, this.DISC_R + 1.4, 0, Math.PI * 2);
                    c.stroke();
                }
            }
            return off;
        }

        cellCenter(r, c) {
            return {
                x: this.BOARD_X + c * this.CELL_W + this.CELL_W / 2,
                y: this.BOARD_Y + r * this.CELL_H + this.CELL_H / 2,
            };
        }

        setActiveTab(active) {
            this.isActiveTab = !!active;
            if (this.isActiveTab) {
                if (this.mode === 'online') {
                    if (this.status === 'lobby') this.startLobbyPolling();
                    else this.startMatchPolling();
                } else if (this.mode === 'ai' && this.status === 'playing' && this.currentTurn === this.mySlot) {
                    this.syncTurnClock(this.TURN_SECONDS);
                }
                this.notifyUI();
            } else {
                if (this.mode === 'ai') {
                    this.stopTurnClock();
                } else if (!(this.mode === 'online' && (this.status === 'waiting' || this.status === 'playing'))) {
                    this.stopTimers();
                }
            }
        }

        async apiGet(action, params = {}) {
            const qs = new URLSearchParams({ action, ...params }).toString();
            const res = await fetch(`${this.apiUrl}?${qs}`, { credentials: 'same-origin' });
            return res.json();
        }

        async apiPost(action, body = {}) {
            const res = await fetch(this.apiUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': this.csrfToken,
                },
                body: JSON.stringify({ action, ...body }),
            });
            return res.json();
        }

        stopTimers() {
            if (this.lobbyTimer) { clearInterval(this.lobbyTimer); this.lobbyTimer = null; }
            if (this.matchTimer) { clearInterval(this.matchTimer); this.matchTimer = null; }
            this.stopTurnClock();
        }

        stopTurnClock() {
            if (this.clockTimer) { clearInterval(this.clockTimer); this.clockTimer = null; }
            this.turnDeadlineMs = 0;
            this.lastRenderedSec = null;
            this.timeoutPollFired = false;
            this.onTimerTick(null, false);
        }

        syncTurnClock(secondsRemaining) {
            if (secondsRemaining === null || secondsRemaining === undefined || this.status !== 'playing') {
                this.stopTurnClock();
                return;
            }
            const clamped = Math.max(0, Math.min(this.TURN_SECONDS, Number(secondsRemaining)));
            this.turnDeadlineMs = Date.now() + clamped * 1000;
            this.timeoutPollFired = false;
            this.emitTurnClock();
            if (!this.clockTimer) {
                this.clockTimer = setInterval(() => this.emitTurnClock(), 250);
            }
        }

        emitTurnClock() {
            if (this.status !== 'playing' || !this.turnDeadlineMs) {
                this.stopTurnClock();
                return;
            }
            const remMs = this.turnDeadlineMs - Date.now();
            const sec = Math.max(0, Math.ceil(remMs / 1000));
            if (sec !== this.lastRenderedSec) {
                this.lastRenderedSec = sec;
                this.onTimerTick(sec, sec <= 6);
            }

            if (remMs <= 0 && !this.timeoutPollFired) {
                this.timeoutPollFired = true;
                if (this.mode === 'online' && this.match) {
                    // Prompt server to execute authoritative random drop immediately
                    this.pollMatchState();
                } else if (this.mode === 'ai' && this.isActiveTab && this.canInteract()) {
                    // Drop a random legal disc for the inactive player in vs AI mode
                    const valid = [];
                    for (let c = 0; c < COLS; c++) {
                        if (getDropRow(this.board, c) !== -1) valid.push(c);
                    }
                    if (valid.length > 0) {
                        const randCol = valid[Math.floor(Math.random() * valid.length)];
                        const row = getDropRow(this.board, randCol);
                        this.onAutoDrop({ col: randCol, slot: this.mySlot, playerName: this.me.name || 'You', isMine: true });
                        this.executeLocalMove(row, randCol, this.mySlot);
                    }
                }
            }
        }

        setMode(newMode) {
            if (this.mode === newMode) return;
            this.mode = newMode;
            this.aiRunId++;
            this.stopTimers();
            this.confetti = [];
            this.fallingDisc = null;
            this.submittingMove = false;
            this.aiThinking = false;

            if (newMode === 'ai') {
                this.startAiGame();
            } else {
                this.status = this.match && ['waiting', 'playing', 'finished'].includes(this.match.status)
                    ? this.match.status
                    : 'lobby';
                if (this.status === 'lobby') {
                    this.board = emptyBoard();
                    this.winningCells = [];
                    this.lastMove = null;
                    if (this.isActiveTab) this.startLobbyPolling();
                } else {
                    this.applyOnlineMatch(this.match, false);
                    this.startMatchPolling();
                }
                this.notifyUI();
            }
        }

        setAiDifficulty(diff) {
            this.aiDifficulty = diff;
            if (this.mode === 'ai') this.startAiGame();
        }

        toggleAiFirst() {
            this.aiGoesFirst = !this.aiGoesFirst;
            if (this.mode === 'ai') this.startAiGame();
        }

        startAiGame() {
            this.aiRunId++;
            this.board = emptyBoard();
            this.mySlot = this.aiGoesFirst ? 2 : 1; // Slot 1 (Red) always moves first!
            this.currentTurn = 1;
            this.status = 'playing';
            this.winner = null;
            this.winningCells = [];
            this.lastMove = null;
            this.fallingDisc = null;
            this.confetti = [];
            this.aiThinking = false;
            this.notifyUI();

            if (this.aiGoesFirst) {
                this.stopTurnClock();
                this.scheduleAiTurn();
            } else if (this.isActiveTab) {
                this.syncTurnClock(this.TURN_SECONDS);
            }
        }

        scheduleAiTurn() {
            const runId = this.aiRunId;
            const aiSlot = this.mySlot === 1 ? 2 : 1;
            this.stopTurnClock();
            this.aiThinking = true;
            this.notifyUI();

            // Natural human-like pause before running search so UI updates cleanly
            setTimeout(() => {
                if (runId !== this.aiRunId || this.mode !== 'ai' || this.status !== 'playing') {
                    this.aiThinking = false;
                    return;
                }
                const t0 = Date.now();
                const res = AI.pickMove(this.board, this.aiDifficulty, aiSlot);
                const elapsed = Date.now() - t0;

                // Natural variable cadence (snappier on forced blocks/openings, thoughtful on deep mid-games)
                const desiredMs = res.tactical === 'win'   ? 240
                    : res.tactical === 'block' || res.tactical === 'forced' ? 280 + Math.random() * 140
                    : res.tactical === 'book'  ? 320 + Math.random() * 180
                    : 400 + Math.random() * 240;

                const remaining = Math.max(40, desiredMs - elapsed);

                setTimeout(() => {
                    if (runId !== this.aiRunId || this.mode !== 'ai' || this.status !== 'playing') {
                        this.aiThinking = false;
                        return;
                    }
                    this.aiThinking = false;
                    const aiRow = getDropRow(this.board, res.col);
                    if (aiRow !== -1) {
                        this.executeLocalMove(aiRow, res.col, aiSlot);
                        if (res.tactical === 'block' && Math.random() < 0.35) {
                            this.emitAiReaction(Math.random() < 0.5 ? '😎' : '🔥', 260);
                        }
                    }
                }, remaining);
            }, 45);
        }

        async fetchLobby(force = false) {
            if (!force && (this.mode !== 'online' || this.status !== 'lobby')) return;
            try {
                const data = await this.apiGet('lobby_list');
                if (data.ok) {
                    this.openRooms = data.rooms || [];
                    this.liveMatches = data.live_matches || [];
                    this.activeLobbyMatch = data.active_match || null;
                    this.notifyUI();
                }
            } catch (_) {}
        }

        startLobbyPolling() {
            this.stopTimers();
            this.fetchLobby(true);
            this.lobbyTimer = setInterval(() => this.fetchLobby(), 3000);
        }

        startMatchPolling() {
            if (this.lobbyTimer) { clearInterval(this.lobbyTimer); this.lobbyTimer = null; }
            if (this.matchTimer) { clearInterval(this.matchTimer); this.matchTimer = null; }
            this.matchTimer = setInterval(() => this.pollMatchState(), 1100);
        }

        async spectateRoom({ matchId = 0, roomCode = '' }) {
            try {
                const data = await this.apiGet('spectate_room', { match_id: matchId, room_code: roomCode });
                if (!data.ok) return { ok: false, message: data.message };
                this.mode = 'online';
                this.applyOnlineMatch(data.match, false);
                this.startMatchPolling();
                return { ok: true, match: data.match };
            } catch (_) {
                return { ok: false, message: 'Network error opening spectate view.' };
            }
        }

        async createRoom(isPrivate = false) {
            try {
                const data = await this.apiPost('create_room', { is_private: isPrivate ? 1 : 0 });
                if (!data.ok) return { ok: false, message: data.message };
                this.mode = 'online';
                this.applyOnlineMatch(data.match, false);
                this.startMatchPolling();
                return { ok: true, match: data.match };
            } catch (_) {
                return { ok: false, message: 'Network error creating room.' };
            }
        }

        async joinRoom({ matchId = 0, roomCode = '' }) {
            try {
                const data = await this.apiPost('join_room', { match_id: matchId, room_code: roomCode });
                if (!data.ok) {
                    if (data.can_spectate && data.match_id) {
                        return this.spectateRoom({ matchId: data.match_id });
                    }
                    return { ok: false, message: data.message };
                }
                this.mode = 'online';
                this.applyOnlineMatch(data.match, false);
                this.startMatchPolling();
                return { ok: true, match: data.match };
            } catch (_) {
                return { ok: false, message: 'Network error joining room.' };
            }
        }

        async pollMatchState() {
            if (this.mode !== 'online' || !this.match || this.submittingMove) return;
            try {
                const data = await this.apiGet('match_state', { match_id: this.match.id });
                if (data.ok && data.match) {
                    this.applyOnlineMatch(data.match, true);
                    if (data.leaderboards) this.onLeaderboards(data.leaderboards);
                }
            } catch (_) {}
        }

        async requestRematch() {
            if (!this.match) return;
            try {
                const data = await this.apiPost('rematch', { match_id: this.match.id });
                if (data.ok && data.match) this.applyOnlineMatch(data.match, true);
            } catch (_) {}
        }

        async leaveRoom() {
            const matchId = this.match ? this.match.id : 0;
            this.stopTimers();
            this.match = null;
            this.isSpectator = false;
            this.lastSeenReactionId = 0;
            this.lastReactionMatchId = 0;
            this.status = 'lobby';
            this.board = emptyBoard();
            this.winningCells = [];
            this.lastMove = null;
            this.winner = null;
            this.confetti = [];
            this.notifyUI();

            if (matchId > 0) {
                try {
                    const data = await this.apiPost('leave_room', { match_id: matchId });
                    if (data.leaderboards) this.onLeaderboards(data.leaderboards);
                } catch (_) {}
            }
            if (this.isActiveTab) this.startLobbyPolling();
        }

        applyOnlineMatch(m, animateNewMove) {
            const prev = this.match;
            const prevMoves = prev ? prev.move_count : -1;
            const prevStatus = prev ? prev.status : '';

            this.match = m;
            this.mySlot = m.my_slot || 0;
            this.isSpectator = !!m.is_spectator || this.mySlot === 0;
            this.status = m.status === 'abandoned' ? 'lobby' : m.status;
            this.currentTurn = m.current_turn;
            this.winner = m.winner;
            this.winningCells = m.winning_cells || [];
            this.lastMove = m.last_move || null;

            // Sync authoritative turn countdown timer
            if (m.status === 'playing' && m.turn_remaining !== null && m.turn_remaining !== undefined) {
                this.syncTurnClock(m.turn_remaining);
            } else {
                this.stopTurnClock();
            }

            if (prevStatus === 'finished' && m.status === 'playing' && m.move_count === 0) {
                this.confetti = [];
                this.fallingDisc = null;
                this.board = m.board;
                if (global.ArcadeSFX) global.ArcadeSFX.turnPing();
                this.notifyUI();
                return;
            }

            // Detect new incoming reaction (players see opponent; spectators see both players!)
            const isNewMatch = this.lastReactionMatchId !== m.id;
            if (isNewMatch) {
                this.lastReactionMatchId = m.id;
                this.lastSeenReactionId = m.last_reaction ? m.last_reaction.id : 0;
            } else if (m.last_reaction && m.last_reaction.id > this.lastSeenReactionId) {
                this.lastSeenReactionId = m.last_reaction.id;
                const shouldShow = (this.isSpectator || m.last_reaction.slot !== this.mySlot) && (m.last_reaction.age_seconds ?? 0) <= 12;
                if (shouldShow) {
                    const senderName = m.last_reaction.slot === 1
                        ? (m.host ? m.host.name : 'Host')
                        : (m.guest ? m.guest.name : 'Guest');
                    if (global.ArcadeSFX) global.ArcadeSFX.react();
                    this.onReaction({
                        emoji: m.last_reaction.emoji,
                        slot: m.last_reaction.slot,
                        senderName,
                        isMine: false,
                    });
                }
            }

            if (animateNewMove && m.move_count > prevMoves && m.last_move) {
                const { row, col } = m.last_move;
                const player = m.board[row][col];
                if (m.last_move_auto) {
                    const autoName = player === 1 ? (m.host ? m.host.name : 'Host') : (m.guest ? m.guest.name : 'Guest');
                    this.onAutoDrop({ col, slot: player, playerName: autoName, isMine: player === this.mySlot });
                }
                const tempBoard = cloneBoard(m.board);
                tempBoard[row][col] = 0;
                this.board = tempBoard;
                this.triggerDropAnimation(col, row, player, () => {
                    this.board = m.board;
                    if (m.status === 'finished') {
                        this.handleFinishedEffects(m.winner, this.mySlot);
                    } else if (!this.isSpectator && m.current_turn === this.mySlot) {
                        if (global.ArcadeSFX) global.ArcadeSFX.turnPing();
                    }
                });
            } else {
                this.board = m.board;
                if (prevStatus === 'waiting' && m.status === 'playing') {
                    if (global.ArcadeSFX) global.ArcadeSFX.turnPing();
                } else if (prevStatus !== 'finished' && m.status === 'finished') {
                    this.handleFinishedEffects(m.winner, this.mySlot);
                }
            }

            this.notifyUI();
        }

        handleFinishedEffects(winner, mySlot) {
            if (this.isSpectator && this.mode === 'online') {
                if (winner === 0) {
                    if (global.ArcadeSFX) global.ArcadeSFX.draw();
                } else {
                    if (global.ArcadeSFX) global.ArcadeSFX.win();
                    this.spawnConfetti();
                }
                return;
            }
            if (winner === mySlot) {
                if (global.ArcadeSFX) global.ArcadeSFX.win();
                this.spawnConfetti();
                if (this.mode === 'ai') this.emitAiReaction(Math.random() < 0.5 ? '😱' : '👏', 450);
            } else if (winner === 0) {
                if (global.ArcadeSFX) global.ArcadeSFX.draw();
                if (this.mode === 'ai') this.emitAiReaction('🤝', 450);
            } else {
                if (global.ArcadeSFX) global.ArcadeSFX.lose();
                if (this.mode === 'ai') this.emitAiReaction(Math.random() < 0.5 ? '😎' : '🔥', 450);
            }
        }

        emitAiReaction(emoji, delayMs = 600) {
            const runId = this.aiRunId;
            const aiSlot = this.mySlot === 1 ? 2 : 1;
            const diffName = this.aiDifficulty.charAt(0).toUpperCase() + this.aiDifficulty.slice(1);
            setTimeout(() => {
                if (this.mode !== 'ai' || runId !== this.aiRunId) return;
                if (global.ArcadeSFX) global.ArcadeSFX.react();
                this.onReaction({
                    emoji,
                    slot: aiSlot,
                    senderName: `AI (${diffName})`,
                    isMine: false,
                });
            }, delayMs);
        }

        async sendReaction(emoji) {
            if (this.isSpectator) return false;
            const now = Date.now();
            if (now - this.lastReactionSentAt < 1200) return false;
            if (this.status !== 'playing' && this.status !== 'finished') return false;
            this.lastReactionSentAt = now;

            if (global.ArcadeSFX) global.ArcadeSFX.swap();
            this.onReaction({
                emoji,
                slot: this.mySlot,
                senderName: this.me.name || this.me.username || 'You',
                isMine: true,
            });

            if (this.mode === 'ai') {
                const replyMap = {
                    '👏': ['😎', '🤝'],
                    '😂': ['😤', '😎'],
                    '🔥': ['🔥', '😎'],
                    '😱': ['😎', '😂'],
                    '🤔': ['🤔', '😎'],
                    '😎': ['😤', '🔥'],
                    '😤': ['😎', '🔥'],
                    '🤝': ['🤝', '👏'],
                };
                if (Math.random() < 0.65) {
                    const pool = replyMap[emoji] || ['😎', '👏'];
                    this.emitAiReaction(pool[Math.floor(Math.random() * pool.length)], 650 + Math.random() * 450);
                }
                return true;
            }

            if (this.match) {
                try {
                    const data = await this.apiPost('send_reaction', { match_id: this.match.id, emoji });
                    if (data.ok && data.reaction && data.reaction.id > this.lastSeenReactionId) {
                        this.lastSeenReactionId = data.reaction.id;
                    }
                    return !!data.ok;
                } catch (_) {
                    return false;
                }
            }
            return false;
        }

        canInteract() {
            if (this.isSpectator || this.mySlot === 0 || this.status !== 'playing' || this.fallingDisc || this.submittingMove || this.aiThinking) {
                return false;
            }
            return this.currentTurn === this.mySlot;
        }

        async playColumn(col) {
            if (!this.canInteract()) return;
            const row = getDropRow(this.board, col);
            if (row === -1) return;

            this.stopTurnClock();

            if (this.mode === 'ai') {
                this.executeLocalMove(row, col, this.mySlot);
            } else if (this.match) {
                this.submittingMove = true;
                let serverMatch = null;
                let serverLeaderboards = null;
                const applyServerResult = () => {
                    if (!serverMatch) return;
                    this.match = serverMatch;
                    this.board = serverMatch.board;
                    this.currentTurn = serverMatch.current_turn;
                    this.status = serverMatch.status;
                    this.winner = serverMatch.winner;
                    this.winningCells = serverMatch.winning_cells || [];
                    this.lastMove = serverMatch.last_move;
                    if (serverMatch.status === 'finished') {
                        this.stopTurnClock();
                        this.handleFinishedEffects(serverMatch.winner, this.mySlot);
                    } else if (serverMatch.turn_remaining !== null && serverMatch.turn_remaining !== undefined) {
                        this.syncTurnClock(serverMatch.turn_remaining);
                    }
                    if (serverLeaderboards) this.onLeaderboards(serverLeaderboards);
                    this.notifyUI();
                };

                this.triggerDropAnimation(col, row, this.mySlot, () => {
                    if (serverMatch) {
                        applyServerResult();
                    } else {
                        this.board[row][col] = this.mySlot;
                        this.lastMove = { row, col };
                    }
                });
                try {
                    const data = await this.apiPost('make_move', { match_id: this.match.id, col });
                    this.submittingMove = false;
                    if (data.ok && data.match) {
                        serverMatch = data.match;
                        serverLeaderboards = data.leaderboards || null;
                        if (!this.fallingDisc) applyServerResult();
                    } else {
                        await this.pollMatchState();
                    }
                } catch (_) {
                    this.submittingMove = false;
                    await this.pollMatchState();
                }
            }
        }

        executeLocalMove(row, col, player) {
            this.triggerDropAnimation(col, row, player, () => {
                this.board[row][col] = player;
                this.lastMove = { row, col };

                const winCells = findWinningCells(this.board, row, col, player);
                if (winCells) {
                    this.status = 'finished';
                    this.winner = player;
                    this.winningCells = winCells;
                    this.stopTurnClock();
                    this.handleFinishedEffects(player, this.mySlot);
                    this.notifyUI();
                    return;
                }
                if (isBoardFull(this.board)) {
                    this.status = 'finished';
                    this.winner = 0;
                    this.stopTurnClock();
                    this.handleFinishedEffects(0, this.mySlot);
                    this.notifyUI();
                    return;
                }

                this.currentTurn = player === 1 ? 2 : 1;
                this.notifyUI();

                if (this.currentTurn !== this.mySlot) {
                    this.scheduleAiTurn();
                } else if (this.isActiveTab) {
                    this.syncTurnClock(this.TURN_SECONDS);
                }
            });
        }

        triggerDropAnimation(col, targetRow, player, onLand) {
            this.fallingDisc = {
                col,
                targetRow,
                y: this.BOARD_Y - 24,
                targetY: this.cellCenter(targetRow, col).y,
                vy: 2,
                player,
                bounces: 0,
                onLand,
            };
        }

        spawnConfetti() {
            const colors = ['#e11d48', '#f5b82e', '#b8f35a', '#024442', '#16b8d4'];
            for (let i = 0; i < 55; i++) {
                this.confetti.push({
                    x: this.W / 2 + (Math.random() - 0.5) * 150,
                    y: this.BOARD_Y + 35 + (Math.random() - 0.5) * 50,
                    vx: (Math.random() - 0.5) * 8.5,
                    vy: -3.5 - Math.random() * 5.5,
                    size: 4 + Math.random() * 3.5,
                    rot: Math.random() * Math.PI * 2,
                    vrot: (Math.random() - 0.5) * 0.24,
                    color: colors[i % colors.length],
                    life: 1,
                });
            }
        }

        notifyUI() {
            this.onStateChange({
                mode: this.mode,
                status: this.status,
                currentTurn: this.currentTurn,
                mySlot: this.mySlot,
                isSpectator: this.isSpectator,
                winner: this.winner,
                match: this.match,
                openRooms: this.openRooms,
                liveMatches: this.liveMatches,
                activeLobbyMatch: this.activeLobbyMatch,
                aiDifficulty: this.aiDifficulty,
                aiGoesFirst: this.aiGoesFirst,
                aiThinking: this.aiThinking,
            });
        }

        getColFromClientX(clientX) {
            const rect = this.canvas.getBoundingClientRect();
            const mx = ((clientX - rect.left) / rect.width) * this.W;
            if (mx < this.BOARD_X || mx > this.BOARD_X + this.BOARD_W) return -1;
            return Math.max(0, Math.min(COLS - 1, Math.floor((mx - this.BOARD_X) / this.CELL_W)));
        }

        bindCanvasEvents() {
            this.canvas.addEventListener('mousemove', (e) => {
                this.hoverCol = this.getColFromClientX(e.clientX);
            });
            this.canvas.addEventListener('mouseleave', () => {
                this.hoverCol = -1;
            });
            this.canvas.addEventListener('click', (e) => {
                const col = this.getColFromClientX(e.clientX);
                if (col !== -1) this.playColumn(col);
            });
            this.canvas.addEventListener('touchstart', (e) => {
                const t = e.touches[0];
                const col = this.getColFromClientX(t.clientX);
                if (col !== -1) {
                    e.preventDefault();
                    this.hoverCol = col;
                    this.playColumn(col);
                }
            }, { passive: false });
        }

        drawDisc(x, y, player, radius = this.DISC_R, alpha = 1) {
            const ctx = this.ctx;
            ctx.save();
            ctx.globalAlpha = alpha;

            const isRed = player === 1;
            const grad = ctx.createRadialGradient(x - radius * 0.28, y - radius * 0.3, radius * 0.1, x, y, radius);
            if (isRed) {
                grad.addColorStop(0, '#ff8fa8');
                grad.addColorStop(0.45, '#e11d48');
                grad.addColorStop(1, '#881337');
            } else {
                grad.addColorStop(0, '#fef08a');
                grad.addColorStop(0.45, '#eab308');
                grad.addColorStop(1, '#a16207');
            }

            ctx.fillStyle = grad;
            ctx.beginPath();
            ctx.arc(x, y, radius, 0, Math.PI * 2);
            ctx.fill();

            ctx.strokeStyle = isRed ? 'rgba(255, 228, 230, 0.36)' : 'rgba(254, 249, 195, 0.48)';
            ctx.lineWidth = 1.8;
            ctx.beginPath();
            ctx.arc(x, y, radius * 0.68, 0, Math.PI * 2);
            ctx.stroke();

            ctx.fillStyle = 'rgba(255,255,255,0.26)';
            ctx.beginPath();
            ctx.ellipse(x - radius * 0.26, y - radius * 0.3, radius * 0.26, radius * 0.14, -0.5, 0, Math.PI * 2);
            ctx.fill();

            ctx.restore();
        }

        update() {
            this.time += 0.05;

            if (this.fallingDisc) {
                const fd = this.fallingDisc;
                fd.vy += 1.45;
                fd.y += fd.vy;
                if (fd.y >= fd.targetY) {
                    fd.y = fd.targetY;
                    if (fd.bounces === 0 && fd.vy > 6) {
                        fd.vy = -fd.vy * 0.25;
                        fd.bounces++;
                        if (global.ArcadeSFX) global.ArcadeSFX.discDrop();
                    } else {
                        const cb = fd.onLand;
                        this.fallingDisc = null;
                        if (cb) cb();
                    }
                }
            }

            for (let i = this.confetti.length - 1; i >= 0; i--) {
                const c = this.confetti[i];
                c.x += c.vx;
                c.y += c.vy;
                c.vy += 0.22;
                c.rot += c.vrot;
                c.life -= 0.012;
                if (c.life <= 0) this.confetti.splice(i, 1);
            }
        }

        draw() {
            const ctx = this.ctx;
            ctx.fillStyle = '#f4f7f8';
            ctx.fillRect(0, 0, this.W, this.H);

            if (this.canInteract()) {
                for (let c = 0; c < COLS; c++) {
                    if (getDropRow(this.board, c) === -1) continue;
                    const cx = this.BOARD_X + c * this.CELL_W + this.CELL_W / 2;
                    const isHover = c === this.hoverCol;
                    ctx.fillStyle = isHover ? '#024442' : 'rgba(2, 68, 66, 0.2)';
                    ctx.beginPath();
                    ctx.moveTo(cx - 5, 44);
                    ctx.lineTo(cx + 5, 44);
                    ctx.lineTo(cx, 51);
                    ctx.closePath();
                    ctx.fill();
                }
            }

            if (this.canInteract() && this.hoverCol >= 0) {
                const dropRow = getDropRow(this.board, this.hoverCol);
                if (dropRow !== -1) {
                    const colX = this.BOARD_X + this.hoverCol * this.CELL_W;
                    const hoverY = 26 + Math.sin(this.time * 2.2) * 2.5;
                    this.drawDisc(colX + this.CELL_W / 2, hoverY, this.mySlot, this.DISC_R * 0.85, 0.95);
                }
            }

            ctx.fillStyle = '#e6ecee';
            ctx.beginPath();
            ctx.roundRect(this.BOARD_X + 2, this.BOARD_Y + 2, this.BOARD_W - 4, this.BOARD_H - 4, 15);
            ctx.fill();

            if (this.canInteract() && this.hoverCol >= 0) {
                const dropRow = getDropRow(this.board, this.hoverCol);
                if (dropRow !== -1) {
                    const land = this.cellCenter(dropRow, this.hoverCol);
                    ctx.strokeStyle = this.mySlot === 1 ? 'rgba(225,29,72,0.4)' : 'rgba(202,138,4,0.45)';
                    ctx.lineWidth = 2;
                    ctx.setLineDash([4, 4]);
                    ctx.beginPath();
                    ctx.arc(land.x, land.y, this.DISC_R * 0.7, 0, Math.PI * 2);
                    ctx.stroke();
                    ctx.setLineDash([]);
                }
            }

            for (let r = 0; r < ROWS; r++) {
                for (let c = 0; c < COLS; c++) {
                    const val = this.board[r][c];
                    if (val === 0) continue;
                    const { x, y } = this.cellCenter(r, c);
                    this.drawDisc(x, y, val);
                }
            }

            if (this.fallingDisc) {
                const { x } = this.cellCenter(0, this.fallingDisc.col);
                this.drawDisc(x, this.fallingDisc.y, this.fallingDisc.player);
            }

            ctx.drawImage(this.boardMaskCanvas, 0, 0, this.W, this.H);

            ctx.fillStyle = '#012f2d';
            ctx.beginPath();
            ctx.roundRect(this.BOARD_X - 4, this.BOARD_Y + this.BOARD_H - 5, this.BOARD_W + 8, 11, 6);
            ctx.fill();

            if (this.lastMove && !this.fallingDisc && this.winningCells.length === 0) {
                const { row, col } = this.lastMove;
                if (this.board[row]?.[col]) {
                    const { x, y } = this.cellCenter(row, col);
                    ctx.strokeStyle = 'rgba(255,255,255,0.9)';
                    ctx.lineWidth = 2.4;
                    ctx.beginPath();
                    ctx.arc(x, y, this.DISC_R * 0.3, 0, Math.PI * 2);
                    ctx.stroke();
                }
            }

            if (this.winningCells.length >= 4) {
                const pulse = 0.7 + Math.sin(this.time * 3.5) * 0.3;
                ctx.save();
                for (const [r, c] of this.winningCells) {
                    const { x, y } = this.cellCenter(r, c);
                    ctx.strokeStyle = `rgba(184, 243, 90, ${pulse})`;
                    ctx.shadowBlur = 12;
                    ctx.shadowColor = '#b8f35a';
                    ctx.lineWidth = 4;
                    ctx.beginPath();
                    ctx.arc(x, y, this.DISC_R + 1, 0, Math.PI * 2);
                    ctx.stroke();
                }
                ctx.restore();
            }

            for (const c of this.confetti) {
                ctx.save();
                ctx.globalAlpha = Math.max(0, c.life);
                ctx.translate(c.x, c.y);
                ctx.rotate(c.rot);
                ctx.fillStyle = c.color;
                ctx.fillRect(-c.size / 2, -c.size / 2, c.size, c.size * 0.65);
                ctx.restore();
            }
        }

        renderLoop() {
            this.update();
            this.draw();
            requestAnimationFrame(() => this.renderLoop());
        }
    }

    global.ConnectFour = ConnectFour;
})(window);
