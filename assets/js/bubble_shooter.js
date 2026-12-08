/**
 * assets/js/bubble_shooter.js
 * Graphicafix Entertainment Hub — Classic Hex-Grid Bubble Shooter
 * - Harmonized brand dark-teal arena + refined satin bubble palette
 * - Mobile-first touch aiming (drag to aim, drag below cannon to cancel, lift to fire)
 * - Auto-pause/resume support for single-game tab switching
 * - Bank-shot laser, Swap mechanic, Rainbow Wild & Bomb power-ups, Avalanche drops
 */
(function (global) {
    'use strict';

    // Refined, color-distinct satin palette harmonized with Graphicafix #024442 / #b8f35a
    const PALETTE = [
        { main: '#e84865', light: '#ff9eb0', dark: '#9e1934' }, // Coral Rose
        { main: '#16b8d4', light: '#99ecfa', dark: '#0b687a' }, // Ocean Cyan
        { main: '#9be545', light: '#e0ffad', dark: '#467d11' }, // Brand Lime
        { main: '#f5b82e', light: '#ffea9e', dark: '#9e6908' }, // Warm Amber
        { main: '#8b6cf6', light: '#d6c8ff', dark: '#4c2ea6' }, // Soft Iris
        { main: '#f07c41', light: '#ffc5a6', dark: '#9c3c0e' }, // Terracotta
    ];

    const UI_FONT = '-apple-system, BlinkMacSystemFont, "Inter", "Segoe UI", Roboto, sans-serif';

    class BubbleShooter {
        constructor(opts) {
            this.canvas = opts.canvas;
            this.ctx = this.canvas.getContext('2d');
            this.onHudUpdate = opts.onHudUpdate || function () {};
            this.onGameOver = opts.onGameOver || function () {};
            this.onStateChange = opts.onStateChange || function () {};

            // Logical dimensions
            this.W = 460;
            this.H = 540;
            this.R = 20;
            this.ROW_H = this.R * Math.sqrt(3);
            this.COLS_EVEN = 11;
            this.COLS_ODD = 10;
            this.LEFT = (this.W - this.COLS_EVEN * this.R * 2) / 2; // 10px
            this.RIGHT = this.W - this.LEFT;                        // 450px
            this.TOP = 16;
            this.MAX_ROWS = 13;
            this.DANGER_ROW = 11;
            this.DANGER_Y = this.TOP + this.R + (this.DANGER_ROW - 0.35) * this.ROW_H;
            this.SHOOT_X = this.W / 2;
            this.SHOOT_Y = this.H - 46;
            this.NEXT_X = this.SHOOT_X - 80;
            this.NEXT_Y = this.SHOOT_Y + 4;

            this.setupHiDPI();

            this.grid = [];
            this.parity = 0;
            this.aimAngle = -Math.PI / 2;
            this.projectile = null;
            this.currentBubble = null;
            this.nextBubble = null;

            this.score = 0;
            this.level = 1;
            this.combo = 0;
            this.shotsLeft = 6;
            this.shotsPerDrop = 6;
            this.state = 'idle'; // idle | playing | paused | level_transition | gameover

            this.particles = [];
            this.fallingBubbles = [];
            this.popups = [];
            this.shockwaves = [];
            this.shake = 0;
            this.time = 0;
            this.animId = null;
            this.keys = {};

            // Touch state
            this.touchAiming = false;
            this.touchCancelled = false;

            this.bindEvents();
            this.buildLevel(1, true);
            this.renderLoop();
        }

        setupHiDPI() {
            const dpr = Math.min(global.devicePixelRatio || 1, 2);
            this.canvas.width = this.W * dpr;
            this.canvas.height = this.H * dpr;
            this.ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        }

        isOddRow(r) {
            return ((r + this.parity) & 1) === 1;
        }

        colsForRow(r) {
            return this.isOddRow(r) ? this.COLS_ODD : this.COLS_EVEN;
        }

        cellToXY(r, c) {
            const xOffset = this.isOddRow(r) ? this.R : 0;
            return {
                x: this.LEFT + this.R + xOffset + c * (this.R * 2),
                y: this.TOP + this.R + r * this.ROW_H,
            };
        }

        getNeighbors(r, c) {
            const odd = this.isOddRow(r);
            const dirs = odd
                ? [[0, -1], [0, 1], [-1, 0], [-1, 1], [1, 0], [1, 1]]
                : [[0, -1], [0, 1], [-1, -1], [-1, 0], [1, -1], [1, 0]];
            const out = [];
            for (const [dr, dc] of dirs) {
                const nr = r + dr;
                const nc = c + dc;
                if (nr >= 0 && nr < this.MAX_ROWS && nc >= 0 && nc < this.colsForRow(nr)) {
                    out.push([nr, nc]);
                }
            }
            return out;
        }

        colorCountForLevel(lvl) {
            if (lvl === 1) return 4;
            if (lvl === 2) return 5;
            return 6;
        }

        activeColorsOnBoard() {
            const set = new Set();
            for (let r = 0; r < this.MAX_ROWS; r++) {
                for (let c = 0; c < this.colsForRow(r); c++) {
                    const cell = this.grid[r]?.[c];
                    if (cell && cell.type === 'normal') {
                        set.add(cell.color);
                    }
                }
            }
            return Array.from(set);
        }

        makeRandomBubble(allowPowerup = false) {
            const active = this.activeColorsOnBoard();
            const maxC = this.colorCountForLevel(this.level);
            const color = active.length > 0
                ? active[Math.floor(Math.random() * active.length)]
                : Math.floor(Math.random() * maxC);

            if (allowPowerup && Math.random() < 0.055) {
                return { type: Math.random() < 0.55 ? 'rainbow' : 'bomb', color: -1 };
            }
            return { type: 'normal', color };
        }

        buildLevel(lvl, isPreview = false) {
            this.level = lvl;
            this.parity = 0;
            this.grid = Array.from({ length: this.MAX_ROWS }, (_, r) =>
                Array(this.colsForRow(r)).fill(null)
            );
            this.projectile = null;
            this.combo = 0;
            this.shotsPerDrop = Math.max(4, 7 - Math.floor((lvl + 1) / 2));
            this.shotsLeft = this.shotsPerDrop;

            const numColors = this.colorCountForLevel(lvl);
            const initialRows = Math.min(5 + Math.floor((lvl - 1) / 2), 7);

            for (let r = 0; r < initialRows; r++) {
                const cols = this.colsForRow(r);
                for (let c = 0; c < cols; c++) {
                    if (lvl >= 2 && r === initialRows - 1 && (c % 3 === 1)) {
                        continue;
                    }
                    let color = Math.floor(Math.random() * numColors);
                    if (c > 0 && this.grid[r][c - 1] && Math.random() < 0.36) {
                        color = this.grid[r][c - 1].color;
                    } else if (r > 0 && this.grid[r - 1][Math.min(c, this.colsForRow(r - 1) - 1)] && Math.random() < 0.25) {
                        color = this.grid[r - 1][Math.min(c, this.colsForRow(r - 1) - 1)].color;
                    }
                    this.grid[r][c] = { type: 'normal', color, scale: 1 };
                }
            }

            this.currentBubble = this.makeRandomBubble(false);
            this.nextBubble = this.makeRandomBubble(false);

            if (!isPreview) {
                this.emitHud();
            }
        }

        setState(next) {
            this.state = next;
            this.onStateChange(next);
        }

        start() {
            this.score = 0;
            this.particles = [];
            this.fallingBubbles = [];
            this.popups = [];
            this.shockwaves = [];
            this.buildLevel(1, false);
            this.setState('playing');
            this.emitHud();
        }

        pause() {
            if (this.state === 'playing') {
                this.touchAiming = false;
                this.touchCancelled = false;
                this.setState('paused');
            }
        }

        resume() {
            if (this.state === 'paused') {
                this.setState('playing');
            }
        }

        togglePause() {
            if (this.state === 'playing') this.pause();
            else if (this.state === 'paused') this.resume();
        }

        reset() {
            this.score = 0;
            this.particles = [];
            this.fallingBubbles = [];
            this.popups = [];
            this.shockwaves = [];
            this.touchAiming = false;
            this.touchCancelled = false;
            this.setState('idle');
            this.buildLevel(1, false);
            this.emitHud();
        }

        swapBubbles() {
            if (this.state !== 'playing' || this.projectile) return;
            const tmp = this.currentBubble;
            this.currentBubble = this.nextBubble;
            this.nextBubble = tmp;
            if (global.ArcadeSFX) global.ArcadeSFX.swap();
        }

        setAimFromPoint(clientX, clientY, isTouch = false) {
            const rect = this.canvas.getBoundingClientRect();
            const mx = ((clientX - rect.left) / rect.width) * this.W;
            const my = ((clientY - rect.top) / rect.height) * this.H;

            if (Math.hypot(mx - this.NEXT_X, my - this.NEXT_Y) <= 28) {
                return 'swap';
            }

            // Touch cancel zone: dragging finger down below the launcher cancels shot cleanly
            if (isTouch && my > this.SHOOT_Y + 26) {
                this.touchCancelled = true;
                return 'cancel';
            }
            if (isTouch) {
                this.touchCancelled = false;
            }

            const dx = mx - this.SHOOT_X;
            const dy = my - this.SHOOT_Y;
            let angle = Math.atan2(dy, dx);
            const minA = -Math.PI + 0.21;
            const maxA = -0.21;
            if (dy > -12) {
                angle = dx < 0 ? minA : maxA;
            } else {
                angle = Math.max(minA, Math.min(maxA, angle));
            }
            this.aimAngle = angle;
            return 'aim';
        }

        fire() {
            if (this.state !== 'playing' || this.projectile || !this.currentBubble) return;
            const speed = 15.5;
            this.projectile = {
                x: this.SHOOT_X,
                y: this.SHOOT_Y,
                vx: Math.cos(this.aimAngle) * speed,
                vy: Math.sin(this.aimAngle) * speed,
                bubble: this.currentBubble,
                trail: [],
            };
            this.currentBubble = this.nextBubble;
            this.nextBubble = this.makeRandomBubble(true);
            if (global.ArcadeSFX) global.ArcadeSFX.shoot();
        }

        bindEvents() {
            this.canvas.addEventListener('mousemove', (e) => {
                if (this.state !== 'playing') return;
                this.setAimFromPoint(e.clientX, e.clientY, false);
            });

            this.canvas.addEventListener('mousedown', (e) => {
                if (this.state !== 'playing') return;
                if (e.button === 2) {
                    e.preventDefault();
                    this.swapBubbles();
                    return;
                }
                const hit = this.setAimFromPoint(e.clientX, e.clientY, false);
                if (hit === 'swap') {
                    this.swapBubbles();
                } else {
                    this.fire();
                }
            });

            this.canvas.addEventListener('contextmenu', (e) => {
                if (this.state === 'playing') e.preventDefault();
            });

            this.canvas.addEventListener('touchstart', (e) => {
                if (this.state !== 'playing') return;
                e.preventDefault();
                const t = e.touches[0];
                const hit = this.setAimFromPoint(t.clientX, t.clientY, true);
                if (hit === 'swap') {
                    this.swapBubbles();
                    this.touchAiming = false;
                } else {
                    this.touchAiming = true;
                }
            }, { passive: false });

            this.canvas.addEventListener('touchmove', (e) => {
                if (this.state !== 'playing' || !this.touchAiming) return;
                e.preventDefault();
                const t = e.touches[0];
                this.setAimFromPoint(t.clientX, t.clientY, true);
            }, { passive: false });

            this.canvas.addEventListener('touchend', (e) => {
                if (this.state !== 'playing' || !this.touchAiming) return;
                e.preventDefault();
                const wasCancelled = this.touchCancelled;
                this.touchAiming = false;
                this.touchCancelled = false;
                if (!wasCancelled) {
                    this.fire();
                }
            }, { passive: false });

            this.canvas.addEventListener('touchcancel', () => {
                this.touchAiming = false;
                this.touchCancelled = false;
            });

            global.addEventListener('keydown', (e) => {
                if (this.state !== 'playing') return;
                const tag = (e.target && e.target.tagName) || '';
                if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;

                if (['ArrowLeft', 'ArrowRight', 'Space', 'ArrowUp'].includes(e.code)) {
                    e.preventDefault();
                }
                this.keys[e.code] = true;
                if (e.code === 'Space' || e.code === 'ArrowUp' || e.code === 'KeyW') {
                    this.fire();
                } else if (e.code === 'KeyS' || e.code === 'ShiftLeft' || e.code === 'ShiftRight') {
                    this.swapBubbles();
                } else if (e.code === 'KeyP' || e.code === 'Escape') {
                    this.pause();
                }
            });

            global.addEventListener('keyup', (e) => {
                this.keys[e.code] = false;
            });
        }

        computeAimPreview() {
            const pts = [{ x: this.SHOOT_X, y: this.SHOOT_Y }];
            let x = this.SHOOT_X;
            let y = this.SHOOT_Y;
            let vx = Math.cos(this.aimAngle) * 6;
            let vy = Math.sin(this.aimAngle) * 6;
            let bounces = 0;

            for (let step = 0; step < 190; step++) {
                x += vx;
                y += vy;

                if (x <= this.LEFT + this.R) {
                    x = this.LEFT + this.R;
                    vx = Math.abs(vx);
                    bounces++;
                    pts.push({ x, y });
                    if (bounces > 2) break;
                } else if (x >= this.RIGHT - this.R) {
                    x = this.RIGHT - this.R;
                    vx = -Math.abs(vx);
                    bounces++;
                    pts.push({ x, y });
                    if (bounces > 2) break;
                }

                if (y <= this.TOP + this.R) {
                    pts.push({ x, y: this.TOP + this.R });
                    return { pts, end: { x, y: this.TOP + this.R } };
                }

                if (this.hitsAnyBubble(x, y, this.R * 1.82)) {
                    pts.push({ x, y });
                    return { pts, end: { x, y } };
                }
            }
            pts.push({ x, y });
            return { pts, end: { x, y } };
        }

        hitsAnyBubble(px, py, threshold) {
            const t2 = threshold * threshold;
            for (let r = 0; r < this.MAX_ROWS; r++) {
                const cols = this.colsForRow(r);
                for (let c = 0; c < cols; c++) {
                    if (!this.grid[r][c]) continue;
                    const pos = this.cellToXY(r, c);
                    const dx = px - pos.x;
                    const dy = py - pos.y;
                    if (dx * dx + dy * dy <= t2) {
                        return { r, c };
                    }
                }
            }
            return null;
        }

        findNearestEmptyCell(px, py) {
            let best = null;
            let bestDist = Infinity;
            for (let r = 0; r < this.MAX_ROWS; r++) {
                const cols = this.colsForRow(r);
                for (let c = 0; c < cols; c++) {
                    if (this.grid[r][c]) continue;
                    if (r > 0) {
                        const neigh = this.getNeighbors(r, c);
                        if (!neigh.some(([nr, nc]) => this.grid[nr][nc] !== null)) {
                            continue;
                        }
                    }
                    const pos = this.cellToXY(r, c);
                    const d = (px - pos.x) ** 2 + (py - pos.y) ** 2;
                    if (d < bestDist) {
                        bestDist = d;
                        best = { r, c };
                    }
                }
            }
            return best;
        }

        snapProjectile() {
            const p = this.projectile;
            this.projectile = null;
            if (!p) return;

            const target = this.findNearestEmptyCell(p.x, p.y);
            if (!target) {
                this.triggerGameOver();
                return;
            }

            const { r, c } = target;
            const pos = this.cellToXY(r, c);
            this.grid[r][c] = { type: p.bubble.type, color: p.bubble.color, scale: 1.2 };

            let poppedCount = 0;

            if (p.bubble.type === 'bomb') {
                const blasted = [];
                const blastR = this.R * 2.55;
                for (let br = 0; br < this.MAX_ROWS; br++) {
                    for (let bc = 0; bc < this.colsForRow(br); bc++) {
                        if (!this.grid[br][bc]) continue;
                        const bPos = this.cellToXY(br, bc);
                        if (Math.hypot(bPos.x - pos.x, bPos.y - pos.y) <= blastR) {
                            blasted.push([br, bc]);
                        }
                    }
                }
                poppedCount = blasted.length;
                this.shockwaves.push({ x: pos.x, y: pos.y, r: 10, maxR: blastR + 18, alpha: 1, color: '#f07c41' });
                this.shake = 8;
                if (global.ArcadeSFX) global.ArcadeSFX.bomb();
                this.popCells(blasted, 20);
                this.combo++;
                this.addPopup(pos.x, pos.y - 10, `BOOM +${poppedCount * 20 * this.combo}`, '#ffc5a6', 15);
            } else {
                const matched = this.findMatchCluster(r, c);
                const minRequired = p.bubble.type === 'rainbow' ? 2 : 3;
                if (matched.length >= minRequired) {
                    poppedCount = matched.length;
                    this.combo++;
                    const ptsPer = 15 * this.combo;
                    this.popCells(matched, ptsPer);
                    if (global.ArcadeSFX) global.ArcadeSFX.pop(poppedCount, this.combo);
                    if (poppedCount >= 5) this.shake = 4;

                    const label = this.combo >= 2
                        ? `+${poppedCount * ptsPer} (${this.combo}×)`
                        : `+${poppedCount * ptsPer}`;
                    this.addPopup(pos.x, pos.y - 10, label, this.combo >= 2 ? '#b8f35a' : '#ffffff', this.combo >= 2 ? 15 : 13);

                    if (this.combo > 0 && this.combo % 3 === 0 && this.nextBubble && this.nextBubble.type === 'normal') {
                        const reward = Math.random() < 0.5 ? 'bomb' : 'rainbow';
                        this.nextBubble = { type: reward, color: -1 };
                        this.addPopup(this.NEXT_X + 24, this.NEXT_Y - 26, reward === 'bomb' ? 'Bomb Ready' : 'Rainbow Ready', '#b8f35a', 12);
                    }
                } else {
                    this.combo = 0;
                    if (global.ArcadeSFX) global.ArcadeSFX.stick();
                }
            }

            if (poppedCount > 0) {
                const dropped = this.dropFloatingBubbles();
                if (dropped > 0) {
                    const bonus = dropped * 25 * Math.max(1, this.combo);
                    this.score += bonus;
                    this.addPopup(this.W / 2, this.H / 2 - 40, `Avalanche ×${dropped} +${bonus}`, '#99ecfa', 15);
                }
            } else {
                this.shotsLeft--;
                if (this.shotsLeft <= 0) {
                    this.descendCeilingRow();
                    this.shotsLeft = this.shotsPerDrop;
                }
            }

            this.sanitizeQueuedBubbles();

            if (this.isBoardEmpty()) {
                const clearBonus = 500 * this.level;
                this.score += clearBonus;
                this.setState('level_transition');
                if (global.ArcadeSFX) global.ArcadeSFX.levelUp();
                this.addPopup(this.W / 2, this.H / 2 - 16, `Level ${this.level} Clear +${clearBonus}`, '#b8f35a', 18);
                this.spawnConfetti(this.W / 2, this.H / 2, 36);
                this.emitHud();
                setTimeout(() => {
                    if (this.state === 'level_transition') {
                        this.buildLevel(this.level + 1, false);
                        this.setState('playing');
                        this.emitHud();
                    }
                }, 1300);
                return;
            }

            if (this.hasBreachedDangerLine()) {
                this.triggerGameOver();
                return;
            }

            this.emitHud();
        }

        findMatchCluster(startR, startC) {
            const startCell = this.grid[startR][startC];
            if (!startCell) return [];

            if (startCell.type === 'rainbow') {
                const neigh = this.getNeighbors(startR, startC);
                const colors = new Set();
                for (const [nr, nc] of neigh) {
                    const ncCell = this.grid[nr][nc];
                    if (ncCell && ncCell.type === 'normal') {
                        colors.add(ncCell.color);
                    }
                }
                const combined = new Map();
                combined.set(`${startR},${startC}`, [startR, startC]);
                let matchedAny = false;
                for (const col of colors) {
                    const group = this.bfsColor(startR, startC, col);
                    if (group.length >= 3) {
                        matchedAny = true;
                        for (const cell of group) {
                            combined.set(`${cell[0]},${cell[1]}`, cell);
                        }
                    }
                }
                if (!matchedAny && colors.size > 0) {
                    let bestGroup = [];
                    for (const col of colors) {
                        const group = this.bfsColor(startR, startC, col);
                        if (group.length > bestGroup.length) bestGroup = group;
                    }
                    if (bestGroup.length >= 2) return bestGroup;
                }
                return Array.from(combined.values());
            }

            return this.bfsColor(startR, startC, startCell.color);
        }

        bfsColor(startR, startC, targetColor) {
            const visited = new Set([`${startR},${startC}`]);
            const queue = [[startR, startC]];
            const result = [[startR, startC]];

            while (queue.length > 0) {
                const [r, c] = queue.shift();
                for (const [nr, nc] of this.getNeighbors(r, c)) {
                    const key = `${nr},${nc}`;
                    if (visited.has(key)) continue;
                    const cell = this.grid[nr][nc];
                    if (!cell) continue;
                    if (cell.type === 'rainbow' || (cell.type === 'normal' && cell.color === targetColor)) {
                        visited.add(key);
                        queue.push([nr, nc]);
                        result.push([nr, nc]);
                    }
                }
            }
            return result;
        }

        popCells(cells, ptsPerCell) {
            for (const [r, c] of cells) {
                const cell = this.grid[r][c];
                if (!cell) continue;
                const pos = this.cellToXY(r, c);
                const col = cell.type === 'normal' ? PALETTE[cell.color].main : '#ffffff';
                this.spawnBurst(pos.x, pos.y, col, 9);
                this.grid[r][c] = null;
                this.score += ptsPerCell;
            }
        }

        dropFloatingBubbles() {
            const anchored = new Set();
            const queue = [];

            for (let c = 0; c < this.colsForRow(0); c++) {
                if (this.grid[0][c]) {
                    anchored.add(`0,${c}`);
                    queue.push([0, c]);
                }
            }

            while (queue.length > 0) {
                const [r, c] = queue.shift();
                for (const [nr, nc] of this.getNeighbors(r, c)) {
                    const key = `${nr},${nc}`;
                    if (anchored.has(key) || !this.grid[nr][nc]) continue;
                    anchored.add(key);
                    queue.push([nr, nc]);
                }
            }

            let dropped = 0;
            for (let r = 0; r < this.MAX_ROWS; r++) {
                for (let c = 0; c < this.colsForRow(r); c++) {
                    const cell = this.grid[r][c];
                    if (cell && !anchored.has(`${r},${c}`)) {
                        const pos = this.cellToXY(r, c);
                        this.fallingBubbles.push({
                            x: pos.x,
                            y: pos.y,
                            vx: (Math.random() - 0.5) * 4,
                            vy: -2 - Math.random() * 2,
                            bubble: cell,
                        });
                        this.grid[r][c] = null;
                        dropped++;
                    }
                }
            }
            return dropped;
        }

        descendCeilingRow() {
            this.parity = 1 - this.parity;
            const numColors = this.colorCountForLevel(this.level);
            const active = this.activeColorsOnBoard();

            const newTopCols = this.colsForRow(0);
            const newTopRow = Array.from({ length: newTopCols }, () => {
                const color = active.length >= 2 && Math.random() < 0.75
                    ? active[Math.floor(Math.random() * active.length)]
                    : Math.floor(Math.random() * numColors);
                return { type: 'normal', color, scale: 1 };
            });

            this.grid.unshift(newTopRow);
            this.grid.pop();
            this.shake = 4;
            if (global.ArcadeSFX) global.ArcadeSFX.dropRow();
        }

        sanitizeQueuedBubbles() {
            const active = this.activeColorsOnBoard();
            if (active.length === 0) return;
            if (this.currentBubble && this.currentBubble.type === 'normal' && !active.includes(this.currentBubble.color)) {
                this.currentBubble.color = active[Math.floor(Math.random() * active.length)];
            }
            if (this.nextBubble && this.nextBubble.type === 'normal' && !active.includes(this.nextBubble.color)) {
                this.nextBubble.color = active[Math.floor(Math.random() * active.length)];
            }
        }

        isBoardEmpty() {
            for (let r = 0; r < this.MAX_ROWS; r++) {
                for (let c = 0; c < this.colsForRow(r); c++) {
                    if (this.grid[r][c]) return false;
                }
            }
            return true;
        }

        hasBreachedDangerLine() {
            for (let r = this.DANGER_ROW; r < this.MAX_ROWS; r++) {
                for (let c = 0; c < this.colsForRow(r); c++) {
                    if (this.grid[r][c]) return true;
                }
            }
            return false;
        }

        maxOccupiedRow() {
            for (let r = this.MAX_ROWS - 1; r >= 0; r--) {
                for (let c = 0; c < this.colsForRow(r); c++) {
                    if (this.grid[r][c]) return r;
                }
            }
            return -1;
        }

        triggerGameOver() {
            this.setState('gameover');
            this.projectile = null;
            if (global.ArcadeSFX) global.ArcadeSFX.gameOver();
            this.emitHud();
            this.onGameOver(this.score, this.level);
        }

        emitHud() {
            this.onHudUpdate({
                score: this.score,
                level: this.level,
                combo: this.combo,
                shotsLeft: this.shotsLeft,
                shotsPerDrop: this.shotsPerDrop,
            });
        }

        spawnBurst(x, y, color, count) {
            for (let i = 0; i < count; i++) {
                const a = Math.random() * Math.PI * 2;
                const s = 1.5 + Math.random() * 4.2;
                this.particles.push({
                    x, y,
                    vx: Math.cos(a) * s,
                    vy: Math.sin(a) * s - 0.7,
                    r: 2.2 + Math.random() * 3.2,
                    color,
                    life: 1,
                    decay: 0.026 + Math.random() * 0.024,
                });
            }
        }

        spawnConfetti(x, y, count) {
            for (let i = 0; i < count; i++) {
                const a = Math.random() * Math.PI * 2;
                const s = 2 + Math.random() * 5.5;
                const pal = PALETTE[i % PALETTE.length];
                this.particles.push({
                    x, y,
                    vx: Math.cos(a) * s,
                    vy: Math.sin(a) * s - 2.8,
                    r: 3 + Math.random() * 3,
                    color: pal.main,
                    life: 1,
                    decay: 0.016 + Math.random() * 0.014,
                });
            }
        }

        addPopup(x, y, text, color, size = 14) {
            this.popups.push({
                x: Math.max(76, Math.min(this.W - 76, x)),
                y,
                text,
                color,
                size,
                life: 1,
            });
        }

        update() {
            if (this.state === 'paused') return;
            this.time += 0.04;

            if (this.state === 'playing') {
                const aimSpeed = 0.036;
                if (this.keys['ArrowLeft'] || this.keys['KeyA']) {
                    this.aimAngle = Math.max(-Math.PI + 0.21, this.aimAngle - aimSpeed);
                }
                if (this.keys['ArrowRight'] || this.keys['KeyD']) {
                    this.aimAngle = Math.min(-0.21, this.aimAngle + aimSpeed);
                }
            }

            if (this.projectile && this.state === 'playing') {
                const steps = 3;
                const sx = this.projectile.vx / steps;
                const sy = this.projectile.vy / steps;
                let snapped = false;

                for (let i = 0; i < steps; i++) {
                    this.projectile.x += sx;
                    this.projectile.y += sy;

                    if (this.projectile.x <= this.LEFT + this.R) {
                        this.projectile.x = this.LEFT + this.R;
                        this.projectile.vx = Math.abs(this.projectile.vx);
                        if (global.ArcadeSFX) global.ArcadeSFX.bounce();
                    } else if (this.projectile.x >= this.RIGHT - this.R) {
                        this.projectile.x = this.RIGHT - this.R;
                        this.projectile.vx = -Math.abs(this.projectile.vx);
                        if (global.ArcadeSFX) global.ArcadeSFX.bounce();
                    }

                    if (this.projectile.y <= this.TOP + this.R || this.hitsAnyBubble(this.projectile.x, this.projectile.y, this.R * 1.82)) {
                        this.snapProjectile();
                        snapped = true;
                        break;
                    }
                }

                if (!snapped && this.projectile) {
                    this.projectile.trail.push({ x: this.projectile.x, y: this.projectile.y });
                    if (this.projectile.trail.length > 8) this.projectile.trail.shift();
                }
            }

            for (let r = 0; r < this.MAX_ROWS; r++) {
                for (let c = 0; c < this.colsForRow(r); c++) {
                    const cell = this.grid[r][c];
                    if (cell && cell.scale && cell.scale > 1) {
                        cell.scale = Math.max(1, cell.scale - 0.04);
                    }
                }
            }

            for (let i = this.fallingBubbles.length - 1; i >= 0; i--) {
                const fb = this.fallingBubbles[i];
                fb.x += fb.vx;
                fb.y += fb.vy;
                fb.vy += 0.42;
                if (fb.y > this.H + 30) this.fallingBubbles.splice(i, 1);
            }

            for (let i = this.particles.length - 1; i >= 0; i--) {
                const pt = this.particles[i];
                pt.x += pt.vx;
                pt.y += pt.vy;
                pt.vy += 0.14;
                pt.life -= pt.decay;
                if (pt.life <= 0) this.particles.splice(i, 1);
            }

            for (let i = this.shockwaves.length - 1; i >= 0; i--) {
                const sw = this.shockwaves[i];
                sw.r += 5.2;
                sw.alpha = Math.max(0, 1 - sw.r / sw.maxR);
                if (sw.r >= sw.maxR) this.shockwaves.splice(i, 1);
            }

            for (let i = this.popups.length - 1; i >= 0; i--) {
                const pop = this.popups[i];
                pop.y -= 1.0;
                pop.life -= 0.019;
                if (pop.life <= 0) this.popups.splice(i, 1);
            }

            if (this.shake > 0) this.shake *= 0.84;
            if (this.shake < 0.25) this.shake = 0;
        }

        drawBubble(x, y, bubble, radius = this.R, alpha = 1) {
            const ctx = this.ctx;
            ctx.save();
            ctx.globalAlpha = alpha;

            if (bubble.type === 'rainbow') {
                const hue = (this.time * 65) % 360;
                const grad = ctx.createRadialGradient(x - radius * 0.3, y - radius * 0.3, radius * 0.1, x, y, radius);
                grad.addColorStop(0, '#ffffff');
                grad.addColorStop(0.38, `hsl(${hue}, 82%, 62%)`);
                grad.addColorStop(0.72, `hsl(${(hue + 110) % 360}, 82%, 52%)`);
                grad.addColorStop(1, `hsl(${(hue + 220) % 360}, 78%, 36%)`);
                ctx.fillStyle = grad;
                ctx.beginPath();
                ctx.arc(x, y, radius - 0.8, 0, Math.PI * 2);
                ctx.fill();

                ctx.fillStyle = 'rgba(255,255,255,0.92)';
                ctx.beginPath();
                for (let i = 0; i < 8; i++) {
                    const a = (i * Math.PI) / 4 + this.time * 0.6;
                    const rr = i % 2 === 0 ? radius * 0.44 : radius * 0.16;
                    const px = x + Math.cos(a) * rr;
                    const py = y + Math.sin(a) * rr;
                    i === 0 ? ctx.moveTo(px, py) : ctx.lineTo(px, py);
                }
                ctx.closePath();
                ctx.fill();
                ctx.restore();
                return;
            }

            if (bubble.type === 'bomb') {
                const pulse = 1 + Math.sin(this.time * 4) * 0.05;
                const r = (radius - 0.8) * pulse;
                const grad = ctx.createRadialGradient(x - r * 0.3, y - r * 0.3, r * 0.1, x, y, r);
                grad.addColorStop(0, '#475569');
                grad.addColorStop(0.55, '#1e293b');
                grad.addColorStop(1, '#0f172a');
                ctx.fillStyle = grad;
                ctx.beginPath();
                ctx.arc(x, y, r, 0, Math.PI * 2);
                ctx.fill();

                ctx.strokeStyle = '#f07c41';
                ctx.lineWidth = 2;
                ctx.beginPath();
                ctx.arc(x, y, r * 0.52, 0, Math.PI * 2);
                ctx.stroke();

                ctx.fillStyle = '#f5b82e';
                ctx.beginPath();
                ctx.arc(x, y, r * 0.24, 0, Math.PI * 2);
                ctx.fill();
                ctx.restore();
                return;
            }

            const pal = PALETTE[bubble.color % PALETTE.length];
            const r = radius - 0.8;
            const grad = ctx.createRadialGradient(x - r * 0.32, y - r * 0.34, r * 0.08, x, y, r);
            grad.addColorStop(0, pal.light);
            grad.addColorStop(0.45, pal.main);
            grad.addColorStop(1, pal.dark);

            ctx.fillStyle = grad;
            ctx.beginPath();
            ctx.arc(x, y, r, 0, Math.PI * 2);
            ctx.fill();

            // Clean satin highlight
            ctx.fillStyle = 'rgba(255,255,255,0.38)';
            ctx.beginPath();
            ctx.ellipse(x - r * 0.28, y - r * 0.32, r * 0.3, r * 0.16, -0.55, 0, Math.PI * 2);
            ctx.fill();

            ctx.strokeStyle = 'rgba(255,255,255,0.18)';
            ctx.lineWidth = 1.1;
            ctx.beginPath();
            ctx.arc(x, y, r - 1.2, 0.35, Math.PI - 0.35);
            ctx.stroke();

            ctx.restore();
        }

        draw() {
            const ctx = this.ctx;
            ctx.save();

            if (this.shake > 0) {
                ctx.translate((Math.random() - 0.5) * this.shake, (Math.random() - 0.5) * this.shake);
            }

            // Graphicafix brand dark-teal playfield (refined & calm, never harsh raw blue)
            const bg = ctx.createLinearGradient(0, 0, 0, this.H);
            bg.addColorStop(0, '#022c2b');
            bg.addColorStop(0.65, '#033836');
            bg.addColorStop(1, '#022625');
            ctx.fillStyle = bg;
            ctx.fillRect(0, 0, this.W, this.H);

            // Subtle architectural guide lines
            ctx.strokeStyle = 'rgba(255, 255, 255, 0.035)';
            ctx.lineWidth = 1;
            for (let gx = this.LEFT; gx <= this.RIGHT; gx += 40) {
                ctx.beginPath();
                ctx.moveTo(gx, 0);
                ctx.lineTo(gx, this.DANGER_Y);
                ctx.stroke();
            }

            // Subtle side rails
            ctx.fillStyle = 'rgba(0, 0, 0, 0.18)';
            ctx.fillRect(0, 0, this.LEFT, this.H);
            ctx.fillRect(this.RIGHT, 0, this.W - this.RIGHT, this.H);
            ctx.strokeStyle = 'rgba(184, 243, 90, 0.22)';
            ctx.lineWidth = 1.5;
            ctx.beginPath();
            ctx.moveTo(this.LEFT, 0);
            ctx.lineTo(this.LEFT, this.DANGER_Y);
            ctx.moveTo(this.RIGHT, 0);
            ctx.lineTo(this.RIGHT, this.DANGER_Y);
            ctx.stroke();

            // Ceiling rail
            ctx.fillStyle = 'rgba(184, 243, 90, 0.14)';
            ctx.fillRect(this.LEFT, 0, this.RIGHT - this.LEFT, this.TOP - 2);

            // Danger line
            const maxRow = this.maxOccupiedRow();
            const isDanger = maxRow >= this.DANGER_ROW - 2;
            const pulse = isDanger ? 0.5 + Math.sin(this.time * 4) * 0.35 : 0.22;
            ctx.save();
            ctx.setLineDash([6, 6]);
            ctx.strokeStyle = isDanger ? `rgba(232, 72, 101, ${pulse})` : 'rgba(255, 255, 255, 0.2)';
            ctx.lineWidth = isDanger ? 2 : 1.2;
            ctx.beginPath();
            ctx.moveTo(this.LEFT, this.DANGER_Y);
            ctx.lineTo(this.RIGHT, this.DANGER_Y);
            ctx.stroke();
            ctx.restore();

            if (isDanger && this.state === 'playing') {
                ctx.fillStyle = `rgba(255, 158, 176, ${pulse})`;
                ctx.font = `700 10px ${UI_FONT}`;
                ctx.textAlign = 'right';
                ctx.fillText('LIMIT LINE', this.RIGHT - 8, this.DANGER_Y - 6);
            }

            // Dotted aim preview (hidden when finger is in cancel zone)
            if (this.state === 'playing' && !this.projectile && this.currentBubble && !this.touchCancelled) {
                const preview = this.computeAimPreview();
                const rayColor = this.currentBubble.type === 'normal'
                    ? PALETTE[this.currentBubble.color].light
                    : (this.currentBubble.type === 'bomb' ? '#ffc5a6' : '#ffffff');

                ctx.save();
                ctx.strokeStyle = rayColor;
                ctx.globalAlpha = 0.52;
                ctx.lineWidth = 2;
                ctx.setLineDash([4, 7]);
                ctx.lineDashOffset = -this.time * 16;
                ctx.beginPath();
                preview.pts.forEach((pt, idx) => (idx === 0 ? ctx.moveTo(pt.x, pt.y) : ctx.lineTo(pt.x, pt.y)));
                ctx.stroke();

                ctx.setLineDash([]);
                ctx.globalAlpha = 0.36;
                ctx.lineWidth = 1.8;
                ctx.beginPath();
                ctx.arc(preview.end.x, preview.end.y, this.R - 3, 0, Math.PI * 2);
                ctx.stroke();
                ctx.restore();
            }

            // Grid bubbles
            for (let r = 0; r < this.MAX_ROWS; r++) {
                const cols = this.colsForRow(r);
                for (let c = 0; c < cols; c++) {
                    const cell = this.grid[r][c];
                    if (!cell) continue;
                    const pos = this.cellToXY(r, c);
                    const sc = cell.scale || 1;
                    this.drawBubble(pos.x, pos.y, cell, this.R * sc);
                }
            }

            // Falling bubbles
            for (const fb of this.fallingBubbles) {
                this.drawBubble(fb.x, fb.y, fb.bubble, this.R * 0.94, 0.92);
            }

            // Projectile
            if (this.projectile) {
                const tr = this.projectile.trail;
                const trailCol = this.projectile.bubble.type === 'normal'
                    ? PALETTE[this.projectile.bubble.color].light
                    : '#b8f35a';
                for (let i = 0; i < tr.length; i++) {
                    const frac = (i + 1) / tr.length;
                    ctx.fillStyle = trailCol;
                    ctx.globalAlpha = frac * 0.22;
                    ctx.beginPath();
                    ctx.arc(tr[i].x, tr[i].y, this.R * frac * 0.5, 0, Math.PI * 2);
                    ctx.fill();
                }
                ctx.globalAlpha = 1;
                this.drawBubble(this.projectile.x, this.projectile.y, this.projectile.bubble, this.R);
            }

            // Shockwaves
            for (const sw of this.shockwaves) {
                ctx.save();
                ctx.strokeStyle = sw.color;
                ctx.globalAlpha = sw.alpha;
                ctx.lineWidth = 3.5;
                ctx.beginPath();
                ctx.arc(sw.x, sw.y, sw.r, 0, Math.PI * 2);
                ctx.stroke();
                ctx.restore();
            }

            // Particles
            for (const pt of this.particles) {
                ctx.save();
                ctx.globalAlpha = Math.max(0, pt.life);
                ctx.fillStyle = pt.color;
                ctx.beginPath();
                ctx.arc(pt.x, pt.y, pt.r * pt.life, 0, Math.PI * 2);
                ctx.fill();
                ctx.restore();
            }

            // Launcher deck
            ctx.fillStyle = 'rgba(1, 30, 29, 0.85)';
            ctx.fillRect(this.LEFT, this.DANGER_Y + 2, this.RIGHT - this.LEFT, this.H - this.DANGER_Y);

            // Cancel shot feedback on touch
            if (this.touchCancelled) {
                ctx.fillStyle = 'rgba(255, 255, 255, 0.65)';
                ctx.font = `600 11px ${UI_FONT}`;
                ctx.textAlign = 'center';
                ctx.fillText('Release to cancel shot', this.SHOOT_X, this.DANGER_Y + 18);
            }

            // Turret barrel
            ctx.save();
            ctx.translate(this.SHOOT_X, this.SHOOT_Y);
            ctx.rotate(this.aimAngle + Math.PI / 2);
            ctx.fillStyle = '#0c524f';
            ctx.beginPath();
            ctx.roundRect(-9, -38, 18, 32, 6);
            ctx.fill();
            ctx.strokeStyle = 'rgba(184, 243, 90, 0.55)';
            ctx.lineWidth = 1.4;
            ctx.stroke();
            ctx.restore();

            // Base pedestal
            ctx.fillStyle = '#023b39';
            ctx.strokeStyle = 'rgba(184, 243, 90, 0.45)';
            ctx.lineWidth = 2;
            ctx.beginPath();
            ctx.arc(this.SHOOT_X, this.SHOOT_Y, 27, 0, Math.PI * 2);
            ctx.fill();
            ctx.stroke();

            if (this.currentBubble) {
                this.drawBubble(this.SHOOT_X, this.SHOOT_Y, this.currentBubble, this.R);
            }

            // Next bubble swap slot
            ctx.save();
            ctx.fillStyle = 'rgba(2, 68, 66, 0.72)';
            ctx.strokeStyle = 'rgba(255, 255, 255, 0.2)';
            ctx.lineWidth = 1.5;
            ctx.beginPath();
            ctx.arc(this.NEXT_X, this.NEXT_Y, 22, 0, Math.PI * 2);
            ctx.fill();
            ctx.stroke();
            if (this.nextBubble) {
                this.drawBubble(this.NEXT_X, this.NEXT_Y, this.nextBubble, 15);
            }
            ctx.fillStyle = 'rgba(255, 255, 255, 0.65)';
            ctx.font = `600 10px ${UI_FONT}`;
            ctx.textAlign = 'center';
            ctx.fillText('Next · Swap', this.NEXT_X, this.NEXT_Y + 33);
            ctx.restore();

            // Shots-until-drop indicator
            const meterX = this.SHOOT_X + 82;
            const meterY = this.SHOOT_Y + 4;
            ctx.save();
            ctx.fillStyle = 'rgba(255, 255, 255, 0.65)';
            ctx.font = `600 10px ${UI_FONT}`;
            ctx.textAlign = 'center';
            ctx.fillText('Row drop', meterX, meterY - 12);
            const dotGap = 13;
            const startX = meterX - ((this.shotsPerDrop - 1) * dotGap) / 2;
            for (let i = 0; i < this.shotsPerDrop; i++) {
                const filled = i < this.shotsLeft;
                ctx.fillStyle = filled
                    ? (this.shotsLeft <= 2 ? '#e84865' : '#b8f35a')
                    : 'rgba(255, 255, 255, 0.16)';
                ctx.beginPath();
                ctx.arc(startX + i * dotGap, meterY + 5, 4, 0, Math.PI * 2);
                ctx.fill();
            }
            ctx.restore();

            // Floating score popups
            for (const pop of this.popups) {
                ctx.save();
                ctx.globalAlpha = Math.max(0, pop.life);
                ctx.font = `700 ${pop.size}px ${UI_FONT}`;
                ctx.textAlign = 'center';
                ctx.shadowBlur = 8;
                ctx.shadowColor = 'rgba(0,0,0,0.65)';
                ctx.fillStyle = pop.color;
                ctx.fillText(pop.text, pop.x, pop.y);
                ctx.restore();
            }

            ctx.restore();
        }

        renderLoop() {
            this.update();
            this.draw();
            this.animId = requestAnimationFrame(() => this.renderLoop());
        }
    }

    global.BubbleShooter = BubbleShooter;
})(window);
