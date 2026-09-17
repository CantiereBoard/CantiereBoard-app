{{-- Email e referenti di un'impresa, un artigiano o un tecnico, in una cella.
     Un blocco solo per le tre anagrafiche: il fascicolo li scrive tutti allo
     stesso modo, e tre copie divergerebbero alla prima modifica. --}}
@foreach ($entita->indirizziEmail as $indirizzo)
    <div>{{ $indirizzo->email }}@if ($indirizzo->etichetta) <span class="muted">({{ $indirizzo->etichetta }})</span>@endif</div>
@endforeach
@foreach ($entita->referenti as $referente)
    <div>
        {{ $referente->nome ?? 'Telefono' }}@if ($referente->ruolo) <span class="muted">({{ $referente->ruolo }})</span>@endif
        @if ($referente->telefono) · {{ $referente->telefono }}@endif
    </div>
@endforeach
@if ($entita->indirizziEmail->isEmpty() && $entita->referenti->isEmpty())
    <span class="muted">—</span>
@endif
