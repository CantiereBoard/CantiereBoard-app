#!/usr/bin/env bash
# Il backup completo di un'installazione, a stack acceso.
#
#   bash docker/dati/backup.sh                 # in backup/, tiene gli ultimi 14
#   bash docker/dati/backup.sh /mnt/disco 30   # altrove, tiene gli ultimi 30
#
# Ne esce una cartella `cantiereboard-AAAAMMGG-HHMMSS/` con dentro tutto quello
# che serve per rimettere in piedi l'installazione, anche su un'altra macchina:
#
#   database.sql.gz   il database, esportato in una transazione sola
#   file.tar          tutti i file caricati (data/file)
#   env               src/.env: senza la sua APP_KEY i campi cifrati del
#                     database (le credenziali dei canali di notifica, per
#                     dire) non si leggono più
#   versione          il commit del codice da cui è stato fatto
#
# Per rimetterlo: bash docker/dati/ripristino.sh <cartella>
#
# ## Perché a stack acceso
#
# Il database si esporta con `--single-transaction`: una fotografia coerente
# senza fermare nessuno. I file si archiviano mentre il programma gira, e un
# caricamento che arriva proprio in quel secondo può restare fuori; non
# succede niente di peggio, perché nessun file viene mai riscritto sul posto
# (ogni caricamento ha un nome nuovo). Copiare `data/db` a caldo, invece, dà
# un database rotto: per questo si passa dall'esportazione.
#
# ## Perché una cartella e non un archivio solo
#
# I file sono il grosso, e foto e PDF non si comprimono. Metterli in un
# archivio dentro un altro archivio vorrebbe dire scriverli due volte sul
# disco, e averne bisogno del doppio dello spazio, per niente.
#
# Contiene la APP_KEY e la password del database: la cartella nasce leggibile
# solo da chi la crea, e va custodita come tale.

set -euo pipefail

cd "$(dirname "$0")/../.."

DESTINAZIONE="${1:-backup}"
TIENI="${2:-14}"

if ! docker compose ps --status running --services 2>/dev/null | grep -qx db; then
    echo "Il database non è acceso: accendi lo stack con «docker compose up -d»." >&2
    exit 1
fi

CARTELLA="$DESTINAZIONE/cantiereboard-$(date +%Y%m%d-%H%M%S)"
mkdir -p "$CARTELLA"
chmod 700 "$CARTELLA"

# Una cartella a metà non deve sembrare un backup.
trap 'echo "Backup NON riuscito: tolgo $CARTELLA" >&2; rm -rf "$CARTELLA"' ERR

echo "==> database"
# Le credenziali le legge il container dal proprio ambiente: non passano da
# questa shell e non finiscono nella lista dei processi dell'host.
docker compose exec -T db sh -c \
    'exec mariadb-dump --single-transaction --quick --routines --triggers \
        --default-character-set=utf8mb4 -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' \
    | gzip > "$CARTELLA/database.sql.gz"

echo "==> file"
# Dal container e non dall'host: i file appartengono a www-data, e l'utente
# dell'host non sempre li può leggere. Se `app` è spento se ne accende uno
# usa e getta con gli stessi montaggi.
if docker compose ps --status running --services | grep -qx app; then
    docker compose exec -T app tar -C storage/app/public --exclude=./.gitignore -cf - . \
        > "$CARTELLA/file.tar"
else
    docker compose run --rm --no-deps -T --entrypoint tar app \
        -C storage/app/public --exclude=./.gitignore -cf - . > "$CARTELLA/file.tar"
fi

echo "==> configurazione"
cp src/.env "$CARTELLA/env"
git rev-parse HEAD > "$CARTELLA/versione" 2>/dev/null || echo "sconosciuta" > "$CARTELLA/versione"

trap - ERR

echo "==> fatto: $CARTELLA ($(du -sh "$CARTELLA" | cut -f1))"

# I backup più vecchi se ne vanno, tenendo gli ultimi $TIENI. Solo le cartelle
# con il nome che questo script dà: in una destinazione condivisa con altro,
# nient'altro viene toccato.
if [ "$TIENI" -gt 0 ]; then
    find "$DESTINAZIONE" -mindepth 1 -maxdepth 1 -type d -name 'cantiereboard-????????-??????' \
        | sort -r | tail -n +"$((TIENI + 1))" | while read -r vecchio; do
            echo "==> tolgo il backup vecchio $(basename "$vecchio")"
            rm -rf "$vecchio"
        done
fi
