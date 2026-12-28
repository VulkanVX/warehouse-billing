// Each run owns an isolated database. Wait for the previous dialog's cleanup before starting another.
const openLiveLoad = (() => {
    let active = Promise.resolve();
    const modes = {
        mixed: ['Mixed payments', 'Balance 1¢ top-ups and charges across 100 wallets.'],
        repeat: ['Duplicate requests', 'Send each 1¢ top-up twice concurrently with the same key. Half the keys are distinct.'],
        wallet: ['One busy wallet', 'Send all 1¢ charges to the same wallet.']
    };
    const clockText = ms => (ms / 1000).toFixed(2)+' s';
    const metric = (name, value) => `<div class="fact"><span><small>${name}</small><b>${esc(value)}</b></span></div>`;
    const percentiles = [50, 95, 99];
    function latencySummary(samples) {
        samples.sort((a,b) => a-b);
        const ranks = samples.length === 10000 ? [...percentiles, 99.9] : percentiles;
        return ranks.map(p => {
            const ms = samples[Math.ceil(samples.length*p/100)-1];
            return metric('p'+p, ms.toFixed(2)+' ms');
        }).join('');
    }
    const style = document.createElement('style');
    style.textContent = `
        #live-load fieldset{margin:0;padding:0;border:0;min-width:0}
        #live-load .sizes{margin:12px 0}
        #live-load .line{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px}
        #live-load progress{width:100%;height:12px;accent-color:var(--${pageStack === 'optimized' ? 'tpe' : 'traditional'});margin:6px 0}
        #live-load .facts{grid-template-columns:repeat(3,minmax(0,1fr));gap:5px}
        #live-load .latency:has(.fact:nth-child(4)){grid-template-columns:repeat(4,minmax(0,1fr))}
        #live-load .fact{padding:7px;overflow-wrap:anywhere}
        #live-load .fact b{font-size:clamp(12px,3vw,15px)}
        #live-load .stop{padding:5px 9px;background:#ffede1;color:#953d1b}
        #live-load .warn{color:#953d1b;overflow-wrap:anywhere}
        #live-load .run{margin-top:12px;padding-top:12px;border-top:1px solid var(--line)}
        #live-load #weekly-load{background:#123543;color:white;width:100%;padding:12px 14px;white-space:normal;text-align:left;justify-content:start;gap:12px}
        #live-load #weekly-load:hover:enabled{background:#215265}
        #weekly-load .glyph{color:#a8e7d5}
        #weekly-load small{display:block;color:#a8e7d5;font-weight:500;margin-top:3px}
        #weekly-load svg:last-child{margin-left:auto}
        #live-load .weekly-note{margin:8px 0 15px;color:var(--dim);font-size:13px}
        #live-load .quick{border-top:1px solid var(--line);padding-top:12px}
        #live-load.weekly .run{margin:0;padding:0;border:0}
        #live-load.weekly > .why-links{display:none}
        #live-load.weekly .elapsed{font-size:13px;color:var(--ink)}
        #live-load .counters{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;font-size:13px}
        #live-load .counters progress{display:block}
        #live-load .run .line .mark,#live-load .counters .mark{vertical-align:middle;margin-right:6px}
        #live-load .coverage,#live-load .posting{margin:10px 0 0;padding:7px 10px;background:#eff5f6;border-radius:6px;font-size:13px}
        #live-load .coverage.ok{color:var(--teal);background:var(--soft)}
        #weekly-back{padding:7px 10px;background:#e8eff1;margin-top:12px}
        @media(max-width:480px){
            #live-load .counters{grid-template-columns:1fr;gap:4px}
            #live-load #weekly-load{gap:7px;padding:10px}
            #live-load .latency:has(.fact:nth-child(4)),#live-load .reconciliation .facts{grid-template-columns:repeat(2,minmax(0,1fr))}
        }
    `;
    document.head.append(style);

    // Keep requests mounted while the counters update, including any SQL the viewer has expanded.
    function weeklyView(get) {
        const phases = {queued:'Waiting for workers', preparing:'Preparing PostgreSQL', seeding:'Loading orders',
            billing:'Billing and payments', verifying:'Reconciling records', complete:'Complete', stopped:'Stopped', failed:'Failed'};
        get('.results').innerHTML = `
            <div class="counters">
                <label>${chip(['arrived'])}Orders loaded <b class="orders"></b><progress max="6000000" value="0"></progress></label>
                <label>${chip(['payment'])}Invoices paid <b class="paid-count"></b><progress max="150000" value="0"></progress></label>
            </div>
            <h3>HTTP latency · 4 concurrent streams</h3>
            <div class="facts latency">${percentiles.map(p => metric('p'+p, '—')).join('')}</div>
            <h3>Run times</h3>
            <div class="facts times">${['Payment window','Weekly command','Server elapsed'].map(t => metric(t, '—')).join('')}</div>
            <p class="label">The payment window runs inside the weekly command. Server elapsed includes setup and verification. Browser elapsed includes the latest progress check.</p>
            <p class="wallet-info label" hidden></p>
            <p class="coverage"></p>
            ${whyLinks({batch:'Why limit wallet groups?',query:'Why a lock wait?',browser:'Read the timings',stop:'Why stop early?'})}
            <h3 class="inspect-title" hidden>Backend request breakdown</h3>
            <div class="trace"></div>
            <div class="reconciliation"></div>`;
        const example = (key, title, op) => {
            const trace = get('.results .trace');
            if (!op || trace.querySelector(`[data-example="${key}"]`)) return;
            get('.inspect-title').hidden = false;
            const row = op.posting;
            const posting = row ? `<p class="posting">Wallet entry #${esc(String(row.entry))} · €${esc(row.before)} → €${esc(row.after)} · Receipt ${esc(row.key)}</p>` : '';
            trace.insertAdjacentHTML('beforeend', `<details class="execution" data-example="${key}">
                <summary>${title} · ${op.ms.toFixed(2)} ms</summary>${posting}${renderTrace.operation(op)}</details>`);
        };
        const update = (selector, n) => {
            const label = get(selector), bar = label.nextElementSibling;
            bar.value = n ?? 0;
            label.textContent = count(bar.value)+' / '+count(bar.max);
        };
        const eur = value => '€'+String(value).replace(/\B(?=(\d{3})+\.)/g, ',');
        return (r, elapsed) => {
            const done = r.state === 'complete', t = r.totals;
            const verified = done && r.verified === true && r.overlap === true && r.sent === r.total && !!t;
            const phase = r.queued ? 'queued' : r.phase;
            const info = get('.wallet-info');
            if (Number.isInteger(r.wallets_per_transaction)) {
                info.hidden = false;
                info.textContent = 'Billing locks up to '+count(r.wallets_per_transaction)+' wallets per scheduled transaction.'+
                    (pageStack === 'optimized'
                        ? ' TPE can alternate two parallel groups with one solo group. Busy periods can shorten groups to 55 or 56 wallets.' : '')+
                    (Number.isFinite(r.wallet_query_max_ms)
                        ? ' Longest payment lock query '+r.wallet_query_max_ms.toFixed(2)+' ms, including any wait.' : '');
            }
            if (!get('.stop').disabled || r.state !== 'running')
                get('[role=status]').textContent = 'Weekly billing · '+(phase === 'billing' && r.sent === r.total
                    ? 'Payments complete, finishing invoices' : phases[phase] ?? 'Preparing');
            get('.elapsed').textContent = count(r.sent)+' / 10,000 payments · Browser elapsed '+clockText(elapsed);
            update('.orders', r.orders ?? t?.orders);
            update('.paid-count', r.paid);
            // Progress carries three running percentiles. The final report includes every timing.
            if (done && r.latencies?.length === r.total) {
                get('.latency').innerHTML = latencySummary(r.latencies);
            } else {
                for (const [i,p] of percentiles.entries()) {
                    const ms = r.latency?.['p'+p];
                    if (r.sent && Number.isFinite(ms)) get(`.latency .fact:nth-child(${i+1}) b`).textContent = ms.toFixed(2)+' ms';
                }
            }
            [r.ms, r.weekly_ms, r.elapsed_ms].forEach((ms,i) => {
                if (Number.isFinite(ms)) get(`.times .fact:nth-child(${i+1}) b`).textContent = clockText(ms);
            });
            const coverage = get('.coverage');
            coverage.classList.toggle('ok', r.overlap === true);
            coverage.classList.toggle('warn', r.overlap === false);
            coverage.textContent = r.overlap === true ? 'Coverage confirmed · All 10,000 payments finished during weekly billing.' :
                r.overlap === false ? 'Incomplete coverage · Billing did not span the payment window.' :
                r.state === 'running' ? 'Checking payment overlap with weekly billing…' : 'Payment overlap unconfirmed.';
            example('top-up','Top-up request',r.examples?.['top-up']);
            example('charge','Charge request',r.examples?.charge);
            example('slowest','Slowest request',r.sample);
            if (r.state === 'running') return;
            if (r.billing) get('.results .trace').insertAdjacentHTML('beforeend',
                `<details class="execution command"><summary>Weekly command · ${clockText(r.weekly_ms)}</summary>
                 <pre>php artisan invoices:generate --if-due --json</pre>
                 <pre>${esc(JSON.stringify(r.billing,null,2))}</pre></details>`);
            get('.reconciliation').innerHTML = `<h3>PostgreSQL · <span class="${verified ? 'pass' : 'warn'}">
                ${verified ? 'Verified and reconciled' : done ? 'Verification failed' : 'Partial run · unverified'}</span></h3>`;
            if (done && t) get('.reconciliation').insertAdjacentHTML('beforeend', `<div class="facts">
                ${metric('Receipts',count(t.receipts))}${metric('Payment entries',count(t.entries))}${metric('Balance',eur(t.balance))}
                ${metric('Orders',count(t.orders))}${metric('Invoices',count(t.invoices))}${metric('Collected',eur(t.collected))}</div>`);
        };
    }

    return async function openLiveLoad() {
        let size = 100;
        modal('High load · Live PostgreSQL', `<div id="live-load">
            <fieldset disabled>
                <button id="weekly-load" data-kind="weekly">${glyph('monday',24)}<span>Weekly billing · 10,000 payments
                    <small>150,000 clients · 6,000,000 orders · 4 concurrent HTTP streams</small></span>${icons.next}</button>
                <p class="weekly-note"><b>${stacks[pageStack].name}</b> · Run 5,000 top-ups and 5,000 charges during weekly billing. This fixed run uses a separate PostgreSQL instance with persistent disk storage. Allow several minutes and extra disk space. You can stop early.</p>
                <p class="lead quick"><b>Payment scenarios</b> · 4 HTTP workers. Two extra workers start for the run and stop afterwards. Each run has its own 100 wallets at €100 each. Your playground stays unchanged.</p>
                <div class="line"><b>HTTP requests</b><div class="sizes" role="group" aria-label="Request count">
                ${[100,1000,10000].map(n => `<button data-size="${n}" aria-pressed="${n === size}">${count(n)}</button>`).join('')}</div></div>
                ${Object.entries(modes).map(([kind,[title,text]]) => `<button class="pick" data-kind="${kind}">
                    ${chip(['load'])}<span><b>${title}</b><small>${text}</small></span></button>`).join('')}
            </fieldset>
            ${whyLinks({weeklyload:'Why 10,000 payments?',workers:'Why four HTTP workers?',dispatch:'Why run on the server?',timing:'What counts as latency?'})}
            ${pageStack === 'optimized' ? whyLinks({'tpe-priority':'Why adjust billing during payments?','tpe-storage':'What happens at commit?'}) : ''}
            <div class="run" hidden>
                <div class="line"><span>${chip(['load'])}<b role="status"></b></span><button class="stop">Stop after batch</button></div>
                <progress aria-label="Requests completed"></progress>
                <div class="label elapsed"></div>
                <div class="results"></div>
                <p class="warn" role="alert"></p>
                <button id="weekly-back" hidden>Back to scenarios</button>
            </div></div>`);
        const panel = $('#live-load'), dialog = $('#dialog');
        const get = selector => panel.querySelector(selector);
        const choices = get('fieldset'), stop = get('.stop'), progress = get('progress'), status = get('[role=status]');
        const back = get('#weekly-back'), warning = get('[role=alert]');
        back.onclick = () => {
            panel.classList.remove('weekly');
            choices.hidden = false;
            get('.run').hidden = back.hidden = true;
            get('.results').textContent = '';
            get('#weekly-load').focus();
        };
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
            const weekly = kind === 'weekly';
            stop.textContent = weekly ? 'Stop run' : 'Stop after batch';
            panel.classList.toggle('weekly', weekly);
            choices.hidden = weekly;
            choices.disabled = true;
            get('.run').hidden = stop.hidden = stop.disabled = false;
            get('.elapsed').textContent = get('.results').textContent = warning.textContent = '';
            progress.max = weekly ? 10000 : size;
            progress.value = 0;
            status.textContent = 'Preparing a private warehouse…';
            const showWeekly = weekly && weeklyView(get);
            if (weekly) { dialog.scrollTop = 0; stop.focus({preventScroll:true}); }
            const started = performance.now();
            let session, cancellation, report;
            const cancel = () => {
                stop.disabled = true;
                status.textContent = weekly ? 'Stopping and removing the private database…' : 'Stopping after this batch…';
                if (!session || cancellation) return;
                cancellation = rpc('cancel', {}, session).then(reply => {
                    if (!reply.ok) throw new Error();
                }).catch(() => { warning.textContent = 'Cancellation could not be confirmed.'; });
            };
            stop.onclick = cancel;
            dialog.addEventListener('close', cancel);
            try {
                ({session} = await rpc('start', weekly ? {mode:'weekly'} : {mode:'server-load', kind, count:size}));
                if (!session) throw new Error('Could not start the load test.');
                if (stop.disabled || !dialog.open || !panel.isConnected) cancel();
                // The worker dispatches payments independently. Polling only observes its progress.
                for (;;) {
                    report = await rpc('progress', {}, session);
                    if (report.total !== progress.max || !Number.isInteger(report.sent) || report.sent < progress.value || report.sent > progress.max)
                        throw new Error('Unexpected progress from the load test.');
                    progress.value = report.sent;
                    if (weekly) showWeekly(report, performance.now()-started);
                    else {
                        if (!stop.disabled) status.textContent = report.queued ? 'Waiting for load workers…' :
                            modes[kind][0]+' · '+count(report.sent)+' / '+count(size);
                        get('.elapsed').textContent = 'Active server '+clockText(report.ms)+' · Server loop '+clockText(report.elapsed_ms)
                            +' · Browser elapsed '+clockText(performance.now()-started);
                    }
                    if (report.state === 'failed') throw new Error(report.error || 'The server stopped the run. Check the demo logs.');
                    if (report.state !== 'running') break;
                    await new Promise(resolve => setTimeout(resolve, 350));
                }
                if (weekly) return;
                const {state, sent, totals, latencies:samples, sample:slowest} = report;
                const done = state === 'complete';
                if ((done ? sent !== size : state !== 'stopped') || !Array.isArray(samples) || samples.length !== sent || (sent && !totals))
                    throw new Error('Incomplete payment timings. Run the scenario again.');
                status.textContent = modes[kind][0]+' · '+(done ? 'Complete' : 'Stopped')+' · '+many(sent, 'request');
                if (!sent) return;
                const verified = done && totals.verified;
                get('.results').innerHTML = `
                    <h3>HTTP latency · nearest rank</h3>
                    <p class="label">${report.worker_counts.length} HTTP workers · Requests per worker ${report.worker_counts.map(count).join(' / ')}</p>
                    <div class="facts latency">${latencySummary(samples)}</div>
                    <p class="label">Each sample times one private HTTP request to Laravel. Active server time covers dispatch. The server loop includes checks. Browser elapsed includes database setup and the final progress check.</p>
                    <h3>PostgreSQL · <span class="${verified ? 'pass' : 'warn'}">${verified ? 'Verified and reconciled' : done ? 'Verification failed' : 'Partial run · unverified'}</span></h3>
                    <div class="facts">${metric('Receipts',count(totals.receipts))}${metric('Wallet entries',count(totals.entries))}${metric('Balance','€'+totals.balance)}</div>
                    ${slowest ? `<div class="trace"><details class="execution"><summary>Slowest request · ${slowest.ms.toFixed(2)} ms</summary>${renderTrace.operation(slowest)}</details></div>` : ''}`;
            } catch (e) {
                // Losing the progress response does not imply the server stopped.
                // Ask the original controller to cancel once. Never resubmit a payment.
                if (session && (!report || report.state === 'running')) cancel();
                status.textContent = 'Run interrupted · unverified';
                warning.textContent = e.message;
            } finally {
                stop.hidden = true;
                dialog.removeEventListener('close', cancel);
                if (session) {
                    await cancellation;
                    try { await rpc('stop', {}, session); }
                    catch { warning.textContent += ' Session cleanup could not be confirmed.'; }
                }
                choices.disabled = false;
                back.hidden = !weekly;
            }
        }
    };
})();
