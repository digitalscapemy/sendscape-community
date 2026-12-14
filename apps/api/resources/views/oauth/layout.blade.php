{{--
    Shared shell for the MCP OAuth pages on the API host (consent, done).
    Plain server-rendered HTML: no SPA bundle lives on this host. Sign-in
    itself happens in the SPA and hands off here (McpOAuthController).
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title') - Sendscape</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg: #020311; --surface: #0b0c1d; --raised: #12142a; --border: #1e2138;
            --text: #fafafa; --muted: #9ca3af; --accent: #818cf8; --accent-strong: #6366f1;
            --accent-soft: #1e1b3a; --danger-bg: #2a1215; --danger: #fca5a5;
        }
        @media (prefers-color-scheme: light) {
            :root {
                --bg: #ffffff; --surface: #f7f7f9; --raised: #ffffff; --border: #e5e5ea;
                --text: #0a0a0a; --muted: #6b7280; --accent: #6366f1; --accent-strong: #4f46e5;
                --accent-soft: #eef2ff; --danger-bg: #fef2f2; --danger: #b91c1c;
            }
        }
        * { box-sizing: border-box; }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: var(--bg); color: var(--text); margin: 0;
            min-height: 100vh; display: grid; place-items: center; padding: 24px 16px;
        }
        .card {
            background: var(--surface); border: 1px solid var(--border); border-radius: 14px;
            width: 100%; max-width: 440px; padding: 32px 28px;
        }
        .brandbar { font-size: 14px; font-weight: 700; margin-bottom: 22px; letter-spacing: -.01em; }
        h1 { font-size: 19px; font-weight: 700; margin: 0 0 6px; letter-spacing: -.01em; }
        .sub { color: var(--muted); font-size: 13.5px; line-height: 1.55; margin: 0 0 20px; }
        .sub b, .who b { color: var(--text); font-weight: 600; }
        .label { font-size: 12px; font-weight: 600; color: var(--muted); text-transform: uppercase; letter-spacing: .04em; margin: 0 0 8px; }
        .error { background: var(--danger-bg); color: var(--danger); font-size: 13px; padding: 10px 12px; border-radius: 9px; margin-bottom: 16px; line-height: 1.45; }
        button {
            width: 100%; padding: 11px 16px; border-radius: 9px; font: inherit;
            font-weight: 600; font-size: 14px; cursor: pointer; border: 1px solid transparent;
        }
        .btn-primary { background: var(--accent-strong); color: #fff; }
        .btn-primary:hover { filter: brightness(1.1); }
        .btn-ghost { background: transparent; color: var(--text); border-color: var(--border); }
        .btn-ghost:hover { background: var(--raised); }
        .accounts { list-style: none; padding: 0; margin: 0 0 20px; }
        .accounts li + li { margin-top: 8px; }
        .accounts label {
            display: flex; gap: 10px; align-items: center; padding: 10px 12px; cursor: pointer;
            background: var(--raised); border: 1px solid var(--border); border-radius: 9px; font-size: 13.5px;
        }
        .accounts label:has(input:checked) { border-color: var(--accent); background: var(--accent-soft); }
        .accounts input { accent-color: var(--accent-strong); margin: 0; }
        .accounts small { display: block; color: var(--muted); font-size: 12px; margin-top: 2px; }
        .notice { background: var(--raised); border: 1px solid var(--border); border-radius: 9px; padding: 10px 12px; margin: 0 0 18px; font-size: 12.5px; color: var(--muted); line-height: 1.5; }
        .notice p { margin: 0 0 4px; }
        .notice p:last-child { margin-bottom: 0; }
        .notice .badge { display: inline-block; background: var(--danger-bg); color: var(--danger); font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; padding: 2px 7px; border-radius: 6px; margin-bottom: 6px; }
        .notice .target { color: var(--text); font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12.5px; word-break: break-all; }
        .who { font-size: 12.5px; color: var(--muted); margin-bottom: 18px; }
        .scopes { list-style: none; padding: 0; margin: 0 0 24px; }
        .scopes li { display: flex; gap: 10px; align-items: flex-start; padding: 6px 0; font-size: 13.5px; line-height: 1.45; }
        .scopes svg { flex-shrink: 0; margin-top: 2px; color: var(--accent); }
        .actions { display: flex; gap: 10px; }
        .actions form { flex: 1; margin: 0; }
        .foot { margin-top: 18px; font-size: 11.5px; color: var(--muted); text-align: center; line-height: 1.55; }
    </style>
</head>
<body>
    <div class="card">
        <div class="brandbar">Sendscape</div>
        @yield('content')
    </div>
</body>
</html>
