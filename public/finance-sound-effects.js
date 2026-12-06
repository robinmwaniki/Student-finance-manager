(() => {
    'use strict';

    const script = document.currentScript;
    const enabled = script?.dataset.enabled === '1';
    const eventTones = {
        income_saved: [660, 880],
        expense_saved: [523, 784],
        budget_threshold: [620, 520],
        budget_exceeded: [440, 330],
        savings_goal_reached: [659, 784, 988],
        sync_complete: [587, 740],
        operation_failed: [330, 247],
    };
    const dedupeWindowMs = 1200;
    const recentEvents = new Map();
    let context = null;
    let unlocked = false;
    let playing = false;

    function getContext() {
        const AudioContextClass = window.AudioContext || window.webkitAudioContext;
        if (!AudioContextClass) return null;
        if (!context) context = new AudioContextClass();
        return context;
    }

    async function unlockAudio() {
        if (!enabled) return;
        const audio = getContext();
        if (!audio) return;
        try {
            await audio.resume();
            unlocked = audio.state === 'running';
        } catch (_) {
            unlocked = false;
        }
    }

    function play(eventName, eventId) {
        if (!enabled || !Object.prototype.hasOwnProperty.call(eventTones, eventName)) return false;
        const audio = getContext();
        if (!audio || !unlocked || audio.state !== 'running' || playing) return false;

        const now = Date.now();
        const key = eventId ? String(eventId) : eventName;
        const previous = recentEvents.get(key);
        if (previous && now - previous < dedupeWindowMs) return false;
        recentEvents.set(key, now);
        for (const [id, timestamp] of recentEvents) {
            if (now - timestamp > dedupeWindowMs) recentEvents.delete(id);
        }

        playing = true;
        const frequencies = eventTones[eventName];
        const start = audio.currentTime + 0.01;
        frequencies.forEach((frequency, index) => {
            const oscillator = audio.createOscillator();
            const gain = audio.createGain();
            const onset = start + index * 0.105;
            oscillator.type = 'sine';
            oscillator.frequency.setValueAtTime(frequency, onset);
            gain.gain.setValueAtTime(0.0001, onset);
            gain.gain.exponentialRampToValueAtTime(0.055, onset + 0.012);
            gain.gain.exponentialRampToValueAtTime(0.0001, onset + 0.085);
            oscillator.connect(gain);
            gain.connect(audio.destination);
            oscillator.start(onset);
            oscillator.stop(onset + 0.09);
            oscillator.onended = () => {
                oscillator.disconnect();
                gain.disconnect();
                if (index === frequencies.length - 1) playing = false;
            };
        });
        return true;
    }

    window.financeSoundEffects = Object.freeze({
        play: (eventName, eventId) => play(eventName, eventId),
        enabled,
    });

    document.addEventListener('pointerdown', unlockAudio, { once: true, passive: true });
    document.addEventListener('keydown', unlockAudio, { once: true });

    window.addEventListener('finance:sound', event => {
        const detail = event.detail || {};
        play(detail.event, detail.id);
    });

    document.addEventListener('DOMContentLoaded', () => {
        const preview = document.getElementById('sound-effects-preview');
        const status = document.getElementById('sound-effects-preview-status');
        if (!preview) return;
        preview.addEventListener('click', async () => {
            if (!enabled) {
                if (status) status.textContent = 'Enable sound effects and save preferences to preview.';
                return;
            }
            await unlockAudio();
            const played = play('savings_goal_reached', 'settings-preview-' + Date.now());
            if (status) {
                status.textContent = played
                    ? 'Preview played.'
                    : 'Audio is unavailable or blocked by this browser.';
            }
        });
    });
})();
