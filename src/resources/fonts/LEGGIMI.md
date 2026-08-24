# Perché c'è un font qui dentro

Il visualizzatore dei disegni disegna il testo delle tavole — quote, numeri di
locale, cartigli — trasformando i glifi di un font TrueType in geometria. Se non
gli si passa nessun font, **il testo non viene disegnato affatto**: si vedono le
linee e non le scritte.

I CAD usano di norma font SHX di AutoCAD, che sono proprietari e che comunque il
visualizzatore non sa leggere. Liberation Sans è la sostituzione ragionevole:
ha le stesse metriche di Arial, che è il font TrueType più usato nelle tavole, e
copre l'alfabeto latino con gli accenti italiani.

Licenza: SIL Open Font License 1.1 (vedi `LiberationSans-LICENSE.txt`), che
consente la ridistribuzione anche dentro un prodotto commerciale.
