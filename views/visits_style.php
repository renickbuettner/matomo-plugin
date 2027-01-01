<style>
.matomo-visits {
    --matomo-bg: var(--oc-document-content-bg, #fff);
    --matomo-line: var(--oc-tab-border, #d7e1ea);
    --matomo-text: var(--bs-body-color, #333);
    --matomo-muted: var(--oc-toolbar-color, #536061);
    --matomo-bar: var(--bs-primary, #6a6cf7);
    --matomo-hover: var(--bs-tertiary-bg, #f0f4f8);
    container-type: inline-size;
    /* The size of such a container does not follow its content. In a table or a flex row it would be zero */
    contain-intrinsic-inline-size: 320px;
    width: 100%;
    max-width: 720px;
    color: var(--matomo-text);
}
.matomo-visits-card { padding: 16px 18px; border: 1px solid var(--matomo-line); border-radius: 10px; background: var(--matomo-bg); }
.matomo-visits p { margin: 0; }
.matomo-visits a { color: var(--matomo-text); text-decoration: underline; }
.matomo-visits-figures { display: grid; grid-template-columns: 1fr 1fr; gap: 14px 20px; margin: 0; }
.matomo-visits-figures > div:first-child { grid-column: 1 / -1; }
.matomo-visits-figures dt { font-weight: normal; color: var(--matomo-muted); }
.matomo-visits-figures dt span { display: inline-block; }
.matomo-visits-figures dd { margin: 0; font-size: 20px; line-height: 28px; }
.matomo-visits-figures .is-main { display: flex; flex-wrap: wrap; align-items: center; gap: 0 10px; font-size: 34px; line-height: 42px; font-weight: 600; }
.matomo-visits-figures .is-note { max-width: 420px; font-size: 14px; line-height: 20px; color: var(--matomo-muted); }
.matomo-visits-change { display: inline-flex; align-items: center; gap: 4px; padding: 1px 7px; border-radius: 6px; background: var(--matomo-hover); font-size: 14px; line-height: 20px; font-weight: normal; white-space: nowrap; }
.matomo-visits-change.is-more { background: var(--bs-success-bg-subtle, #e7f5d9); color: var(--bs-success-text-emphasis, #36511b); }
.matomo-visits-change.is-less { background: var(--bs-danger-bg-subtle, #ffd8d2); color: var(--bs-danger-text-emphasis, #66190c); }
.matomo-visits-graph { margin: 16px 0 0; padding-top: 14px; border-top: 1px solid var(--matomo-line); }
.matomo-visits-graph figcaption { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: baseline; gap: 2px 16px; color: var(--matomo-muted); }
.matomo-visits-key { display: flex; flex-wrap: wrap; gap: 0 14px; font-size: 12px; }
.matomo-visits-key span::before { content: ""; display: inline-block; width: 10px; height: 10px; margin-right: 6px; border-radius: 2px; vertical-align: -1px; }
.matomo-visits-bars { display: flex; margin: 0; padding: 36px 0 0; list-style: none; font-size: 12px; line-height: 16px; text-align: center; }
.matomo-visits-bars li { position: relative; flex: 1 1 0; min-width: 0; outline: 0; }
.matomo-visits-plot { position: relative; display: block; height: 110px; border-bottom: 1px solid var(--bs-border-color, #c4ced7); }
.matomo-visits-bar { position: absolute; right: 0; bottom: 0; left: 0; width: 60%; max-width: 24px; height: var(--height); min-height: 3px; margin: 0 auto; border-radius: 4px 4px 0 0; background: var(--matomo-bar); }
.is-running .matomo-visits-bar, .matomo-visits-key .is-running::before {
    border: 1px solid var(--matomo-bar); border-bottom: 0;
    background: repeating-linear-gradient(135deg, var(--matomo-bar) 0 2px, transparent 2px 5px);
}
.matomo-visits-key .is-running::before { border-bottom: 1px solid var(--matomo-bar); }
.is-zero .matomo-visits-bar { display: none; }
.is-unlisted .matomo-visits-bar, .matomo-visits-key .is-unlisted::before { bottom: 7px; width: 8px; height: 2px; min-height: 0; border-radius: 1px; background: var(--matomo-muted); }
.matomo-visits-key .is-unlisted::before { vertical-align: 3px; }
.matomo-visits-number { position: absolute; bottom: calc(max(var(--height), 3px) + 3px); left: 50%; transform: translateX(-50%); font-weight: 600; white-space: nowrap; text-shadow: 0 0 2px var(--matomo-bg), 0 0 2px var(--matomo-bg), 0 0 3px var(--matomo-bg), 0 0 3px var(--matomo-bg); }
.is-lifted .matomo-visits-number { bottom: calc(100% + 18px); }
.matomo-visits-name { position: absolute; bottom: calc(100% + 3px); left: 50%; z-index: 2; padding: 4px 8px; border-radius: 4px; transform: translateX(-50%); background: var(--bs-emphasis-color, #333); color: var(--matomo-bg); white-space: nowrap; clip-path: inset(50%); pointer-events: none; }
/* The pointer may move onto it, for a screen magnifier. The second rule closes the gap to the bar */
.matomo-visits-name::after { content: ""; position: absolute; top: 100%; right: 0; left: 0; height: 4px; }
.matomo-visits-bars li:nth-child(-n+3) .matomo-visits-name { left: 0; transform: none; }
.matomo-visits-bars li:nth-last-child(-n+3) .matomo-visits-name { right: 0; left: auto; transform: none; }
.matomo-visits-bars li:hover .matomo-visits-name, .matomo-visits-bars li:focus .matomo-visits-name { clip-path: none; pointer-events: auto; }
.matomo-visits-bars li:hover .matomo-visits-plot, .matomo-visits-bars li:focus .matomo-visits-plot { background: var(--matomo-hover); }
.matomo-visits-bars li:focus-visible .matomo-visits-plot { outline: 2px solid var(--matomo-bar); }
.matomo-visits-month { display: block; margin-top: 4px; color: var(--matomo-muted); }
.matomo-visits-month b { font-weight: normal; }
.matomo-visits-month .is-short { display: none; }
.matomo-visits-month small { display: block; height: 14px; font-size: 11px; line-height: 14px; }
@container (min-width: 480px) {
    .matomo-visits-month .is-short { display: inline; }
    .matomo-visits-month .is-letter { display: none; }
    .matomo-visits-figures { grid-template-columns: 1fr auto auto; gap: 14px 32px; }
    .matomo-visits-figures > div:first-child { grid-column: auto; }
    .matomo-visits-figures dd:nth-child(2) { line-height: 42px; }
}
.matomo-visits-about { margin-top: 10px; color: var(--matomo-muted); font-size: 12.25px; }
.matomo-visits-about p + p { margin-top: 2px; }
@media print { .matomo-visits-bar, .matomo-visits-key span::before { print-color-adjust: exact; } }
@media (forced-colors: active) {
    .matomo-visits { --matomo-bar: CanvasText; --matomo-muted: CanvasText; }
    .matomo-visits-bar, .matomo-visits-key span::before { forced-color-adjust: none; }
    .matomo-visits-name { border: 1px solid; }
}
</style>
