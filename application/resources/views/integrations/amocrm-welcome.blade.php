<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>Первый вход в Clever</title>
    @include('components.favicon')
    <link rel="stylesheet" href="/fonts/clevercrm/clevercrm-brandbook-v2.css">
    <script>
        try {
            const mode = localStorage.getItem('filament:theme:mode') || 'system';
            document.documentElement.classList.toggle('dark', mode === 'dark' ||
                (mode === 'system' && matchMedia('(prefers-color-scheme: dark)').matches));
        } catch (_) {}
    </script>
    <style>
        :root { color-scheme:light; --page:#f7f7f7; --card:#fff; --ink:#262626; --text:#4f4f4f; --line:#e6e6e6; --link:#b92e1c; }
        .dark { color-scheme:dark; --page:#111; --card:#1b1b1b; --ink:#fafafa; --text:#ccc; --line:#404040; --link:#ff917e; }
        * { box-sizing:border-box; }
        body { margin:0; min-height:100vh; min-height:100dvh; display:grid; place-items:center; padding:24px 16px; background:var(--page); color:var(--ink); font:16px/1.55 Mulish,sans-serif; }
        main { width:min(100%,512px); min-width:0; padding:clamp(24px,6vw,48px); text-align:center; background:var(--card); border:1px solid var(--line); border-radius:14px; box-shadow:0 2px 8px #00000006; }
        img { display:block; margin:0 auto 24px; width:94px; height:auto; }
        h1 { margin:0 0 14px; font:700 clamp(24px,5vw,30px)/1.2 Jost,Mulish,sans-serif; }
        p { margin:0 0 14px; color:var(--text); }
        strong { color:var(--ink); overflow-wrap:anywhere; }
        .hint { margin:24px 0 12px; font-size:14px; }
        button { width:100%; min-height:44px; padding:10px 14px; border:0; border-radius:8px; font:inherit; font-weight:700; cursor:pointer; background:#ff4e36; color:#fff; }
        button:hover { background:#e7432d; }
        button.secondary { background:var(--card); color:var(--ink); border:1px solid var(--line); }
        button.secondary:hover { background:var(--page); }
        a { color:var(--link); font-weight:600; text-decoration:none; }
        .login { display:inline-block; margin-top:18px; }
        .support { margin:18px 0 0; font-size:14px; }
        a:hover { text-decoration:underline; }
        :focus-visible { outline:2px solid var(--link); outline-offset:4px; }
    </style>
</head>
<body>
<main>
    <img src="/logo/full_logo.png" width="2667" height="908" alt="Clever">
    <h1>{{ $sent ? 'Проверьте почту' : 'Аккаунт Clever создан' }}</h1>
    @if ($sent)
        <p>При установке виджета @if ($widgetLabel)«{{ $widgetLabel }}» @endif в amoCRM мы создали для вас аккаунт Clever.</p>
        <p role="status">{{ $resent ? 'Письмо отправлено повторно на' : 'Письмо отправлено на' }} <strong>{{ $maskedEmail }}</strong>.</p>
        <p>В письме нажмите «Задать пароль». Затем войдите с этой почтой и новым паролем, чтобы открыть настройки виджета.</p>
        @unless ($throttled)
            <p class="hint">Письма нет? Проверьте папку «Спам».</p>
        @endunless
    @else
        <p>Чтобы настроить виджет @if ($widgetLabel)«{{ $widgetLabel }}» @endif в amoCRM, задайте пароль для Clever по ссылке из письма.</p>
        <p role="alert">Не удалось отправить письмо на <strong>{{ $maskedEmail }}</strong>.</p>
    @endif
    @if ($throttled || ! $sent)
        <p class="hint" role="status">Повторить отправку можно через минуту.</p>
    @endif
    <form method="post" action="{{ $resendUrl }}">
        @csrf
        <button type="submit" @class(['secondary' => $sent])>Отправить письмо ещё раз</button>
    </form>
    <a class="login" href="{{ route('filament.app.auth.login') }}">Уже задали пароль? Войти</a>
    <p class="support">Нет доступа к почте? <a href="https://t.me/cleverplatform_support_bot" target="_blank" rel="noopener noreferrer">Напишите в поддержку</a></p>
</main>
</body>
</html>
