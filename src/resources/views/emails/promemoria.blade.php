<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <title>Promemoria</title>
</head>
<body style="margin:0; padding:24px; background:#f5f6f7; font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif; color:#1f2933;">
<div style="max-width:560px; margin:0 auto; background:#fff; border-radius:10px; overflow:hidden;">
@include('emails.intestazione', ['organizzazione' => $organizzazione])
<div style="padding:28px;">

    <p style="margin:0 0 4px; font-size:12px; letter-spacing:.08em; text-transform:uppercase; color:#6b7280;">
        Promemoria
    </p>

    <h1 style="margin:0 0 18px; font-size:20px;">
        {{ $lavorazione?->nome ?? 'Lavorazione' }}
    </h1>

    <table style="width:100%; border-collapse:collapse; font-size:14px;">
        @if ($cantiere)
            <tr>
                <td style="padding:6px 0; color:#6b7280; width:120px;">Cantiere</td>
                <td style="padding:6px 0;"><strong>{{ $cantiere->nome }}</strong></td>
            </tr>
        @endif
        @if ($gantt)
            <tr>
                <td style="padding:6px 0; color:#6b7280;">Diagramma</td>
                <td style="padding:6px 0;">{{ $gantt->nome }}</td>
            </tr>
        @endif
        <tr>
            <td style="padding:6px 0; color:#6b7280;">Date</td>
            <td style="padding:6px 0;">
                @if ($lavorazione?->haDate())
                    {{ $lavorazione->data_inizio->format('d/m/Y') }} → {{ $lavorazione->data_fine->format('d/m/Y') }}
                @else
                    <span style="color:#6b7280;">non ancora definite</span>
                @endif
            </td>
        </tr>
        @if ($lavorazione && $lavorazione->avanzamento > 0)
            <tr>
                <td style="padding:6px 0; color:#6b7280;">Avanzamento</td>
                <td style="padding:6px 0;">{{ $lavorazione->avanzamento }}%</td>
            </tr>
        @endif
        @unless ($lavorazione?->confermata)
            <tr>
                <td style="padding:6px 0; color:#6b7280;">Stato</td>
                <td style="padding:6px 0;">da confermare</td>
            </tr>
        @endunless
    </table>

    @if ($promemoria->nota)
        <div style="margin-top:20px; padding:14px 16px; background:#f5f6f7; border-radius:8px; font-size:14px; white-space:pre-line;">{{ $promemoria->nota }}</div>
    @endif

    @if ($cantiere)
        <p style="margin:24px 0 0;">
            <a href="{{ rtrim(config('app.url'), '/') }}/cantieri/{{ $cantiere->id }}"
               style="display:inline-block; padding:10px 18px; background:#2f9e69; color:#fff; text-decoration:none; border-radius:6px; font-size:14px;">
                Apri il cantiere
            </a>
        </p>
    @endif

    <p style="margin:24px 0 0; font-size:12px; color:#9aa5b1;">
        Ricevi questo messaggio perché è stato impostato un promemoria su questa
        lavorazione in {{ config('app.name') }}.
    </p>
</div>
</div>
</body>
</html>
