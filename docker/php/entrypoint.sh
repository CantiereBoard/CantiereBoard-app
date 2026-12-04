#!/bin/bash
set -e

cd /var/www/html

echo "==> Gestionale Sicurezza Cantieri - avvio container app"

# Le cache di Laravel sono PHP che il framework esegue a ogni avvio
# (bootstrap/cache/*.php, le viste compilate) o dati che deserializza (la
# cache su file), e stanno in cartelle scrivibili da www-data. Chi riuscisse a
# eseguire comandi come www-data (nella demo, con un file costruito apposta
# per LibreDWG o poppler) potrebbe lasciarci il suo codice: il ripristino
# notturno gira come www-data e lo eseguirebbe senza toglierlo, e i comandi
# artisan qui sotto, da root, gli darebbero root nel container, da cui src/ è
# scrivibile. Quindi si buttano prima di qualunque comando artisan: Laravel le
# ricostruisce da sé, e `optimize:clear` più sotto le svuotava già a ogni
# avvio, solo troppo tardi.
rm -f bootstrap/cache/*.php
find storage/framework/views storage/framework/cache -mindepth 1 ! -name .gitignore -delete 2>/dev/null || true

# Un dominio ospitato su questa stessa macchina (la propria istanza ntfy) va
# fatto puntare al container del reverse proxy: dettagli e motivi nello script.
# Non deve mai impedire l'avvio, da qui il `|| true`.
bash /usr/local/bin/rete-interna.sh || true

# Install PHP dependencies if missing
if [ ! -d "vendor" ]; then
    echo "==> composer install"
    composer install --no-interaction --prefer-dist --optimize-autoloader
fi

# Prepare .env
if [ ! -f ".env" ]; then
    echo "==> creazione .env da .env.example"
    cp .env.example .env
fi

# Generate app key if not set
if ! grep -q "^APP_KEY=base64:" .env; then
    echo "==> php artisan key:generate"
    php artisan key:generate --force
fi

# Storage symlink
php artisan storage:link || true

# Wait for the database
echo "==> attendo il database..."
until php -r "try { new PDO('mysql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT'), getenv('DB_USERNAME'), getenv('DB_PASSWORD')); exit(0); } catch (Exception \$e) { exit(1); }" 2>/dev/null; do
    sleep 2
done
echo "==> database raggiungibile"

# Run migrations and seeders
echo "==> php artisan migrate --seed"
php artisan migrate --force --seed

# I file caricati stanno in data/file, montata su storage/app/public. Su
# un'installazione di prima, finché non si lancia docker/dati/riordina.sh, la
# cartella è vuota mentre il database cita centinaia di file: il programma
# parte lo stesso e risponde «file non trovato» a ogni download. Non lo si
# ferma, perché i dati non corrono rischi (sono ancora al posto vecchio), ma
# lo si dice in modo che si veda nei log.
if [ -z "$(find storage/app/public -mindepth 1 -maxdepth 1 ! -name .gitignore -print -quit)" ]; then
    citati=$(php -r "try { \$p = new PDO('mysql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT').';dbname='.getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD')); echo (int) \$p->query('SELECT (SELECT COUNT(*) FROM documents) + (SELECT COUNT(*) FROM allegati) + (SELECT COUNT(*) FROM disegni)')->fetchColumn(); } catch (Exception \$e) { echo 0; }" 2>/dev/null || echo 0)
    if [ "${citati:-0}" -gt 0 ]; then
        echo "!!! ATTENZIONE: il database cita $citati file, ma data/file è vuota."
        echo "!!! I file di un'installazione precedente vanno spostati una volta sola:"
        echo "!!!   docker compose stop && bash docker/dati/riordina.sh && docker compose up -d"
    fi
fi

# Cache clear (dev friendly)
php artisan optimize:clear || true

# Permessi: php-fpm gira come www-data e deve poter scrivere su storage.
# IMPORTANTE: va fatto DOPO i comandi artisan qui sopra (eseguiti come root),
# altrimenti laravel.log resta di proprietà di root e fpm non può scriverci.
chown -R www-data:www-data storage bootstrap/cache || true
chmod -R 775 storage bootstrap/cache || true

echo "==> avvio php-fpm"
exec "$@"
