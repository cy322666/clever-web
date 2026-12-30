<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ваш аккаунт Clever создан</title>
</head>
<body style="margin:0;background:#f6f6f6;font:16px/1.55 Arial,sans-serif;color:#262626">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f6f6f6">
    <tr>
        <td align="center" style="padding:24px 12px">
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0"
                   style="max-width:540px;background:#fff;border-radius:14px">
                <tr>
                    <td style="padding:28px 26px 12px">
                        <img src="{{ asset('logo/full_logo.png') }}" width="108" alt="Clever" style="display:block">
                        <h1 style="margin:28px 0 12px;font-size:24px;line-height:1.25">Ваш аккаунт Clever создан</h1>
                        <p style="margin:0 0 16px">При установке виджета @if ($widgetLabel)«{{ $widgetLabel }}» @endif в amoCRM мы создали для вас аккаунт Clever.</p>
                        <p style="margin:0 0 6px">Ваш логин в Clever</p>
                        <p style="margin:0 0 16px;overflow-wrap:anywhere"><strong>{{ $user->email }}</strong></p>
                        <p style="margin:0 0 20px">Придумайте пароль для Clever. Затем войдите с этим адресом и новым паролем, чтобы открыть настройки виджета.</p>
                        <a href="{{ $url }}" style="display:inline-block;padding:12px 22px;background:#ff4e36;color:#fff;font-weight:700;border-radius:8px;text-decoration:none">Задать пароль</a>
                        <p style="margin:12px 0 16px;font-size:14px;color:#555">Ссылка действует {{ $expiresInMinutes }} мин. и работает один раз.</p>
                    </td>
                </tr>
                <tr>
                    <td style="padding:18px 26px 24px;border-top:1px solid #e6e6e6;font-size:14px;color:#555">
                        Если вы не устанавливали виджет, не переходите по ссылке.
                        <a href="https://t.me/cleverplatform_support_bot" style="display:inline-block;color:#b92e1c">Поддержка Clever</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
