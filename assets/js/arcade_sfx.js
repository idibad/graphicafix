/**
 * assets/js/arcade_sfx.js
 * Lightweight Web Audio API synthesized arcade sound effects (zero external assets).
 */
(function (global) {
    'use strict';

    let ctx = null;
    let muted = localStorage.getItem('gfx_ent_muted') === '1';

    function ensureCtx() {
        if (muted) return null;
        if (!ctx) {
            const AudioCtx = global.AudioContext || global.webkitAudioContext;
            if (!AudioCtx) return null;
            ctx = new AudioCtx();
        }
        if (ctx.state === 'suspended') {
            ctx.resume().catch(() => {});
        }
        return ctx;
    }

    function tone(freq, duration, type = 'sine', gainVal = 0.12, slideTo = null, delay = 0) {
        const c = ensureCtx();
        if (!c) return;
        const now = c.currentTime + delay;
        const osc = c.createOscillator();
        const g = c.createGain();
        osc.type = type;
        osc.frequency.setValueAtTime(freq, now);
        if (slideTo !== null) {
            osc.frequency.exponentialRampToValueAtTime(Math.max(30, slideTo), now + duration);
        }
        g.gain.setValueAtTime(0.0001, now);
        g.gain.exponentialRampToValueAtTime(gainVal, now + 0.012);
        g.gain.exponentialRampToValueAtTime(0.0001, now + duration);
        osc.connect(g);
        g.connect(c.destination);
        osc.start(now);
        osc.stop(now + duration + 0.02);
    }

    const SFX = {
        isMuted() {
            return muted;
        },
        setMuted(val) {
            muted = !!val;
            try {
                localStorage.setItem('gfx_ent_muted', muted ? '1' : '0');
            } catch (_) {}
            return muted;
        },
        toggleMute() {
            return this.setMuted(!muted);
        },
        shoot() {
            tone(320, 0.09, 'triangle', 0.11, 620);
        },
        bounce() {
            tone(520, 0.05, 'sine', 0.07, 420);
        },
        stick() {
            tone(190, 0.06, 'sine', 0.09, 130);
        },
        swap() {
            tone(440, 0.06, 'triangle', 0.07, 580);
            tone(580, 0.06, 'triangle', 0.06, 700, 0.04);
        },
        pop(count = 3, combo = 1) {
            const base = 420 + Math.min(combo, 6) * 55;
            const pops = Math.min(count, 6);
            for (let i = 0; i < pops; i++) {
                tone(base + i * 70, 0.09, 'sine', 0.1, base + i * 70 + 180, i * 0.032);
            }
        },
        bomb() {
            tone(140, 0.28, 'sawtooth', 0.14, 38);
            tone(90, 0.34, 'triangle', 0.15, 32, 0.02);
        },
        dropRow() {
            tone(160, 0.14, 'triangle', 0.1, 95);
        },
        levelUp() {
            const notes = [523.25, 659.25, 783.99, 1046.5];
            notes.forEach((n, i) => tone(n, 0.16, 'triangle', 0.11, null, i * 0.08));
        },
        gameOver() {
            const notes = [392, 349.23, 311.13, 246.94];
            notes.forEach((n, i) => tone(n, 0.18, 'sawtooth', 0.08, null, i * 0.11));
        },
        discDrop() {
            tone(290, 0.07, 'sine', 0.12, 165);
            tone(190, 0.05, 'triangle', 0.08, 120, 0.065);
        },
        turnPing() {
            tone(660, 0.09, 'sine', 0.08, 880);
        },
        win() {
            const notes = [523.25, 659.25, 783.99, 1046.5, 1318.5];
            notes.forEach((n, i) => tone(n, 0.18, 'triangle', 0.11, null, i * 0.075));
        },
        lose() {
            tone(320, 0.16, 'triangle', 0.09, 240);
            tone(240, 0.22, 'triangle', 0.09, 175, 0.15);
        },
        draw() {
            tone(440, 0.12, 'sine', 0.08);
            tone(440, 0.14, 'sine', 0.08, null, 0.14);
        },
        react() {
            tone(587.33, 0.07, 'sine', 0.085, 783.99);
            tone(880, 0.09, 'triangle', 0.07, 1046.5, 0.055);
        },
    };

    global.ArcadeSFX = SFX;
})(window);
