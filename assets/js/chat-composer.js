const emojis = [
    ['😊', 'Smile'], ['👋', 'Wave'], ['😂', 'Laugh'], ['❤️', 'Heart'], ['👍', 'Thumbs up'], ['🙌', 'Celebrate'],
    ['🙏', 'Thanks'], ['👏', 'Applause'], ['✅', 'Done'], ['🎉', 'Congratulations'], ['💡', 'Idea'], ['👀', 'Take a look'],
    ['🤔', 'Thinking'], ['🙂', 'Slight smile'], ['😅', 'Relieved'], ['😍', 'Love it'], ['😮', 'Surprised'], ['😕', 'Confused'],
    ['🚀', 'Launch'], ['💪', 'Let’s do it'], ['📌', 'Important'], ['📅', 'Schedule'], ['📎', 'Attachment'], ['📷', 'Photo'],
    ['🎬', 'Video'], ['📣', 'Announcement'], ['⏰', 'Reminder'], ['⚠️', 'Attention'], ['🤝', 'Agreement'], ['✨', 'Sparkles']
];

const recordingTypes = ['audio/webm;codecs=opus', 'audio/mp4', 'audio/ogg;codecs=opus'];
const maxVoiceBytes = 10 * 1024 * 1024;
const recordingLimitMs = 120000;

export function initChatComposer(form, messages, { chatUrl, members, onSaved }) {
    const textarea = form.elements.body;
    const files = document.getElementById('chat-files');
    const fileNames = document.getElementById('chat-file-names');
    const status = document.getElementById('chat-upload-status');
    const progress = document.getElementById('chat-upload-progress');
    const send = form.querySelector('.tc-send');
    const sendIcon = send.innerHTML;
    const context = form.querySelector('[data-tc-context]');
    const contextTitle = form.querySelector('[data-tc-context-title]');
    const contextText = form.querySelector('[data-tc-context-text]');
    const emojiButton = form.querySelector('[data-tc-emoji]');
    const mentionButton = form.querySelector('[data-tc-mention]');
    const emojiPicker = document.getElementById('chat-emojis');
    const mentionPicker = document.getElementById('chat-mentions');
    const voiceButton = form.querySelector('[data-tc-voice]');
    const voiceDraft = form.querySelector('[data-tc-voice-draft]');
    const voiceClock = voiceDraft.querySelector('[data-tc-voice-time]');
    const voicePreview = voiceDraft.querySelector('audio');
    const stopVoice = voiceDraft.querySelector('[data-tc-voice-stop]');
    const discardVoice = voiceDraft.querySelector('[data-tc-voice-discard]');

    let reply = null, edit = null, sending = false;
    let activeMention = -1, mentionStart = 0;
    let recorder = null, requestingMic = false, discardRecording = false;
    let recorded = null, previewUrl = '', clockInterval, stopTimer;

    function showStatus(message = '', error = false) {
        status.textContent = message;
        status.classList.toggle('is-error', error);
    }

    function grow() {
        textarea.style.height = 'auto';
        textarea.style.height = Math.min(textarea.scrollHeight, 140) + 'px';
    }

    function renderComposer() {
        const capturing = requestingMic || Boolean(recorder);
        context.hidden = !edit && !reply;
        contextTitle.textContent = edit ? 'Edit message' : reply ? 'Replying to ' + reply.sender : '';
        contextText.textContent = edit ? edit.excerpt : reply?.excerpt || '';
        form.elements.reply_to_message_id.value = edit ? '' : reply?.id || '';
        form.classList.toggle('is-editing', Boolean(edit));
        textarea.readOnly = sending;
        textarea.placeholder = edit ? 'Edit your message…' : 'Write a message…';
        files.disabled = Boolean(edit);
        send.disabled = sending || requestingMic;
        send.setAttribute('aria-label', edit ? 'Save edit' : 'Send');
        send.innerHTML = edit ? 'Save' : sendIcon;
        mentionButton?.toggleAttribute('hidden', members.length === 0);
        voiceButton.disabled = capturing || sending || Boolean(recorded);
        voiceDraft.hidden = Boolean(edit) || (!capturing && !recorded);
        voicePreview.hidden = !recorded;
        stopVoice.hidden = !recorder;
        stopVoice.disabled = recorder?.state !== 'recording';
        discardVoice.disabled = sending;
    }

    function closePickers() {
        emojiPicker.hidden = true;
        emojiButton.setAttribute('aria-expanded', 'false');
        if (mentionPicker) mentionPicker.hidden = true;
        mentionButton?.setAttribute('aria-expanded', 'false');
        activeMention = -1;
    }

    function insertText(text, start = textarea.selectionStart, end = textarea.selectionEnd) {
        if (sending) return;
        if (textarea.value.length - (end - start) + text.length > textarea.maxLength) {
            showStatus('The message has reached its character limit.', true);
            return;
        }
        textarea.setRangeText(text, start, end, 'end');
        textarea.focus();
        grow();
        closePickers();
    }

    function renderMentions() {
        if (!mentionPicker) return;
        const before = textarea.value.slice(0, textarea.selectionStart);
        const trigger = before.match(/(?:^|[^\p{L}\p{N}_.@-])(@\[?[\p{L}\p{N}_.-]*)$/u);
        if (!trigger || textarea.selectionStart !== textarea.selectionEnd || sending) {
            mentionPicker.hidden = true;
            mentionButton.setAttribute('aria-expanded', 'false');
            return;
        }
        mentionStart = before.length - trigger[1].length;
        const search = trigger[1].replace(/^@\[?/, '').toLowerCase();
        emojiPicker.hidden = true;
        emojiButton.setAttribute('aria-expanded', 'false');
        mentionPicker.replaceChildren();
        activeMention = -1;
        const matches = members.filter(person => person.full_name.toLowerCase().includes(search) || person.token.toLowerCase().includes(search)).slice(0, 8);
        for (const person of matches) {
            const option = document.createElement('button');
            option.type = 'button';
            const name = document.createElement('strong');
            name.textContent = person.full_name;
            const handle = document.createElement('small');
            handle.textContent = person.token;
            option.append(name, handle);
            option.addEventListener('mousedown', event => event.preventDefault());
            option.addEventListener('click', () => insertText(person.token + ' ', mentionStart, textarea.selectionEnd));
            mentionPicker.append(option);
        }
        mentionPicker.hidden = matches.length === 0;
        mentionButton.setAttribute('aria-expanded', String(matches.length > 0));
    }

    for (const [emoji, label] of emojis) {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = emoji;
        button.title = label;
        button.setAttribute('aria-label', label);
        button.addEventListener('click', () => insertText(emoji));
        emojiPicker.append(button);
    }
    emojiButton.hidden = false;
    emojiButton.addEventListener('click', () => {
        if (sending) return;
        const open = emojiPicker.hidden;
        closePickers();
        emojiPicker.hidden = !open;
        emojiButton.setAttribute('aria-expanded', String(open));
        if (open && document.activeElement === emojiButton) emojiPicker.firstElementChild.focus();
    });
    mentionButton?.addEventListener('click', () => {
        if (sending) return;
        if (!mentionPicker.hidden) { closePickers(); textarea.focus(); return; }
        const before = textarea.value.slice(0, textarea.selectionStart);
        insertText(before && /[\p{L}\p{N}_.@-]$/u.test(before) ? ' @' : '@');
        renderMentions();
    });
    document.addEventListener('pointerdown', event => {
        if (!event.target.closest('.tc-compose-popover,.tc-compose-tools,#chat-body')) closePickers();
    });
    form.addEventListener('keydown', event => {
        if (event.key === 'Escape' && (!emojiPicker.hidden || (mentionPicker && !mentionPicker.hidden))) {
            event.preventDefault();
            closePickers();
            textarea.focus();
        }
    });
    textarea.addEventListener('input', () => { grow(); renderMentions(); });
    textarea.addEventListener('keydown', event => {
        if (event.isComposing) return;
        if (mentionPicker && !mentionPicker.hidden) {
            const options = [...mentionPicker.children];
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                const offset = event.key === 'ArrowDown' ? 1 : -1;
                activeMention = activeMention < 0 && offset < 0 ? options.length - 1 : (activeMention + offset + options.length) % options.length;
                options.forEach((option, index) => option.classList.toggle('is-active', index === activeMention));
                options[activeMention].scrollIntoView({ block: 'nearest' });
                return;
            }
            if (event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                options[Math.max(0, activeMention)].click();
                return;
            }
        }
        if (event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            form.requestSubmit();
        }
    });

    function closeEdit() {
        textarea.value = edit.draft;
        edit = null;
    }

    function refocus() {
        closePickers();
        renderComposer();
        grow();
        textarea.focus();
    }

    messages.addEventListener('click', event => {
        const action = event.target.closest('[data-tc-reply],[data-tc-edit]');
        if (!action || sending || requestingMic || recorder) return;
        const item = action.closest('[data-message-id]');
        if (action.hasAttribute('data-tc-edit')) {
            if (edit?.id === item.dataset.messageId) { textarea.focus(); return; }
            if (edit) closeEdit();
            edit = { id: item.dataset.messageId, version: action.dataset.editVersion, excerpt: item.dataset.excerpt, draft: textarea.value };
            textarea.value = action.dataset.body;
        } else {
            if (edit) closeEdit();
            reply = { id: item.dataset.messageId, sender: item.dataset.sender, excerpt: item.dataset.excerpt };
        }
        showStatus();
        refocus();
        textarea.setSelectionRange(textarea.value.length, textarea.value.length);
    });
    form.querySelector('[data-tc-context-cancel]').addEventListener('click', () => {
        if (sending) return;
        if (edit) closeEdit();
        else reply = null;
        showStatus();
        refocus();
    });
    files.addEventListener('change', () => {
        fileNames.textContent = files.files.length ? '📎 ' + [...files.files].map(file => file.name).join(', ') : '';
    });

    function clearVoice() {
        recorded = null;
        voicePreview.removeAttribute('src');
        voicePreview.load();
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        previewUrl = '';
    }

    function endRecording() {
        if (recorder?.state === 'recording') recorder.stop();
        stopVoice.disabled = true;
    }

    voiceButton.hidden = false;
    voiceButton.addEventListener('click', async () => {
        closePickers();
        if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) {
            showStatus('Voice recording needs a supported browser on HTTPS or localhost.', true);
            return;
        }
        if (recorder || requestingMic || recorded || sending || edit) return;
        requestingMic = true;
        discardRecording = false;
        voiceClock.textContent = 'Waiting for microphone…';
        showStatus();
        renderComposer();
        let stream;
        try {
            stream = await navigator.mediaDevices.getUserMedia({ audio: true });
            if (discardRecording) { stream.getTracks().forEach(track => track.stop()); return; }
            const mimeType = recordingTypes.find(type => MediaRecorder.isTypeSupported?.(type));
            const capture = new MediaRecorder(stream, { ...(mimeType ? { mimeType } : {}), audioBitsPerSecond: 64000 });
            const chunks = [];
            capture.addEventListener('dataavailable', event => { if (event.data.size) chunks.push(event.data); });
            capture.addEventListener('error', () => {
                discardRecording = true;
                showStatus('Recording stopped because the microphone became unavailable.', true);
            });
            capture.addEventListener('stop', () => {
                clearInterval(clockInterval);
                clearTimeout(stopTimer);
                stream.getTracks().forEach(track => track.stop());
                recorder = null;
                if (!discardRecording) {
                    const audio = new Blob(chunks, { type: capture.mimeType || chunks[0]?.type || '' });
                    if (audio.size && audio.size <= maxVoiceBytes) {
                        recorded = audio;
                        previewUrl = URL.createObjectURL(audio);
                        voicePreview.src = previewUrl;
                        voiceClock.textContent = 'Voice note';
                    } else showStatus(audio.size ? 'Record a shorter voice note. The limit is 10 MB.' : 'No audio was recorded. Try again.', true);
                }
                renderComposer();
            });
            capture.start();
            recorder = capture;
            const started = Date.now();
            const tick = () => {
                const elapsed = Math.min(Math.floor((Date.now() - started) / 1000), recordingLimitMs / 1000);
                voiceClock.textContent = 'Recording ' + Math.floor(elapsed / 60) + ':' + String(elapsed % 60).padStart(2, '0');
            };
            tick();
            clockInterval = setInterval(tick, 250);
            stopTimer = setTimeout(endRecording, recordingLimitMs);
        } catch (error) {
            stream?.getTracks().forEach(track => track.stop());
            if (!discardRecording) showStatus(error.name === 'NotAllowedError' ? 'Allow microphone access to record a voice note.' : 'The microphone could not start. Check that it is connected.', true);
        } finally {
            requestingMic = false;
            renderComposer();
        }
    });
    stopVoice.addEventListener('click', endRecording);
    discardVoice.addEventListener('click', () => {
        discardRecording = true;
        endRecording();
        clearVoice();
        showStatus();
        renderComposer();
    });
    window.addEventListener('pagehide', () => {
        discardRecording = true;
        endRecording();
        recorder?.stream.getTracks().forEach(track => track.stop());
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (sending || requestingMic || (recorder && discardRecording)) return;
        if (!edit && !textarea.value.trim() && !files.files.length && !recorded && !recorder) return;
        if (!edit && (recorded || recorder) && files.files.length >= 20) {
            showStatus('Attach up to 20 items, including the voice note.', true);
            return;
        }
        sending = true;
        closePickers();
        renderComposer();
        let pieced;
        let saved = false;
        try {
            if (recorder) {
                // The final dataavailable event and the preview handler run before this listener.
                const stopped = new Promise(resolve => recorder.addEventListener('stop', resolve, { once: true }));
                endRecording();
                await stopped;
                if (!recorded) return;
            }
            const hasFiles = !edit && (files.files.length > 0 || Boolean(recorded));
            progress.hidden = !hasFiles;
            progress.value = 0;
            showStatus(hasFiles ? 'Uploading…' : '');
            const big = hasFiles && [...files.files].reduce((sum, file) => sum + file.size, 0) >= 5 * 1024 * 1024;
            if (big && window.bhaviChunkUploadReady?.()) {
                pieced = await window.bhaviChunkUpload(form, update => {
                    progress.value = Math.floor(update.loaded / update.total * 100);
                    showStatus('Uploading… ' + progress.value + '%');
                });
                showStatus('Sending…');
            }
            const data = new FormData(form);
            data.append('ajax', '1');
            if (edit) {
                data.set('action', 'edit_message');
                data.set('message_id', edit.id);
                data.set('edit_version', edit.version);
            } else if (recorded) {
                const extension = { 'audio/webm': 'webm', 'audio/mp4': 'm4a', 'audio/ogg': 'ogg' }[recorded.type.split(';')[0]];
                data.append('voice', recorded, extension ? 'voice-note.' + extension : 'voice-note');
            }
            await new Promise((resolve, reject) => {
                const xhr = new XMLHttpRequest();
                xhr.open('POST', chatUrl);
                xhr.responseType = 'json';
                if (hasFiles && !pieced) xhr.upload.onprogress = event => {
                    if (event.lengthComputable) {
                        progress.value = Math.round(event.loaded / event.total * 100);
                        showStatus('Uploading… ' + progress.value + '%');
                    }
                };
                xhr.onload = () => {
                    if (xhr.status >= 200 && xhr.status < 300 && xhr.response?.ok) resolve();
                    else reject(new Error(xhr.response?.error || (xhr.status === 413 ? 'Upload exceeds the server request size limit.' : 'The message could not be saved. Please try again.')));
                };
                xhr.onerror = () => reject(new Error('Check the connection and try again.'));
                xhr.send(data);
            });
            saved = true;
            showStatus();
        } catch (error) {
            showStatus(error.message, true);
        } finally {
            pieced?.restore();
            sending = false;
            progress.hidden = true;
            if (saved) {
                const sent = !edit;
                if (edit) closeEdit();
                else {
                    textarea.value = '';
                    files.value = '';
                    fileNames.textContent = '';
                    reply = null;
                    if (recorded) clearVoice();
                }
                refocus();
                onSaved(sent);
            } else renderComposer();
        }
    });

    renderComposer();
    return {
        showError(message) { showStatus(message, true); },
        setMembers(next) {
            if (JSON.stringify(next) === JSON.stringify(members)) return;
            members = next;
            if (!mentionPicker?.hidden) renderMentions();
            renderComposer();
        },
        updateReply(item) {
            if (reply?.id !== item.dataset.messageId) return;
            if (item.dataset.deleted && !sending) {
                reply = null;
                showStatus('The message you selected for reply was deleted.', true);
            } else reply.excerpt = item.dataset.excerpt;
            renderComposer();
        }
    };
}
