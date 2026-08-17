(() => {
    'use strict';

    const root = document.querySelector('[data-job-console]');
    if (!root) return;

    const output = root.querySelector('[data-console-output]');
    const connection = root.querySelector('[data-connection-status]');
    const count = root.querySelector('[data-log-count]');
    const levelFilter = root.querySelector('[data-level-filter]');
    const scrollButton = root.querySelector('[data-toggle-scroll]');
    const copyButton = root.querySelector('[data-copy-console]');
    const clearButton = root.querySelector('[data-clear-console]');
    const note = root.querySelector('[data-console-note]');
    let cursor = Number.parseInt(root.dataset.lastSequence || '0', 10) || 0;
    let autoScroll = true;
    let source = null;

    const setConnection = (label, tone = 'neutral') => {
        connection.textContent = label;
        connection.className = `badge badge-${tone}`;
    };

    const formatTimestamp = (value) => {
        if (!value) return '—';
        const normalized = value.includes('T') ? value : value.replace(' ', 'T') + 'Z';
        const date = new Date(normalized);
        return Number.isNaN(date.getTime()) ? value : date.toLocaleString('en-GB', { hour12: false });
    };

    const applyFilter = () => {
        const selected = levelFilter.value;
        output.querySelectorAll('[data-log-entry]').forEach((entry) => {
            entry.hidden = selected !== 'all' && entry.dataset.level !== selected;
        });
    };

    const refreshCount = () => {
        count.textContent = String(output.querySelectorAll('[data-log-entry]').length);
    };

    const appendLog = (log) => {
        const sequence = Number.parseInt(String(log.sequence), 10) || 0;
        if (sequence <= cursor) return;
        cursor = sequence;

        output.querySelector('[data-empty-console]')?.remove();
        const row = document.createElement('div');
        row.dataset.logEntry = '';
        row.dataset.sequence = String(sequence);
        row.dataset.level = String(log.level || 'info');

        const time = document.createElement('time');
        time.dateTime = String(log.created_at || '');
        time.textContent = formatTimestamp(String(log.created_at || ''));
        row.append(time, document.createTextNode(' '));

        const level = document.createElement('strong');
        level.textContent = `[${String(log.level || 'info').toUpperCase()}]`;
        row.append(level, document.createTextNode(' '));

        if (log.step_key) {
            const step = document.createElement('span');
            step.textContent = `[${String(log.step_key)}]`;
            row.append(step, document.createTextNode(' '));
        }

        const message = document.createElement('span');
        message.textContent = String(log.message || '');
        row.append(message);
        output.append(row);

        while (output.querySelectorAll('[data-log-entry]').length > 2000) {
            output.querySelector('[data-log-entry]')?.remove();
        }

        applyFilter();
        refreshCount();
        if (autoScroll) output.scrollTop = output.scrollHeight;
    };

    const renderSteps = (steps) => {
        const container = root.querySelector('[data-job-steps]');
        container.replaceChildren();

        if (!Array.isArray(steps) || steps.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'muted';
            empty.dataset.emptySteps = '';
            empty.textContent = 'Steps are created when a worker claims the job.';
            container.append(empty);
            return;
        }

        steps.forEach((step) => {
            const row = document.createElement('div');
            row.dataset.stepKey = String(step.step_key || '');
            const symbol = document.createElement('span');
            symbol.className = 'check';
            symbol.textContent = step.status === 'completed' ? '✓' : step.status === 'failed' ? '!' : '·';
            const body = document.createElement('span');
            const heading = document.createElement('strong');
            heading.textContent = `${String(step.name || step.step_key || 'Step')} · ${String(step.status || 'pending')}`;
            const detail = document.createElement('small');
            detail.textContent = `${String(step.message || 'Waiting')} · weight ${String(step.progress_weight || 0)}`;
            body.append(heading, detail);
            row.append(symbol, body);
            container.append(row);
        });
    };

    const updateSnapshot = (snapshot) => {
        const job = snapshot.job || {};
        const progress = Math.max(0, Math.min(100, Number(job.progress_percent) || 0));
        root.querySelector('[data-job-status]').textContent = String(job.status || 'unknown');
        root.querySelector('[data-progress]').value = progress;
        root.querySelector('[data-progress-label]').textContent = `${progress.toFixed(2)}%`;

        ['attempts', 'max_attempts', 'available_at', 'claimed_by', 'heartbeat_at', 'started_at', 'finished_at'].forEach((field) => {
            const element = root.querySelector(`[data-job-field="${field}"]`);
            if (!element) return;
            const value = job[field];
            element.textContent = value === null || value === undefined || value === ''
                ? (field === 'claimed_by' ? 'Not claimed' : '—')
                : String(value);
        });

        const available = root.querySelector('[data-available-at]');
        if (available) available.hidden = !job.available_at;
        const error = root.querySelector('[data-job-error]');
        error.textContent = String(job.last_error || '');
        error.hidden = !job.last_error;
        renderSteps(snapshot.steps);

        if (snapshot.terminal) {
            root.querySelector('[data-cancel-form]')?.remove();
            setConnection(`Finished: ${String(job.status || 'unknown')}`, job.status === 'completed' ? 'success' : 'neutral');
            source?.close();
        }
    };

    levelFilter.addEventListener('change', applyFilter);
    scrollButton.addEventListener('click', () => {
        autoScroll = !autoScroll;
        scrollButton.textContent = autoScroll ? 'Pause autoscroll' : 'Resume autoscroll';
        scrollButton.setAttribute('aria-pressed', autoScroll ? 'false' : 'true');
        note.textContent = autoScroll ? 'Autoscroll is active.' : 'Autoscroll is paused; new lines are still received.';
        if (autoScroll) output.scrollTop = output.scrollHeight;
    });

    clearButton.addEventListener('click', () => {
        output.querySelectorAll('[data-log-entry]').forEach((entry) => entry.remove());
        const empty = document.createElement('p');
        empty.className = 'muted';
        empty.dataset.emptyConsole = '';
        empty.textContent = 'The local view has been cleared. Persistent logs were not deleted.';
        output.append(empty);
        refreshCount();
    });

    copyButton.addEventListener('click', async () => {
        const text = Array.from(output.querySelectorAll('[data-log-entry]:not([hidden])'))
            .map((entry) => entry.innerText.trim())
            .join('\n');
        if (!text) {
            note.textContent = 'There are no visible lines to copy.';
            return;
        }

        try {
            await navigator.clipboard.writeText(text);
            note.textContent = 'Visible output was copied.';
        } catch {
            const area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.className = 'clipboard-fallback';
            document.body.append(area);
            area.select();
            document.execCommand('copy');
            area.remove();
            note.textContent = 'Visible output was copied.';
        }
    });

    if (root.dataset.terminal === '1') {
        setConnection('Finished', 'neutral');
        return;
    }

    if (!('EventSource' in window)) {
        setConnection('SSE is not supported', 'neutral');
        note.textContent = 'This browser does not support EventSource. Reload the page to retrieve new logs.';
        return;
    }

    source = new EventSource(`${root.dataset.streamUrl}?after=${encodeURIComponent(String(cursor))}`);
    source.addEventListener('open', () => setConnection('Live', 'success'));
    source.addEventListener('log', (event) => {
        try { appendLog(JSON.parse(event.data)); } catch { /* Ignore malformed server events. */ }
    });
    source.addEventListener('snapshot', (event) => {
        try { updateSnapshot(JSON.parse(event.data)); } catch { /* Keep the last valid snapshot. */ }
    });
    source.addEventListener('error', () => {
        if (source.readyState !== EventSource.CLOSED) setConnection('Reconnecting', 'neutral');
    });
})();
