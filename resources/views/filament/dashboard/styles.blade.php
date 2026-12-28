{{--
    The dashboard's own look: dark whatever the admin's theme, one gold accent. Everything is under .wpd, so nothing else in the admin changes. Inline like the
    admin's other styles (no build step). Sizes are in px because the admin's compact mode makes 1rem smaller.
--}}
<style>
    .wpd { --line: #26262A; --panel: #151517; --box: #1C1C1F; --soft: #A1A1AA; --text: #F4F4F5; --gold: #F5A524; --good: #4ADE80; --bad: #FCA5A5; --warn: #FCD34D;
        background: #0B0B0C; color: var(--text); color-scheme: dark; border-radius: 18px; padding: 24px; display: flex; flex-direction: column; gap: 16px; font-size: 14px; line-height: 1.45; min-width: 0; }
    .wpd *, .wpd *::before { box-sizing: border-box; }
    .wpd p { margin: 0; }
    .wpd b { font-weight: 600; }
    .wpd small { font-size: 12px; color: var(--soft); }
    .wpd button, .wpd a, .wpd input { font: inherit; }
    .wpd button:focus-visible, .wpd a:focus-visible, .wpd input:focus-visible { outline: 2px solid var(--gold); outline-offset: 2px; }
    .wpd-head { display: flex; flex-wrap: wrap; gap: 16px; align-items: flex-end; justify-content: space-between; }
    .wpd-head > * { min-width: 0; max-width: 100%; }
    .wpd-brand { display: block; font-family: 'Cormorant Garamond', Georgia, serif; font-size: 20px; color: var(--gold); }
    .wpd-head h1 { margin: 0; font-size: 28px; line-height: 1.2; font-weight: 600; letter-spacing: -.02em; }
    .wpd-sub, .wpd-muted { color: var(--soft); font-size: 13px; }
    .wpd-muted b { color: var(--text); }
    .wpd-ranges { display: flex; gap: 8px; }
    .wpd-scroll { overflow-x: auto; scrollbar-width: none; }
    .wpd-scroll::-webkit-scrollbar { display: none; }
    .wpd-pill { flex: none; min-height: 44px; padding: 0 16px; border-radius: 999px; border: 1px solid var(--line); color: #D4D4D8; font-size: 13px; font-weight: 500; }
    .wpd-pill.is-on { background: var(--gold); border-color: var(--gold); color: #18181B; }
    .wpd-dates { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; }
    .wpd-dates label { display: flex; align-items: center; gap: 8px; color: var(--soft); font-size: 13px; }
    .wpd-dates input { min-height: 44px; font-size: 16px; padding: 0 10px; border-radius: 10px; border: 1px solid var(--line); background: var(--panel); color: var(--text); }
    .wpd-alerts { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; background: var(--panel); border: 1px solid var(--line); border-radius: 14px; padding: 12px 16px; }
    .wpd-title { color: var(--soft); font-size: 12px; text-transform: uppercase; letter-spacing: .08em; }
    .wpd-alerts .wpd-title { margin-right: 4px; }
    .wpd-alert { display: inline-flex; align-items: center; min-height: 32px; padding: 5px 12px; border-radius: 999px; font-size: 13px; text-align: left; overflow-wrap: anywhere; border: 1px solid; }
    .wpd-alert.is-bad { background: #2A1414; border-color: #4C1D1D; color: var(--bad); }
    .wpd-alert.is-warn { background: #2A230F; border-color: #4A3B12; color: var(--warn); }
    .wpd-tabs { display: flex; gap: 6px; border-bottom: 1px solid var(--line); }
    .wpd-tabs button { flex: none; min-height: 44px; padding: 0 16px; border-bottom: 2px solid transparent; color: var(--soft); font-weight: 500; }
    .wpd-tabs button.is-on { border-color: var(--gold); color: var(--text); }
    .wpd-tabs button:focus-visible { outline-offset: -2px; }
    .wpd-body, .wpd-column { display: flex; flex-direction: column; gap: 16px; min-width: 0; }
    .wpd-body.is-loading { opacity: .55; transition: opacity .15s .15s; }
    .wpd-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; }
    .wpd-card, .wpd-panel { background: var(--panel); border: 1px solid var(--line); min-width: 0; display: flex; flex-direction: column; }
    .wpd-card { border-radius: 14px; padding: 16px; gap: 4px; }
    .wpd-panel { border-radius: 16px; padding: 20px; gap: 12px; }
    .wpd-panel.is-later { border-style: dashed; }
    .wpd-notice { color: var(--warn); font-size: 13px; }
    .wpd-label { color: var(--soft); font-size: 13px; }
    .wpd-value { font-size: 24px; line-height: 1.25; font-weight: 700; letter-spacing: -.02em; overflow-wrap: anywhere; }
    .wpd-note { font-size: 12px; color: var(--soft); }
    .wpd .is-good { color: var(--good); } .wpd .is-bad { color: var(--bad); } .wpd .is-warn { color: var(--warn); }
    .wpd-two { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 440px), 1fr)); gap: 16px; align-items: start; }
    .wpd-stack { display: flex; height: 12px; border-radius: 6px; overflow: hidden; }
    .wpd-legend { display: flex; flex-wrap: wrap; gap: 8px 16px; font-size: 13px; }
    .wpd-legend span, .wpd-dot { display: inline-flex; align-items: center; gap: 8px; }
    .wpd-legend i, .wpd-dot i { width: 10px; height: 10px; border-radius: 3px; flex: none; }
    .wpd-table { overflow-x: auto; }
    .wpd table { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; }
    .wpd th { padding: 8px; font-weight: 500; color: var(--soft); font-size: 12px; text-align: right; white-space: nowrap; }
    .wpd td { padding: 10px 8px; text-align: right; border-top: 1px solid #222226; white-space: nowrap; }
    .wpd th:first-child, .wpd td:first-child { text-align: left; padding-left: 0; }
    .wpd td.is-name { white-space: normal; min-width: 150px; overflow-wrap: anywhere; }
    .wpd-line { display: flex; justify-content: space-between; align-items: center; gap: 12px; border-top: 1px solid #222226; padding-top: 10px; }
    .wpd-line > :first-child { min-width: 0; overflow-wrap: anywhere; }
    .wpd-line > :last-child { text-align: right; }
    .wpd-line code { font-family: ui-monospace, monospace; }
    .wpd-product { display: flex; align-items: center; gap: 12px; }
    .wpd-product img { width: 40px; height: 40px; border-radius: 8px; object-fit: cover; flex: none; }
    .wpd-product small { display: block; }
    .wpd-bar { display: grid; grid-template-columns: 116px minmax(0, 1fr) 118px; gap: 12px; align-items: center; }
    .wpd-bar > div { height: 8px; background: #1F1F23; border-radius: 4px; }
    .wpd-bar > div > div { height: 100%; min-width: 2px; background: #60A5FA; border-radius: 4px; }
    .wpd-bar.is-gold > div { height: 22px; border-radius: 6px; } .wpd-bar.is-gold > div > div { background: var(--gold); border-radius: 6px; }
    .wpd-bar > :last-child { text-align: right; }
    .wpd-heat { display: flex; flex-direction: column; gap: 4px; }
    .wpd-heat > div { display: grid; grid-template-columns: 34px repeat(12, minmax(0, 1fr)); gap: 4px; align-items: center; font-size: 11px; color: var(--soft); }
    .wpd-heat .wpd-cell { height: 24px; border-radius: 4px; }
    .wpd-boxes { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
    .wpd-boxes > div { background: var(--box); border-radius: 12px; padding: 12px; display: flex; flex-direction: column; gap: 2px; }
    .wpd-boxes b { font-size: 18px; overflow-wrap: anywhere; }
    .wpd-hide { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
    @media (max-width: 767px) {
        .wpd { margin: 0 -1rem; border-radius: 0; padding: 18px 16px 28px; gap: 14px; }
        .wpd-head h1 { font-size: 22px; }
        .wpd-alerts { flex-direction: column; align-items: stretch; }
        .wpd-alert { min-height: 44px; border-radius: 12px; }
        .wpd-tabs button { padding: 0 12px; }
        .wpd-cards { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        .wpd-card { padding: 14px; } .wpd-value { font-size: 21px; } .wpd-panel { padding: 16px; }
        .wpd-bar { grid-template-columns: 92px minmax(0, 1fr) 104px; gap: 8px; }
        .wpd-heat > div { grid-template-columns: 28px repeat(12, minmax(0, 1fr)); gap: 3px; font-size: 10px; }
        .wpd-boxes b { font-size: 16px; }
        /* A table row reads as a small card: its name, then each figure under its own heading. */
        .wpd thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
        .wpd table, .wpd tbody { display: block; }
        .wpd tbody tr { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px 12px; padding: 12px 0; border-top: 1px solid #222226; }
        .wpd td, .wpd td:first-child { border: 0; padding: 0; text-align: left; white-space: normal; overflow-wrap: anywhere; }
        .wpd td:first-child { grid-column: 1 / -1; font-weight: 500; }
        .wpd td[data-label]::before { content: attr(data-label); display: block; font-size: 11px; font-weight: 400; color: var(--soft); }
    }
    @media (prefers-reduced-motion: reduce) { .wpd-body.is-loading { transition: none; } }
</style>
