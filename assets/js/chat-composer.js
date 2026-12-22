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
const voicePieceBytes = 512 * 1024;

function voiceFile(recording) {
    // MediaRecorder adds codec parameters that some multipart parsers reject.
    const type = recording.type.split(';')[0].trim().toLowerCase();
    const extension = { 'audio/webm': 'webm', 'audio/mp4': 'm4a', 'audio/x-m4a': 'm4a', 'audio/ogg': 'ogg' }[type];
    return new File([recording], extension ? 'voice-note.' + extension : recording.name || 'voice-note', { type });
}

function sendError(xhr) {
    if (xhr.response?.error) return xhr.response.error;
    if (xhr.status === 401 || xhr.status === 419 || /\/login\.php(?:[?#]|$)/.test(xhr.responseURL)) {
        return 'Your session expired. Sign in again and refresh the chat.';
    }
    if (xhr.status === 413) return 'Upload exceeds the server request size limit. Try a shorter recording or fewer files.';
    if (xhr.status === 403) return 'The server denied the upload (403). Ask the administrator to check hosting upload rules.';
    return 'Could not confirm the message was saved (HTTP ' + xhr.status + '). Check the chat before retrying.';
}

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
    const micDialog = document.getElementById('chat-mic-dialog');
    const micMessage = micDialog.querySelector('#chat-mic-message');
    const micAccess = micDialog.querySelector('[data-tc-mic-access]');
    const nativeMic = micAccess.querySelector('microphone');
    const retryMic = micDialog.querySelector('[data-tc-mic-retry]');
    const openChat = micDialog.querySelector('[data-tc-open-chat]');
    const savedRecording = micDialog.querySelector('[data-tc-recording]');

    let reply = null, edit = null, sending = false;
    let activeMention = -1, mentionStart = 0;
    let recorder = null, micRequest = null, discardRecording = false;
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
        const capturing = Boolean(micRequest || recorder);
        context.hidden = !edit && !reply;
        contextTitle.textContent = edit ? 'Edit message' : reply ? 'Replying to ' + reply.sender : '';
        contextText.textContent = edit ? edit.excerpt : reply?.excerpt || '';
        form.elements.reply_to_message_id.value = edit ? '' : reply?.id || '';
        form.classList.toggle('is-editing', Boolean(edit));
        textarea.readOnly = sending;
        textarea.placeholder = edit ? 'Edit your message…' : 'Write a message…';
        files.disabled = Boolean(edit);
        send.disabled = sending || Boolean(micRequest);
        send.setAttribute('aria-label', edit ? 'Save edit' : 'Send');
        send.innerHTML = edit ? 'Save' : sendIcon;
        mentionButton?.toggleAttribute('hidden', members.length === 0);
        voiceButton.disabled = capturing || sending || Boolean(recorded);
        voiceDraft.hidden = Boolean(edit) || (!capturing && !recorded);
        voicePreview.closest('[data-tc-voice-player]').hidden = !recorded;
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
        if (!action || sending || micRequest || recorder) return;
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
        voicePreview.pause();
        voicePreview.removeAttribute('src');
        voicePreview.load();
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        previewUrl = '';
    }

    function previewVoice(audio) {
        if (!audio.size || audio.size > maxVoiceBytes) {
            showStatus(audio.size ? 'Choose a shorter recording. The limit is 10 MB.' : 'No audio was recorded. Try again.', true);
            return;
        }
        recorded = audio;
        previewUrl = URL.createObjectURL(audio);
        voicePreview.src = previewUrl;
        voiceClock.textContent = 'Voice note';
        showStatus();
    }

    function endRecording() {
        if (recorder?.state === 'recording') recorder.stop();
        stopVoice.disabled = true;
    }

    function showMicHelp(reason, useNative = true) {
        const permission = reason === 'NotAllowedError' || reason === 'SecurityError';
        const blocked = reason === 'policy' || reason === 'insecure' || reason === 'unsupported';
        openChat.hidden = window.self === window.top || !(blocked || permission);
        micAccess.hidden = !permission || !useNative || !('ontrack' in nativeMic);
        retryMic.hidden = blocked || !micAccess.hidden;
        if (reason === 'insecure') {
            micMessage.textContent = 'Open this chat over HTTPS or on localhost to use your microphone.';
        } else if (reason === 'policy') {
            micMessage.textContent = openChat.hidden ? 'The site’s permissions policy blocks recording. Ask the site administrator to enable microphone access.' : 'This page cannot use the microphone inside the current window. Open the chat in a new tab.';
        } else if (reason === 'unsupported') {
            micMessage.textContent = 'This browser cannot record voice notes. Open the chat in a browser that supports microphone recording.';
        } else if (permission) {
            const deviceHint = /Windows/.test(navigator.userAgent)
                ? 'In Windows microphone settings, allow desktop apps to use the microphone.'
                : 'If already allowed, check your browser’s microphone permission in device settings.';
            micMessage.textContent = (micAccess.hidden
                ? 'Open site settings next to the web address, set Microphone to Allow, then try again. '
                : 'Use the microphone button below and choose Allow to start recording. ') + deviceHint;
        } else if (reason === 'NotFoundError') {
            micMessage.textContent = 'No microphone was found. Connect or select an input device and try again.';
        } else {
            micMessage.textContent = 'The microphone could not start. Close other apps using it and check the selected input device.';
        }
        if (!micDialog.open) micDialog.showModal();
    }

    async function startRecording(stream) {
        if (recorder || micRequest || recorded || sending || edit) {
            stream?.getTracks().forEach(track => track.stop());
            return;
        }
        closePickers();
        if (!stream) {
            if (!window.isSecureContext) return showMicHelp('insecure');
            const policy = document.permissionsPolicy || document.featurePolicy;
            if (policy?.allowsFeature?.('microphone') === false) return showMicHelp('policy');
            if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) return showMicHelp('unsupported');
        }
        // Discarding while a browser permission prompt is open invalidates that request.
        const request = Symbol();
        micRequest = request;
        discardRecording = false;
        voiceClock.textContent = 'Choose Allow in the microphone prompt…';
        showStatus();
        renderComposer();
        try {
            stream ??= await navigator.mediaDevices.getUserMedia({ audio: true });
            if (micRequest !== request) { stream.getTracks().forEach(track => track.stop()); return; }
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
                if (!discardRecording) previewVoice(new Blob(chunks, { type: capture.mimeType || chunks[0]?.type || '' }));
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
            if (micRequest === request) showMicHelp(error.name);
        } finally {
            if (micRequest === request) micRequest = null;
            renderComposer();
        }
    }

    voiceButton.hidden = false;
    voiceButton.addEventListener('click', () => startRecording());
    retryMic.addEventListener('click', () => {
        micDialog.close();
        startRecording();
    });
    // A browser-controlled microphone button can offer permission recovery after a denial.
    nativeMic.addEventListener('track', () => {
        const track = nativeMic.track;
        if (!track) return;
        if (!micDialog.open || micAccess.hidden) { track.stop(); return; }
        micDialog.close();
        startRecording(new MediaStream([track]));
    });
    nativeMic.addEventListener('error', () => {
        if (micDialog.open) showMicHelp(nativeMic.error?.name || 'NotAllowedError', false);
    });
    nativeMic.addEventListener('cancel', () => {
        if (micDialog.open) showMicHelp('NotAllowedError', false);
    });
    micDialog.querySelector('[data-tc-choose-recording]').addEventListener('click', () => savedRecording.click());
    savedRecording.addEventListener('change', () => {
        const file = savedRecording.files[0];
        savedRecording.value = '';
        if (!file || !micDialog.open) return;
        micDialog.close();
        previewVoice(file);
        renderComposer();
    });
    stopVoice.addEventListener('click', endRecording);
    discardVoice.addEventListener('click', () => {
        micRequest = null;
        discardRecording = true;
        endRecording();
        clearVoice();
        showStatus();
        renderComposer();
    });
    window.addEventListener('pagehide', () => {
        micRequest = null;
        discardRecording = true;
        endRecording();
        recorder?.stream.getTracks().forEach(track => track.stop());
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (sending || micRequest || (recorder && discardRecording)) return;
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
            const voice = !edit && recorded ? voiceFile(recorded) : null;
            const hasFiles = !edit && (files.files.length > 0 || Boolean(voice));
            progress.hidden = !hasFiles;
            progress.value = 0;
            showStatus(hasFiles ? 'Uploading…' : '');
            const totalBytes = [...files.files].reduce((sum, file) => sum + file.size, voice?.size || 0);
            const threshold = voice ? Math.min(voicePieceBytes, Number(document.body.dataset.chunkBytes) || voicePieceBytes) : 5 * 1024 * 1024;
            if (hasFiles && totalBytes >= threshold && window.bhaviChunkUploadReady?.()) {
                pieced = await window.bhaviChunkUpload(form, update => {
                    progress.value = Math.floor(update.loaded / update.total * 100);
                    showStatus('Uploading… ' + progress.value + '%');
                }, voice ? { extraFiles: [{ field: 'voice', file: voice }], maxPieceBytes: voicePieceBytes } : {});
                showStatus('Sending…');
            }
            const data = new FormData(form);
            if (!files.files.length || pieced) data.delete(files.name);
            data.append('ajax', '1');
            if (edit) {
                data.set('action', 'edit_message');
                data.set('message_id', edit.id);
                data.set('edit_version', edit.version);
            } else if (voice) {
                data.set('voice_bytes', String(voice.size));
                if (!pieced) data.set('voice', voice);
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
                    else reject(new Error(sendError(xhr)));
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
