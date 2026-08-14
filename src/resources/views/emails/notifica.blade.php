<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <title>{{ $titolo }}</title>
</head>
<body style="margin:0; padding:24px; background:#f5f6f7; font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif; color:#1f2933;">
<div style="max-width:560px; margin:0 auto; background:#fff; border-radius:10px; padding:28px;">

    <p style="margin:0 0 4px; font-size:12px; letter-spacing:.08em; text-transform:uppercase; color:#6b7280;">
        {{ config('app.name') }}
    </p>

    <h1 style="margin:0 0 18px; font-size:20px;">{{ $titolo }}</h1>

    {{-- Il testo arriva a righe, come per ogni altro canale: white-space le conserva. --}}
    <div style="font-size:14px; line-height:1.55; white-space:pre-line;">{{ $testo }}</div>

    @if ($link)
        <p style="margin:24px 0 0;">
            <a href="{{ $link }}"
               style="display:inline-block; padding:10px 18px; background:#2f9e69; color:#fff; text-decoration:none; border-radius:6px; font-size:14px;">
                Apri {{ config('app.name') }}
            </a>
        </p>
    @endif

    <p style="margin:24px 0 0; font-size:12px; color:#9aa5b1;">
        Ricevi questo messaggio perché hai attivato il canale email nelle
        impostazioni di {{ config('app.name') }}. Puoi sospenderlo da lì.
    </p>
</div>
</body>
</html>
