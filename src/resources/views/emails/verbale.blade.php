<!DOCTYPE html>
<html lang="it">
<head><meta charset="utf-8"></head>
<body style="font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; color:#1c2733; background:#f4f6f9; margin:0; padding:24px;">
    <div style="max-width:560px; margin:0 auto; background:#fff; border:1px solid #e2e6ec; border-radius:12px; overflow:hidden;">
        <div style="background:#16293f; color:#dfe6ee; padding:16px 22px; font-weight:700;">
            🦺 BuntCSE — Sicurezza Cantieri
        </div>
        <div style="padding:22px;">
            <h2 style="margin:0 0 6px; font-size:18px; color:#16293f;">Verbale di cantiere</h2>
            <p style="margin:0 0 16px; color:#44505d;">
                In allegato il verbale del cantiere <strong>{{ $verbale->cantiere->nome }}</strong>
                in data <strong>{{ $verbale->data_verbale->format('d/m/Y') }}</strong>@if($verbale->titolo) — {{ $verbale->titolo }}@endif.
            </p>

            @if($verbale->impresePresenti->isNotEmpty())
                <p style="margin:0 0 4px; color:#6b7785; font-size:13px;"><strong>Imprese presenti:</strong>
                    {{ $verbale->impresePresenti->pluck('ragione_sociale')->join(', ') }}
                </p>
            @endif

            <p style="margin:16px 0 0; color:#9aa3ad; font-size:12px;">
                Documento di sola lettura generato automaticamente dal gestionale.
            </p>
        </div>
    </div>
</body>
</html>
