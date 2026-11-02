# ============================================================================
# Stadio a parte: GNU LibreDWG, il convertitore da DWG a DXF
# ============================================================================
#
# Serve al modulo disegni. DWG è il formato proprietario di AutoCAD e nel
# browser non si legge: l'unico modo di mostrarlo è convertirlo in DXF, e
# l'unica implementazione libera che sappia aprirlo è LibreDWG.
#
# Sta in uno stadio suo e ne esce **un solo binario**, non una libreria da
# collegare. La distinzione è di licenza prima che di tecnica: LibreDWG è
# GPL-3.0, e un programma esterno chiamato come processo è aggregazione — quello
# che CantiereBoard può concedere in licenza commerciale non cambia (vedi
# LICENSING.md). Con `--disable-shared` il binario si porta dentro la libreria e
# non ha altre dipendenze oltre alla libc, quindi basta copiarlo.
#
# La compilazione aggiunge qualche minuto alla costruzione dell'immagine. È il
# prezzo di non dipendere da un servizio esterno per aprire i disegni dei
# clienti, che sono documenti di progetto e non devono uscire da qui.
#
# Se un giorno lo si volesse togliere: senza `dwg2dxf` il modulo continua a
# funzionare con i file DXF, che si esportano da qualunque CAD.
FROM php:8.4-fpm AS libredwg

ARG LIBREDWG_VERSIONE=0.14
ARG LIBREDWG_SHA256=cb6ee0b078c6d9e0f09d66f1feac33ba6342df88ae544e9f9335fab475218351

RUN apt-get update && apt-get install -y --no-install-recommends \
    build-essential \
    ca-certificates \
    curl \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /tmp/libredwg

# --disable-python non è un vezzo: senza, configure si ferma cercando un
# interprete che serve solo ai binding e ai test.
RUN curl -fsSLO "https://github.com/LibreDWG/libredwg/releases/download/${LIBREDWG_VERSIONE}/libredwg-${LIBREDWG_VERSIONE}.tar.gz" \
    && echo "${LIBREDWG_SHA256}  libredwg-${LIBREDWG_VERSIONE}.tar.gz" | sha256sum -c - \
    && tar xzf "libredwg-${LIBREDWG_VERSIONE}.tar.gz" \
    && cd "libredwg-${LIBREDWG_VERSIONE}" \
    && ./configure \
        --disable-bindings \
        --disable-python \
        --disable-docs \
        --disable-shared \
        --enable-release \
        --prefix=/usr/local \
    && make -j"$(nproc)" \
    && make install-strip


# ============================================================================
# L'immagine vera
# ============================================================================
FROM php:8.4-fpm

# Il convertitore DWG → DXF del modulo disegni: un binario solo, senza la
# libreria e senza gli strumenti di compilazione che sono serviti a farlo.
COPY --from=libredwg /usr/local/bin/dwg2dxf /usr/local/bin/dwg2dxf

# System dependencies
#
# poppler-utils porta `pdftotext`, che legge il testo dei documenti caricati
# perché la pagina pubblica del cantiere possa cercarci dentro. Come
# `dwg2dxf`, si chiama come programma a parte: vedi config/documenti.php.
RUN apt-get update && apt-get install -y \
    git \
    poppler-utils \
    curl \
    zip \
    unzip \
    libpng-dev \
    libjpeg62-turbo-dev \
    libwebp-dev \
    libonig-dev \
    libxml2-dev \
    libzip-dev \
    default-mysql-client \
    && rm -rf /var/lib/apt/lists/*

# PHP extensions required by Laravel
#
# GD va configurato per JPEG e WebP prima di compilarlo: senza, sa leggere
# solo il PNG, e ogni foto fatta con un telefono — che è un JPEG — veniva
# rifiutata come «immagine illeggibile» (foto del cantiere, copie per la
# stampa dei verbali). Le librerie sono quelle installate qui sopra.
RUN docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo_mysql mbstring exif pcntl bcmath gd zip

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Entrypoint that installs deps, prepares Laravel and starts php-fpm
COPY docker/php/entrypoint.sh /usr/local/bin/entrypoint.sh
# Raggiungibilità dei domini ospitati su questa stessa macchina: serve sia a
# `app` sia a `scheduler`, che condividono l'immagine.
COPY docker/php/rete-interna.sh /usr/local/bin/rete-interna.sh
RUN chmod +x /usr/local/bin/entrypoint.sh /usr/local/bin/rete-interna.sh

EXPOSE 9000
ENTRYPOINT ["entrypoint.sh"]
CMD ["php-fpm"]
