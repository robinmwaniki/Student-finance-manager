(() => {
    'use strict';

    const body = document.body;
    if (!body || !body.dataset.userId) return;

    const enabled = body.dataset.soundEnabled === '1';
    const previewButton = document.getElementById('sound-effects-preview');
    const previewStatus = document.getElementById('sound-effects-preview-status');
    const AudioContextClass = window.AudioContext || window.webkitAudioContext;
    let audioContext = null;
    let unlocked = false;
    let pendingEvent = body.dataset.soundEvent || null;
    let pendingEventId = pendingEvent ? 'page-flash-' + pendingEvent : null;
    const recentlyPlayed = new Map();
    let audioBusyUntil = 0;

    const patterns = {
        income_saved: [660, 880],
        expense_saved: [520, 660],
        savings_saved: [587, 784],
        budget_threshold: [740, 587],
        budget_exceeded: [440, 330, 262],
        savings_goal_reached: [523, 659, 784, 1047],
        sync_completed: [659, 880],
        operation_failed: [220, 165],
    };

    const createContext = () => {
        if (!AudioContextClass) return null;
        if (!audioContext) audioContext = new AudioContextClass();
        return audioContext;
    };

    const unlockAudio = async () => {
        const context = createContext();
        if (!context) return false;
        try {
            if (context.state === 'suspended') await context.resume();
            unlocked = context.state === 'running';
            if (unlocked && pendingEvent) {
                const eventName = pendingEvent;
                pendingEvent = null;
                const eventId = pendingEventId;
                pendingEventId = null;
                play(eventName, {force: false, eventId});
            }
            return unlocked;
        } catch (_) {
            unlocked = false;
            return false;
        }
    };

    const play = async (eventName, options = {}) => {
        if (!patterns[eventName] || (!enabled && !options.force)) return false;
        const eventId = options.eventId || eventName;
        const now = Date.now();
        const lastPlayed = recentlyPlayed.get(eventId);
        if (lastPlayed && now - lastPlayed < 1200) return false;
        for (const [key, timestamp] of recentlyPlayed) {
            if (now - timestamp > 5000) recentlyPlayed.delete(key);
        }

        const context = createContext();
        if (!context) return false;
        if (context.state !== 'running') {
            if (options.fromGesture) await unlockAudio();
            else return false;
        }
        if (context.state !== 'running') return false;
        recentlyPlayed.set(eventId, now);

        const notes = patterns[eventName];
        if (context.currentTime < audioBusyUntil) return false;
        const startAt = context.currentTime + 0.015;
        const noteDuration = eventName === 'operation_failed' ? 0.13 : 0.095;
        audioBusyUntil = startAt + (notes.length - 1) * 0.105 + noteDuration + 0.01;
        notes.forEach((frequency, index) => {
            const oscillator = context.createOscillator();
            const gain = context.createGain();
            const noteStart = startAt + index * 0.105;
            const duration = noteDuration;
            oscillator.type = eventName === 'operation_failed' ? 'triangle' : 'sine';
            oscillator.frequency.setValueAtTime(frequency, noteStart);
            gain.gain.setValueAtTime(0.0001, noteStart);
            gain.gain.exponentialRampToValueAtTime(0.075, noteStart + 0.018);
            gain.gain.exponentialRampToValueAtTime(0.0001, noteStart + duration);
            oscillator.connect(gain);
            gain.connect(context.destination);
            oscillator.start(noteStart);
            oscillator.stop(noteStart + duration + 0.01);
        });
        return true;
    };

    // Browsers require a user gesture before audio output can be activated.
    // Do not create an AudioContext at all when effects are disabled, except
    // when the user explicitly opens Settings and requests the preview.
    if (enabled) {
        document.addEventListener('pointerdown', () => { unlockAudio(); }, {capture: true});
        document.addEventListener('keydown', () => { unlockAudio(); }, {capture: true});
    }

    window.addEventListener('sfm:sound', event => {
        const detail = event.detail || {};
        if (typeof detail.event !== 'string') return;
        if (!unlocked || !audioContext || audioContext.state !== 'running') {
            if (enabled && !pendingEvent) {
                pendingEvent = detail.event;
                pendingEventId = detail.eventId || detail.event;
            }
            return;
        }
        play(detail.event, {eventId: detail.eventId || detail.event});
    });

    if (previewButton) {
        previewButton.addEventListener('click', async () => {
            const played = await play('income_saved', {force: true, fromGesture: true, eventId: 'settings-preview-' + Date.now()});
            if (previewStatus) {
                previewStatus.textContent = played
                    ? 'Preview played.'
                    : (AudioContextClass ? 'Audio is unavailable or blocked by this browser.' : 'This browser does not support audio previews.');
            }
        });
    }

    document.querySelectorAll('[data-sound-notification-id][data-sound-event]').forEach(node => {
        const notificationId = node.dataset.soundNotificationId;
        const createdAt = Number(node.dataset.soundCreatedAt || 0) * 1000;
        if (!notificationId || !createdAt || Date.now() - createdAt > 300000) return;
        const storageKey = 'sfm-sound-notification-' + notificationId;
        try {
            if (sessionStorage.getItem(storageKey)) return;
            sessionStorage.setItem(storageKey, '1');
        } catch (_) {
            // In-memory duplicate protection still applies when storage is unavailable.
        }
        window.dispatchEvent(new CustomEvent('sfm:sound', {
            detail: {event: node.dataset.soundEvent, eventId: storageKey}
        }));
    });

    if (pendingEvent && !enabled) pendingEvent = null;
})();
