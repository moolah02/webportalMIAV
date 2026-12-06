@extends('layouts.app')
@section('title', 'Report Builder')

@section('content')
<meta name="csrf-token" content="{{ csrf_token() }}">

<style>
/* Report Builder — portal design tokens (miav-shell.css). Class names are
   unchanged because the Alpine component and templates rely on them. */
:root {
    --rb-accent:   var(--mv-accent);
    --rb-accent-h: var(--mv-accent-ink);
    --rb-dim-bg:   var(--mv-surface);
    --rb-dim-fg:   var(--mv-ink-2);
    --rb-dim-bd:   var(--mv-line);
    --rb-mes-bg:   var(--mv-surface);
    --rb-mes-fg:   var(--mv-ink-2);
    --rb-mes-bd:   var(--mv-line);
    --rb-surface:  var(--mv-surface);
    --rb-muted:    var(--mv-surface-2);
    --rb-border:   var(--mv-line);
    --rb-text:     var(--mv-ink);
    --rb-sub:      var(--mv-muted);
    --rb-radius:   10px;
    --rb-shadow:   none;
}

[x-cloak] { display:none !important; }
.rb-page .mv-i, .rb-backdrop .mv-i, .rb-chart-modal .mv-i { width:16px; height:16px; }

/* ─── Page shell ─────────────────────────────────────────────── */
.rb-page {
    display: flex;
    flex-direction: column;
    min-height: calc(100vh - 124px);
}
.rb-page > .rb-topbar,
.rb-page > .rb-strip { flex-shrink: 0; }
/* The results always get a usable height; the page scrolls when the strips above take the rest. */
.rb-page > .rb-body { flex: 1 0 520px; }

/* ─── Toolbar ────────────────────────────────────────────────── */
.rb-topbar {
    display: flex; align-items: center; justify-content: space-between;
    gap: 12px; flex-wrap: wrap; padding: 0 0 14px;
}
.rb-topbar-left { display:flex; align-items:center; gap:12px; min-width:0; }
.rb-topbar-left p { margin:0; font-size:13px; color:var(--rb-sub); }
.rb-topbar-right { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }

/* ─── Filter strip ───────────────────────────────────────────── */
.rb-strip {
    display: flex; align-items: flex-end; gap: 10px;
    padding: 12px 14px; margin: 0 0 12px;
    background: var(--rb-surface); border: 1px solid var(--rb-border); border-radius: var(--rb-radius);
    flex-wrap: wrap;
}
.rb-strip-group { display:flex; flex-direction:column; gap:4px; }
.rb-strip-group label {
    font-size:12px; font-weight:500; color:var(--mv-ink-2);
    display:flex; align-items:center; gap:6px;
}
.rb-strip-select,
.rb-strip-input {
    height: 34px; padding: 0 10px; min-width: 120px;
    border: 1px solid var(--mv-line-strong); border-radius: 8px;
    font: inherit; font-size: 13px; color: var(--rb-text); background: var(--rb-surface);
    cursor: pointer; transition: border-color .15s, box-shadow .15s;
}
.rb-strip-select:focus,
.rb-strip-input:focus { outline: none; border-color: var(--rb-accent); box-shadow: 0 0 0 3px rgba(43,100,168,.15); }
.rb-strip-input[disabled] { background: var(--rb-muted); color: var(--rb-sub); cursor: default; }
.rb-strip-sep { width:1px; height:34px; background:var(--rb-border); margin:0 2px; align-self:flex-end; }
.rb-strip-input[type="date"] { min-width:136px; }
.rb-strip-input[type="number"] { min-width:72px; max-width:84px; font-variant-numeric: tabular-nums; }
.rb-strip-note { font-size:12.5px; color:var(--rb-sub); padding:4px 0; }

/* ─── Main body ──────────────────────────────────────────────── */
.rb-body { display:grid; grid-template-columns:256px minmax(0,1fr); gap:12px; overflow:hidden; min-height:0; }

/* ─── Field panel ────────────────────────────────────────────── */
.rb-fields-panel {
    background: var(--rb-surface); border: 1px solid var(--rb-border); border-radius: var(--rb-radius);
    display: flex; flex-direction: column; overflow: hidden;
}
.rb-fields-head { padding: 12px 12px 10px; border-bottom: 1px solid var(--rb-border); flex-shrink: 0; }
.rb-fields-head h4 { margin:0 0 8px; font-size:13px; font-weight:600; color:var(--rb-text); }
.rb-search-wrap { position:relative; }
.rb-search-wrap .mv-i { position:absolute; left:9px; top:50%; transform:translateY(-50%); width:15px; height:15px; color:var(--rb-sub); pointer-events:none; }
.rb-search {
    width:100%; height:32px; padding:0 10px 0 30px; box-sizing:border-box;
    border:1px solid var(--mv-line-strong); border-radius:8px;
    font:inherit; font-size:13px; color:var(--rb-text); background:var(--rb-surface);
}
.rb-search:focus { outline:none; border-color:var(--rb-accent); box-shadow:0 0 0 3px rgba(43,100,168,.15); }
.rb-fields-body { flex:1; overflow-y:auto; padding:6px 8px 12px; }
.rb-cat-label {
    font-size:11.5px; font-weight:600; color:var(--rb-sub); letter-spacing:.04em;
    padding:12px 6px 4px;
}
.rb-chip {
    display:flex; align-items:center; gap:8px; width:100%;
    padding:5px 8px; margin:0; border:1px solid transparent; border-radius:6px;
    font:inherit; font-size:13px; font-weight:400; color:var(--mv-ink-2);
    cursor:grab; user-select:none; text-align:left; background:none;
}
.rb-chip::before { content:''; width:6px; height:6px; border-radius:2px; flex-shrink:0; background:var(--mv-line-strong); }
.rb-chip:active { cursor:grabbing; }
.rb-chip:hover { background:var(--rb-muted); color:var(--rb-text); border-color:var(--rb-border); }
.rb-chip-dim::before { background:#9AA6B4; }
.rb-chip-mes::before { background:var(--rb-accent); }
.rb-legend {
    display:flex; align-items:center; gap:12px; padding:8px 12px;
    border-top:1px solid var(--rb-border); flex-shrink:0; font-size:12px;
}
.rb-legend > span { display:flex; align-items:center; gap:5px; color:var(--rb-sub); }
.rb-dot { width:7px; height:7px; border-radius:2px; display:inline-block; }
.rb-dot-dim { background:#9AA6B4; }
.rb-dot-mes { background:var(--rb-accent); }
.rb-link-btn { margin-left:auto; background:none; border:none; padding:0; cursor:pointer; font:inherit; font-size:12px; color:var(--mv-accent-ink); }
.rb-link-btn:hover { text-decoration:underline; }

/* ─── Right panel ────────────────────────────────────────────── */
.rb-right { display:flex; flex-direction:column; gap:12px; overflow:hidden; min-height:0; }

/* ─── Columns bar ────────────────────────────────────────────── */
.rb-columns-bar { background:var(--rb-surface); border:1px solid var(--rb-border); border-radius:var(--rb-radius); flex-shrink:0; overflow:hidden; }
.rb-columns-head { display:flex; align-items:center; justify-content:space-between; gap:12px; padding:10px 14px; border-bottom:1px solid var(--rb-border); }
.rb-columns-head-left { display:flex; align-items:center; gap:8px; font-size:13px; font-weight:600; color:var(--rb-text); }
.rb-col-count {
    background:var(--mv-accent-soft); color:var(--mv-accent-ink);
    font-size:12px; font-weight:600; padding:0 7px; border-radius:6px; font-variant-numeric:tabular-nums;
}
.rb-columns-body { padding:10px 12px; min-height:50px; }
.rb-dropzone {
    min-height:44px; padding:8px; border:1px dashed var(--mv-line-strong); border-radius:8px;
    background:var(--rb-muted); display:flex; flex-wrap:wrap; gap:6px; align-items:center;
    transition:border-color .15s, background .15s;
}
.rb-dropzone.over { border-color:var(--rb-accent); background:var(--mv-accent-soft); }
.rb-dz-empty { width:100%; display:flex; align-items:center; justify-content:space-between; gap:16px; padding:6px 6px; flex-wrap:wrap; }
.rb-dz-empty-title { font-size:13.5px; font-weight:600; color:var(--rb-text); }
.rb-dz-empty-sub { font-size:12.5px; color:var(--rb-sub); margin-top:2px; }
.rb-pill {
    display:inline-flex; align-items:center; gap:6px; padding:3px 6px 3px 10px;
    border-radius:6px; font-size:12.5px; font-weight:500;
    background:var(--rb-surface); color:var(--rb-text); border:1px solid var(--mv-line-strong);
}
.rb-pill-dim { border-left:3px solid #9AA6B4; }
.rb-pill-mes { border-left:3px solid var(--rb-accent); }
.rb-pill select {
    border:1px solid var(--rb-border); border-radius:4px; background:var(--rb-muted);
    font:inherit; font-size:11.5px; color:var(--mv-ink-2); cursor:pointer; outline:none; padding:0 2px;
}
.rb-pill-x {
    width:20px; height:20px; display:grid; place-items:center; border-radius:4px;
    background:none; border:none; cursor:pointer; font-size:15px; line-height:1; padding:0; color:var(--rb-sub);
}
.rb-pill-x:hover { background:var(--mv-crit-soft); color:var(--mv-crit); }
.rb-agg-hint { display:inline-flex; align-items:center; gap:5px; font-size:12px; color:var(--rb-sub); }
.rb-agg-hint .mv-i { width:14px; height:14px; }

/* ─── Results ────────────────────────────────────────────────── */
.rb-results {
    flex:1; background:var(--rb-surface); border:1px solid var(--rb-border); border-radius:var(--rb-radius);
    display:flex; flex-direction:column; overflow:hidden; min-height:0;
}
.rb-results-head { display:flex; align-items:center; justify-content:space-between; gap:12px; padding:10px 14px; border-bottom:1px solid var(--rb-border); flex-shrink:0; }
.rb-results-title { font-size:13px; font-weight:600; color:var(--rb-text); display:flex; align-items:center; gap:8px; }
.rb-results-meta { font-size:12.5px; color:var(--rb-sub); font-variant-numeric:tabular-nums; }
.rb-row-badge {
    background:var(--mv-good-soft); color:var(--mv-good);
    font-size:12px; font-weight:500; padding:1px 8px; border-radius:6px; font-variant-numeric:tabular-nums;
}
.rb-results-body { flex:1; overflow:auto; min-height:0; }
.rb-results-empty {
    flex:1; display:flex; align-items:center; justify-content:center; flex-direction:column; gap:6px;
    color:var(--rb-sub); padding:48px 20px; text-align:center;
}
.rb-results-empty-icon { width:40px; height:40px; border-radius:10px; display:grid; place-items:center; background:var(--rb-muted); border:1px solid var(--rb-border); color:var(--rb-sub); margin-bottom:6px; }
.rb-results-empty-icon .mv-i { width:20px; height:20px; }
.rb-results-empty-title { font-size:14px; font-weight:600; color:var(--rb-text); margin:0; }
.rb-results-empty-sub { font-size:13px; margin:0; color:var(--rb-sub); }

/* ─── Table ──────────────────────────────────────────────────── */
.rb-table { width:100%; border-collapse:collapse; font-size:13px; font-variant-numeric:tabular-nums; }
.rb-table thead { position:sticky; top:0; z-index:2; }
.rb-table th {
    padding:9px 14px; background:var(--rb-muted); border-bottom:1px solid var(--rb-border);
    text-align:left; font-size:12px; font-weight:600; color:var(--rb-sub); white-space:nowrap;
}
.rb-table td { padding:9px 14px; border-bottom:1px solid var(--rb-border); color:var(--mv-ink-2); font-size:13px; }
.rb-table tbody tr:hover td { background:var(--rb-muted); }

/* ─── Buttons ────────────────────────────────────────────────── */
.rb-btn {
    display:inline-flex; align-items:center; gap:7px; height:34px; padding:0 14px;
    border-radius:8px; border:1px solid transparent;
    font:inherit; font-size:13px; font-weight:500; cursor:pointer; white-space:nowrap; line-height:1;
    text-decoration:none; transition:background .15s, border-color .15s;
}
.rb-btn:disabled { opacity:.45; cursor:not-allowed; }
.rb-btn-primary  { background:var(--rb-accent); color:#fff; border-color:var(--rb-accent); }
.rb-btn-primary:hover:not(:disabled)  { background:var(--rb-accent-h); border-color:var(--rb-accent-h); color:#fff; }
.rb-btn-run { padding:0 16px; font-weight:600; }
.rb-btn-run:disabled { opacity:1; background:var(--mv-accent-soft); border-color:#C9D9EE; color:var(--mv-accent-ink); }
.rb-btn-export   { background:var(--rb-surface); color:var(--rb-text); border-color:var(--mv-line-strong); }
.rb-btn-export:hover:not(:disabled)   { background:var(--rb-muted); }
.rb-btn-outline, .rb-btn-secondary { background:var(--rb-surface); color:var(--rb-text); border-color:var(--mv-line-strong); }
.rb-btn-outline:hover:not(:disabled), .rb-btn-secondary:hover:not(:disabled) { background:var(--rb-muted); }
.rb-btn-ghost    { background:transparent; color:var(--rb-sub); border-color:transparent; }
.rb-btn-ghost:hover:not(:disabled)    { background:var(--rb-muted); color:var(--rb-text); }
.rb-btn-danger   { background:var(--rb-surface); color:var(--mv-crit); border-color:#EBC3C3; }
.rb-btn-danger:hover:not(:disabled)   { background:var(--mv-crit-soft); }
.rb-btn-sm { height:30px; padding:0 10px; font-size:12.5px; }
.rb-btn-icon { width:30px; padding:0; justify-content:center; }
.rb-caret { width:14px !important; height:14px !important; margin-left:-2px; }

/* x-show removes inline display, so the label layout lives in a class */
.rb-run-label { display:inline-flex; align-items:center; gap:7px; }
.rb-fields-head .rb-search { padding-left:30px !important; }
.rb-link-btn { white-space:nowrap; }
.rb-strip-select { max-width:240px; }

/* ─── Spinner ────────────────────────────────────────────────── */
.rb-spinner {
    width:28px; height:28px; border:3px solid var(--rb-border); border-top-color:var(--rb-accent);
    border-radius:50%; animation:rb-spin .7s linear infinite; margin:0 auto 10px;
}
@keyframes rb-spin { to { transform:rotate(360deg); } }

/* ─── Alerts ─────────────────────────────────────────────────── */
.rb-alert { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:10px 14px; border-radius:8px; font-size:13.5px; margin-bottom:12px; border:1px solid transparent; }
.rb-alert-err { background:var(--mv-crit-soft); border-color:#F2CACA; color:var(--mv-crit); }
.rb-alert-ok  { background:var(--mv-good-soft); border-color:#C6E6D2; color:var(--mv-good); }
.rb-alert button { background:none; border:none; cursor:pointer; font-size:18px; line-height:1; opacity:.7; color:inherit; padding:0 2px; }
.rb-alert button:hover { opacity:1; }

/* ─── Dropdown menu ──────────────────────────────────────────── */
.rb-menu {
    position:absolute; right:0; top:calc(100% + 6px); z-index:99; min-width:180px; padding:6px;
    background:var(--rb-surface); border:1px solid var(--rb-border); border-radius:10px;
    box-shadow:0 12px 32px rgba(22,32,44,.12);
}
.rb-menu button {
    display:flex; align-items:center; gap:10px; width:100%; padding:8px 10px; border-radius:6px;
    border:none; background:none; font:inherit; font-size:13.5px; color:var(--mv-ink-2); cursor:pointer; text-align:left;
}
.rb-menu button .mv-i { color:var(--rb-sub); }
.rb-menu button:hover { background:var(--rb-muted); color:var(--rb-text); }

/* ─── Modal ──────────────────────────────────────────────────── */
.rb-backdrop {
    position:fixed; inset:0; background:rgba(22,32,44,.45);
    display:flex; align-items:center; justify-content:center; z-index:1100;
}
.rb-modal, .rb-modal-lg {
    background:var(--rb-surface); border:1px solid var(--rb-border); border-radius:12px;
    box-shadow:0 20px 48px rgba(22,32,44,.18); padding:20px 22px; width:460px; max-width:92vw;
}
.rb-modal-lg { width:640px; max-height:85vh; display:flex; flex-direction:column; overflow:hidden; }
.rb-modal h3, .rb-modal-lg h3 { margin:0 0 16px; font-size:15px; font-weight:600; color:var(--rb-text); }
.rb-label { font-size:12.5px; font-weight:500; color:var(--mv-ink-2); margin-bottom:5px; display:block; }
.rb-input {
    width:100%; padding:8px 11px; box-sizing:border-box;
    border:1px solid var(--mv-line-strong); border-radius:8px;
    font:inherit; font-size:13.5px; color:var(--rb-text);
}
.rb-input:focus { outline:none; border-color:var(--rb-accent); box-shadow:0 0 0 3px rgba(43,100,168,.15); }
.rb-modal-foot { display:flex; justify-content:flex-end; gap:8px; }
.rb-section-label { font-size:12px; font-weight:600; color:var(--rb-sub); letter-spacing:.04em; margin-bottom:10px; position:sticky; top:0; background:var(--rb-surface); padding-bottom:4px; }

/* ─── Template card ──────────────────────────────────────────── */
.rb-tpl { border:1px solid var(--rb-border); border-radius:8px; padding:12px 14px; cursor:pointer; margin-bottom:8px; }
.rb-tpl:hover { border-color:var(--mv-line-strong); background:var(--rb-muted); }
.rb-tpl-name { font-size:13.5px; font-weight:600; color:var(--rb-text); }
.rb-tpl-desc { font-size:12.5px; color:var(--rb-sub); margin-top:3px; }
.rb-tpl-meta { font-size:12px; color:var(--rb-sub); margin-top:5px; }
.rb-badge-global { background:var(--mv-good-soft); color:var(--mv-good); border-radius:5px; font-size:11px; font-weight:500; padding:1px 6px; }

/* ─── Confirm dialog ─────────────────────────────────────────── */
.rb-confirm { max-width:400px; }
.rb-confirm-head { display:flex; align-items:center; gap:10px; margin-bottom:10px; }
.rb-confirm-head h3 { margin:0 !important; }
.rb-confirm-icon { width:32px; height:32px; border-radius:8px; display:grid; place-items:center; background:var(--mv-warn-soft); color:var(--mv-warn); flex-shrink:0; }
.rb-confirm p { font-size:13.5px; color:var(--mv-ink-2); margin:0 0 18px; line-height:1.55; }

/* ─── Chart panel (overlay) ──────────────────────────────────── */
.rb-chart-modal {
    position:fixed; inset:24px; z-index:1100;
    background:var(--rb-surface); border:1px solid var(--rb-border); border-radius:12px;
    box-shadow:0 0 0 100vmax rgba(22,32,44,.45), 0 20px 48px rgba(22,32,44,.18);
    display:flex; flex-direction:column; overflow:hidden;
}
.rb-chart-modal-head {
    display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap;
    padding:12px 16px; border-bottom:1px solid var(--rb-border); flex-shrink:0;
}
.rb-chart-modal-title { font-size:14px; font-weight:600; color:var(--rb-text); display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.rb-chart-modal-title .rb-results-meta { font-weight:400; }
.rb-chart-mode {
    display:none; font-size:12px; font-weight:500; background:var(--mv-warn-soft); color:var(--mv-warn);
    border-radius:5px; padding:1px 7px;
}
.rb-chart-controls { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.rb-chart-controls-label { font-size:12px; color:var(--rb-sub); }
.rb-chart-hint { width:100%; font-size:12px; color:var(--mv-warn); }
.rb-chart-modal-body { flex:1; min-height:0; padding:20px 28px; position:relative; display:flex; align-items:center; justify-content:center; }
.rb-chart-modal-body canvas { max-width:100%; max-height:100%; }
.rb-chart-select {
    height:30px; padding:0 8px; max-width:180px; cursor:pointer;
    border:1px solid var(--mv-line-strong); border-radius:7px;
    font:inherit; font-size:12.5px; color:var(--rb-text); background:var(--rb-surface);
}
.rb-chart-type-group { display:flex; align-items:center; gap:2px; background:var(--rb-muted); border:1px solid var(--rb-border); border-radius:8px; padding:2px; }
.rb-btn-export-chart {
    display:inline-flex; align-items:center; gap:6px; height:30px; padding:0 12px;
    font:inherit; font-size:12.5px; font-weight:500; cursor:pointer; white-space:nowrap;
    border:1px solid var(--mv-line-strong); border-radius:7px; background:var(--rb-surface); color:var(--rb-text);
}
.rb-btn-export-chart:hover { background:var(--rb-muted); }
.rb-chart-type-btn {
    padding:4px 11px; border:none; background:none; border-radius:6px; cursor:pointer;
    font:inherit; font-size:12.5px; font-weight:500; color:var(--rb-sub);
}
.rb-chart-type-btn:hover { color:var(--rb-text); }
.rb-chart-type-active { background:var(--rb-surface) !important; color:var(--mv-accent-ink) !important; box-shadow:0 0 0 1px var(--rb-border); }
.rb-btn-chart-on { background:var(--mv-accent-soft) !important; color:var(--mv-accent-ink) !important; border-color:#C9D9EE !important; }

/* ─── Preset list ────────────────────────────────────────────── */
.rb-preset-grid { display:grid; grid-template-columns:1fr 1fr; gap:10px; padding:2px 0 4px; }
@media (max-width: 540px) { .rb-preset-grid { grid-template-columns:1fr; } }
.rb-preset-card {
    display:grid; grid-template-columns:32px minmax(0,1fr); gap:4px 12px; align-items:start;
    border:1px solid var(--rb-border); border-radius:10px; padding:12px 14px; cursor:pointer;
    background:var(--rb-surface); text-align:left; font:inherit;
}
.rb-preset-card:hover { border-color:var(--mv-line-strong); background:var(--rb-muted); }
.rb-preset-card:focus-visible { outline:2px solid var(--rb-accent); outline-offset:2px; }
.rb-preset-icon { grid-row:span 3; width:32px; height:32px; border-radius:8px; display:grid; place-items:center; background:var(--mv-accent-soft); color:var(--mv-accent-ink); }
.rb-preset-name { font-size:13.5px; font-weight:600; color:var(--rb-text); }
.rb-preset-desc { font-size:12.5px; color:var(--rb-sub); line-height:1.45; }
.rb-preset-cols { margin-top:6px; display:flex; flex-wrap:wrap; gap:4px; }
.rb-preset-col-tag { font-size:11.5px; background:var(--rb-muted); color:var(--mv-ink-2); border:1px solid var(--rb-border); border-radius:5px; padding:0 6px; }

/* ─── Having (aggregate filter) rows ─────────────────────────── */
.rb-having-head { width:100%; display:flex; align-items:center; gap:10px; }
.rb-having-head label { font-size:13px !important; font-weight:600 !important; color:var(--rb-text) !important; }
.rb-having-row { display:flex; gap:6px; align-items:center; flex-direction:row !important; }
.rb-having-paren { color:var(--rb-sub); }

/* ─── Row count + active filters under the results title ─────── */
.rb-results-head { flex-wrap:wrap; }
.rb-row-badge.is-partial { background:var(--mv-warn-soft); color:var(--mv-warn); }
.rb-results-notes { width:100%; display:flex; flex-direction:column; gap:6px; }
.rb-limit-note { display:flex; align-items:center; gap:8px; flex-wrap:wrap; font-size:12.5px; color:var(--mv-warn); }
.rb-smart-note { font-size:12.5px; color:var(--rb-sub); padding:8px 10px; background:var(--rb-muted); border:1px solid var(--rb-border); border-radius:8px; }
.rb-limit-note .mv-i { width:14px; height:14px; }
.rb-filter-summary { display:flex; align-items:center; gap:6px; flex-wrap:wrap; font-size:12.5px; color:var(--rb-sub); }
.rb-fs-chip { display:inline-flex; align-items:center; gap:4px; padding:1px 4px 1px 8px; border:1px solid var(--rb-border); border-radius:6px; background:var(--rb-muted); color:var(--rb-text); }
.rb-fs-chip button { border:0; background:transparent; color:var(--rb-sub); cursor:pointer; font-size:14px; line-height:1; padding:0 3px; border-radius:4px; }
.rb-fs-chip button:hover { color:var(--mv-crit); background:var(--mv-crit-soft); }
.rb-link-btn { border:0; background:transparent; padding:0; font:inherit; font-size:12.5px; font-weight:500; color:var(--mv-accent-ink); cursor:pointer; }
.rb-link-btn:hover { text-decoration:underline; }
.rb-strip-select:disabled { opacity:.55; cursor:not-allowed; }

@media (max-width: 1100px) { .rb-body { grid-template-columns:200px minmax(0,1fr); } }
</style>

<div x-data="reportBuilder()" x-cloak>

    {{-- Alerts --}}
    <template x-if="errorMessage">
        <div class="rb-alert rb-alert-err" x-transition>
            <span x-text="errorMessage"></span>
            <a x-show="signedOut" href="{{ route('login') }}" target="_blank" rel="noopener"
               class="rb-link-btn">Sign in</a>
            <button @click="errorMessage=''" aria-label="Dismiss">&times;</button>
        </div>
    </template>
    <template x-if="successMessage">
        <div class="rb-alert rb-alert-ok" x-transition>
            <span x-text="successMessage"></span>
            <button @click="successMessage=''" aria-label="Dismiss">&times;</button>
        </div>
    </template>

    <div class="rb-page">

        {{-- ═══════════════════════════════════════════════
             TOOLBAR
        ════════════════════════════════════════════════ --}}
        <div class="rb-topbar">
            <div class="rb-topbar-left">
                <p>Pick a data source, add columns, apply filters — then run your report.</p>
            </div>
            <div class="rb-topbar-right">

                <span :title="(fields.length === 0 && !smartKind) ? 'Add at least one column from the left panel first' : 'Run your report'">
                <button @click="runReport()" :disabled="loading || (fields.length === 0 && !smartKind)" class="rb-btn rb-btn-primary rb-btn-run">
                    <span x-show="!loading" class="rb-run-label"><svg class="mv-i" aria-hidden="true"><use href="#i-play"/></svg>Run Report</span>
                    <span x-show="loading" class="rb-run-label">
                        <span style="width:13px;height:13px;border:2px solid rgba(31,79,135,.25);border-top-color:currentColor;border-radius:50%;animation:rb-spin .7s linear infinite;display:inline-block;"></span>
                        Running…
                    </span>
                </button>
                </span>

                <div style="position:relative;" x-data="{ open:false }">
                    <button @click="open=!open"
                            :disabled="!reportData || reportData.length===0"
                            class="rb-btn rb-btn-export">
                        <svg class="mv-i" aria-hidden="true"><use href="#i-download"/></svg>Export<svg class="mv-i rb-caret" aria-hidden="true"><use href="#i-chevron-down"/></svg>
                    </button>
                    <div x-show="open" @click.outside="open=false" x-transition class="rb-menu">
                        <button @click="exportReport('csv');open=false">
                            <svg class="mv-i" aria-hidden="true"><use href="#i-table"/></svg> Download CSV
                        </button>
                        <button @click="exportReport('xlsx');open=false">
                            <svg class="mv-i" aria-hidden="true"><use href="#i-table"/></svg> Download Excel
                        </button>
                        <button @click="exportReport('pdf');open=false">
                            <svg class="mv-i" aria-hidden="true"><use href="#i-file"/></svg> Download PDF
                        </button>
                    </div>
                </div>

                <button @click="toggleChart()"
                        :disabled="!reportData || reportData.length===0"
                        :class="{ 'rb-btn-chart-on': showChart }"
                        class="rb-btn rb-btn-outline"
                        :title="showChart ? 'Hide chart' : 'Show chart'">
                    <svg class="mv-i" aria-hidden="true"><use href="#i-chart"/></svg>Chart
                </button>

                @if($canRunSql)
                <button @click="showSqlModal=true" class="rb-btn rb-btn-outline">
                    <svg class="mv-i" aria-hidden="true"><use href="#i-database"/></svg>SQL Query
                </button>
                @endif

                <button @click="openTemplateModal()" class="rb-btn rb-btn-outline">
                    <svg class="mv-i" aria-hidden="true"><use href="#i-layers"/></svg>Templates
                </button>

                <a href="{{ route('reports.history') }}" class="rb-btn rb-btn-outline">
                    <svg class="mv-i" aria-hidden="true"><use href="#i-history"/></svg>History
                </a>

                <button x-show="fields.length > 0" @click="clearAll()" class="rb-btn rb-btn-danger">
                    <svg class="mv-i" aria-hidden="true"><use href="#i-trash"/></svg>Clear
                </button>

            </div>
        </div>

        {{-- ═══════════════════════════════════════════════
             FILTER STRIP
        ════════════════════════════════════════════════ --}}
        <div class="rb-strip">

            <div class="rb-strip-group">
                <label>Data Source</label>
                <select class="rb-strip-select" x-model="config.baseTable" @change="onDataSourceChange()" :disabled="!!smartKind" style="min-width:160px;">
                    <template x-for="(t,tn) in availableFields" :key="tn">
                        <option :value="tn" x-text="t.label"></option>
                    </template>
                </select>
            </div>

            <div class="rb-strip-sep"></div>

            <div class="rb-strip-group">
                <label>Region</label>
                <select class="rb-strip-select" x-model="config.regionId"
                        :disabled="!regionMode() || !Object.keys(regionOptions()).length"
                        :title="regionHint()">
                    <option value="" x-text="regionMode() && !Object.keys(regionOptions()).length ? 'No regions recorded' : 'All Regions'"></option>
                    <template x-for="(name,id) in regionOptions()" :key="id">
                        <option :value="id" x-text="name"></option>
                    </template>
                </select>
            </div>

            <div class="rb-strip-group">
                <label>Client</label>
                <select class="rb-strip-select" x-model="config.clientId" :disabled="!clientColumn()"
                        :title="clientColumn() ? '' : 'This data source is not linked to a single client'">
                    <option value="">All Clients</option>
                    <template x-for="(name,id) in availableFilters.clients" :key="id">
                        <option :value="id" x-text="name"></option>
                    </template>
                </select>
            </div>

            <div class="rb-strip-group">
                <label>Terminals</label>
                <select class="rb-strip-select" x-model="config.terminalSource" :disabled="!terminalSourceApplies() || smartKind === 'coverage'"
                        :title="terminalSourceApplies() ? 'Terminals found on site by technicians are extra work — they were not on the original list' : 'This data source is not about terminals'">
                    <option value="">All terminals</option>
                    <option value="office">Original list only</option>
                    <option value="field_discovery">Discovered on site (extra work)</option>
                </select>
            </div>

            <div class="rb-strip-group">
                <label>Visited</label>
                <select class="rb-strip-select" x-model="config.visitState" :disabled="!visitStateApplies() || !!smartKind"
                        :title="visitStateApplies() ? 'Whether a technician has ever recorded a visit to the terminal' : 'This filter only applies to a POS Terminals report'">
                    <option value="">Visited or not</option>
                    <option value="never">Never visited</option>
                    <option value="visited">Visited at least once</option>
                </select>
            </div>

            <div class="rb-strip-sep"></div>

            <div class="rb-strip-group">
                <label>Date Column</label>
                <select class="rb-strip-select" x-model="config.dateColumn" :disabled="!!smartKind" :title="smartKind ? 'Ready-made reports use the visit date' : ''" style="min-width:160px;">
                    <option value="">No date filter</option>
                    <optgroup label="In this report">
                        <template x-for="o in dateColumnOptions().inReport" :key="o.value">
                            <option :value="o.value" x-text="o.label"></option>
                        </template>
                    </optgroup>
                    <optgroup label="Other tables (only rows that have one)">
                        <template x-for="o in dateColumnOptions().other" :key="o.value">
                            <option :value="o.value" x-text="o.label"></option>
                        </template>
                    </optgroup>
                </select>
            </div>

            <div class="rb-strip-group">
                <label>From</label>
                <input type="date" class="rb-strip-input" x-model="config.dateFrom" :disabled="!config.dateColumn">
            </div>

            <div class="rb-strip-group">
                <label>To</label>
                <input type="date" class="rb-strip-input" x-model="config.dateTo" :disabled="!config.dateColumn">
            </div>

            <div class="rb-strip-sep"></div>

            <div class="rb-strip-group">
                <label>Rows</label>
                <input type="number" class="rb-strip-input" x-model.number="config.limit" min="1" max="10000" :disabled="!!smartKind" style="text-align:center;">
            </div>

            <div class="rb-strip-group">
                <label>Order</label>
                <select class="rb-strip-select" x-model="config.sort" :disabled="hasAggregates() || !!smartKind"
                        :title="hasAggregates() ? 'Grouped reports are not sorted' : ''">
                    <option value="activity">Newest added or edited first</option>
                    <option value="date_desc" :disabled="!config.dateColumn">Date column, newest first</option>
                    <option value="date_asc" :disabled="!config.dateColumn">Date column, oldest first</option>
                </select>
            </div>

        </div>

        {{-- Filters on any field --}}
        <div class="rb-strip" x-show="!smartKind" style="gap:8px; align-items:flex-start;">
            <div class="rb-having-head">
                <label>Filters</label>
                <span x-show="filters.length === 0" class="rb-strip-note" style="padding:0;">Narrow the report by any field, for example Terminal Model is a particular model.</span>
                <button type="button" class="rb-btn rb-btn-secondary rb-btn-sm" style="margin-left:auto;" @click="addFilter()">
                    <svg class="mv-i" aria-hidden="true"><use href="#i-plus"/></svg> Add filter
                </button>
            </div>
            <template x-for="(flt, idx) in filters" :key="idx">
                <div class="rb-strip-group rb-having-row">
                    <select class="rb-strip-select" x-model="flt.field" @change="onFilterFieldChange(flt)" style="min-width:200px;">
                        <option value="">Choose a field…</option>
                        <template x-for="(table, tn) in availableFields" :key="tn">
                            <optgroup :label="table.label">
                                <template x-for="f in table.fields.filter(x => !x.hidden)" :key="f.expression">
                                    <option :value="f.expression" x-text="f.label"></option>
                                </template>
                            </optgroup>
                        </template>
                    </select>
                    <select class="rb-strip-select" x-model="flt.op" :disabled="!flt.field" style="min-width:130px;">
                        <template x-for="o in filterOps(flt.field)" :key="o[0]">
                            <option :value="o[0]" x-text="o[1]"></option>
                        </template>
                    </select>
                    <input x-show="filterNeedsValue(flt)" :type="filterInputType(flt.field)" class="rb-strip-input"
                           x-model="flt.value" :disabled="!flt.field" placeholder="value" style="width:160px;"
                           @keydown.enter="runReport()">
                    <button type="button" class="rb-btn rb-btn-danger rb-btn-sm rb-btn-icon" title="Remove filter"
                            @click="filters.splice(idx, 1)">&times;</button>
                </div>
            </template>
        </div>

        {{-- ═══════════════════════════════════════════════
             HAVING FILTER STRIP (shown when aggregates used)
        ════════════════════════════════════════════════ --}}
        <div class="rb-strip" x-show="hasAggregates()" x-cloak style="gap:8px; align-items:flex-start;">
            <div class="rb-having-head">
                <label>Aggregate Filters (HAVING)</label>
                <button type="button" class="rb-btn rb-btn-secondary rb-btn-sm" style="margin-left:auto;"
                    @click="having.push({ fn:'COUNT', column:'*', operator:'>', value:'' })"><svg class="mv-i" aria-hidden="true"><use href="#i-plus"/></svg> Add Filter</button>
            </div>
            <template x-for="(h, idx) in having" :key="idx">
                <div class="rb-strip-group rb-having-row">
                    <select class="rb-strip-select" x-model="h.fn">
                        <template x-for="fn in havingFunctions" :key="fn">
                            <option :value="fn" x-text="fn"></option>
                        </template>
                    </select>
                    <span class="rb-having-paren">(</span>
                    <select class="rb-strip-select" x-model="h.column">
                        <option value="*">* (all)</option>
                        <template x-for="f in fields" :key="f.expression">
                            <option :value="f.expression" x-text="f.label"></option>
                        </template>
                    </select>
                    <span class="rb-having-paren">)</span>
                    <select class="rb-strip-select" x-model="h.operator" style="min-width:64px;width:64px;">
                        <template x-for="op in havingOperators" :key="op">
                            <option :value="op" x-text="op"></option>
                        </template>
                    </select>
                    <input type="number" class="rb-strip-input" x-model="h.value" placeholder="value" style="width:84px;">
                    <button type="button" class="rb-btn rb-btn-danger rb-btn-sm rb-btn-icon" title="Remove filter"
                        @click="having.splice(idx, 1)">&times;</button>
                </div>
            </template>
            <div x-show="having.length === 0" class="rb-strip-note">
                No aggregate filters. Click "Add Filter" to filter by aggregate values (e.g. COUNT() &gt; 5).
            </div>
        </div>

        {{-- ═══════════════════════════════════════════════
             MAIN BODY
        ════════════════════════════════════════════════ --}}
        <div class="rb-body">

            {{-- ─── LEFT: Field browser ─────────────────── --}}
            <div class="rb-fields-panel">
                <div class="rb-fields-head">
                    <h4>Report Fields</h4>
                    <div class="rb-search-wrap">
                        <svg class="mv-i" aria-hidden="true"><use href="#i-search"/></svg>
                        <input type="text" class="rb-search" x-model="fieldSearch" placeholder="Search fields…" aria-label="Search fields">
                    </div>
                </div>
                <div class="rb-fields-body">
                    <div x-show="!fieldSearch || 'number of records count total'.includes(fieldSearch.toLowerCase())">
                        <div class="rb-cat-label">Counts</div>
                        <button class="rb-chip rb-chip-mes"
                                draggable="true"
                                @dragstart="startDrag($event, countField)"
                                @click="addField(countField)"
                                title="Counts the rows in the report. Add it with a field such as Terminal Model to count per value."
                                x-text="countField.label">
                        </button>
                    </div>
                    <template x-for="(table, tableName) in availableFields" :key="tableName">
                        <div x-show="tableVisible(table)">
                            <div class="rb-cat-label" x-text="table.label"></div>
                            <template x-for="field in table.fields.filter(f => fieldVisible(f))" :key="field.expression">
                                <button class="rb-chip"
                                        :class="field.category==='measures' ? 'rb-chip-mes' : 'rb-chip-dim'"
                                        draggable="true"
                                        @dragstart="startDrag($event, field)"
                                        @click="addField(field)"
                                        :title="field.description || 'Click or drag to add to report'"
                                        x-text="field.label">
                                </button>
                            </template>
                        </div>
                    </template>
                </div>
                <div class="rb-legend">
                    <span><span class="rb-dot rb-dot-dim"></span> Text</span>
                    <span><span class="rb-dot rb-dot-mes"></span> Number</span>
                    <button type="button" class="rb-link-btn"
                        @click="showHiddenFields = !showHiddenFields"
                        x-text="showHiddenFields ? 'Hide technical fields' : 'Show technical fields'">
                    </button>
                </div>
            </div>

            {{-- ─── RIGHT ───────────────────────────────── --}}
            <div class="rb-right">

                {{-- Columns bar --}}
                <div class="rb-columns-bar">
                    <div class="rb-columns-head">
                        <div class="rb-columns-head-left">
                            Report Columns
                            <span x-show="fields.length > 0" class="rb-col-count" x-text="fields.length"></span>
                        </div>
                        <span x-show="hasAggregates()" class="rb-agg-hint"><svg class="mv-i" aria-hidden="true"><use href="#i-info"/></svg> Non-aggregated fields will be grouped</span>
                    </div>
                    <div class="rb-columns-body">
                        <div class="rb-smart-note" x-show="smartKind" x-cloak>
                            Ready-made report: the columns are fixed. Choose a client, region, terminals or dates above, then press Run Report. Click any field on the left to build your own report instead.
                        </div>
                        <div class="rb-dropzone" x-show="!smartKind"
                             :class="{ over: draggingOver }"
                             @dragover.prevent="draggingOver=true"
                             @dragleave="draggingOver=false"
                             @drop="onDrop($event)">

                            <div x-show="fields.length===0" class="rb-dz-empty">
                                <div>
                                    <div class="rb-dz-empty-title">No columns selected yet</div>
                                    <div class="rb-dz-empty-sub">Not sure where to start? Pick a preset — it fills in the columns for you. Or click any field on the left to add it. To count things (for example terminals per model), add Number of records and the field to count by.</div>
                                </div>
                                <button type="button" @click="showTemplateModal=true" class="rb-btn rb-btn-primary rb-btn-sm">
                                    <svg class="mv-i" aria-hidden="true"><use href="#i-zap"/></svg> Choose a Preset
                                </button>
                            </div>

                            <template x-for="(field, i) in fields" :key="i">
                                <div class="rb-pill" :class="field.category==='measures' ? 'rb-pill-mes' : 'rb-pill-dim'">
                                    <span x-text="field.label"></span>
                                    <template x-if="field.expression !== '*' && field.category==='measures'">
                                        <select x-model="field.aggregate" class="rb-pill select">
                                            <option value="">Raw</option>
                                            <option value="COUNT">COUNT</option>
                                            <option value="SUM">SUM</option>
                                            <option value="AVG">AVG</option>
                                            <option value="MIN">MIN</option>
                                            <option value="MAX">MAX</option>
                                        </select>
                                    </template>
                                    <template x-if="field.expression !== '*' && field.category!=='measures'">
                                        <select x-model="field.aggregate" class="rb-pill select" title="Show each value, or count how many rows have it">
                                            <option value="">Show</option>
                                            <option value="COUNT">COUNT</option>
                                        </select>
                                    </template>
                                    <button class="rb-pill-x" @click="removeField(i)" title="Remove column">&times;</button>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>

                {{-- Chart overlay --}}
                <div class="rb-chart-modal" x-show="showChart && reportData && reportData.length > 0"
                     x-transition:enter="transition ease-out duration-150"
                     @keydown.escape.window="showChart=false;destroyChart()"
                     style="display:none;">
                    <div class="rb-chart-modal-head">
                        <div class="rb-chart-modal-title">Chart Visualisation
                            <span x-show="reportData" class="rb-results-meta"
                                  x-text="reportData ? reportData.length + ' rows' : ''"></span>
                            <span id="rb-chart-mode-badge" class="rb-chart-mode">COUNT MODE — no numeric column selected</span>
                        </div>
                        <div class="rb-chart-controls">
                            <div class="rb-chart-controls" x-show="reportColumns.length > 0">
                                <span class="rb-chart-controls-label">Label</span>
                                <select x-model="chartLabelCol" @change="renderChart()" class="rb-chart-select" title="Label / X-axis column">
                                    <template x-for="col in reportColumns" :key="col">
                                        <option :value="col" x-text="col"></option>
                                    </template>
                                </select>
                                <svg class="mv-i" aria-hidden="true" style="color:var(--rb-sub);"><use href="#i-arrow-right"/></svg>
                                <span class="rb-chart-controls-label">Value</span>
                                <select x-model="chartValueCol" @change="renderChart()" class="rb-chart-select" title="Value / Y-axis column">
                                    <option value="__count__">Count rows</option>
                                    <template x-for="col in chartNumCols" :key="col">
                                        <option :value="col" x-text="col"></option>
                                    </template>
                                </select>
                            </div>
                            <div class="rb-chart-type-group">
                                <button @click="chartType='bar';renderChart()"      :class="{'rb-chart-type-active':chartType==='bar'}"      class="rb-chart-type-btn">Bar</button>
                                <button @click="chartType='h-bar';renderChart()"    :class="{'rb-chart-type-active':chartType==='h-bar'}"    class="rb-chart-type-btn">H-Bar</button>
                                <button @click="chartType='line';renderChart()"     :class="{'rb-chart-type-active':chartType==='line'}"     class="rb-chart-type-btn">Line</button>
                                <button @click="chartType='area';renderChart()"     :class="{'rb-chart-type-active':chartType==='area'}"     class="rb-chart-type-btn">Area</button>
                                <button @click="chartType='pie';renderChart()"      :class="{'rb-chart-type-active':chartType==='pie'}"      class="rb-chart-type-btn">Pie</button>
                                <button @click="chartType='doughnut';renderChart()" :class="{'rb-chart-type-active':chartType==='doughnut'}" class="rb-chart-type-btn">Ring</button>
                            </div>
                            <button @click="exportChart()" class="rb-btn-export-chart" title="Download chart as PNG"><svg class="mv-i" aria-hidden="true"><use href="#i-download"/></svg> Export PNG</button>
                            <button @click="showChart=false;destroyChart()" class="rb-btn rb-btn-outline rb-btn-sm">
                                <svg class="mv-i" aria-hidden="true"><use href="#i-x"/></svg> Close
                            </button>
                            <div x-show="chartHint" class="rb-chart-hint" x-text="chartHint"></div>
                        </div>
                    </div>
                    <div class="rb-chart-modal-body">
                        <canvas id="rb-chart-canvas"></canvas>
                    </div>
                </div>

                {{-- Results --}}
                <div class="rb-results">
                    <div class="rb-results-head">
                        <div class="rb-results-title">
                            Results
                            <span x-show="reportData && reportData.length > 0"
                                  class="rb-row-badge" :class="{ 'is-partial': isPartial() }"
                                  x-text="rowBadgeText()">
                            </span>
                        </div>
                        <span x-show="reportData && reportData.length > 0"
                              class="rb-results-meta"
                              x-text="(smartKind ? reportColumns.length : fields.length) + ' column' + ((smartKind ? reportColumns.length : fields.length)===1?'':'s')">
                        </span>
                        <div class="rb-results-notes" x-show="reportData" x-cloak>
                            <div class="rb-filter-summary" x-show="smartKind && smartNote">
                                <span x-text="smartNote"></span>
                            </div>
                            <div class="rb-limit-note" x-show="isPartial()">
                                <svg class="mv-i" aria-hidden="true"><use href="#i-alert-triangle"/></svg>
                                <span x-text="'Showing the first ' + reportData?.length + ' of ' + reportTotal + ' rows. Exports include all rows.'"></span>
                                <button type="button" class="rb-link-btn" @click="showAllRows()"
                                        x-text="reportTotal > 10000 ? 'Show 10,000' : 'Show all ' + reportTotal"></button>
                            </div>
                            <div class="rb-filter-summary">
                                <span x-text="activeFilters().length ? 'Filtered by:' : 'No filters: every record is included.'"></span>
                                <template x-for="f in activeFilters()" :key="f.key">
                                    <span class="rb-fs-chip">
                                        <span x-text="f.text"></span>
                                        <button type="button" @click="clearFilter(f.key)" :aria-label="'Remove filter: ' + f.text" title="Remove this filter">&times;</button>
                                    </span>
                                </template>
                                <button type="button" class="rb-link-btn" x-show="activeFilters().length > 1" @click="clearAllFilters()">Clear all</button>
                            </div>
                        </div>
                    </div>

                    {{-- Idle --}}
                    <div x-show="!reportData && !loading" class="rb-results-empty">
                        <div class="rb-results-empty-icon"><svg class="mv-i" aria-hidden="true"><use href="#i-table"/></svg></div>
                        <p class="rb-results-empty-title">Your report will appear here</p>
                        <p class="rb-results-empty-sub">Add columns from the left panel, set filters above, then hit <strong>Run Report</strong></p>
                    </div>

                    {{-- Loading --}}
                    <div x-show="loading" class="rb-results-empty">
                        <div class="rb-spinner"></div>
                        <p class="rb-results-empty-title">Fetching data…</p>
                        <p class="rb-results-empty-sub">Hang tight</p>
                    </div>

                    {{-- No rows --}}
                    <div x-show="reportData && reportData.length===0 && !loading" class="rb-results-empty">
                        <div class="rb-results-empty-icon"><svg class="mv-i" aria-hidden="true"><use href="#i-search"/></svg></div>
                        <p class="rb-results-empty-title">No results found</p>
                        <p class="rb-results-empty-sub">Try broadening your filters or choosing a different data source</p>
                    </div>

                    {{-- Table --}}
                    <div x-show="reportData && reportData.length > 0" class="rb-results-body">
                        <table class="rb-table">
                            <thead>
                                <tr>
                                    <template x-for="col in reportColumns" :key="col">
                                        <th x-text="col"></th>
                                    </template>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="(row,i) in reportData" :key="i">
                                    <tr>
                                        <template x-for="col in reportColumns" :key="col">
                                            <td x-text="row[col] ?? '—'"></td>
                                        </template>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>

                </div>{{-- /rb-results --}}
            </div>{{-- /rb-right --}}
        </div>{{-- /rb-body --}}
    </div>{{-- /rb-page --}}

    {{-- ══════════════════ MODALS ══════════════════ --}}

    {{-- Save template --}}
    <div x-show="showSaveModal" x-transition class="rb-backdrop" @click.self="showSaveModal=false">
        <div class="rb-modal">
            <h3>Save as Template</h3>
            <div style="margin-bottom:12px;">
                <label class="rb-label">Name *</label>
                <input type="text" x-model="saveForm.name" class="rb-input"
                       placeholder="e.g. Monthly Terminal Report"
                       @keydown.enter="saveTemplate()">
            </div>
            <div style="margin-bottom:14px;">
                <label class="rb-label">Description</label>
                <textarea x-model="saveForm.description" rows="2" class="rb-input" style="resize:vertical;height:64px;"></textarea>
            </div>
            @if($canMakeGlobal)
            <div style="margin-bottom:18px;">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:13.5px;color:var(--rb-text);">
                    <input type="checkbox" x-model="saveForm.isGlobal"> Make visible to all users
                </label>
            </div>
            @endif
            <div class="rb-modal-foot">
                <button @click="showSaveModal=false" class="rb-btn rb-btn-outline">Cancel</button>
                <button @click="saveTemplate()" :disabled="!saveForm.name" class="rb-btn rb-btn-primary">Save Template</button>
            </div>
        </div>
    </div>

    {{-- Load template (includes built-in presets at top) --}}
    <div x-show="showTemplateModal" x-transition class="rb-backdrop" @click.self="showTemplateModal=false">
        <div class="rb-modal-lg">
            <h3>Templates</h3>

            {{-- ── Ready-made reports ── --}}
            <div style="margin-bottom:16px;">
                <div class="rb-section-label">Ready-made reports</div>
                <div class="rb-preset-grid">
                    <template x-for="t in smartTemplates" :key="t.kind">
                        <button class="rb-preset-card" @click="applySmart(t)">
                            <div class="rb-preset-icon"><svg class="mv-i" aria-hidden="true"><use href="#i-chart"/></svg></div>
                            <div class="rb-preset-name" x-text="t.name"></div>
                            <div class="rb-preset-desc" x-text="t.desc"></div>
                        </button>
                    </template>
                </div>
            </div>

            {{-- ── Built-in Presets ── --}}
            <div style="margin-bottom:16px;min-height:0;max-height:60vh;overflow-y:auto;">
                <div class="rb-section-label">Built-in Presets</div>
                <div class="rb-preset-grid">
                    <template x-for="preset in presets" :key="preset.id">
                        <button class="rb-preset-card" @click="applyPreset(preset)">
                            <div class="rb-preset-icon"><svg class="mv-i" aria-hidden="true"><use href="#i-table"/></svg></div>
                            <div class="rb-preset-name" x-text="preset.name"></div>
                            <div class="rb-preset-desc" x-text="preset.desc"></div>
                            <div class="rb-preset-cols">
                                <template x-for="col in preset.fields" :key="col.expression">
                                    <span class="rb-preset-col-tag" x-text="col.label"></span>
                                </template>
                            </div>
                        </button>
                    </template>
                </div>
            </div>

            <div class="rb-modal-foot" style="flex-shrink:0;padding-top:12px;border-top:1px solid var(--rb-border);">
                <button @click="showTemplateModal=false" class="rb-btn rb-btn-outline">Close</button>
            </div>
        </div>
    </div>

    {{-- Advanced SQL query --}}
    @if($canRunSql)
    <div x-show="showSqlModal" x-transition class="rb-backdrop" @click.self="showSqlModal=false">
        <div class="rb-modal-lg" style="width:760px;max-height:85vh;">
            <div class="rb-modal-head">
                <h3>Advanced SQL Query</h3>
                <button type="button" @click="showSqlModal=false" class="rb-modal-close" aria-label="Close">&times;</button>
            </div>
            <p style="font-size:12px;color:var(--rb-sub);margin:0 0 10px;">
                Read-only SELECT queries only. Use the reporting tables: POS terminals, clients, regions, visits, technician visits, visit terminals, tickets, assignments, and projects.
            </p>
            <textarea x-model="sqlQuery" class="rb-input" rows="12" spellcheck="false"
                      style="height:230px;resize:vertical;font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:13px;line-height:1.55;"
                      placeholder="SELECT technician_visits.terminal_condition, COUNT(*) AS issue_count&#10;FROM technician_visits&#10;WHERE technician_visits.issues_found IS NOT NULL&#10;GROUP BY technician_visits.terminal_condition&#10;ORDER BY issue_count DESC"></textarea>
            <div class="rb-modal-foot">
                <button @click="showSqlModal=false" class="rb-btn rb-btn-outline">Cancel</button>
                <button @click="runSqlQuery()" :disabled="loading || !sqlQuery.trim()" class="rb-btn rb-btn-primary">
                    <span x-show="!loading">Run SQL Query</span>
                    <span x-show="loading">Running...</span>
                </button>
            </div>
        </div>
    </div>
    @endif

    {{-- Data source confirm --}}
    <div x-show="showSourceConfirm" x-transition class="rb-backdrop">
        <div class="rb-modal rb-confirm">
            <div class="rb-confirm-head">
                <div class="rb-confirm-icon"><svg class="mv-i" aria-hidden="true"><use href="#i-alert-triangle"/></svg></div>
                <h3>Change Data Source?</h3>
            </div>
            <p>Switching data sources will clear your current column selection. This can't be undone.</p>
            <div class="rb-modal-foot">
                <button @click="cancelDataSourceChange()" class="rb-btn rb-btn-outline">Cancel</button>
                <button @click="confirmDataSourceChange()" class="rb-btn rb-btn-danger">Yes, Switch It</button>
            </div>
        </div>
    </div>

</div>

@push('scripts')
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/3.9.1/chart.min.js"></script>
<script defer src="https://unpkg.com/alpinejs@3.x.x/dist/cdn.min.js"></script>
<script>
document.addEventListener('alpine:init', () => {
  Alpine.data('reportBuilder', () => ({

    availableFields:    @json($fields),
    availableFilters:   @json($filters),
    canManageTemplates: @json($canManageTemplates),

    loading:            false,
    templatesLoading:   false,
    fieldSearch:        '',
    showHiddenFields:   false,
    draggingOver:       false,
    errorMessage:       '',
    successMessage:     '',
    showSaveModal:      false,
    showTemplateModal:  false,
    showSqlModal:       false,
    showSourceConfirm:  false,
    pendingBaseTable:   '',
    availableTemplates: [],

    fields: [],
    filters: [], // { field, op, value } rows that narrow the report by any field
    countField: { label: 'Number of records', expression: '*', category: 'measures', aggregate: 'COUNT', type: 'numeric' },
    sqlQuery: '',
    smartKind: '', // a ready-made report: fixed columns, the strip above supplies the filters
    smartNote: '',
    smartTemplates: [
      { kind: 'coverage', name: 'Coverage Summary',    desc: 'Terminals expected, discovered and visited, with the coverage percentage.' },
      { kind: 'outcome',  name: 'Device Outcome',      desc: 'Working, Not Working, Not Found and Denied Access, one count each.' },
      { kind: 'active',   name: 'Active and Inactive', desc: 'Active, Inactive, Not Found and Denied Access, one count each.' },
      { kind: 'issues',   name: 'Issues Found',        desc: 'One bar per issue with the count on each, including No issues.' },
      { kind: 'actions',  name: 'Corrective Actions',  desc: 'One bar per action taken, with Not recorded shown too.' },
      { kind: 'attended', name: 'Issues Addressed',    desc: 'How many terminals with an issue were addressed, and the percentage.' },
    ],
    reportTitle: '', // preset/template name, printed on the PDF

    config: {
      baseTable:  'pos_terminals',
      regionId:   '',
      clientId:   '',
      terminalSource: '', // '' | 'office' | 'field_discovery'
      visitState: '',     // '' | 'never' | 'visited'
      dateColumn: '',
      dateFrom:   '',
      dateTo:     '',
      limit:      100,
      sort:       'activity', // 'activity' | 'date_desc' | 'date_asc'
    },

    having: [],
    reportTotal: null, // all matching rows (the preview may show fewer)

    havingOperators: ['=', '!=', '<', '<=', '>', '>='],
    havingFunctions: ['COUNT', 'SUM', 'AVG', 'MIN', 'MAX'],

    saveForm: { name:'', description:'', isGlobal:false },
    reportData:    null,
    reportColumns: [],

    signedOut:       false,      // the last request came back unauthenticated
    lastInteraction: Date.now(), // drives the keep-alive; see init()

    showChart:     false,
    chartType:     'bar',
    chartInstance: null,
    chartLabelCol: '',
    chartValueCol: '',
    chartNumCols:  [],
    chartHint:     '',

    init() {
      // Load a run payload from history page (via Re-run button)
      const runData = sessionStorage.getItem('rb_load_run');
      if (runData) {
        sessionStorage.removeItem('rb_load_run');
        try {
          const p = JSON.parse(runData);
          if (p.base?.table) this.config.baseTable = p.base.table;
          if (p.limit)       this.config.limit      = p.limit;
          if (p.sort)        this.config.sort       = p.sort;
          this.fields = (p.select || []).map(item => ({
            label:      item.aggregate
                          ? item.as.replace(new RegExp('^'+item.aggregate+'\\('), '').replace(/\)$/, '')
                          : item.as,
            expression: item.expr,
            category:   item.aggregate ? 'measures' : 'dimensions',
            aggregate:  item.aggregate || '',
          }));
          const regionCol = this.regionColumn(), clientCol = this.clientColumn();
          const knownOps  = ['=', '!=', '<', '>', '<=', '>=', 'like', 'not like', 'is_empty', 'is_not_empty'];
          (p.where || []).forEach(w => {
            if (w.column === 'pos_terminals.source') this.config.terminalSource = w.value || '';
            else if (w.operator === 'between_dates') {
              this.config.dateColumn = w.column;
              this.config.dateFrom   = w.value?.from || '';
              this.config.dateTo     = w.value?.to   || '';
            }
            else if (w.operator === '=' && w.column === regionCol) this.config.regionId = w.value || '';
            else if (w.operator === '=' && w.column === clientCol) this.config.clientId = w.value || '';
            else if (knownOps.includes(w.operator)) {
              this.filters.push({ field: w.column, op: w.operator, value: String(w.value ?? '').replace(/ 23:59:59$/, '') });
            }
          });
          this.successMessage = 'Report loaded from history \u2014 click Run Report to execute.';
        } catch(e) {}
      } else {
        this.restoreDraft();
      }

      // Keep this tab's CSRF token current while the page is being used.
      //
      // The session itself does not go stale here - the layout polls
      // notifications every 30 seconds, which keeps it alive. The token can
      // still go stale: signing in again in another tab regenerates the
      // session, and this tab is left holding the old token. That is a 419 on
      // the next Run Report, which is what used to read as "Unknown error".
      ['click', 'keydown'].forEach(ev => window.addEventListener(
        ev, () => { this.lastInteraction = Date.now(); }, { passive: true }
      ));
      setInterval(() => {
        if (document.visibilityState !== 'visible') return;
        if (Date.now() - this.lastInteraction > 30 * 60 * 1000) return;
        this.refreshCsrf();
      }, 10 * 60 * 1000);

      // Nothing a person spent time arranging should be lost to a refresh.
      ['fields', 'config', 'having', 'filters', 'reportTitle'].forEach(
        prop => this.$watch(prop, () => this.saveDraft())
      );
    },

    // \u2500\u2500 Surviving a sign-out \u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500
    // The columns, filters and title live only in this tab until the report is
    // run, so a refresh - or signing in again - used to throw the work away.
    DRAFT_KEY: 'rb_draft_v1',

    saveDraft() {
      try {
        localStorage.setItem(this.DRAFT_KEY, JSON.stringify({
          at: Date.now(),
          fields: this.fields,
          config: this.config,
          having: this.having,
          filters: this.filters,
          reportTitle: this.reportTitle,
        }));
      } catch(e) { /* private browsing, or storage full - not worth an alert */ }
    },

    restoreDraft() {
      let d;
      try {
        d = JSON.parse(localStorage.getItem(this.DRAFT_KEY) || 'null');
      } catch(e) { return; }
      if (!d || !Array.isArray(d.fields) || !d.fields.length) return;
      // A week old is someone else's Monday, not an interrupted session.
      if (!d.at || Date.now() - d.at > 7 * 24 * 60 * 60 * 1000) return;
      if (d.config?.baseTable && !this.availableFields[d.config.baseTable]) return;

      this.fields = d.fields;
      if (d.config) this.config = { ...this.config, ...d.config };
      if (Array.isArray(d.having)) this.having = d.having;
      if (Array.isArray(d.filters)) this.filters = d.filters;
      this.reportTitle = d.reportTitle || '';
      this.successMessage = 'Picked up where you left off \u2014 click Run Report.';
    },

    clearDraft() {
      try { localStorage.removeItem(this.DRAFT_KEY); } catch(e) {}
    },

    tableVisible(table) {
      return table.fields.some(f => this.fieldVisible(f));
    },
    fieldVisible(field) {
      // Hide technical FK/PK columns unless user toggled them on
      if (field.hidden && !this.showHiddenFields) return false;
      if (!this.fieldSearch) return true;
      const q = this.fieldSearch.toLowerCase();
      return field.label.toLowerCase().includes(q)
          || (field.description || '').toLowerCase().includes(q);
    },

    addField(field) {
      if (this.smartKind) { this.smartKind = ''; this.smartNote = ''; this.reportData = null; this.reportColumns = []; this.reportTitle = ''; }
      if (this.fields.some(f => f.expression === field.expression)) {
        this.errorMessage = `"${field.label}" is already in the report.`;
        return;
      }
      this.fields.push({ ...field, aggregate: field.aggregate || '' });
      this.errorMessage = '';
    },

    startDrag(event, field) {
      event.dataTransfer.setData('application/json', JSON.stringify(field));
      event.dataTransfer.effectAllowed = 'copy';
    },
    onDrop(event) {
      event.preventDefault();
      this.draggingOver = false;
      try {
        const field = JSON.parse(event.dataTransfer.getData('application/json'));
        this.addField(field);
      } catch(e) {
        this.errorMessage = 'Drop failed: ' + e.message;
      }
    },

    removeField(i) {
      this.fields.splice(i, 1);
      if (!this.fields.length) { this.reportData = null; this.reportColumns = []; }
    },

    onDataSourceChange() {
      if (this.fields.length > 0) {
        this.pendingBaseTable  = this.config.baseTable;
        this.showSourceConfirm = true;
      }
    },
    confirmDataSourceChange() { this.clearAll(); this.showSourceConfirm = false; },
    cancelDataSourceChange() {
      const keys = Object.keys(this.availableFields);
      this.config.baseTable  = keys.find(k => k !== this.config.baseTable) || keys[0];
      this.showSourceConfirm = false;
    },

    clearAll() {
      this.fields = []; this.filters = []; this.having = []; this.reportData = null; this.reportColumns = []; this.reportTitle = '';
      this.smartKind = ''; this.smartNote = '';
      this.errorMessage = ''; this.successMessage = '';
      this.clearDraft();
      this.destroyChart();
    },

    // ── Chart ─────────────────────────────────────────────────────────
    toggleChart() {
      if (!this.reportData || !this.reportData.length) return;
      this.showChart = !this.showChart;
      if (this.showChart) {
        this.chartLabelCol = '';
        this.chartValueCol = '';
        this.renderChart();
      } else {
        this.destroyChart();
      }
    },

    detectChartCols() {
      if (!this.reportData || !this.reportColumns.length) return;
      const sample  = this.reportData.slice(0, 10);
      const numCols = this.reportColumns.filter(col => {
        const vals = sample.map(r => r[col]).filter(v => v !== null && v !== '' && v !== undefined);
        return vals.length > 0 && vals.every(v => !isNaN(parseFloat(v)) && isFinite(v));
      });
      const labelCols = this.reportColumns.filter(col => !numCols.includes(col));
      this.chartNumCols = numCols;

      if (!this.chartLabelCol || !this.reportColumns.includes(this.chartLabelCol)) {
        // Prefer low-cardinality text columns (2–20 unique values) — they make
        // the most useful group-by labels for count charts (Status, Type, Priority…)
        const scored = labelCols.map(col => {
          const unique = new Set(this.reportData.map(r => r[col])).size;
          return { col, unique };
        });
        const best = scored
          .filter(s => s.unique >= 2 && s.unique <= 20)
          .sort((a, b) => a.unique - b.unique)[0];
        this.chartLabelCol = best ? best.col : (labelCols[0] || this.reportColumns[0] || '');
      }

      if (!this.chartValueCol || (this.chartValueCol !== '__count__' && !this.reportColumns.includes(this.chartValueCol)))
        this.chartValueCol = numCols[0] || '__count__';
    },

    destroyChart() {
      if (this.chartInstance) { this.chartInstance.destroy(); this.chartInstance = null; }
    },

    renderChart() {
      if (!this.reportData || !this.reportData.length) return;
      this.detectChartCols();
      this.destroyChart();
      this.$nextTick(() => {
        const canvas = document.getElementById('rb-chart-canvas');
        if (!canvas || !window.Chart) return;

        const isPie  = (this.chartType === 'pie' || this.chartType === 'doughnut');
        const isHBar = (this.chartType === 'h-bar');
        const isArea = (this.chartType === 'area');
        const chartJsType = isHBar ? 'bar' : isArea ? 'line' : this.chartType;
        const pal   = ['#2B64A8','#9AA6B4','#1D7F46','#C28A2C','#5B87BE','#6A7686',
                        '#B83232','#CBD3DD','#1F4F87','#445162','#8FB0D6','#E1E6EC','#16202C'];

        // Detect if value column has real numeric data (explicit __count__ forces count mode)
        const hasNumericValues = this.chartValueCol &&
          this.chartValueCol !== '__count__' &&
          this.chartValueCol !== this.chartLabelCol &&
          this.reportData.some(r => {
            const v = r[this.chartValueCol];
            return v !== null && v !== '' && v !== undefined &&
                   !isNaN(parseFloat(v)) && isFinite(Number(v)) && Number(v) !== 0;
          });

        let labels, values, datasetLabel;
        const PIE_MAX = 12;

        if (hasNumericValues) {
          // ── Numeric mode: plot value column directly ──────────────────
          datasetLabel = this.chartValueCol;
          if (isPie) {
            const allRows = this.reportData.map(r => ({
              label: String(r[this.chartLabelCol] ?? '—'),
              value: Number(r[this.chartValueCol] ?? 0),
            })).sort((a, b) => b.value - a.value);
            if (allRows.length > PIE_MAX) {
              const top    = allRows.slice(0, PIE_MAX);
              const others = allRows.slice(PIE_MAX).reduce((s, r) => s + r.value, 0);
              labels = [...top.map(r => r.label), 'Others'];
              values = [...top.map(r => r.value), others];
            } else {
              labels = allRows.map(r => r.label);
              values = allRows.map(r => r.value);
            }
          } else {
            const slice = this.reportData.slice(0, 50);
            labels = slice.map(r => String(r[this.chartLabelCol] ?? '—'));
            values = slice.map(r => Number(r[this.chartValueCol] ?? 0));
          }
        } else {
          // ── Count mode: group by label col, count occurrences ─────────
          datasetLabel = 'Count';
          const countMap = {};
          this.reportData.forEach(r => {
            const key = String(r[this.chartLabelCol] ?? '—');
            countMap[key] = (countMap[key] || 0) + 1;
          });
          const sorted = Object.entries(countMap).sort((a, b) => b[1] - a[1]);
          if (isPie) {
            const top = sorted.slice(0, PIE_MAX);
            const othersSum = sorted.slice(PIE_MAX).reduce((s, e) => s + e[1], 0);
            labels = top.map(e => e[0]);
            values = top.map(e => e[1]);
            if (othersSum > 0) { labels.push('Others'); values.push(othersSum); }
          } else {
            const slice = sorted.slice(0, 40);
            labels = slice.map(e => e[0]);
            values = slice.map(e => e[1]);
          }
        }

        // Show/hide count mode badge
        const badge = document.getElementById('rb-chart-mode-badge');
        if (badge) badge.style.display = hasNumericValues ? 'none' : 'inline';

        // Soft hint line beneath the controls
        if (!hasNumericValues) {
          this.chartHint = `Counting rows grouped by "${this.chartLabelCol}"`;
        } else if (values.every(v => v === 0)) {
          this.chartHint = 'All values are zero — the chart may not be informative.';
        } else if (isPie && this.reportData.length > PIE_MAX) {
          this.chartHint = `${this.reportData.length} categories → top ${PIE_MAX} shown, rest grouped as "Others".`;
        } else {
          this.chartHint = '';
        }

        const manyLabels = isPie && labels.length > 6;

        // Writes each value on its bar so a chart pasted into a report can be read without hovering.
        const valueLabels = {
          id: 'valueLabels',
          afterDatasetsDraw(chart) {
            if (isPie || labels.length > 25) return;
            const ctx = chart.ctx;
            ctx.save();
            ctx.font = '600 11px "IBM Plex Sans", "Segoe UI", system-ui, sans-serif';
            ctx.fillStyle = '#16202C';
            chart.getDatasetMeta(0).data.forEach((el, i) => {
              const v = chart.data.datasets[0].data[i];
              if (v === null || v === undefined) return;
              if (isHBar) { ctx.textAlign = 'left';   ctx.textBaseline = 'middle'; ctx.fillText(v, el.x + 6, el.y); }
              else        { ctx.textAlign = 'center'; ctx.textBaseline = 'bottom'; ctx.fillText(v, el.x, el.y - 4); }
            });
            ctx.restore();
          }
        };

        Chart.defaults.font.family = '"IBM Plex Sans", "Segoe UI", system-ui, sans-serif';
        this.chartInstance = new Chart(canvas.getContext('2d'), {
          type: chartJsType,
          plugins: [valueLabels],
          data: {
            labels,
            datasets: [{
              label:           datasetLabel,
              data:            values,
              backgroundColor: isPie
                ? labels.map((_,i) => pal[i % pal.length])
                : isArea
                  ? 'rgba(43,100,168,.10)'
                  : '#2B64A8',
              borderColor:     isPie ? '#ffffff' : '#2B64A8',
              borderWidth:     isPie ? 2 : (chartJsType === 'line' ? 2 : 0),
              borderRadius:    (isPie || isArea) ? 0 : 4,
              maxBarThickness: 28,
              tension:         0.35,
              fill:            isArea,
              pointRadius:     isArea ? 3 : undefined,
            }]
          },
          options: {
            responsive:          true,
            maintainAspectRatio: false,
            indexAxis:           isHBar ? 'y' : 'x',
            layout:              { padding: { top: 18, right: isHBar ? 28 : 0 } },
            cutout:              this.chartType === 'doughnut' ? '68%' : 0,
            plugins: {
              legend: isPie ? {
                display:  true,
                position: 'bottom',
                labels:   {
                  color:    '#445162',
                  font:     { size: manyLabels ? 11 : 12 },
                  usePointStyle: true, pointStyle: 'rect',
                  boxWidth: 8,
                  padding:  manyLabels ? 10 : 16,
                  generateLabels(chart) {
                    return Chart.defaults.plugins.legend.labels.generateLabels(chart).map(item => {
                      if (item.text && item.text.length > 25) item.text = item.text.slice(0, 23) + '…';
                      return item;
                    });
                  }
                }
              } : { display: false },
              tooltip: {
                mode:            'index',
                intersect:       false,
                backgroundColor: '#16202C',
                titleColor:      '#ffffff',
                bodyColor:       '#E1E6EC',
                borderColor:     'transparent',
                borderWidth:     1,
                padding:         10,
                callbacks: {
                  title(items) { return items[0]?.label || ''; },
                  label(ctx) {
                    const val    = isHBar ? ctx.parsed.x : (ctx.parsed.y ?? ctx.parsed);
                    const total  = ctx.dataset.data.reduce((s,v) => s + (Number(v)||0), 0);
                    const pct    = (isPie && total) ? ` (${((val/total)*100).toFixed(1)}%)` : '';
                    if (isPie) return `  ${val}${pct}`;
                    const metric = ctx.dataset.label === 'Count'
                      ? 'Count'
                      : ctx.dataset.label.replace(/\s*\([^)]*\)/g, '').trim() || ctx.dataset.label;
                    return `  ${metric}: ${val}`;
                  }
                }
              },
            },
            scales: isPie ? {} : isHBar ? {
              x: {
                ticks: { font: { size: 11 }, color: '#6A7686' },
                grid:  { color: '#E1E6EC', drawBorder: false },
                beginAtZero: true,
              },
              y: {
                ticks: { font: { size: 11 }, color: '#6A7686', maxTicksLimit: 20 },
                grid:  { display: false, drawBorder: false },
              },
            } : {
              x: {
                ticks: { maxRotation: 40, font: { size: 11 }, color: '#6A7686' },
                grid:  { display: false, drawBorder: false },
              },
              y: {
                ticks: { font: { size: 11 }, color: '#6A7686' },
                grid:  { color: '#E1E6EC', drawBorder: false },
                beginAtZero: true,
              },
            }
          }
        });
      });
    },

    exportChart() {
      const canvas = document.getElementById('rb-chart-canvas');
      if (!canvas || !this.chartInstance) { alert('Run a report and open the chart first.'); return; }
      const link    = document.createElement('a');
      link.download = 'report-chart.png';
      link.href     = canvas.toDataURL('image/png');
      link.click();
    },
    // ── End chart ─────────────────────────────────────────────────────

    hasAggregates() {
      return this.fields.some(f => f.aggregate && f.aggregate !== '');
    },

    // ── Filters that fit the data source ─────────────────────────────
    baseFieldNames() {
      return (this.availableFields[this.config.baseTable]?.fields || []).map(f => f.name);
    },
    // 'column' = the table has its own region text · 'regions' = linked to a region record
    // 'terminal' = region of the visited terminal · null = not applicable
    regionMode() {
      const names = this.baseFieldNames();
      if (names.includes('region')) return 'column';
      if (names.includes('region_id')) return 'regions';
      if (['technician_visits', 'visits', 'visit_terminals', 'tickets'].includes(this.config.baseTable)) return 'terminal';
      return null;
    },
    regionOptions() {
      const mode = this.regionMode();
      if (!mode) return {};
      const terminalBased = mode === 'terminal' || this.config.baseTable === 'pos_terminals';
      return (terminalBased ? this.availableFilters.terminal_regions : this.availableFilters.regions) || {};
    },
    regionHint() {
      if (!this.regionMode()) return 'This data source is not linked to a region';
      if (!Object.keys(this.regionOptions()).length) return 'No terminals have a region filled in yet, so a region filter would hide every row';
      return '';
    },
    regionColumn() {
      const mode = this.regionMode();
      if (mode === 'column')  return this.config.baseTable + '.region';
      if (mode === 'regions') return 'regions.name';
      if (mode === 'terminal') return 'pos_terminals.region';
      return null;
    },
    clientColumn() {
      const base = this.config.baseTable;
      if (base === 'clients') return 'clients.id';
      if (this.baseFieldNames().includes('client_id')) return base + '.client_id';
      if (['technician_visits', 'visits', 'visit_terminals'].includes(base)) return 'pos_terminals.client_id';
      return null;
    },
    terminalSourceApplies() {
      return ['pos_terminals', 'technician_visits', 'visits', 'visit_terminals', 'tickets'].includes(this.config.baseTable);
    },
    // "Never visited" is the absence of a visit row, so it only means
    // anything when each row of the report IS a terminal.
    visitStateApplies() {
      return this.config.baseTable === 'pos_terminals';
    },
    dateColumnOptions() {
      const inReport = new Set([this.config.baseTable, ...this.fields.map(f => (f.expression || '').split('.')[0])]);
      const out = { inReport: [], other: [] };
      Object.entries(this.availableFields).forEach(([tn, t]) => {
        t.fields.filter(f => f.type === 'date').forEach(f => {
          (inReport.has(tn) ? out.inReport : out.other).push({ value: f.expression, label: t.label + ' › ' + f.label });
        });
      });
      return out;
    },
    dateColumnLabel(expr) {
      const [tn] = (expr || '').split('.');
      const t = this.availableFields[tn];
      const f = t?.fields.find(x => x.expression === expr);
      return t && f ? t.label + ' › ' + f.label : expr;
    },

    // ── What the results show ────────────────────────────────────────
    isPartial() {
      return !!(this.reportData && this.reportTotal && this.reportTotal > this.reportData.length);
    },
    rowBadgeText() {
      const n = this.reportData?.length || 0;
      if (this.isPartial()) return n + ' of ' + this.reportTotal + ' rows';
      return n + ' row' + (n === 1 ? '' : 's');
    },
    showAllRows() {
      this.config.limit = Math.min(this.reportTotal || 10000, 10000);
      this.runReport();
    },
    activeFilters() {
      const out = [];
      const fmt = d => d ? new Date(d + 'T00:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '…';
      if (this.config.regionId && this.regionColumn()) out.push({ key: 'region', text: 'Region: ' + (this.regionOptions()[this.config.regionId] || this.config.regionId) });
      if (this.config.clientId && this.clientColumn()) out.push({ key: 'client', text: 'Client: ' + (this.availableFilters.clients?.[this.config.clientId] || this.config.clientId) });
      if (this.config.terminalSource && this.terminalSourceApplies()) {
        out.push({ key: 'source', text: this.config.terminalSource === 'office' ? 'Terminals: original list only' : 'Terminals: discovered on site' });
      }
      if (this.config.visitState && this.visitStateApplies()) {
        out.push({ key: 'visitState', text: this.config.visitState === 'never' ? 'Never visited' : 'Visited at least once' });
      }
      if (this.config.dateColumn && (this.config.dateFrom || this.config.dateTo)) {
        out.push({ key: 'date', text: this.dateColumnLabel(this.config.dateColumn) + ': ' + fmt(this.config.dateFrom) + ' to ' + fmt(this.config.dateTo) });
      }
      this.filters.forEach((f, i) => {
        if (!f.field || !f.op) return;
        if (this.filterNeedsValue(f) && (f.value === '' || f.value == null)) return;
        const opText = (this.filterOps(f.field).find(o => o[0] === f.op) || [f.op, f.op])[1];
        out.push({ key: 'filter:' + i, text: (this.fieldMeta(f.field)?.label || f.field) + ' ' + opText + (this.filterNeedsValue(f) ? ' ' + f.value : '') });
      });
      this.having.filter(h => h.fn && h.column && h.operator && h.value !== '').forEach((h, i) => {
        out.push({ key: 'having:' + i, text: h.fn + '(' + h.column + ') ' + h.operator + ' ' + h.value });
      });
      return out;
    },
    clearFilter(key) {
      if (key === 'region') this.config.regionId = '';
      else if (key === 'client') this.config.clientId = '';
      else if (key === 'source') this.config.terminalSource = '';
      else if (key === 'visitState') this.config.visitState = '';
      else if (key === 'date') { this.config.dateFrom = ''; this.config.dateTo = ''; }
      else if (key.startsWith('filter:')) this.filters.splice(parseInt(key.slice(7), 10), 1);
      else if (key.startsWith('having:')) this.having = [];
      this.runReport();
    },
    clearAllFilters() {
      Object.assign(this.config, { regionId: '', clientId: '', terminalSource: '', visitState: '', dateFrom: '', dateTo: '' });
      this.having = [];
      this.filters = [];
      this.runReport();
    },

    // ── Filters on any field ─────────────────────────────────────────
    fieldMeta(expr) {
      const [tn] = (expr || '').split('.');
      return this.availableFields[tn]?.fields.find(f => f.expression === expr) || null;
    },
    fieldType(expr) { return this.fieldMeta(expr)?.type || 'text'; },
    filterOps(expr) {
      const type = this.fieldType(expr);
      if (type === 'numeric') return [['=', 'is'], ['!=', 'is not'], ['>', 'greater than'], ['>=', 'at least'], ['<', 'less than'], ['<=', 'at most']];
      if (type === 'date')    return [['>=', 'on or after'], ['<=', 'on or before'], ['is_not_empty', 'has a date'], ['is_empty', 'has no date']];
      return [['=', 'is'], ['!=', 'is not'], ['like', 'contains'], ['not like', 'does not contain'], ['is_not_empty', 'is not empty'], ['is_empty', 'is empty']];
    },
    filterInputType(expr) {
      const type = this.fieldType(expr);
      return type === 'date' ? 'date' : (type === 'numeric' ? 'number' : 'text');
    },
    filterNeedsValue(f) { return !['is_empty', 'is_not_empty'].includes(f.op); },
    addFilter() { this.filters.push({ field: '', op: '=', value: '' }); },
    onFilterFieldChange(f) {
      f.op = this.filterOps(f.field)[0][0];
      f.value = '';
    },
    filterWhere() {
      const out = [];
      this.filters.forEach(f => {
        if (!f.field || !f.op) return;
        const needsValue = this.filterNeedsValue(f);
        if (needsValue && (f.value === '' || f.value == null)) return;
        let value = needsValue ? f.value : null;
        // A date picker gives a day, so "on or before" has to include that whole day.
        if (needsValue && f.op === '<=' && this.fieldType(f.field) === 'date') value += ' 23:59:59';
        out.push({ column: f.field, operator: f.op, value });
      });
      return out;
    },

    buildPayload() {
      const withAgg = this.hasAggregates();
      const select = [], group_by = [];
      this.fields.forEach(f => {
        if (f.aggregate && f.aggregate !== '') {
          select.push({ expr:f.expression, as:f.expression === '*' ? f.label : f.aggregate+'('+f.label+')', aggregate:f.aggregate });
        } else {
          select.push({ expr:f.expression, as:f.label });
          if (withAgg) group_by.push(f.expression);
        }
      });
      const where = this.filterWhere();
      // Only filters that fit the data source are sent (see regionMode / clientColumn / terminalSourceApplies).
      if (this.config.regionId && this.regionColumn()) {
        where.push({ column: this.regionColumn(), operator: '=', value: this.config.regionId });
      }
      if (this.config.clientId && this.clientColumn()) {
        where.push({ column: this.clientColumn(), operator: '=', value: this.config.clientId });
      }
      if (this.config.terminalSource && this.terminalSourceApplies()) {
        where.push({ column: 'pos_terminals.source', operator: '=', value: this.config.terminalSource });
      }
      if (this.config.dateColumn && (this.config.dateFrom || this.config.dateTo)) {
        where.push({ column:this.config.dateColumn, operator:'between_dates', value:{from:this.config.dateFrom||null, to:this.config.dateTo||null} });
      }
      // Not a where clause: it asks whether a row exists in another table,
      // which no comparison operator can say.
      const visitState = this.visitStateApplies() ? this.config.visitState : '';
      const having = this.having.filter(h => h.fn && h.column && h.operator && h.value !== '');
      // Row order (grouped reports are left unsorted)
      const order = {};
      if (!withAgg) {
        const sort = (this.config.sort || 'activity').startsWith('date') && !this.config.dateColumn ? 'activity' : (this.config.sort || 'activity');
        order.sort = sort;
        if (sort !== 'activity') order.sort_column = this.config.dateColumn;
      }
      return { base:{table:this.config.baseTable}, select, joins:[], group_by, where, limit:this.config.limit, ...(visitState ? { visit_state: visitState } : {}), ...order, ...(having.length ? { having: having.map(h => ({ column: h.fn+'('+h.column+')', operator: h.operator, value: parseFloat(h.value) })) } : {}) };
    },

    // ── Talking to the server ─────────────────────────────────────────
    // Every button here used to report a failed request as "Unknown error".
    // The reason was narrow: the page treated an HTML login page as the only
    // sign of a lost session, but Laravel answers a request that asks for JSON
    // with JSON - {"message":"CSRF token mismatch."} and a 419 - so the one
    // failure a user can actually do something about was the one it could not
    // name. Read the status, and say which of the three things went wrong.

    csrfToken() {
      return document.querySelector('meta[name="csrf-token"]').content;
    },

    /** Fetches a fresh CSRF token. False means the session itself is gone. */
    async refreshCsrf() {
      try {
        const res = await fetch('/api/report/csrf', {
          credentials: 'same-origin',
          headers: { 'Accept':'application/json', 'X-Requested-With':'XMLHttpRequest' },
        });
        if (!res.ok) return false;
        const r = await res.json();
        if (!r.token) return false;
        document.querySelector('meta[name="csrf-token"]').content = r.token;
        this.signedOut = false;
        return true;
      } catch(e) { return false; }
    },

    /**
     * POSTs JSON and reports back honestly.
     *
     * A stale token on a session that is still alive - which is what a user
     * gets after signing in again in another tab - is retried once with a
     * fresh one, so the advice "sign in, then press it again" is true.
     */
    async postJson(url, payload, attempt = 0) {
      const res = await fetch(url, {
        method: 'POST', credentials: 'same-origin',
        headers: {
          'Accept':'application/json', 'Content-Type':'application/json',
          'X-CSRF-TOKEN': this.csrfToken(), 'X-Requested-With':'XMLHttpRequest',
        },
        body: JSON.stringify(payload),
      });
      if (res.status === 419 && attempt === 0 && await this.refreshCsrf()) {
        return this.postJson(url, payload, 1);
      }
      return res;
    },

    /** Why a response failed, in words the person can act on. */
    async failureText(res) {
      if (res.status === 419 || res.status === 401 || res.status === 403) {
        this.signedOut = true;
        return 'You have been signed out. Sign in again in the tab that opens, '
             + 'come back here and press the button again — the report you built is kept.';
      }
      const body = await res.json().catch(() => null);
      const said = body && (body.error || body.message);
      if (said) return said;
      return `The server could not complete that request (HTTP ${res.status}).`;
    },

    applySmart(t) {
      this.smartKind = t.kind;
      this.smartNote = '';
      this.reportTitle = t.name;
      this.fields = []; this.filters = []; this.having = [];
      this.config.baseTable  = 'pos_terminals';
      this.config.dateColumn = 'technician_visits.visit_date';
      this.reportData = null; this.reportColumns = [];
      this.showTemplateModal = false;
      this.runReport();
    },

    smartPayload() {
      return {
        kind:            this.smartKind,
        client_id:       this.config.clientId || null,
        region:          this.config.regionId || null,
        terminal_source: this.config.terminalSource || null,
        date_from:       this.config.dateFrom || null,
        date_to:         this.config.dateTo || null,
      };
    },

    async runSmart() {
      this.loading = true; this.errorMessage = ''; this.successMessage = '';
      try {
        const res = await this.postJson('/api/report/smart', this.smartPayload());
        if (!res.ok) { this.errorMessage = await this.failureText(res); return; }
        const r = await res.json();
        if (r.success) {
          this.reportData    = r.data;
          this.reportTotal   = r.count;
          this.reportColumns = r.columns;
          this.smartNote     = r.note || '';
          if (this.showChart && r.data.length > 0) {
            this.chartLabelCol = '';
            this.chartValueCol = '';
            this.renderChart();
          }
        } else this.errorMessage = r.error || 'The report could not be built.';
      } catch(e) { this.errorMessage = 'Request failed: ' + e.message; }
      finally { this.loading = false; }
    },

    async runSqlQuery() {
      if (!this.sqlQuery.trim()) { this.errorMessage = 'Enter a SQL query.'; return; }
      this.loading = true;
      this.errorMessage = '';
      try {
        const res = await this.postJson('/api/report/sql-preview', { sql: this.sqlQuery, limit: 1000 });
        if (!res.ok) { this.errorMessage = await this.failureText(res); return; }
        const r = await res.json();
        if (r.success) {
          this.reportData = r.data;
          this.reportTotal = r.total ?? r.count ?? r.data.length;
          this.reportColumns = r.data.length ? Object.keys(r.data[0]) : [];
          this.showSqlModal = false;
          this.successMessage = `SQL query returned ${r.count} row${r.count === 1 ? '' : 's'}.`;
        } else {
          this.errorMessage = r.error || 'The SQL query could not be run.';
        }
      } catch(e) {
        this.errorMessage = 'SQL query failed: ' + e.message;
      } finally {
        this.loading = false;
      }
    },

    async runReport() {
      if (this.smartKind) return this.runSmart();
      if (!this.fields.length) { this.errorMessage = 'Add at least one column first.'; return; }
      this.loading = true; this.errorMessage = ''; this.successMessage = '';
      try {
        const res = await this.postJson('/api/report/preview', this.buildPayload());
        if (!res.ok) { this.errorMessage = await this.failureText(res); return; }
        const text = await res.text();
        if (text.trim().startsWith('<!')) { this.errorMessage = 'Session expired — please refresh.'; return; }
        const r = JSON.parse(text);
        if (r.success) {
          this.reportData    = r.data;
          this.reportTotal   = (r.total ?? r.count ?? r.data.length);
          this.reportColumns = r.data.length ? Object.keys(r.data[0]) : [];
          if (this.showChart && r.data.length > 0) {
            this.chartLabelCol = '';
            this.chartValueCol = '';
            this.renderChart();
          }
        } else this.errorMessage = r.error || r.message || 'The report could not be built.';
      } catch(e) { this.errorMessage = 'Request failed: '+e.message; }
      finally { this.loading = false; }
    },

    async exportReport(format) {
      this.errorMessage = '';
      if (this.smartKind) {
        try {
          const slug = (this.reportTitle || 'report').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'report';
          const filename = slug + '_' + new Date().toISOString().slice(0, 10);
          const res = await this.postJson('/api/report/smart/export', { ...this.smartPayload(), format });
          if (!res.ok) { this.errorMessage = 'Export failed: ' + await this.failureText(res); return; }
          const url = URL.createObjectURL(await res.blob());
          const a   = Object.assign(document.createElement('a'), { href: url, download: filename + '.' + format });
          document.body.appendChild(a); a.click(); document.body.removeChild(a); URL.revokeObjectURL(url);
        } catch(e) { this.errorMessage = 'Export failed: ' + e.message; }
        return;
      }
      try {
        const payload = this.buildPayload();
        const slug = (this.reportTitle || 'report').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'report';
        payload.format = format; payload.filename = slug+'_'+new Date().toISOString().slice(0,10); payload.download_all = true;
        if (this.reportTitle) payload.title = this.reportTitle;
        const res = await this.postJson('/api/report/export', payload);
        if (res.ok) {
          const blob = await res.blob();
          const url  = URL.createObjectURL(blob);
          const a    = Object.assign(document.createElement('a'),{href:url,download:payload.filename+'.'+format});
          document.body.appendChild(a); a.click(); document.body.removeChild(a); URL.revokeObjectURL(url);
        } else {
          this.errorMessage = 'Export failed: ' + await this.failureText(res);
        }
      } catch(e) { this.errorMessage = 'Export failed: '+e.message; }
    },

    async loadTemplates() {
      this.templatesLoading = true;
      this.availableTemplates = [];
      try {
        const res  = await fetch('/api/report/templates', { credentials:'same-origin', headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest'} });
        if (!res.ok) { this.errorMessage = await this.failureText(res); return; }
        const text = await res.text();
        if (text.trim().startsWith('<!')) {
          this.errorMessage = 'Session expired — please refresh.';
          return;
        }
        const r = JSON.parse(text);
        if (r.success) {
          if (Array.isArray(r.data)) {
            this.availableTemplates = r.data;
          } else if (Array.isArray(r.data?.data)) {
            this.availableTemplates = r.data.data;
          }
        } else {
          this.errorMessage = r.error || 'Failed to load templates';
        }
      } catch(e) {
        console.error(e);
        this.errorMessage = 'Failed to load templates: ' + e.message;
      } finally {
        this.templatesLoading = false;
      }
    },

    openTemplateModal() { this.showTemplateModal = true; this.loadTemplates(); },

    applyPreset(preset) {
      this.fields = preset.fields.map(f => ({ ...f, aggregate: '' }));
      this.config = { baseTable: preset.baseTable, regionId: '', clientId: '', terminalSource: preset.terminalSource || '', dateColumn: preset.dateColumn || '', dateFrom: '', dateTo: '', limit: 100, sort: preset.sort || 'activity' };
      this.reportTitle = preset.name;
      this.filters = []; this.having = [];
      this.smartKind = ''; this.smartNote = '';
      this.reportData = null; this.reportColumns = [];
      this.showTemplateModal = false;
      this.runReport();
    },

    presets: [
      {
        id: 'technician-visits-detail',
        icon: '',
        name: 'Technician Visits Detail',
        desc: 'Every tablet visit: technician, merchant, terminal state and condition, issues found, corrective action, notes and updated contact details.',
        baseTable: 'technician_visits',
        dateColumn: 'technician_visits.started_at',
        fields: [
          { label: 'Visit Date',          expression: 'technician_visits.started_at',                   category: 'dimensions' },
          { label: 'Technician',          expression: 'employees.first_name',                           category: 'dimensions' },
          { label: 'Technician Surname',  expression: 'employees.last_name',                            category: 'dimensions' },
          { label: 'Merchant Name',       expression: 'pos_terminals.merchant_name',                    category: 'dimensions' },
          { label: 'Terminal Code',       expression: 'pos_terminals.terminal_id',                      category: 'dimensions' },
          { label: 'State',               expression: 'technician_visits.terminal_status_during_visit', category: 'dimensions' },
          { label: 'Condition',           expression: 'technician_visits.terminal_condition',           category: 'dimensions' },
          { label: 'Issues Found',        expression: 'technician_visits.issues_found',                 category: 'dimensions' },
          { label: 'Corrective Action',   expression: 'technician_visits.corrective_action',            category: 'dimensions' },
          { label: 'Visit Summary',       expression: 'technician_visits.visit_summary',                category: 'dimensions' },
          { label: 'New Contact Person',  expression: 'visits.new_contact_person',                      category: 'dimensions' },
          { label: 'New Phone',           expression: 'visits.new_phone_number',                        category: 'dimensions' },
          { label: 'New Address',         expression: 'visits.new_physical_address',                    category: 'dimensions' },
        ],
      },
      {
        id: 'discovered-terminals',
        icon: '',
        name: 'Discovered Terminals (Extra Work)',
        desc: 'Terminals found on site by technicians that were not on the original list — the extra work done in the field.',
        baseTable: 'pos_terminals',
        terminalSource: 'field_discovery',
        dateColumn: 'pos_terminals.created_at',
        fields: [
          { label: 'Terminal Code',     expression: 'pos_terminals.terminal_id',             category: 'dimensions' },
          { label: 'Merchant Name',     expression: 'pos_terminals.merchant_name',           category: 'dimensions' },
          { label: 'Discovered On',     expression: 'pos_terminals.created_at',              category: 'dimensions' },
          { label: 'City',              expression: 'pos_terminals.city',                    category: 'dimensions' },
          { label: 'Physical Address',  expression: 'pos_terminals.physical_address',        category: 'dimensions' },
          { label: 'Terminal Model',    expression: 'pos_terminals.terminal_model',          category: 'dimensions' },
          { label: 'Serial Number',     expression: 'pos_terminals.serial_number',           category: 'dimensions' },
          { label: 'Contact Person',    expression: 'pos_terminals.merchant_contact_person', category: 'dimensions' },
          { label: 'Phone',             expression: 'pos_terminals.merchant_phone',          category: 'dimensions' },
        ],
      },
      {
        id: 'new-terminals',
        icon: '',
        name: 'New Terminals (Added in Period)',
        desc: 'Every terminal added in a date range, whether imported or added by the office or found on site by a technician, with where it came from. Set From and To.',
        baseTable: 'pos_terminals',
        dateColumn: 'pos_terminals.created_at',
        sort: 'date_desc',
        fields: [
          { label: 'Terminal Code',     expression: 'pos_terminals.terminal_id',             category: 'dimensions' },
          { label: 'Merchant Name',     expression: 'pos_terminals.merchant_name',           category: 'dimensions' },
          { label: 'Client',            expression: 'clients.company_name',                  category: 'dimensions' },
          { label: 'Source',            expression: 'pos_terminals.source',                  category: 'dimensions' },
          { label: 'Added On',          expression: 'pos_terminals.created_at',              category: 'dimensions' },
          { label: 'City',              expression: 'pos_terminals.city',                    category: 'dimensions' },
          { label: 'Physical Address',  expression: 'pos_terminals.physical_address',        category: 'dimensions' },
          { label: 'Terminal Model',    expression: 'pos_terminals.terminal_model',          category: 'dimensions' },
          { label: 'Serial Number',     expression: 'pos_terminals.serial_number',           category: 'dimensions' },
          { label: 'Current Status',    expression: 'pos_terminals.current_status',          category: 'dimensions' },
        ],
      },
      {
        id: 'visit-summary',
        icon: '',
        name: 'Visit Summary Report',
        desc: 'All site visits with technician, merchant, completion time and outcome notes.',
        baseTable: 'visits',
        dateColumn: 'visits.completed_at',
        fields: [
          { label: 'Merchant Name',       expression: 'visits.merchant_name',  category: 'dimensions' },
          { label: 'Technician',           expression: 'employees.first_name',  category: 'dimensions' },
          { label: 'Technician Surname',   expression: 'employees.last_name',   category: 'dimensions' },
          { label: 'Visit Completed At',   expression: 'visits.completed_at',   category: 'dimensions' },
          { label: 'Visit Summary',        expression: 'visits.visit_summary',  category: 'dimensions' },
          { label: 'Action Points',        expression: 'visits.action_points',  category: 'dimensions' },
          { label: 'Corrective Action',    expression: 'visits.terminal_comments', category: 'dimensions' },
        ],
      },
      {
        id: 'terminal-condition',
        icon: '',
        name: 'Terminal Condition Report',
        desc: 'Detailed per-visit terminal health: condition, issues found and corrective action.',
        baseTable: 'technician_visits',
        dateColumn: 'technician_visits.started_at',
        fields: [
          { label: 'Merchant Name',          expression: 'pos_terminals.merchant_name',                    category: 'dimensions' },
          { label: 'Terminal Code',          expression: 'pos_terminals.terminal_id',                      category: 'dimensions' },
          { label: 'Terminal Condition',     expression: 'technician_visits.terminal_condition',            category: 'dimensions' },
          { label: 'State',                  expression: 'technician_visits.terminal_status_during_visit',  category: 'dimensions' },
          { label: 'Issues Found',           expression: 'technician_visits.issues_found',                  category: 'dimensions' },
          { label: 'Corrective Action',      expression: 'technician_visits.corrective_action',             category: 'dimensions' },
          { label: 'Visit Start',            expression: 'technician_visits.started_at',                    category: 'dimensions' },
        ],
      },
      {
        id: 'terminal-overview',
        icon: '',
        name: 'Terminal Activity Overview',
        desc: 'Master list of POS terminals with location, business type and current operational status.',
        baseTable: 'pos_terminals',
        dateColumn: 'pos_terminals.installation_date',
        fields: [
          { label: 'Terminal Code',          expression: 'pos_terminals.terminal_id',       category: 'dimensions' },
          { label: 'Terminal Status',        expression: 'pos_terminals.current_status',     category: 'dimensions' },
          { label: 'City',                   expression: 'pos_terminals.city',               category: 'dimensions' },
          { label: 'Business Type',          expression: 'pos_terminals.business_type',      category: 'dimensions' },
          { label: 'Installation Date',      expression: 'pos_terminals.installation_date',  category: 'dimensions' },
        ],
      },
      {
        id: 'job-assignments',
        icon: '',
        name: 'Field Assignment Overview',
        desc: 'All job assignments with technician, client, priority, status and scheduled date.',
        baseTable: 'job_assignments',
        dateColumn: 'job_assignments.scheduled_date',
        fields: [
          { label: 'Assignment Code',   expression: 'job_assignments.assignment_id',   category: 'dimensions' },
          { label: 'Technician ID',     expression: 'job_assignments.technician_id',   category: 'measures'   },
          { label: 'Client ID',         expression: 'job_assignments.client_id',       category: 'measures'   },
          { label: 'Assignment Status', expression: 'job_assignments.status',          category: 'dimensions' },
          { label: 'Priority',          expression: 'job_assignments.priority',        category: 'dimensions' },
          { label: 'Scheduled Date',    expression: 'job_assignments.scheduled_date',  category: 'dimensions' },
        ],
      },
      {
        id: 'ticket-summary',
        icon: '',
        name: 'Support Ticket Summary',
        desc: 'Open and resolved support tickets with terminal link, priority, status and resolution date.',
        baseTable: 'tickets',
        dateColumn: 'tickets.created_at',
        fields: [
          { label: 'Ticket Code',   expression: 'tickets.ticket_id',     category: 'dimensions' },
          { label: 'Title',         expression: 'tickets.title',         category: 'dimensions' },
          { label: 'Priority',      expression: 'tickets.priority',      category: 'dimensions' },
          { label: 'Status',        expression: 'tickets.status',        category: 'dimensions' },
          { label: 'Created At',    expression: 'tickets.created_at',    category: 'dimensions' },
          { label: 'Resolved At',   expression: 'tickets.resolved_at',   category: 'dimensions' },
        ],
      },
      {
        id: 'client-contracts',
        icon: '',
        name: 'Client Contract Overview',
        desc: 'All clients with contract dates, status and priority — useful for spotting upcoming renewals.',
        baseTable: 'clients',
        dateColumn: 'clients.contract_end_date',
        fields: [
          { label: 'Company Name',        expression: 'clients.company_name',         category: 'dimensions' },
          { label: 'Phone',               expression: 'clients.phone',                category: 'dimensions' },
          { label: 'Region',              expression: 'clients.region',               category: 'dimensions' },
          { label: 'Status',              expression: 'clients.status',               category: 'dimensions' },
          { label: 'Priority',            expression: 'clients.priority',             category: 'dimensions' },
          { label: 'Contract Start',      expression: 'clients.contract_start_date',  category: 'dimensions' },
          { label: 'Contract End',        expression: 'clients.contract_end_date',    category: 'dimensions' },
        ],
      },
      {
        id: 'project-pipeline',
        icon: '',
        name: 'Project Pipeline',
        desc: 'All projects with type, status, priority and scheduled dates for a full portfolio view.',
        baseTable: 'projects',
        dateColumn: 'projects.start_date',
        fields: [
          { label: 'Project Code',   expression: 'projects.project_code',  category: 'dimensions' },
          { label: 'Project Name',   expression: 'projects.project_name',  category: 'dimensions' },
          { label: 'Type',           expression: 'projects.project_type',  category: 'dimensions' },
          { label: 'Status',         expression: 'projects.status',        category: 'dimensions' },
          { label: 'Priority',       expression: 'projects.priority',      category: 'dimensions' },
          { label: 'Start Date',     expression: 'projects.start_date',    category: 'dimensions' },
          { label: 'End Date',       expression: 'projects.end_date',      category: 'dimensions' },
        ],
      },
      {
        id: 'terminal-visit-log',
        icon: '',
        name: 'Terminal Visit Log',
        desc: 'Per-visit record of terminal device details, condition observed and technician comments.',
        baseTable: 'visit_terminals',
        dateColumn: 'visit_terminals.created_at',
        fields: [
          { label: 'Serial Number',  expression: 'visit_terminals.serial_number',    category: 'dimensions' },
          { label: 'Terminal Model', expression: 'visit_terminals.terminal_model',   category: 'dimensions' },
          { label: 'Device Type',    expression: 'visit_terminals.device_type',      category: 'dimensions' },
          { label: 'Condition',      expression: 'visit_terminals.condition',        category: 'dimensions' },
          { label: 'Status',         expression: 'visit_terminals.status',           category: 'dimensions' },
          { label: 'Comments',       expression: 'visit_terminals.comments',         category: 'dimensions' },
          { label: 'Visit Date',     expression: 'visit_terminals.created_at',       category: 'dimensions' },
        ],
      },
    ],

    applyTemplate(tpl) {
      this.showTemplateModal = false;
      try {
        const raw = tpl.payload;
        if (!raw) { this.errorMessage='Template has no payload.'; return; }
        const p = (typeof raw === 'string') ? JSON.parse(raw) : raw;
        this.fields = Array.isArray(p.fields) ? p.fields : [];
        this.config = { baseTable:p.baseTable||'pos_terminals', regionId:p.regionId||'', clientId:p.clientId||'', terminalSource:p.terminalSource||'', visitState:p.visitState||'', dateColumn:p.dateColumn||'', dateFrom:p.dateFrom||'', dateTo:p.dateTo||'', limit:p.limit||100, sort:p.sort||'activity' };
        this.having = Array.isArray(p.having) ? p.having : [];
        this.filters = Array.isArray(p.filters) ? p.filters : [];
        this.smartKind = ''; this.smartNote = '';
        this.reportTitle = tpl.name || '';
        this.reportData = null; this.reportColumns = [];
        this.runReport();
      } catch(e) { this.errorMessage='Failed to load template: '+e.message; }
    },

    async saveTemplate() {
      if (!this.saveForm.name) { this.errorMessage='Enter a template name.'; return; }
      try {
        const res = await this.postJson('/api/report/templates', { name:this.saveForm.name, description:this.saveForm.description, is_global:this.saveForm.isGlobal, payload:{fields:this.fields,baseTable:this.config.baseTable,regionId:this.config.regionId,clientId:this.config.clientId,terminalSource:this.config.terminalSource,visitState:this.config.visitState,dateColumn:this.config.dateColumn,dateFrom:this.config.dateFrom,dateTo:this.config.dateTo,limit:this.config.limit,sort:this.config.sort,having:this.having,filters:this.filters} });
        if (!res.ok) { this.errorMessage = await this.failureText(res); return; }
        const text = await res.text();
        if (text.trim().startsWith('<!')) { this.errorMessage='Session expired.'; return; }
        const r = JSON.parse(text);
        if (r.success) {
          this.showSaveModal = false;
          this.saveForm = {name:'',description:'',isGlobal:false};
          this.successMessage = 'Template saved! Click "Templates" to load it in a future session.';
          await this.loadTemplates();
        } else {
          this.errorMessage = r.error || 'Save failed';
        }
      } catch(e) { this.errorMessage='Save failed: '+e.message; }
    },

  }));
});
</script>
@endpush

@endsection
