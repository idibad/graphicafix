/**
 * assets/js/connect_four.js
 * Graphicafix Entertainment Hub — Connect Four (Online 1v1 + Solo vs AI)
 * - Harmonized Graphicafix Brand Teal (#024442) cutout board on crisp airy canvas
 * - Mobile-first tap/touch accuracy + hover ghost preview + smooth drop physics
 * - Idle-aware polling (pauses lobby polling when tab is hidden / another game active)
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

    // ── Smart Alpha-Beta AI ───────────────────────────────────────────────────
    const AI = {
        scoreWindow(w, aiP, huP) {
            let ai = 0, hu = 0, emp = 0;
            for (const v of w) {
                if (v === aiP) ai++;
                else if (v === huP) hu++;
                else emp++;
            }
            if (ai === 4) return 10000;
            if (ai === 3 && emp === 1) return 14;
            if (ai === 2 && emp === 2) return 4;
            if (hu === 3 && emp === 1) return -18;
            if (hu === 2 && emp === 2) return -3;
            return 0;
        },

        evaluate(board, aiP, huP) {
            let score = 0;
            for (let r = 0; r < ROWS; r++) {
                if (board[r][3] === aiP) score += 6;
                else if (board[r][3] === huP) score -= 4;
            }
            for (let r = 0; r < ROWS; r++) {
                for (let c = 0; c <= COLS - 4; c++) {
                    score += this.scoreWindow([board[r][c], board[r][c + 1], board[r][c + 2], board[r][c + 3]], aiP, huP);
                }
            }
            for (let c = 0; c < COLS; c++) {
                for (let r = 0; r <= ROWS - 4; r++) {
                    score += this.scoreWindow([board[r][c], board[r + 1][c], board[r + 2][c], board[r + 3][c]], aiP, huP);
                }
            }
            for (let r = 0; r <= ROWS - 4; r++) {
                for (let c = 0; c <= COLS - 4; c++) {
                    score += this.scoreWindow([board[r][c], board[r + 1][c + 1], board[r + 2][c + 2], board[r + 3][c + 3]], aiP, huP);
                    score += this.scoreWindow([board[r + 3][c], board[r + 2][c + 1], board[r + 1][c + 2], board[r][c + 3]], aiP, huP);
                }
            }
            return score;
        },

        validCols(board) {
            const order = [3, 2, 4, 1, 5, 0, 6];
            return order.filter((c) => board[0][c] === 0);
        },

        minimax(board, depth, alpha, beta, maximizing, aiP, huP) {
            const valid = this.validCols(board);
            if (depth === 0 || valid.length === 0) {
                return { col: valid[0] ?? 3, score: this.evaluate(board, aiP, huP) };
            }

            if (maximizing) {
                let bestScore = -Infinity;
                let bestCol = valid[0];
                for (const col of valid) {
                    const row = getDropRow(board, col);
                    board[row][col] = aiP;
                    let val = findWinningCells(board, row, col, aiP)
                        ? 100000 + depth
                        : this.minimax(board, depth - 1, alpha, beta, false, aiP, huP).score;
                    board[row][col] = 0;
                    if (val > bestScore) { bestScore = val; bestCol = col; }
                    alpha = Math.max(alpha, bestScore);
                    if (alpha >= beta) break;
                }
                return { col: bestCol, score: bestScore };
            } else {
                let bestScore = Infinity;
                let bestCol = valid[0];
                for (const col of valid) {
                    const row = getDropRow(board, col);
                    board[row][col] = huP;
                    let val = findWinningCells(board, row, col, huP)
                        ? -100000 - depth
                        : this.minimax(board, depth - 1, alpha, beta, true, aiP, huP).score;
                    board[row][col] = 0;
                    if (val < bestScore) { bestScore = val; bestCol = col; }
                    beta = Math.min(beta, bestScore);
                    if (alpha >= beta) break;
                }
                return { col: bestCol, score: bestScore };
            }
        },

        pickMove(board, difficulty = 'medium', aiP = 2, huP = 1) {
            const valid = this.validCols(board);
            if (valid.length === 0) return -1;

            if (difficulty !== 'easy') {
                for (const col of valid) {
                    const r = getDropRow(board, col);
                    board[r][col] = aiP;
                    const win = !!findWinningCells(board, r, col, aiP);
                    board[r][col] = 0;
                    if (win) return col;
                }
                for (const col of valid) {
                    const r = getDropRow(board, col);
                    board[r][col] = huP;
                    const lose = !!findWinningCells(board, r, col, huP);
                    board[r][col] = 0;
                    if (lose) return col;
                }
            }

            if (difficulty === 'easy') {
                if (Math.random() < 0.55) return valid[Math.floor(Math.random() * valid.length)];
                return this.minimax(cloneBoard(board), 2, -Infinity, Infinity, true, aiP, huP).col;
            }
            if (difficulty === 'medium') {
                if (Math.random() < 0.16) return valid[Math.floor(Math.random() * valid.length)];
                return this.minimax(cloneBoard(board), 3, -Infinity, Infinity, true, aiP, huP).col;
            }
            return this.minimax(cloneBoard(board), 5, -Infinity, Infinity, true, aiP, huP).col;
        },
    };

    class ConnectFour {
        constructor(opts) {
            this.canvas = opts.canvas;
            this.ctx = this.canvas.getContext('2d');
            this.apiUrl = opts.apiUrl;
            this.csrfToken = opts.csrfToken;
            this.me = opts.me || { userId: 0, username: 'Player', name: 'Player' };
            this.onLeaderboards = opts.onLeaderboards || function () {};
            this.onStateChange = opts.onStateChange || function () {};

            // Logical dimensions
            this.W = 460;
            this.H = 432;
            this.BOARD_X = 20;
            this.BOARD_Y = 58;
            this.BOARD_W = this.W - 40; // 420
            this.BOARD_H = 356;
            this.CELL_W = this.BOARD_W / COLS; // 60
            this.CELL_H = this.BOARD_H / ROWS; // ~59.3
            this.DISC_R = Math.min(this.CELL_W, this.CELL_H) * 0.405;

            this.setupHiDPI();
            this.boardMaskCanvas = this.buildBoardFrameLayer();

            this.mode = 'online'; // online | ai
            this.aiDifficulty = 'medium';
            this.isActiveTab = false;

            this.board = emptyBoard();
            this.currentTurn = 1;
            this.mySlot = 1;
            this.status = 'lobby'; // lobby | waiting | playing | finished
            this.winner = null;
            this.winningCells = [];
            this.lastMove = null;
            this.match = null;
            this.openRooms = [];
            this.activeLobbyMatch = null;
            this.submittingMove = false;
            this.aiThinking = false;

            this.hoverCol = -1;
            this.fallingDisc = null;
            this.confetti = [];
            this.time = 0;

            this.lobbyTimer = null;
            this.matchTimer = null;

            this.bindCanvasEvents();
            this.renderLoop();
            // Do one initial quiet lobby peek so the switcher badge can show live open rooms
            this.fetchLobby(true);
        }

        setupHiDPI() {
            const dpr = Math.min(global.devicePixelRatio || 1, 2);
            this.canvas.width = this.W * dpr;
            this.canvas.height = this.H * dpr;
            this.ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        }

        // Pre-render the physical Graphicafix Brand Teal (#024442) cutout board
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

            // Punch circular holes
            c.globalCompositeOperation = 'destination-out';
            for (let r = 0; r < ROWS; r++) {
                for (let col = 0; col < COLS; col++) {
                    const { x, y } = this.cellCenter(r, col);
                    c.beginPath();
                    c.arc(x, y, this.DISC_R + 1.2, 0, Math.PI * 2);
                    c.fill();
                }
            }

            // Soft recessed slot rims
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
                }
                this.notifyUI();
            } else {
                // Keep polling ONLY if actively waiting/playing in an online room
                if (!(this.mode === 'online' && (this.status === 'waiting' || this.status === 'playing'))) {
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
        }

        setMode(newMode) {
            if (this.mode === newMode) return;
            this.mode = newMode;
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

        startAiGame() {
            this.board = emptyBoard();
            this.currentTurn = 1;
            this.mySlot = 1;
            this.status = 'playing';
            this.winner = null;
            this.winningCells = [];
            this.lastMove = null;
            this.fallingDisc = null;
            this.confetti = [];
            this.aiThinking = false;
            this.notifyUI();
        }

        async fetchLobby(force = false) {
            if (!force && (this.mode !== 'online' || this.status !== 'lobby')) return;
            try {
                const data = await this.apiGet('lobby_list');
                if (data.ok) {
                    this.openRooms = data.rooms || [];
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
            this.stopTimers();
            this.matchTimer = setInterval(() => this.pollMatchState(), 1100);
        }

        async createRoom() {
            try {
                const data = await this.apiPost('create_room');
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
                if (!data.ok) return { ok: false, message: data.message };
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
            this.mySlot = m.my_slot || 1;
            this.status = m.status === 'abandoned' ? 'lobby' : m.status;
            this.currentTurn = m.current_turn;
            this.winner = m.winner;
            this.winningCells = m.winning_cells || [];
            this.lastMove = m.last_move || null;

            if (prevStatus === 'finished' && m.status === 'playing' && m.move_count === 0) {
                this.confetti = [];
                this.fallingDisc = null;
                this.board = m.board;
                if (global.ArcadeSFX) global.ArcadeSFX.turnPing();
                this.notifyUI();
                return;
            }

            if (animateNewMove && m.move_count > prevMoves && m.last_move) {
                const { row, col } = m.last_move;
                const player = m.board[row][col];
                const tempBoard = cloneBoard(m.board);
                tempBoard[row][col] = 0;
                this.board = tempBoard;
                this.triggerDropAnimation(col, row, player, () => {
                    this.board = m.board;
                    if (m.status === 'finished') {
                        this.handleFinishedEffects(m.winner, this.mySlot);
                    } else if (m.current_turn === this.mySlot) {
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
            if (winner === mySlot) {
                if (global.ArcadeSFX) global.ArcadeSFX.win();
                this.spawnConfetti();
            } else if (winner === 0) {
                if (global.ArcadeSFX) global.ArcadeSFX.draw();
            } else {
                if (global.ArcadeSFX) global.ArcadeSFX.lose();
            }
        }

        canInteract() {
            if (this.status !== 'playing' || this.fallingDisc || this.submittingMove || this.aiThinking) {
                return false;
            }
            return this.currentTurn === this.mySlot;
        }

        async playColumn(col) {
            if (!this.canInteract()) return;
            const row = getDropRow(this.board, col);
            if (row === -1) return;

            if (this.mode === 'ai') {
                this.executeLocalMove(row, col, 1);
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
                        this.handleFinishedEffects(serverMatch.winner, this.mySlot);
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
                    this.handleFinishedEffects(player, 1);
                    this.notifyUI();
                    return;
                }
                if (isBoardFull(this.board)) {
                    this.status = 'finished';
                    this.winner = 0;
                    this.handleFinishedEffects(0, 1);
                    this.notifyUI();
                    return;
                }

                this.currentTurn = player === 1 ? 2 : 1;
                this.notifyUI();

                if (this.currentTurn === 2) {
                    this.aiThinking = true;
                    this.notifyUI();
                    setTimeout(() => {
                        if (this.mode !== 'ai' || this.status !== 'playing') {
                            this.aiThinking = false;
                            return;
                        }
                        const aiCol = AI.pickMove(this.board, this.aiDifficulty, 2, 1);
                        const aiRow = getDropRow(this.board, aiCol);
                        this.aiThinking = false;
                        if (aiRow !== -1) this.executeLocalMove(aiRow, aiCol, 2);
                    }, 340);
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
                winner: this.winner,
                match: this.match,
                openRooms: this.openRooms,
                activeLobbyMatch: this.activeLobbyMatch,
                aiDifficulty: this.aiDifficulty,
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
            // Airy dashboard-matched soft canvas backdrop
            ctx.fillStyle = '#f4f7f8';
            ctx.fillRect(0, 0, this.W, this.H);

            // Subtle column drop-indicator triangles when playable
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

            // Hover preview disc & subtle slot target
            if (this.canInteract() && this.hoverCol >= 0) {
                const dropRow = getDropRow(this.board, this.hoverCol);
                if (dropRow !== -1) {
                    const colX = this.BOARD_X + this.hoverCol * this.CELL_W;
                    const hoverY = 26 + Math.sin(this.time * 2.2) * 2.5;
                    this.drawDisc(colX + this.CELL_W / 2, hoverY, this.mySlot, this.DISC_R * 0.85, 0.95);
                }
            }

            // Clean light hole backdrop behind board
            ctx.fillStyle = '#e6ecee';
            ctx.beginPath();
            ctx.roundRect(this.BOARD_X + 2, this.BOARD_Y + 2, this.BOARD_W - 4, this.BOARD_H - 4, 15);
            ctx.fill();

            // Subtle ghost target inside hovered column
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

            // Placed discs (behind cutout frame)
            for (let r = 0; r < ROWS; r++) {
                for (let c = 0; c < COLS; c++) {
                    const val = this.board[r][c];
                    if (val === 0) continue;
                    const { x, y } = this.cellCenter(r, c);
                    this.drawDisc(x, y, val);
                }
            }

            // Falling disc
            if (this.fallingDisc) {
                const { x } = this.cellCenter(0, this.fallingDisc.col);
                this.drawDisc(x, this.fallingDisc.y, this.fallingDisc.player);
            }

            // Pre-rendered brand-teal cutout board frame over discs
            ctx.drawImage(this.boardMaskCanvas, 0, 0, this.W, this.H);

            // Board base foot
            ctx.fillStyle = '#012f2d';
            ctx.beginPath();
            ctx.roundRect(this.BOARD_X - 4, this.BOARD_Y + this.BOARD_H - 5, this.BOARD_W + 8, 11, 6);
            ctx.fill();

            // Last move indicator pin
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

            // Winning 4-in-a-row lime highlight ring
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

            // Confetti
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
