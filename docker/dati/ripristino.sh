#!/usr/bin/env bash
# Rimette un'installazione com'era al momento di un backup fatto con backup.sh.
#
#   bash docker/dati/ripristino.sh backup/cantiereboard-20261203-030000
#
# **Sostituisce** database e file con quelli del backup: quello che è stato
# fatto dopo si perde. Per questo chiede conferma, a meno di --si.
#
# Funziona anche su una macchina nuova: si clona il repository, si copia lì la
# cartella del backup, si crea il `.env` della radice con le password del
# database e si lancia questo script, che accende da sé quello che serve. Il
# `src/.env`, se manca, lo prende dal backup.
#
# ## La APP_KEY
#
# Alcuni campi del database sono cifrati con la APP_KEY di `src/.env`. Se
# quella attuale è diversa da quella del backup, il database rimesso conterrebbe
# campi illeggibili: lo script si ferma e chiede di scegliere.
#
#   --env        rimette anche src/.env dal backup (quello di adesso resta in
#                src/.env.prima-del-ripristino)
#   --tieni-env  tiene src/.env com'è, sapendo che i campi cifrati andranno
#                reinseriti
#
# ## Il backup di un'altra installazione
#
#   --senza-scheduler  alla fine riaccende tutto tranne lo scheduler
#
# Serve quando il backup viene da un'installazione che resta accesa, come per
# separare uno studio su una copia nuova (docs/bunt.md). Lo scheduler
# acceso spedirebbe subito, da qui, i promemoria che sta spedendo anche
# l'altra, a tutti gli studi del backup: doppi, finché non si è tolto quello
# che qui non deve stare. Lo si accende dopo, con `docker compose up -d`.
#
# ## Un backup più vecchio del codice
#
# Va bene: all'avvio il container lancia le migrazioni, che portano il database
# del backup alla versione del codice di adesso. Il contrario (un backup più
# nuovo del codice) no: prima si porta il codice almeno al commit scritto nel
# file `versione` del backup.

set -euo pipefail

cd "$(dirname "$0")/../.."

CARTELLA=""
CONFERMATO=0
ENV_MODO=""
SCHEDULER=1

for argomento in "$@"; do
    case "$argomento" in
        --si) CONFERMATO=1 ;;
        --env) ENV_MODO=rimetti ;;
        --tieni-env) ENV_MODO=tieni ;;
        --senza-scheduler) SCHEDULER=0 ;;
        -*) echo "Opzione sconosciuta: $argomento" >&2; exit 2 ;;
        *) CARTELLA="$argomento" ;;
    esac
done

if [ -z "$CARTELLA" ] || [ ! -f "$CARTELLA/database.sql.gz" ] || [ ! -f "$CARTELLA/file.tar" ]; then
    echo "Uso: bash docker/dati/ripristino.sh <cartella del backup> [--si] [--env|--tieni-env] [--senza-scheduler]" >&2
    echo "La cartella deve contenere database.sql.gz e file.tar (vedi backup.sh)." >&2
    exit 2
fi

chiave() { grep -E '^APP_KEY=' "$1" 2>/dev/null | head -1 | cut -d= -f2- || true; }

if [ ! -f src/.env ]; then
    ENV_MODO=rimetti
elif [ -f "$CARTELLA/env" ] && [ "$(chiave src/.env)" != "$(chiave "$CARTELLA/env")" ] && [ -z "$ENV_MODO" ]; then
    echo "La APP_KEY di src/.env è diversa da quella del backup." >&2
    echo "Con la chiave di adesso i campi cifrati del backup non si leggerebbero." >&2
    echo "Rilancia con --env (rimette src/.env dal backup) o --tieni-env (lo tiene)." >&2
    exit 1
fi

echo "Backup:  $CARTELLA (codice $(cat "$CARTELLA/versione" 2>/dev/null || echo '?'))"
echo "Codice:  $(git rev-parse HEAD 2>/dev/null || echo '?')"
echo
echo "Database e file di questa installazione verranno SOSTITUITI da quelli del backup."

if [ "$CONFERMATO" -ne 1 ]; then
    read -r -p "Scrivi «ripristina» per procedere: " risposta
    [ "$risposta" = "ripristina" ] || { echo "Annullato."; exit 1; }
fi

if [ "$ENV_MODO" = rimetti ]; then
    [ -f src/.env ] && cp src/.env src/.env.prima-del-ripristino
    cp "$CARTELLA/env" src/.env
    echo "==> src/.env rimesso dal backup"
fi

# Nessuno deve scrivere mentre si sostituisce: né le pagine né lo scheduler.
echo "==> fermo applicazione, scheduler e web"
docker compose stop app scheduler web 2>/dev/null || true

echo "==> accendo il database"
docker compose up -d db
until docker compose exec -T db sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" -e "SELECT 1"' >/dev/null 2>&1; do
    sleep 2
done

echo "==> database"
# Si ricrea da vuoto e non si importa sopra: una tabella nata dopo il backup
# resterebbe lì, e la migrazione che la crea fallirebbe dicendo che c'è già.
docker compose exec -T db sh -c 'exec mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" -e "
    DROP DATABASE IF EXISTS \`$MYSQL_DATABASE\`;
    CREATE DATABASE \`$MYSQL_DATABASE\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    GRANT ALL PRIVILEGES ON \`$MYSQL_DATABASE\`.* TO \`$MYSQL_USER\`@\`%\`;"'
gunzip -c "$CARTELLA/database.sql.gz" \
    | docker compose exec -T db sh -c 'exec mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"'

echo "==> file"
# Come per il database: prima si svuota, poi si rimette. Un file caricato dopo
# il backup non lo cita più nessuno, e resterebbe a occupare spazio per sempre.
mkdir -p data/file
docker compose run --rm --no-deps -T --entrypoint sh app -c '
    set -e
    find storage/app/public -mindepth 1 -maxdepth 1 ! -name .gitignore -exec rm -rf {} +
    tar -C storage/app/public -xf -
    chown -R www-data:www-data storage/app/public
' < "$CARTELLA/file.tar"

if [ "$SCHEDULER" -eq 1 ]; then
    echo "==> riaccendo tutto (le migrazioni girano all'avvio)"
    docker compose up -d
else
    echo "==> riaccendo tutto tranne lo scheduler (le migrazioni girano all'avvio)"
    docker compose up -d db app web
    echo "Lo scheduler resta spento: niente promemoria da qui finché non lanci «docker compose up -d»."
fi

echo
echo "Fatto. Per seguire l'avvio: docker compose logs -f app"
