{{--
    The shell around every platform email (PlatformTemplateRenderer).

    Table layout + inline styles: Outlook renders with Word and ignores flex,
    grid and most of <style>. The <style> block below is progressive only -
    mobile padding and dark mode for the clients that honour it. The header
    is dark in both schemes so the white logo always reads. Its colour is also
    set as a background-image gradient: the Gmail apps force-invert background
    colours in dark mode (turning the band light) but leave images alone.

    $body is already-rendered template HTML (values escaped by the renderer).
--}}
@php
    $accent = $brand['accent_color'];
    $accentDark = \App\Support\PlatformTemplateRenderer::mix($accent, '#ffffff', 0.45);
    $name = 'Sendscape';
    $font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
@endphp
<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="color-scheme" content="light dark">
    <meta name="supported-color-schemes" content="light dark">
    <title>{{ $name }}</title>
    <style>
        body { margin: 0; padding: 0; width: 100% !important; -webkit-text-size-adjust: 100%; }
        img { border: 0; outline: none; text-decoration: none; }
        @media only screen and (max-width: 620px) {
            .ss-card-body { padding: 28px 22px !important; }
            .ss-header { padding: 22px !important; }
            .ss-outer { padding: 12px 8px !important; }
        }
        @media (prefers-color-scheme: dark) {
            .ss-canvas { background: #0e0a18 !important; }
            .ss-card { background: #17121f !important; border-color: #2a2238 !important; }
            .ss-card-body h1, .ss-card-body h2, .ss-card-body h3, .ss-strong { color: #f3f0fa !important; }
            .ss-card-body p, .ss-card-body li, .ss-card-body ul { color: #c9c3d8 !important; }
            .ss-row { color: #a39cb6 !important; border-color: #2a2238 !important; }
            .ss-stats, .ss-divider { border-color: #2a2238 !important; }
            .ss-callout, .ss-code { background: #221a31 !important; color: #e6e1f0 !important; }
            .ss-card-body .ss-muted, .ss-footer, .ss-footer p, .ss-footer a { color: #8c85a0 !important; }
            .ss-card-body .ss-eyebrow, .ss-card-body a.ss-link { color: {{ $accentDark }} !important; }
        }
    </style>
</head>
<body class="ss-canvas" style="margin:0;padding:0;background:#f3f1f9;">
    @if ($preheader !== '')
        <div style="display:none;max-height:0;overflow:hidden;mso-hide:all;font-size:1px;line-height:1px;color:#f3f1f9;opacity:0;">
            {{ $preheader }}&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;
        </div>
    @endif
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="ss-canvas" style="background:#f3f1f9;">
        <tr>
            <td align="center" class="ss-outer" style="padding:32px 16px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;">
                    {{-- Header: dark band, logo --}}
                    <tr>
                        <td class="ss-header" bgcolor="#150d2b" style="background:#150d2b;background-image:linear-gradient(#150d2b,#150d2b);border-radius:16px 16px 0 0;padding:26px 40px;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    <td align="left">
                                        <a href="{{ \App\Support\DashboardUrl::public('') }}" target="_blank" style="text-decoration:none;">
                                            <img src="{{ $brand['logo_url'] }}" width="148" height="29" alt="{{ $name }}"
                                                 style="display:block;width:148px;max-width:148px;height:auto;border:0;color:#ffffff;font-family:{{ $font }};font-size:20px;font-weight:700;">
                                        </a>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- Card --}}
                    <tr>
                        <td class="ss-card" bgcolor="#ffffff" style="background:#ffffff;border:1px solid #e9e5f5;border-top:0;border-radius:0 0 16px 16px;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    <td class="ss-card-body" style="padding:40px 40px 36px;font-family:{{ $font }};font-size:15px;line-height:24px;color:#4a4560;">
                                        {!! $body !!}
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- Footer --}}
                    <tr>
                        <td align="center" class="ss-footer" style="padding:28px 24px 8px;font-family:{{ $font }};font-size:12px;line-height:19px;color:#8a85a0;">
                            <p style="margin:0 0 8px;font-family:{{ $font }};font-size:12px;line-height:19px;color:#8a85a0;">{{ $brand['footer_text'] }}</p>
                            <p style="margin:0 0 8px;font-family:{{ $font }};font-size:12px;line-height:19px;color:#8a85a0;">
                                Questions? <a href="mailto:{{ $brand['support_email'] }}" style="color:#8a85a0;text-decoration:underline;">{{ $brand['support_email'] }}</a>
                                &nbsp;&middot;&nbsp;
                                <a href="{{ \App\Support\DashboardUrl::to() }}" target="_blank" style="color:#8a85a0;text-decoration:underline;">Dashboard</a>
                            </p>
                            @if ($unsubscribeUrl)
                                <p style="margin:0 0 8px;font-family:{{ $font }};font-size:12px;line-height:19px;color:#8a85a0;">
                                    You are receiving this because you opted in to product updates from {{ $name }}.
                                    <a href="{{ $unsubscribeUrl }}" style="color:#8a85a0;text-decoration:underline;">Unsubscribe</a>
                                    or change your email preferences any time.
                                </p>
                            @endif
                            <p style="margin:0;font-family:{{ $font }};font-size:12px;line-height:19px;color:#b0abc2;">&copy; {{ now()->year }} {{ $name }}</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
