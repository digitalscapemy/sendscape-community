<x-mcp::app :title="$title">
    <x-slot:head>
        <style>
            :root {
                --ub-bg: var(--color-background-primary, #ffffff);
                --ub-soft: var(--color-background-secondary, #f6f5fb);
                --ub-text: var(--color-text-primary, #1c1a29);
                --ub-muted: var(--color-text-secondary, #6b6880);
                --ub-line: var(--color-border-primary, #dcd9ea);
                --ub-accent: #6d4aff;
                --ub-ok: #1a8f5a;
                --ub-bad: #c4314b;
                --ub-font: var(--font-sans, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif);
            }
            [data-theme="dark"] {
                --ub-bg: var(--color-background-primary, #17151f);
                --ub-soft: var(--color-background-secondary, #211e2c);
                --ub-text: var(--color-text-primary, #ece9f7);
                --ub-muted: var(--color-text-secondary, #a09cb5);
                --ub-line: var(--color-border-primary, #36324a);
                --ub-accent: #9b85ff;
                --ub-ok: #4cc38a;
                --ub-bad: #ff6b81;
            }
            * { box-sizing: border-box; }
            body { margin: 0; padding: 14px; font: 14px/1.45 var(--ub-font); color: var(--ub-text); background: transparent; }
            .drop {
                display: flex; flex-direction: column; align-items: center; gap: 6px;
                padding: 22px 16px; border: 1.5px dashed var(--ub-line); border-radius: 12px;
                background: var(--ub-soft); text-align: center; cursor: pointer;
                transition: border-color .15s, background .15s;
            }
            .drop:hover, .drop:focus-visible, .drop.over { border-color: var(--ub-accent); outline: none; }
            .drop.busy { opacity: .6; pointer-events: none; }
            .drop b { font-weight: 600; }
            .hint { color: var(--ub-muted); font-size: 12.5px; }
            .pick { color: var(--ub-accent); font-weight: 600; text-decoration: underline; text-underline-offset: 2px; }
            input[type=file] { display: none; }
            ul { list-style: none; margin: 10px 0 0; padding: 0; display: grid; gap: 6px; }
            li { display: flex; align-items: center; gap: 10px; padding: 8px 10px; border: 1px solid var(--ub-line); border-radius: 10px; background: var(--ub-bg); }
            li .name { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            li .state { font-size: 12.5px; color: var(--ub-muted); white-space: nowrap; }
            li.ok .state { color: var(--ub-ok); }
            li.bad .state { color: var(--ub-bad); white-space: normal; text-align: right; }
            li img { width: 28px; height: 28px; object-fit: cover; border-radius: 6px; flex: none; }
        </style>
        <script type="module">
            const box = document.getElementById('drop');
            const input = document.getElementById('file');
            const list = document.getElementById('list');
            const maxBytes = Number(box.dataset.maxMb) * 1024 * 1024;

            let multiple = true;

            function row(file) {
                const li = document.createElement('li');
                if (file.type.startsWith('image/')) {
                    const img = document.createElement('img');
                    img.alt = '';
                    img.src = URL.createObjectURL(file);
                    li.appendChild(img);
                }
                const name = document.createElement('span');
                name.className = 'name';
                name.textContent = file.name;
                const state = document.createElement('span');
                state.className = 'state';
                state.textContent = 'Uploading…';
                li.append(name, state);
                list.appendChild(li);

                return {
                    done(text) { li.className = 'ok'; state.textContent = text; },
                    fail(text) { li.className = 'bad'; state.textContent = text; },
                };
            }

            function toolError(result) {
                const text = result?.content?.find((c) => c.type === 'text')?.text;
                return text || 'Sendscape refused the upload.';
            }

            createMcpApp(async (app) => {
                app.onToolInput((params) => {
                    const args = params?.arguments ?? {};
                    multiple = args.multiple !== false;
                    input.multiple = multiple;
                });

                async function uploadOne(file) {
                    const ui = row(file);
                    try {
                        if (file.size > maxBytes) throw new Error('Larger than ' + box.dataset.maxMb + ' MB.');

                        const created = await app.callServerTool('create_upload', {
                            filename: file.name,
                            content_type: file.type || undefined,
                            size: file.size || undefined,
                        });
                        if (created?.isError) throw new Error(toolError(created));
                        const upload = created.structuredContent;

                        const form = new FormData();
                        form.append('file', file, file.name);
                        const res = await fetch(upload.direct_upload_url, {
                            method: 'POST',
                            body: form,
                            headers: { Accept: 'application/json' },
                        });
                        const body = await res.json().catch(() => ({}));
                        if (!res.ok) throw new Error(body.error || 'Upload failed (' + res.status + ').');

                        ui.done('Ready');

                        return body;
                    } catch (e) {
                        ui.fail(e?.message || 'Upload failed.');

                        return null;
                    }
                }

                async function handle(files) {
                    const picked = Array.from(files || []);
                    if (picked.length === 0) return;
                    box.classList.add('busy');

                    const ready = [];
                    for (const file of multiple ? picked : picked.slice(0, 1)) {
                        const result = await uploadOne(file);
                        if (result) ready.push(result);
                    }
                    box.classList.remove('busy');
                    input.value = '';
                    if (ready.length === 0) return;

                    const lines = ready.map((u) => `- ${u.filename}: upload_id ${u.upload_id} (use attachments[].upload_id in send_email)`);
                    const text = 'I uploaded ' + (ready.length === 1 ? 'a file' : ready.length + ' files') + ' to attach to the email:\n' + lines.join('\n');

                    // Context first (quiet, where supported), then a chat message so
                    // the assistant carries on without the person typing "done".
                    try {
                        await app.updateModelContext({ content: [{ type: 'text', text }], structuredContent: { uploads: ready } });
                    } catch (e) { /* host without model context updates */ }
                    try {
                        await app.sendMessage([{ type: 'text', text }]);
                    } catch (e) { /* the assistant can still find it with get_upload */ }
                }

                box.addEventListener('click', () => input.click());
                box.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); input.click(); }
                });
                input.addEventListener('change', () => handle(input.files));
                box.addEventListener('dragover', (e) => { e.preventDefault(); box.classList.add('over'); });
                box.addEventListener('dragleave', () => box.classList.remove('over'));
                box.addEventListener('drop', (e) => {
                    e.preventDefault();
                    box.classList.remove('over');
                    handle(e.dataTransfer?.files);
                });
            });
        </script>
    </x-slot:head>

    <div id="drop" class="drop" role="button" tabindex="0"
         data-max-mb="{{ $maxMb }}">
        <b>Drop a file to attach</b>
        <span class="hint">or <span class="pick">choose from your device</span> · max {{ $maxMb }} MB</span>
        <span class="hint">Email attachments only · deleted after 7 days</span>
    </div>
    <input type="file" id="file" multiple>
    <ul id="list" aria-live="polite"></ul>
</x-mcp::app>
