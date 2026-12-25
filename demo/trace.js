// Live playground only. Reuse the comparison made by showDb() for this history step.
const renderTrace = (() => {
    const style = document.createElement('style');
    style.textContent = `
        #backend{width:100%;margin:var(--gap) auto 0;flex:none}
        #inspect{width:100%;min-height:36px;padding:7px 12px;gap:10px;border:1px solid #b6d2cf;background:white;font-size:13px;color:var(--teal)}
        #inspect:hover{background:#e8f4f1}
        #inspect .operation{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;text-align:left;color:var(--ink);font:13px var(--mono)}
        #inspect .metrics,.trace small{font-weight:500;color:var(--dim);font-size:12px}
        .trace-code{font:600 12px var(--mono);color:var(--teal);background:var(--soft);border-radius:4px;padding:3px 6px;white-space:nowrap}
        .trace-code.bad{color:#953d1b;background:#ffede1}
        .trace{overflow-wrap:anywhere}
        .trace article{border:1px solid var(--line);border-radius:8px;margin:12px 0;overflow:hidden}
        .trace .op{display:flex;align-items:center;gap:8px;background:#eff5f6;padding:10px;font:600 13px var(--mono)}
        .trace .op b{flex:1}
        .trace time{font:12px var(--mono);white-space:nowrap;color:var(--dim)}
        .trace .op+div{padding:4px 10px 8px}
        .trace ol{list-style:none;padding:0 0 0 13px;margin:6px;border-left:2px solid #bfd9d7}
        .trace li{position:relative;font-size:13px}
        .trace li::before{content:'';position:absolute;left:-18px;top:12px;width:8px;height:8px;border-radius:50%;background:#42847a;box-shadow:0 0 0 2px white}
        .trace li time{float:right;margin-left:10px}
        #inside .trace summary,.trace .edge{padding:6px 4px}
        .trace .execution{margin-top:12px}
        #inside .execution > summary{font-size:13px;font-weight:700;color:var(--ink);padding:9px 4px}
        .trace .edge{font-weight:650;color:var(--teal)}
        .trace .edge.warn{color:#a44925}
        #inside .trace pre{margin:2px 0 8px;font-size:12px;max-height:34vh;overflow:auto}
        .trace .delta{display:grid;grid-template-columns:34% 1fr;gap:6px 10px;border-top:1px solid var(--line);padding:7px 0;font-size:13px}
        .trace code{font:12px/1.5 var(--mono);color:var(--blue)}
        @media(max-width:759px){
            #inspect{flex-wrap:wrap;justify-content:start;gap:5px 8px}
            #inspect .operation{display:none}
            #inspect .metrics{order:1;width:100%;text-align:left}
            #inspect svg:last-child{margin-left:auto}
            .trace .delta{grid-template-columns:1fr}
            .trace .op{flex-wrap:wrap}
            .trace .op b{flex-basis:100%}
        }`;
    document.head.append(style);
    const bar = document.createElement('div');
    bar.id = 'backend';
    bar.className = 'wrap';
    bar.hidden = true;
    bar.innerHTML = '<button id="inspect" aria-haspopup="dialog"></button>';
    $('#db').before(bar);
    const inspect = $('#inspect');
    const timing = ms => Number.isFinite(ms) ? `<time>${ms.toFixed(2)} ms</time>` : '';

    function status({status}) {
        if (!Number.isInteger(status)) return '';
        const http = status >= 100;
        const failed = http ? status >= 400 : status !== 0;
        return `<span class="trace-code${failed ? ' bad' : ''}">${http ? 'HTTP' : 'Exit'} ${status}</span>`;
    }

    function operation(op) {
        const events = op.events.map(({label, sql, ms}) => {
            const title = timing(ms) + esc(label);
            if (sql) return `<li><details><summary>${title}</summary>${pre(sql)}</details></li>`;
            const warn = /rollback|roll back|failure|error|abort/i.test(label);
            return `<li class="edge${warn ? ' warn' : ''}">${title}</li>`;
        }).join('');
        const request = op.request ? `<details open><summary>Request</summary>${pre(op.request)}</details>` : '';
        const response = op.body ? `<details open><summary>${op.status >= 100 ? 'Response' : 'Output'}</summary>${pre(op.body)}</details>` : '';
        const sql = op.events.reduce((sum,e) => sum+(e.sql ? e.ms : 0), 0);
        const breakdown = Number.isFinite(op.kernel_ms)
            ? `<small>HTTP round trip ${timing(op.ms)} · Laravel after boot ${timing(op.kernel_ms)} · Logged SQL ${timing(sql)}</small>` : '';
        return `<article><div class="op"><b>${esc(op.label)}</b>${status(op)}${timing(op.ms)}</div>
            <div>${breakdown}${request}${events ? '<ol>'+events+'</ol>' : ''}${response}</div></article>`;
    }

    // Compare the scheduler's checkpoint separately. The five visible tables already have counts.
    function checkpoints(s) {
        const old = new Map((s.dbBefore.billing_runs ?? []).map(r => [r.due_at, r]));
        return (s.dbAfter.billing_runs ?? []).filter(r =>
            JSON.stringify(r.pending) !== JSON.stringify(old.get(r.due_at)?.pending)
        ).map(r => ['billing_runs', old.get(r.due_at), r]);
    }

    function value(field, v) {
        if (field === 'paid_at') return v ? 'paid' : 'open';
        if (v === null) return '—';
        if (field.endsWith('_cents')) return euro(v);
        return Array.isArray(v) ? JSON.stringify(v) : v;
    }

    function delta(table, before, after) {
        const row = after ?? before;
        const id = row.due_at ?? (row.id ? '#'+row.id : key(row));
        const fields = Object.keys(row).filter(k =>
            !['id','key','due_at','created_at','issued_at','response_body'].includes(k)
            && (!before || !after || before[k] !== after[k])
        );
        const values = fields.map(k => {
            const name = k === 'paid_at' ? 'status' : k.replace(/_cents$/, '').replaceAll('_', ' ');
            const from = before && after ? esc(value(k, before[k]))+' → ' : '';
            return esc(name)+' <b>'+from+esc(value(k, row[k]))+'</b>';
        });
        const change = !before ? '+' : !after ? '−' : 'Δ';
        return `<div class="delta"><code>${change} ${esc(table)} ${esc(id)}</code><span>${values.join(' · ')}</span></div>`;
    }

    // Only build the detailed comparison on demand. A large import can change many rows.
    function changes(runs) {
        let html = runs.map(pair => delta(...pair)).join('');
        for (const t of tables) {
            const {added, updated, gone, before} = news[t];
            const total = added + updated + gone;
            if (!total) continue;
            let shown = 0;
            for (const [i, row] of db[t].entries()) {
                const old = before(row, i);
                if (old && Object.keys(row).every(k => old[k] === row[k])) continue;
                html += delta(t, old, row);
                if (++shown === 6) break;
            }
            if (gone) {
                for (const row of baseline[t]) {
                    if (shown >= 6) break;
                    if (spot(db[t], key(row)) < 0) {
                        html += delta(t, row, null);
                        shown++;
                    }
                }
            }
            if (total > shown) html += `<small>${count(total - shown)} more in ${esc(t)}</small>`;
        }
        return html;
    }

    function renderTrace(s) {
        bar.hidden = !s || !playing() || closed || !!error;
        if (bar.hidden) {
            inspect.onclick = null;
            return;
        }
        const trace = s.trace ?? [];
        const setup = s.sign[0] === 'start';
        const runs = checkpoints(s);
        const total = tables.reduce((n, t) => n + news[t].added + news[t].updated + news[t].gone, runs.length);
        const summary = setup ? 'Starting snapshot' : many(total, 'row')+' changed';
        const label = s.sign[0] === 'twice' ? 'Two concurrent charges' : trace[0]?.label ?? 'Demo control';
        const codes = trace.slice(0, 2).map(status).join('');
        const history = latest() ? '' : 'History · ';
        inspect.innerHTML = `${icons.table} Inspect backend <span class="operation">${esc(label)}</span>
            ${codes}<span class="metrics">${history}${summary} · ${timing(s.ms)}</span>${icons.next}`;
        inspect.onclick = () => {
            if (running) return;
            const lost = s.result?.reply === 'lost on the way';
            const note = lost ? 'Reply loss was simulated. The response below was captured on the server.' :
                !trace.length ? 'No application trace was recorded for this action.' :
                'Expand a query to see the SQL. Timings are measured separately for each operation.';
            const diff = setup ? many(db.clients.length, 'customer')+' and '+many(db.orders.length, 'order')+' in this warehouse.' :
                total > 6 ? `<details><summary>Show row changes</summary>${changes(runs)}</details>` :
                total ? changes(runs) : 'No visible rows changed. No new wallet entry was recorded.';
            modal(history+'Backend · '+summary, `<div class="trace">
                <h3>${esc(label)}</h3>
                <small>Server action ${timing(s.ms)} · Browser round trip ${timing(s.browserMs)} including snapshot</small>
                ${whyLinks({[s.why || 'session']:'Why this result?',timing:'Why do times differ?',inspect:'How is this recorded?'})}
                ${pageStack === 'optimized' ? whyLinks({'tpe-worker':'TPE · Why reuse Laravel workers?'}) : ''}
                <p class="lead">${esc(s.note ?? '')}</p>
                <h3>PostgreSQL · ${summary}</h3>${diff}
                <details class="execution" open>
                    <summary>Execution details</summary>
                    <small>${note} Times overlap. Do not add them together.</small>
                    ${trace.map(operation).join('')}
                </details></div>`);
        };
    }
    renderTrace.operation = operation;
    return renderTrace;
})();
