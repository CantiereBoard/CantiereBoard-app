{{--
    La mail che accompagna il verbale.

    Il corpo lo scrive lo studio nelle impostazioni, con i segnaposti gia'
    sostituiti da `TestoMailVerbale`. Qui si stampa **escato**: quel testo lo
    batte una persona, e i valori che ci finiscono dentro — nomi di imprese,
    titoli di verbali — li battono altre persone ancora.

    Sotto restano le imprese presenti, che nel corpo possono esserci o no
    secondo come lo studio ha scritto il testo, ma che chi riceve la mail
    guarda per prime.
--}}
<!DOCTYPE html>
<html lang="it">
<head><meta charset="utf-8"></head>
<body style="font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; color:#1c2733; background:#f4f6f9; margin:0; padding:24px;">
    <div style="max-width:560px; margin:0 auto; background:#fff; border:1px solid #e2e6ec; border-radius:12px; overflow:hidden;">
        @include('emails.intestazione', ['intestazione' => $intestazione])
        <div style="padding:22px;">
            <h2 style="margin:0 0 12px; font-size:18px; color:#0F2231;">
                {{ $verbale->nomeSpecie() }}
            </h2>

            <div style="margin:0 0 16px; color:#44505d; line-height:1.55;">
                {!! nl2br(e($corpo)) !!}
            </div>

            @if($verbale->impresePresenti->isNotEmpty())
                <p style="margin:0 0 4px; color:#6b7785; font-size:13px;"><strong>{{ $verbale->isProvvedimento() ? 'Imprese interessate' : 'Imprese presenti' }}:</strong>
                    {{ $verbale->impresePresenti->pluck('ragione_sociale')->join(', ') }}
                </p>
            @endif

            @if($verbale->foto->isNotEmpty())
                <p style="margin:8px 0 0; color:#6b7785; font-size:13px;">
                    Il verbale allegato contiene
                    <strong>{{ $verbale->foto->count() }}</strong>
                    {{ $verbale->foto->count() === 1 ? 'foto' : 'foto' }}.
                </p>
            @endif

            {{-- A chi è andato, scritto per esteso. Gli indirizzi sono già
                 tutti nel campo «a» del messaggio, ma quel campo i programmi di
                 posta lo accorciano — «e altri 4» — proprio quando la domanda
                 è se l'abbia ricevuto anche l'impresa. Qui restano leggibili, e
                 restano anche quando la mail viene inoltrata. --}}
            @if(!empty($destinatari))
                <p style="margin:16px 0 0; color:#6b7785; font-size:13px;">
                    <strong>Inviato a:</strong>
                    {{ implode(', ', $destinatari) }}
                </p>
            @endif

            <p style="margin:16px 0 0; color:#9aa3ad; font-size:12px;">
                Documento generato da <a href="https://cantiereboard.it/" target="_blank" style="color:inherit;">CantiereBoard</a>, l'ERP per i tuoi cantieri.
            </p>
        </div>
    </div>
</body>
</html>
