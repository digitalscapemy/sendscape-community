<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Mail\PlatformTemplateTest;
use App\Models\PlatformEmailTemplate;
use App\Services\MailBranding;
use App\Services\PlatformMailer;
use App\Services\SecurityLog;
use App\Support\PlatformTemplateRenderer;
use App\Support\PlatformTemplates;
use App\Support\PlatformTemplateStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Superadmin > Email templates: the emails Sendscape sends as itself (not
 * customers' broadcasts). Defaults ship in the repo; a save writes an
 * override row, a reset deletes it.
 */
class EmailTemplateController extends Controller
{
    public function __construct(protected PlatformTemplateRenderer $renderer) {}

    public function index(): JsonResponse
    {
        $overrides = PlatformTemplateStore::overrides();

        $rows = collect(PlatformTemplates::all())->map(function (array $def, string $key) use ($overrides) {
            $o = $overrides[$key] ?? null;

            return [
                'key' => $key,
                'label' => $def['label'],
                'category' => $def['category'],
                'description' => $def['description'],
                'can_disable' => $def['can_disable'],
                'enabled' => PlatformTemplateStore::enabled($key),
                'customized' => $o !== null && ($o['subject'] !== null || $o['preheader'] !== null || $o['html'] !== null),
                'subject' => $o['subject'] ?? $def['subject'],
                'updated_at' => $o['updated_at'] ?? null,
            ];
        })->values();

        return response()->json([
            'data' => $rows,
            'categories' => PlatformTemplates::categories(),
        ]);
    }

    public function show(string $key): JsonResponse
    {
        return response()->json(['data' => $this->present($this->def($key)['key'])]);
    }

    public function update(Request $request, string $key, SecurityLog $log): JsonResponse
    {
        $def = $this->def($key);
        $data = $request->validate([
            'subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'preheader' => ['sometimes', 'nullable', 'string', 'max:255'],
            'html' => ['sometimes', 'nullable', 'string', 'max:200000'],
            'enabled' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('enabled', $data) && ! $data['enabled'] && ! $def['can_disable']) {
            throw ValidationException::withMessages(['enabled' => 'This email is required and cannot be switched off.']);
        }

        $row = PlatformEmailTemplate::firstOrNew(['key' => $key]);
        $before = $row->only(['subject', 'preheader', 'html', 'enabled']);

        foreach (['subject', 'preheader', 'html'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field] === null ? null : trim($data[$field]);
                // Saving the shipped default verbatim stores nothing, so a later
                // improvement to the default still reaches this template.
                $default = $field === 'html' ? trim(PlatformTemplates::defaultHtml($key)) : $def[$field];
                $row->{$field} = $value === '' || $value === trim((string) $default) ? null : $value;
            }
        }
        if (array_key_exists('enabled', $data)) {
            $row->enabled = (bool) $data['enabled'];
        }
        $row->forceFill(['updated_by' => $request->user()->id])->save();

        $changed = array_keys(array_filter(
            $row->only(['subject', 'preheader', 'html', 'enabled']),
            fn ($v, $k) => ($before[$k] ?? null) !== $v,
            ARRAY_FILTER_USE_BOTH,
        ));
        $log->record('admin.email_template_updated', null, ['key' => $key, 'changed' => $changed]);

        return response()->json(['data' => $this->present($key)]);
    }

    /** Reset to the shipped default. The on/off switch is kept. */
    public function destroy(string $key, SecurityLog $log): JsonResponse
    {
        $this->def($key);
        $row = PlatformEmailTemplate::where('key', $key)->first();

        if ($row) {
            if ($row->enabled) {
                $row->delete();
            } else {
                $row->forceFill(['subject' => null, 'preheader' => null, 'html' => null])->save();
            }
            $log->record('admin.email_template_reset', null, ['key' => $key]);
        }

        return response()->json(['data' => $this->present($key)]);
    }

    /** Render unsaved edits with sample values. */
    public function preview(Request $request, string $key): JsonResponse
    {
        $this->def($key);
        $draft = $this->draft($request);

        $out = $this->renderer->render($key, PlatformTemplates::samples($key), $draft);
        $source = ($draft['subject'] ?? '').' '.($draft['preheader'] ?? '').' '.($draft['html'] ?? '');

        return response()->json(['data' => [
            'subject' => $out['subject'],
            'preheader' => $out['preheader'],
            'html' => $out['html'],
            'unknown_tags' => $this->renderer->unknownTags($key, $source),
        ]]);
    }

    /** Send a test copy (sample values, unsaved edits) to the operator. */
    public function test(Request $request, string $key, PlatformMailer $mailer): JsonResponse
    {
        $this->def($key);
        $data = $request->validate(['to' => ['sometimes', 'nullable', 'email', 'max:255']]);
        $to = $data['to'] ?? $request->user()->email;

        $sent = $mailer->sendToAddress($to, new PlatformTemplateTest($key, $this->draft($request)));
        abort_unless($sent, 422, 'The test email could not be queued. Is the address on the platform suppression list?');

        return response()->json(['data' => ['to' => $to]]);
    }

    public function branding(MailBranding $branding): JsonResponse
    {
        return response()->json(['data' => [
            'values' => $branding->stored(),
            'defaults' => $branding->defaults(),
        ]]);
    }

    public function updateBranding(Request $request, MailBranding $branding, SecurityLog $log): JsonResponse
    {
        $data = $request->validate([
            'logo_url' => ['sometimes', 'nullable', 'string', 'max:1000', 'url:https,http'],
            'accent_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'footer_text' => ['sometimes', 'nullable', 'string', 'max:300'],
            'support_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'founder_name' => ['sometimes', 'nullable', 'string', 'max:60'],
            'founder_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'support_name' => ['sometimes', 'nullable', 'string', 'max:60'],
        ]);

        foreach ($data as $field => $value) {
            $branding->set($field, $value);
        }
        $log->record('admin.email_branding_updated', null, ['changed' => array_keys($data)]);

        return $this->branding($branding);
    }

    protected function def(string $key): array
    {
        abort_unless(PlatformTemplates::exists($key), 404, 'Unknown email template.');

        return PlatformTemplates::get($key);
    }

    protected function draft(Request $request): array
    {
        $data = $request->validate([
            'subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'preheader' => ['sometimes', 'nullable', 'string', 'max:255'],
            'html' => ['sometimes', 'nullable', 'string', 'max:200000'],
        ]);

        return array_intersect_key($data, array_flip(['subject', 'preheader', 'html']));
    }

    protected function present(string $key): array
    {
        $def = PlatformTemplates::get($key);
        $o = PlatformTemplateStore::find($key) ?? [];
        $default = PlatformTemplates::defaultHtml($key);
        $vars = [];
        foreach (PlatformTemplates::get($key)['vars'] + PlatformTemplates::GLOBAL_VARS as $name => $meta) {
            $vars[] = [
                'name' => $name,
                'description' => $meta[0],
                'sample' => $meta[1],
                'raw' => ($meta[2] ?? false) === true,
                'global' => isset(PlatformTemplates::GLOBAL_VARS[$name]),
            ];
        }

        return [
            'key' => $key,
            'label' => $def['label'],
            'category' => $def['category'],
            'description' => $def['description'],
            'can_disable' => $def['can_disable'],
            'enabled' => PlatformTemplateStore::enabled($key),
            'subject' => $o['subject'] ?? $def['subject'],
            'preheader' => $o['preheader'] ?? $def['preheader'],
            'html' => $o['html'] ?? $default,
            'customized' => [
                'subject' => ($o['subject'] ?? null) !== null,
                'preheader' => ($o['preheader'] ?? null) !== null,
                'html' => ($o['html'] ?? null) !== null,
            ],
            'default' => [
                'subject' => $def['subject'],
                'preheader' => $def['preheader'],
                'html' => $default,
            ],
            'variables' => $vars,
            'updated_at' => $o['updated_at'] ?? null,
        ];
    }
}
