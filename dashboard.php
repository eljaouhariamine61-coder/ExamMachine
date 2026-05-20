<?php
/**
 * EventHub Pro - dashboard.php
 * Tableau de bord temps reel reserve aux organisateurs.
 */

declare(strict_types=1);

session_start();

if (($_SESSION['user_role'] ?? null) !== 'organizer') {
    http_response_code(403);
    ?>
    <!doctype html>
    <html lang="fr">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Acces refuse - EventHub Pro</title>
        <style>
            body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f1f5f9;color:#0f172a;font-family:Arial,sans-serif}
            .box{width:min(520px,92vw);background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:28px;box-shadow:0 20px 50px rgba(15,23,42,.12)}
            h1{margin:0 0 10px;font-size:24px}
            p{margin:0;color:#475569;line-height:1.6}
        </style>
    </head>
    <body>
        <main class="box">
            <h1>Acces reserve aux organisateurs</h1>
            <p>Connectez-vous avec un compte organisateur pour consulter le dashboard temps reel.</p>
        </main>
    </body>
    </html>
    <?php
    exit;
}
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dashboard organisateur - EventHub Pro</title>
    <style>
        :root{--navy:#0f1f3d;--blue:#2563eb;--amber:#f59e0b;--green:#16a34a;--red:#dc2626;--slate:#64748b}
        *{box-sizing:border-box}
        body{margin:0;background:#f1f5f9;color:#0f172a;font-family:Arial,sans-serif}
        header{background:var(--navy);color:#fff;padding:22px 28px}
        .wrap{max-width:1180px;margin:0 auto}
        .top{display:flex;align-items:center;justify-content:space-between;gap:18px;flex-wrap:wrap}
        h1{margin:0;font-size:26px}
        .muted{color:#64748b}
        header .muted{color:#cbd5e1}
        .status{display:flex;align-items:center;gap:10px;background:rgba(255,255,255,.1);padding:10px 14px;border-radius:999px;font-size:13px}
        .dot{width:9px;height:9px;border-radius:999px;background:#22c55e;box-shadow:0 0 0 5px rgba(34,197,94,.16)}
        main{padding:28px}
        .grid{display:grid;gap:16px}
        .kpis{grid-template-columns:repeat(5,minmax(0,1fr));margin-bottom:22px}
        .card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:18px;box-shadow:0 10px 24px rgba(15,23,42,.05)}
        .label{font-size:11px;text-transform:uppercase;letter-spacing:.08em;font-weight:700;color:#64748b;margin-bottom:10px}
        .value{font-size:32px;font-weight:800;line-height:1;transition:color .25s ease,transform .25s ease}
        .value.bump{color:var(--blue);transform:scale(1.08)}
        .two-col{grid-template-columns:1.1fr .9fr}
        .section-title{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:14px}
        .section-title h2{margin:0;font-size:18px}
        .list{display:grid;gap:10px}
        .row{display:grid;grid-template-columns:1fr auto;gap:14px;align-items:center;padding:12px;border:1px solid #e2e8f0;border-radius:10px;background:#f8fafc}
        .row-title{font-weight:700;font-size:14px;margin-bottom:7px}
        .bar{height:8px;border-radius:999px;background:#e2e8f0;overflow:hidden}
        .fill{height:100%;width:0;border-radius:999px;background:var(--blue);transition:width .5s ease,background .3s ease}
        .pill{font-size:12px;font-weight:800;border-radius:999px;padding:6px 9px;background:#dbeafe;color:#1d4ed8}
        .pill.warn{background:#fef3c7;color:#b45309}
        .pill.full{background:#fee2e2;color:#dc2626}
        .error{display:none;margin-bottom:18px;padding:12px 14px;border-radius:10px;border:1px solid #fecaca;background:#fef2f2;color:#991b1b}
        .chart{display:flex;align-items:end;gap:10px;height:170px;padding:18px 4px 4px;border-bottom:1px solid #cbd5e1}
        .chart-item{flex:1;display:flex;flex-direction:column;align-items:center;gap:7px;height:100%;justify-content:end}
        .chart-bar{width:100%;max-width:34px;min-height:2px;border-radius:7px 7px 0 0;background:var(--blue);transition:height .45s ease}
        .chart-label{font-size:11px;color:#64748b}
        .watch{border-color:#fed7aa;background:#fff7ed}
        #toast-container{position:fixed;right:20px;bottom:20px;display:grid;gap:10px;z-index:10}
        .toast{min-width:280px;max-width:380px;background:#0f1f3d;color:#fff;border-radius:10px;padding:13px 15px;box-shadow:0 14px 34px rgba(15,23,42,.22);animation:slide .22s ease}
        .toast.success{background:var(--green)}
        .toast.error{background:var(--red)}
        .toast.info{background:var(--blue)}
        @keyframes slide{from{transform:translateX(30px);opacity:0}to{transform:none;opacity:1}}
        @media(max-width:900px){.kpis,.two-col{grid-template-columns:1fr}.value{font-size:28px}}
    </style>
</head>
<body>
    <header>
        <div class="wrap top">
            <div>
                <h1>Dashboard organisateur</h1>
                <div class="muted">Mise a jour automatique toutes les 30 secondes</div>
            </div>
            <div class="status"><span class="dot"></span><span id="last-update">En attente...</span></div>
        </div>
    </header>

    <main class="wrap">
        <div id="api-error" class="error"></div>

        <section class="grid kpis">
            <article class="card"><div class="label">Evenements</div><div class="value" id="kpi-events">0</div></article>
            <article class="card"><div class="label">Inscrits</div><div class="value" id="kpi-registered">0</div></article>
            <article class="card"><div class="label">Nouveaux 24h</div><div class="value" id="kpi-new">0</div></article>
            <article class="card"><div class="label">Taux moyen</div><div class="value" id="kpi-fill">0%</div></article>
            <article class="card"><div class="label">Alertes 80%</div><div class="value" id="kpi-alerts">0</div></article>
        </section>

        <section class="grid two-col">
            <article class="card">
                <div class="section-title">
                    <h2>Nombre d'inscrits par evenement</h2>
                    <span class="muted" id="event-count-label">0 evenement</span>
                </div>
                <div class="list" id="per-event"></div>
            </article>

            <div class="grid">
                <article class="card">
                    <div class="section-title"><h2>Top 3 remplissage</h2></div>
                    <div class="list" id="top3"></div>
                </article>

                <article class="card watch">
                    <div class="section-title">
                        <h2>Watchlist capacite</h2>
                        <span class="muted">AJAX creatif</span>
                    </div>
                    <div id="watchlist" class="list"></div>
                </article>
            </div>
        </section>

        <section class="card" style="margin-top:16px">
            <div class="section-title"><h2>Nouveaux inscrits par jour</h2><span class="muted">7 derniers jours</span></div>
            <div class="chart" id="chart"></div>
        </section>
    </main>

    <div id="toast-container"></div>

    <script>
    'use strict';

    const POLL_MS = 30000;
    const RETRY_MS = 10000;
    let pollTimer = null;
    let retryTimer = null;
    let previousFullIds = new Set();
    let hasLoadedOnce = false;

    /*
     * POINT CREATIF AJAX :
     * La "Watchlist capacite" est une zone proactive alimentee par le meme fetch
     * que les KPI. Elle met en avant les evenements >= 80% mais pas encore pleins,
     * afin que l'organisateur voie immediatement ou agir sans ouvrir de rapport.
     */

    function toast(message, type = 'info') {
        const container = document.getElementById('toast-container');
        const node = document.createElement('div');
        node.className = 'toast ' + type;
        node.textContent = message;
        container.appendChild(node);
        setTimeout(() => {
            node.style.opacity = '0';
            node.style.transform = 'translateX(30px)';
            node.style.transition = 'all .25s ease';
            setTimeout(() => node.remove(), 260);
        }, 4200);
    }

    function animateValue(id, nextValue, suffix = '') {
        const el = document.getElementById(id);
        const current = parseInt(el.textContent, 10) || 0;
        const target = Number(nextValue) || 0;
        const diff = target - current;
        const steps = 18;
        let step = 0;

        el.classList.add('bump');
        clearTimeout(el._bumpTimer);
        el._bumpTimer = setTimeout(() => el.classList.remove('bump'), 260);

        if (diff === 0) {
            el.textContent = target + suffix;
            return;
        }

        clearInterval(el._counterTimer);
        el._counterTimer = setInterval(() => {
            step += 1;
            el.textContent = Math.round(current + diff * (step / steps)) + suffix;
            if (step >= steps) {
                el.textContent = target + suffix;
                clearInterval(el._counterTimer);
            }
        }, 18);
    }

    function pillClass(fillPct, isFull) {
        if (isFull) return 'pill full';
        if (fillPct >= 80) return 'pill warn';
        return 'pill';
    }

    function renderEventRows(targetId, events) {
        const target = document.getElementById(targetId);
        if (!events.length) {
            target.innerHTML = '<div class="muted">Aucune donnee disponible.</div>';
            return;
        }

        target.innerHTML = events.map(event => {
            const fill = Math.max(0, Math.min(100, Number(event.fill_pct) || 0));
            const color = event.is_full ? '#dc2626' : fill >= 80 ? '#f59e0b' : '#2563eb';
            return `
                <div class="row">
                    <div>
                        <div class="row-title">${escapeHtml(event.title)}</div>
                        <div class="bar"><div class="fill" style="width:${fill}%;background:${color}"></div></div>
                        <div class="muted" style="font-size:12px;margin-top:6px">${event.registered ?? event.reg} / ${event.capacity} inscrits</div>
                    </div>
                    <span class="${pillClass(fill, event.is_full)}">${fill}%</span>
                </div>
            `;
        }).join('');
    }

    function renderChart(days) {
        const chart = document.getElementById('chart');
        const max = Math.max(1, ...days.map(day => Number(day.count) || 0));
        chart.innerHTML = days.map(day => {
            const count = Number(day.count) || 0;
            const height = Math.max(2, Math.round((count / max) * 130));
            const label = new Date(day.day + 'T00:00:00').toLocaleDateString('fr-FR', { day: '2-digit', month: '2-digit' });
            return `
                <div class="chart-item" title="${count} inscription(s)">
                    <div class="muted" style="font-size:11px">${count}</div>
                    <div class="chart-bar" style="height:${height}px"></div>
                    <div class="chart-label">${label}</div>
                </div>
            `;
        }).join('');
    }

    function renderDashboard(data) {
        const summary = data.summary || {};
        animateValue('kpi-events', summary.total_events);
        animateValue('kpi-registered', summary.total_registered);
        animateValue('kpi-new', summary.new_last_24h);
        animateValue('kpi-fill', summary.avg_fill_pct, '%');
        animateValue('kpi-alerts', summary.alert_count);

        const perEvent = data.per_event || [];
        document.getElementById('event-count-label').textContent = perEvent.length + ' evenement(s)';
        renderEventRows('per-event', perEvent);
        renderEventRows('top3', data.top3 || []);
        renderEventRows('watchlist', data.watchlist || []);
        renderChart(data.registrations_by_day || []);

        const currentFullIds = new Set(perEvent.filter(event => event.is_full).map(event => Number(event.id)));
        if (hasLoadedOnce) {
            perEvent.forEach(event => {
                const id = Number(event.id);
                if (event.is_full && !previousFullIds.has(id)) {
                    toast('Complet : ' + event.title, 'info');
                }
            });
        }
        previousFullIds = currentFullIds;
        hasLoadedOnce = true;

        document.getElementById('last-update').textContent =
            'Mis a jour a ' + new Date().toLocaleTimeString('fr-FR');
    }

    function showError(message) {
        const box = document.getElementById('api-error');
        box.textContent = message + ' Nouvelle tentative dans 10 secondes.';
        box.style.display = 'block';
    }

    function clearError() {
        const box = document.getElementById('api-error');
        box.textContent = '';
        box.style.display = 'none';
    }

    async function fetchStats() {
        clearTimeout(retryTimer);

        try {
            const response = await fetch('api/stats.php', {
                headers: { 'Accept': 'application/json' },
                cache: 'no-store',
            });
            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Erreur API');
            }

            clearError();
            renderDashboard(data);
        } catch (error) {
            console.error('[dashboard]', error);
            showError(error.message || 'Erreur de connexion');
            toast('Dashboard indisponible, nouvel essai dans 10s.', 'error');
            clearInterval(pollTimer);
            retryTimer = setTimeout(startPolling, RETRY_MS);
        }
    }

    function startPolling() {
        clearInterval(pollTimer);
        fetchStats();
        pollTimer = setInterval(fetchStats, POLL_MS);
    }

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, char => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;',
        }[char]));
    }

    document.addEventListener('DOMContentLoaded', startPolling);
    </script>
</body>
</html>
