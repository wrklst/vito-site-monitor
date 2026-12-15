<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @if ($refresh > 0)
        <meta http-equiv="refresh" content="{{ $refresh }}">
    @endif
    @if ($embed)
        <script>
            // Tell Vito's page around this frame that the number of sites that are down may have changed.
            window.parent !== window && window.parent.postMessage('site-monitor:changed', location.origin);
        </script>
        <style>body { background: transparent !important; } main { padding-top: 20px !important; }</style>
    @endif
    <title>{{ $title }} · {{ config('app.name', 'VitoDeploy') }}</title>
    <script>
        // Vito keeps the chosen appearance in the browser; what the server knows of it can be out of date.
        (() => {
            let mode = '{{ $appearance ?? 'system' }}';
            try { mode = localStorage.getItem('appearance') || mode; } catch (e) {}
            let dark = mode === 'dark' || (mode !== 'light' && window.matchMedia('(prefers-color-scheme: dark)').matches);
            @if ($embed)
                // Inside Vito's page, that page decides, also when the appearance is switched while this is open.
                try {
                    const theirs = window.parent.document.documentElement;
                    dark = theirs.classList.contains('dark');
                    new MutationObserver(() => document.documentElement.classList.toggle('dark', theirs.classList.contains('dark')))
                        .observe(theirs, { attributes: true, attributeFilter: ['class'] });
                } catch (e) {}
            @endif
            document.documentElement.classList.toggle('dark', dark);
        })();
    </script>
    <style>
        :root { --bg: #fafafa; --card: #fff; --text: #18181b; --muted: #71717a; --border: #e4e4e7; --accent: #18181b; --accent-text: #fff;
            --warn-bg: #fef3c7; --warn-text: #92400e; --ok-bg: #dcfce7; --ok-text: #166534; --bad-bg: #fee2e2; --bad-text: #991b1b; --info-bg: #e0f2fe; --info-text: #075985; --row: #f4f4f5;
            --cell-ok: #22c55e; --cell-bad: #dc2626; --cell-mixed: #f59e0b; --cell-none: #e4e4e7; }
        .dark { --bg: #09090b; --card: #18181b; --text: #fafafa; --muted: #a1a1aa; --border: #27272a; --accent: #fafafa; --accent-text: #18181b;
            --warn-bg: #451a03; --warn-text: #fcd34d; --ok-bg: #052e16; --ok-text: #86efac; --bad-bg: #450a0a; --bad-text: #fca5a5; --info-bg: #082f49; --info-text: #7dd3fc; --row: #1f1f23;
            --cell-ok: #16a34a; --cell-bad: #ef4444; --cell-mixed: #d97706; --cell-none: #27272a; }
        * { box-sizing: border-box; }
        html { color-scheme: light; }
        html.dark { color-scheme: dark; }
        body { margin: 0; background: var(--bg); color: var(--text); font: 14px/1.5 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; -webkit-font-smoothing: antialiased; overflow-wrap: anywhere; }
        main { max-width: 1100px; margin: 0 auto; padding: 32px 20px 64px; }
        h1 { font-size: 24px; font-weight: 600; letter-spacing: -0.01em; margin: 0; }
        h2 { font-size: 16px; font-weight: 600; margin: 0; }
        h3 { font-size: 14px; font-weight: 600; margin: 0; }
        p { margin: 0; }
        a { color: inherit; }
        code, .mono { font: 12px ui-monospace, SFMono-Regular, Menlo, monospace; }
        .muted { color: var(--muted); }
        .small { font-size: 12px; }
        .num { font-variant-numeric: tabular-nums; }
        .head { display: flex; flex-wrap: wrap; gap: 16px; align-items: flex-end; justify-content: space-between; }
        .head > div { min-width: 0; }
        .actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .actions form { display: inline-flex; }
        .btn { display: inline-flex; align-items: center; height: 34px; padding: 0 14px; border-radius: 6px; border: 1px solid var(--border); background: var(--card); color: var(--text); font: inherit; font-weight: 500; text-decoration: none; cursor: pointer; white-space: nowrap; }
        .btn:hover { background: var(--row); }
        .btn-primary { background: var(--accent); color: var(--accent-text); border-color: var(--accent); }
        .btn-primary:hover { background: var(--accent); opacity: .85; }
        .btn-small { height: 28px; padding: 0 10px; font-size: 12px; }
        .btn:focus-visible, .tabs a:focus-visible, select:focus-visible, input:focus-visible { outline: 2px solid var(--text); outline-offset: 2px; }
        select, input[type="text"] { height: 34px; padding: 0 8px; border-radius: 6px; border: 1px solid var(--border); background: var(--card); color: var(--text); font: inherit; width: 100%; max-width: 100%; min-width: 0; }
        label { display: block; font-weight: 500; margin-bottom: 4px; }
        label.check { display: flex; gap: 8px; align-items: flex-start; font-weight: 400; margin: 0; }
        label.check input { margin-top: 3px; flex: none; }
        .notice { margin-top: 16px; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--info-bg); color: var(--info-text); }
        .notice.error { background: var(--bad-bg); color: var(--bad-text); }
        .notice.warning { background: var(--warn-bg); color: var(--warn-text); }
        .tabs { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 24px; }
        .tabs a { padding: 6px 12px; border-radius: 6px; text-decoration: none; font-weight: 500; color: var(--muted); border: 1px solid transparent; }
        .tabs a[aria-current="page"] { background: var(--card); color: var(--text); border-color: var(--border); }
        .card { background: var(--card); border: 1px solid var(--border); border-radius: 8px; margin-top: 16px; overflow: hidden; }
        .card.pad { padding: 14px; }
        .card-head { display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: center; justify-content: space-between; padding: 10px 14px; background: var(--row); }
        .card-head > div { min-width: 0; }
        .empty { padding: 32px 20px; text-align: center; }
        .badge { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 12px; font-weight: 500; }
        .warn { background: var(--warn-bg); color: var(--warn-text); }
        .ok { background: var(--ok-bg); color: var(--ok-text); }
        .bad { background: var(--bad-bg); color: var(--bad-text); }
        .info { background: var(--info-bg); color: var(--info-text); }
        .plain { background: var(--row); color: var(--muted); }
        .error-text { color: var(--bad-text); font-size: 13px; margin-top: 4px; }
        /* The sites of a server stand below each other. A site is a block whose parts wrap; nothing is a column
           that would need the page to be wider than the window. */
        .sites, .rows { list-style: none; margin: 0; padding: 0; }
        .site { display: flex; flex-wrap: wrap; gap: 10px 20px; align-items: center; justify-content: space-between; padding: 12px 14px; border-top: 1px solid var(--border); }
        .site-main { flex: 1 1 340px; min-width: 0; }
        .site-title { display: flex; flex-wrap: wrap; gap: 4px 8px; align-items: center; }
        .site-title a { font-weight: 600; text-decoration: none; }
        .site-title a:hover { text-decoration: underline; }
        .site-side { flex: 0 1 auto; display: flex; flex-wrap: wrap; gap: 10px 16px; align-items: center; min-width: 0; max-width: 100%; }
        .history { display: flex; gap: 2px; width: 218px; max-width: 100%; }
        .history span { flex: 1 1 0; min-width: 0; height: 20px; border-radius: 2px; background: var(--cell-none); }
        .history .h-ok { background: var(--cell-ok); }
        .history .h-bad { background: var(--cell-bad); }
        .history .h-mixed { background: var(--cell-mixed); }
        .history.wide { width: 100%; }
        .history.wide span { height: 28px; }
        .legend { display: flex; flex-wrap: wrap; gap: 4px 14px; margin-top: 6px; }
        .rows li { display: flex; flex-wrap: wrap; gap: 2px 12px; align-items: baseline; padding: 8px 14px; border-top: 1px solid var(--border); }
        .rows li:first-child { border-top: 0; }
        .rows .when { flex: 0 0 150px; }
        .rows .what { flex: 1 1 260px; min-width: 0; }
        .fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 240px), 1fr)); gap: 14px; }
        .fields .full { grid-column: 1 / -1; }
        .facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 200px), 1fr)); gap: 12px 20px; margin: 0; }
        .facts dt { font-size: 12px; color: var(--muted); }
        .facts dd { margin: 0; font-weight: 500; }
        section { margin-top: 32px; }
        [hidden] { display: none !important; }
        .sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
    </style>
</head>
