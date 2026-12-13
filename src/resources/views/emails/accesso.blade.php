<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <title>{{ $invito ? 'Il tuo accesso' : 'Reimposta la password' }}</title>
</head>
<body style="margin:0; padding:24px; background:#f5f6f7; font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif; color:#1f2933;">
<div style="max-width:520px; margin:0 auto; background:#fff; border-radius:10px; overflow:hidden;">
@include('emails.intestazione', ['intestazione' => $intestazione])
<div style="padding:30px;">

    <h1 style="margin:0 0 16px; font-size:20px;">
        @if ($invito)
            Benvenuto in {{ config('app.name') }}
        @else
            Reimposta la tua password
        @endif
    </h1>

    <p style="margin:0 0 16px; font-size:15px; line-height:1.55;">
        Ciao {{ $utente->name }},
        @if ($iscrizione)
            grazie per aver aperto il tuo studio su <strong>{{ config('app.name') }}</strong>.
            Scegli la tua password per confermare l'indirizzo ed entrare.
        @elseif ($invito)
            è stato creato un account per te su <strong>{{ config('app.name') }}</strong>.
            Scegli la tua password per entrare: nessuno, nemmeno chi ha creato
            l'account, potrà leggerla.
        @else
            hai chiesto di reimpostare la password del tuo account.
            Scegline una nuova con il pulsante qui sotto.
        @endif
    </p>

    <p style="margin:26px 0;">
        <a href="{{ $url }}"
           style="display:inline-block; padding:12px 22px; background:#2f9e69; color:#fff; text-decoration:none; border-radius:6px; font-size:15px; font-weight:600;">
            {{ $invito ? 'Scegli la password' : 'Reimposta la password' }}
        </a>
    </p>

    <p style="margin:0 0 16px; font-size:13px; color:#6b7280; line-height:1.55;">
        Il link vale {{ $minuti }} minuti. Scaduto,
        @if ($iscrizione)
            chiedine un altro da «Password dimenticata?» nella pagina di accesso.
        @elseif ($invito)
            chiedi a chi ti ha creato l'account di rimandartelo.
        @else
            puoi richiederne un altro dalla pagina di accesso.
        @endif
    </p>

    @if ($iscrizione)
        <p style="margin:0 0 16px; font-size:13px; color:#6b7280; line-height:1.55;">
            Se non ti sei iscritto tu, ignora il messaggio: senza questo link
            nessuno può entrare nell'account.
        </p>
    @endif

    @unless ($invito)
        <p style="margin:0 0 16px; font-size:13px; color:#6b7280; line-height:1.55;">
            Se non hai chiesto tu questo cambio, ignora il messaggio: la password
            attuale resta valida e nessuno può cambiarla senza questo link.
        </p>
    @endunless

    <p style="margin:22px 0 0; font-size:12px; color:#9aa5b1; line-height:1.5;">
        Se il pulsante non funziona, copia questo indirizzo nel browser:<br>
        <span style="word-break:break-all;">{{ $url }}</span>
    </p>
</div>
</div>
</body>
</html>
