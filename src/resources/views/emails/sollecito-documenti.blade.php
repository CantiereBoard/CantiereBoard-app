{{--
    La richiesta di rinnovare i documenti di un cantiere.

    Il corpo è quello riletto nell'anteprima, con l'elenco dei documenti già
    dentro: si stampa **escato**, perché lo batte una persona e i nomi che ci
    finiscono li battono altre ancora.
--}}
<!DOCTYPE html>
<html lang="it">
<head><meta charset="utf-8"></head>
<body style="font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; color:#1c2733; background:#f4f6f9; margin:0; padding:24px;">
    <div style="max-width:560px; margin:0 auto; background:#fff; border:1px solid #e2e6ec; border-radius:12px; overflow:hidden;">
        @include('emails.intestazione', ['organizzazione' => $organizzazione])
        <div style="padding:22px;">
            <div style="margin:0; color:#44505d; line-height:1.55;">
                {!! nl2br(e($corpo)) !!}
            </div>

            <p style="margin:16px 0 0; color:#9aa3ad; font-size:12px;">
                Inviato con <a href="https://cantiereboard.it/" target="_blank" style="color:inherit;">CantiereBoard</a>, l'ERP per i tuoi cantieri.
            </p>
        </div>
    </div>
</body>
</html>
