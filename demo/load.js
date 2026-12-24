// Each run owns a fresh database. Let a previous dialog finish cleanup before starting another.
const openLiveLoad = (() => {
    let active = Promise.resolve();
    const modes = {
        mixed: ['Mixed payments', 'Balance 1¢ top-ups and charges across 100 wallets.'],
        repeat: ['Duplicate requests', 'Send each 1¢ top-up twice concurrently with the same key. Half the keys are distinct.'],
        wallet: ['One busy wallet', 'Send all 1¢ charges to the same wallet.']
    };
    const clockText = ms => (ms / 1000).toFixed(2)+' s';
    const metric = (name, value) => `<div class="fact"><span><small>${name}</small><b>${esc(value)}</b></span></div>`;
    const style = document.createElement('style');
    style.textContent = `
        #live-load fieldset{margin:0;padding:0;border:0;min-width:0}
        #live-load .sizes{margin:12px 0}
        #live-load .line{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px}
        #live-load progress{width:100%;height:12px;accent-color:#7048c6;margin:6px 0}
        #live-load .facts{grid-template-columns:repeat(3,minmax(0,1fr));gap:5px}
        #live-load .fact{padding:7px;overflow-wrap:anywhere}
        #live-load .fact b{font-size:clamp(12px,3vw,15px)}
        #live-load .stop{padding:5px 9px;background:#ffede1;color:#953d1b}
        #live-load .warn{color:#953d1b;overflow-wrap:anywhere}
        #live-load .run{margin-top:12px;padding-top:12px;border-top:1px solid var(--line)}
    `;
    document.head.append(style);

    return async function openLiveLoad() {
        let size = 100;
        modal('High load · Live PostgreSQL', `<div id="live-load">
            <p class="lead">High load uses 4 HTTP workers. Two extra workers start for the run and stop afterwards. Each run has its own 100 wallets at €100 each. Your playground stays unchanged.</p>
            <fieldset disabled>
                <div class="line"><b>HTTP requests</b><div class="sizes" role="group" aria-label="Request count">
                ${[100,1000,10000].map(n => `<button data-size="${n}" aria-pressed="${n === size}">${count(n)}</button>`).join('')}</div></div>
                ${Object.entries(modes).map(([kind,[title,text]]) => `<button class="pick" data-kind="${kind}">
                    ${chip(['load'])}<span><b>${title}</b><small>${text}</small></span></button>`).join('')}
            </fieldset>
            <div class="run" hidden>
                <div class="line"><b role="status"></b><button class="stop">Stop after batch</button></div>
                <progress aria-label="Requests completed"></progress>
                <div class="label elapsed"></div>
                <div class="results"></div>
                <p class="warn" role="alert"></p>
            </div></div>`);
        const panel = $('#live-load'), dialog = $('#dialog');
        const get = selector => panel.querySelector(selector);
        const choices = get('fieldset'), stop = get('.stop'), progress = get('progress'), status = get('[role=status]');
        await active;
        if (!panel.isConnected || !dialog.open) return;
        choices.disabled = false;
        choices.onclick = e => {
            const button = e.target.closest('button');
            if (!button || choices.disabled) return;
            if (button.dataset.size) {
                size = Number(button.dataset.size);
                for (const b of panel.querySelectorAll('[data-size]')) b.setAttribute('aria-pressed', b === button);
            } else active = run(button.dataset.kind);
        };

        async function run(kind) {
            choices.disabled = true;
            get('.run').hidden = stop.hidden = stop.disabled = false;
            get('.elapsed').textContent = get('.results').textContent = get('.warn').textContent = '';
            progress.max = size;
            progress.value = 0;
            status.textContent = 'Preparing a private warehouse…';
            const started = performance.now();
            let session, cancellation, report;
            const cancel = () => {
                stop.disabled = true;
                status.textContent = 'Stopping after this batch…';
                if (!session || cancellation) return;
                cancellation = rpc('cancel', {}, session).then(reply => {
                    if (!reply.ok) throw new Error();
                }).catch(() => { get('.warn').textContent = 'Cancellation could not be confirmed. Checking the server…'; });
            };
            stop.onclick = cancel;
            dialog.addEventListener('close', cancel);
            try {
                ({session} = await rpc('start', {mode:'server-load', kind, count:size}));
                if (!session) throw new Error('Could not start the load test.');
                if (stop.disabled || !dialog.open || !panel.isConnected) cancel();
                // The worker dispatches payments independently. Polling only observes its progress.
                for (;;) {
                    report = await rpc('progress', {}, session);
                    if (report.state === 'failed') throw new Error('The server stopped the run. Check the demo logs.');
                    if (report.total !== size || !Number.isInteger(report.sent) || report.sent < progress.value || report.sent > size)
                        throw new Error('Unexpected progress from the load test.');
                    progress.value = report.sent;
                    if (!stop.disabled) status.textContent = report.queued ? 'Waiting for load workers…' :
                        modes[kind][0]+' · '+count(report.sent)+' / '+count(size);
                    get('.elapsed').textContent = 'Active server '+clockText(report.ms)+' · Server loop '+clockText(report.elapsed_ms)
                        +' · Browser elapsed '+clockText(performance.now()-started);
                    if (report.state !== 'running') break;
                    await new Promise(resolve => setTimeout(resolve, 350));
                }
                const {state, sent, totals, latencies:samples, sample:slowest} = report;
                const done = state === 'complete';
                if ((done ? sent !== size : state !== 'stopped') || !Array.isArray(samples) || samples.length !== sent || (sent && !totals))
                    throw new Error('Incomplete payment timings. Run the scenario again.');
                status.textContent = modes[kind][0]+' · '+(done ? 'Complete' : 'Stopped')+' · '+many(sent, 'request');
                if (!sent) return;
                samples.sort((a,b) => a-b);
                const percentile = p => samples[Math.ceil(samples.length*p/100)-1].toFixed(2)+' ms';
                const verified = done && totals.verified;
                get('.results').innerHTML = `
                    <h3>HTTP latency · nearest rank</h3>
                    <p class="label">${report.worker_counts.length} HTTP workers · Requests per worker ${report.worker_counts.map(count).join(' / ')}</p>
                    <div class="facts">${[50,95,99].map(p => metric('p'+p, percentile(p))).join('')}</div>
                    <p class="label">Each sample times one private HTTP request to Laravel. Active server time covers dispatch. The server loop includes checks. Browser elapsed includes database setup and the final progress check.</p>
                    <h3>PostgreSQL · <span class="${verified ? 'pass' : 'warn'}">${verified ? 'Verified and reconciled' : done ? 'Verification failed' : 'Partial run · unverified'}</span></h3>
                    <div class="facts">${metric('Receipts',count(totals.receipts))}${metric('Wallet entries',count(totals.entries))}${metric('Balance','€'+totals.balance)}</div>
                    ${slowest ? `<div class="trace"><details class="execution"><summary>Slowest request · ${slowest.ms.toFixed(2)} ms</summary>${renderTrace.operation(slowest)}</details></div>` : ''}`;
            } catch (e) {
                status.textContent = 'Run interrupted · unverified';
                get('.warn').textContent = e.message;
            } finally {
                stop.hidden = true;
                dialog.removeEventListener('close', cancel);
                if (session) {
                    await cancellation;
                    try { await rpc('stop', {}, session); }
                    catch { get('.warn').textContent += ' Session cleanup could not be confirmed.'; }
                }
                choices.disabled = false;
            }
        }
    };
})();
