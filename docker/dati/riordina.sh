#!/usr/bin/env bash
# Porta i file caricati nella cartella unica `data/file/`. Si lancia una volta
# sola, su un'installazione che esisteva prima di questo cambiamento.
#
# ## Perché
#
# Fino a qui solo i documenti stavano fuori dal codice, in `data/documenti/`.
# Tutto il resto (disegni, fotografie, allegati delle note, foto dei verbali,
# loghi, timbri, inquadramenti del PSC) finiva in `src/storage/app/public/`,
# dentro la cartella del codice e fuori da `data/`. La documentazione diceva
# che per fare il backup bastava copiare `data/`, e chi l'avesse fatto avrebbe
# perso proprio disegni e fotografie.
#
# Adesso l'intero disco `public` di Laravel è `data/file/`, montato al posto di
# `storage/app/public`: tutto quello che si carica sta in un posto solo.
#
# ## Cosa fa
#
# 1. sposta `data/documenti/` in `data/file/documenti/`;
# 2. sposta ogni altra cartella di `src/storage/app/public/` in `data/file/`.
#    Se nel frattempo il programma ha già scritto in `data/file/` una cartella
#    con lo stesso nome (succede se lo stack è ripartito prima di questo
#    script), le due si fondono senza sovrascrivere niente.
#
# Non tocca `src/storage/app/public/documenti/`. È la cartella su cui era
# montato `data/documenti`: quello che ci sta dentro dal lato dell'host il
# programma non l'ha mai visto, perché il montaggio lo copriva. Sono file
# rimasti da prima che il montaggio esistesse, e non è compito di uno script
# decidere se buttarli. Ne dice solo quanti sono.
#
# ## Come si usa
#
#   docker compose stop
#   bash docker/dati/riordina.sh
#   docker compose up -d
#
# Lanciarlo due volte non fa danni: la seconda non trova più niente da
# spostare. Senza sudo: i file appartengono a www-data, quindi lo spostamento
# lo fa un container usa e getta con l'immagine dell'applicazione.

set -euo pipefail

cd "$(dirname "$0")/../.."

if docker compose ps --status running --services 2>/dev/null | grep -qx app; then
    echo "Lo stack è acceso: fermalo prima con «docker compose stop»." >&2
    echo "Spostare file che il programma sta usando può perdere un caricamento a metà." >&2
    exit 1
fi

mkdir -p data/file

# `--entrypoint sh`: l'entrypoint normale aspetterebbe il database e
# lancerebbe le migrazioni. Qui servono solo i file.
docker compose run --rm --no-deps -T \
    -v "$PWD/src/storage/app/public:/vecchio" \
    -v "$PWD/data:/dati" \
    --entrypoint sh app -s <<'SCRIPT'
set -eu

sposta() {
    origine="$1"
    destinazione="$2"

    if [ ! -e "$destinazione" ]; then
        mv "$origine" "$destinazione"
        return
    fi

    # Una cartella con lo stesso nome c'è già: si fondono, e dove un file
    # esiste da tutte e due le parti si tiene quello che c'è già.
    cp -an "$origine/." "$destinazione/"
    rm -rf "$origine"
}

spostati=0

if [ -d /dati/documenti ]; then
    sposta /dati/documenti /dati/file/documenti
    echo "==> data/documenti -> data/file/documenti"
    spostati=$((spostati + 1))
fi

for voce in /vecchio/* /vecchio/.[!.]*; do
    [ -e "$voce" ] || continue
    nome=$(basename "$voce")

    case "$nome" in
        # Il file che tiene la cartella nel repository resta dov'è.
        .gitignore) continue ;;
        # Il punto di montaggio di prima: vedi in cima.
        documenti) continue ;;
    esac

    sposta "$voce" "/dati/file/$nome"
    echo "==> src/storage/app/public/$nome -> data/file/$nome"
    spostati=$((spostati + 1))
done

chown -R www-data:www-data /dati/file

if [ "$spostati" -eq 0 ]; then
    echo "==> niente da spostare: i file sono già in data/file"
fi

if [ -d /vecchio/documenti ]; then
    rimasti=$(find /vecchio/documenti -type f | wc -l)
    if [ "$rimasti" -gt 0 ]; then
        echo
        echo "Nota: in src/storage/app/public/documenti ci sono $rimasti file che il"
        echo "programma non ha mai visto (li copriva il montaggio di data/documenti)."
        echo "Non li ho toccati: guardali e, se non servono, cancellali."
    fi
fi
SCRIPT

echo
echo "Fatto. Riaccendi lo stack con «docker compose up -d»."
