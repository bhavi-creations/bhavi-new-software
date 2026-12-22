// Voice note player shared by the sender's draft preview and sent messages (markup: chat_voice_player_html).
// Listeners sit on the document, so messages added by live refresh work without extra setup.
const clock = seconds => {
    if (!Number.isFinite(seconds) || seconds < 0) seconds = 0;
    return Math.floor(seconds / 60) + ':' + String(Math.floor(seconds % 60)).padStart(2, '0');
};
const lengthOf = audio => (Number.isFinite(audio.duration) && audio.duration > 0 ? audio.duration : 0);

function render(player) {
    const audio = player.querySelector('audio');
    const seek = player.querySelector('[data-tc-voice-seek]');
    const playing = !audio.paused && !audio.ended;
    const length = lengthOf(audio);
    if (!player.classList.contains('is-seeking')) seek.value = length ? Math.round(Math.min(audio.currentTime / length, 1) * 1000) : 0;
    seek.disabled = !length;
    seek.style.setProperty('--tc-voice-progress', seek.value / 10 + '%');
    player.classList.toggle('is-playing', playing);
    player.querySelector('[data-tc-voice-play]').setAttribute('aria-label', playing ? 'Pause voice note' : 'Play voice note');
    if (!player.classList.contains('is-error')) {
        player.querySelector('[data-tc-voice-clock]').textContent = clock(playing || audio.currentTime > 0 ? audio.currentTime : length);
    }
}

function failed(player) {
    player.classList.add('is-error');
    player.classList.remove('is-playing');
    player.querySelector('[data-tc-voice-clock]').textContent = 'Cannot play';
}

export function initVoicePlayers() {
    const playerOf = event => (event.target instanceof HTMLAudioElement ? event.target.closest('[data-tc-voice-player]') : null);

    // Browser recordings (WebM) often report an unknown length. Seeking far past the end makes the
    // browser work it out; the position is then put back to the start.
    document.addEventListener('loadedmetadata', event => {
        const audio = event.target, player = playerOf(event);
        if (!player) return;
        player.classList.remove('is-error');
        if (audio.duration === Infinity) {
            audio.dataset.probing = '1';
            audio.currentTime = 1e7;
        }
        render(player);
    }, true);

    const settle = event => {
        const audio = event.target, player = playerOf(event);
        if (!player) return;
        if (audio.dataset.probing && lengthOf(audio)) {
            delete audio.dataset.probing;
            audio.currentTime = 0;
            if (audio.dataset.playAfter) {
                delete audio.dataset.playAfter;
                audio.play().catch(() => failed(player));
            }
        }
        render(player);
    };
    ['durationchange', 'timeupdate', 'pause', 'emptied'].forEach(type => document.addEventListener(type, settle, true));

    document.addEventListener('play', event => {
        const player = playerOf(event);
        if (!player) return;
        // Only one voice note plays at a time.
        document.querySelectorAll('[data-tc-voice-player] audio').forEach(other => { if (other !== event.target) other.pause(); });
        render(player);
    }, true);

    document.addEventListener('ended', event => {
        const player = playerOf(event);
        if (!player) return;
        event.target.currentTime = 0;
        render(player);
    }, true);

    document.addEventListener('error', event => {
        const player = playerOf(event);
        if (player && event.target.getAttribute('src')) failed(player);
    }, true);

    document.addEventListener('click', event => {
        const button = event.target.closest('[data-tc-voice-play]');
        if (!button) return;
        const player = button.closest('[data-tc-voice-player]');
        const audio = player.querySelector('audio');
        if (!audio.getAttribute('src')) return;
        if (player.classList.contains('is-error')) {
            player.classList.remove('is-error');
            audio.load();
        }
        if (!audio.paused) {
            audio.pause();
            return;
        }
        if (audio.dataset.probing) {
            audio.dataset.playAfter = '1';
            return;
        }
        audio.play().catch(error => { if (error?.name !== 'AbortError') failed(player); });
    });

    document.addEventListener('input', event => {
        const seek = event.target.closest?.('[data-tc-voice-seek]');
        if (!seek) return;
        const player = seek.closest('[data-tc-voice-player]');
        const audio = player.querySelector('audio');
        const length = lengthOf(audio);
        seek.style.setProperty('--tc-voice-progress', seek.value / 10 + '%');
        if (length) audio.currentTime = seek.value / 1000 * length;
        player.querySelector('[data-tc-voice-clock]').textContent = clock(seek.value / 1000 * length);
    });
    document.addEventListener('pointerdown', event => event.target.closest?.('[data-tc-voice-seek]')?.closest('[data-tc-voice-player]').classList.add('is-seeking'));
    document.addEventListener('pointerup', () => document.querySelectorAll('[data-tc-voice-player].is-seeking').forEach(player => {
        player.classList.remove('is-seeking');
        render(player);
    }));
}
